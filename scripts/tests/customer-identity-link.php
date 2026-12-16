<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesAssignments as Assignments;
use Faoxima\Admin\Reporting\ManualSalesDossier as Dossier;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema;
use Faoxima\Api\Runtime\Auth;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/docs/recovery/spike/customer-identity-link.php';
restore_exception_handler();

function check(bool $valid, string $reason): void
{
    if (!$valid) {
        throw new RuntimeException($reason);
    }
}

function rejects(callable $action, string $reason): void
{
    try {
        $action();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException($reason);
}

function signedConfirmation(int $id, string $challenge, string $botToken): string
{
    $fields = [
        'auth_date' => time(),
        'start_param' => $challenge,
        'user' => json_encode(['id' => $id, 'username' => 'same_fixture_name'], JSON_THROW_ON_ERROR),
    ];
    $checkString = "auth_date={$fields['auth_date']}\nstart_param={$fields['start_param']}\nuser={$fields['user']}";
    $fields['hash'] = hash_hmac('sha256', $checkString, hash_hmac('sha256', $botToken, 'WebAppData', true));
    return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
$pdo->exec('CREATE TEMPORARY TABLE user (id VARCHAR(500) PRIMARY KEY, username VARCHAR(40),
    User_Status VARCHAR(30)) ENGINE=InnoDB DEFAULT COLLATE=utf8mb4_unicode_ci');
$pdo->exec("INSERT INTO user VALUES ('710000000001', 'same_fixture_name', 'active'),
    ('710000000002', 'same_fixture_name', 'active')");
$pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', Auth::sessionTableDefinition()));
$pdo->exec('CREATE TEMPORARY TABLE identity_method (
    type VARBINARY(24) NOT NULL, issuer VARBINARY(191) NOT NULL, external_id VARBINARY(255) NOT NULL,
    user_id VARCHAR(32) NOT NULL, PRIMARY KEY (type, issuer, external_id)
) ENGINE=InnoDB');
$pdo->exec('CREATE TEMPORARY TABLE identity_link_request (
    challenge_hash BINARY(32) PRIMARY KEY, issuer VARBINARY(191) NOT NULL, external_id VARBINARY(255) NOT NULL,
    expected_user_id VARCHAR(32) NOT NULL, expires_at INT UNSIGNED NOT NULL
) ENGINE=InnoDB');

$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, bottype VARCHAR(32), user_info TEXT)');
ManualSales::install($pdo);
ManualSalesDossierSchema::install($pdo);

$telegramA = 710000000001;
$telegramB = 710000000002;
$webA = 'browser-a';
$webB = 'browser-b';
$debtor = Assignments::createPerson($pdo, 'Fixture A', '101', bin2hex(random_bytes(16)));
$owner = Assignments::createPerson($pdo, 'Fixture B', '101', bin2hex(random_bytes(16)));
$subscription = 'c000000000000001';
$order = 'd000000000000001';
$pdo->prepare("INSERT INTO admin_manual_subscription (id, panel_code, panel_name, username, created_at)
    VALUES (?, 'fixture', 'Fixture', 'separate-dossier', 1700000000)")->execute([$subscription]);
$pdo->prepare("INSERT INTO admin_manual_sale
    (id, admin_id, panel_code, panel_name, username, gigabytes, days, amount, ip_limit, state, created_at, subscription_id, order_kind)
    VALUES (?, '101', 'fixture', 'Fixture', 'separate-dossier', 10, 10, 780000, 2, 'delivered', 1700000100, ?, 'renew')")
    ->execute([$order, $subscription]);
Assignments::confirm($pdo, Assignments::preview($pdo, 'debtor', $order, $debtor, 'Fixture order'), '101', bin2hex(random_bytes(16)));
Assignments::confirm($pdo, Assignments::preview($pdo, 'owner', $subscription, $owner, 'Fixture subscription'), '101', bin2hex(random_bytes(16)));
$debtorBefore = Dossier::person($pdo, $debtor);
$ownerBefore = Dossier::person($pdo, $owner);
check($debtorBefore['totals']['outstanding'] === '780000'
    && $debtorBefore['orders']['items'][0]['owner_id'] === $owner
    && array_column($ownerBefore['subscriptions']['items'], 'id') === [$subscription],
    'Fixture must have separate historical debtor and subscription owner');

$botToken = 'fixture-bot-signing-key';
$link = new CustomerIdentityLink('https://identity.example.test', $botToken);
$anotherIssuer = new CustomerIdentityLink('https://other.example.test', $botToken);
$miniAppToken = Auth::issueToken($telegramA);
$challengeA = $link->begin($webA, $telegramA);
$proofA = signedConfirmation($telegramA, $challengeA, $botToken);

rejects(fn () => $link->issueSession($webA), 'Unlinked web principal received a session');
rejects(fn () => $link->complete($webB, $proofA), 'Another web principal consumed A’s link');
rejects(fn () => $anotherIssuer->complete($webA, $proofA), 'Another issuer consumed A’s link');
rejects(fn () => $link->complete($webA, signedConfirmation($telegramB, $challengeA, $botToken)),
    'Another Telegram customer consumed A’s link');
rejects(fn () => $link->complete($webA, signedConfirmation($telegramA, $challengeA, 'fixture-different-bot-key')),
    'Another bot confirmed A’s link');
rejects(fn () => $link->complete($webA, signedConfirmation($telegramA, bin2hex(random_bytes(24)), $botToken)),
    'A confirmation unrelated to the pending request was accepted');
check((int) $pdo->query('SELECT COUNT(*) FROM identity_method')->fetchColumn() === 0
    && (int) $pdo->query('SELECT COUNT(*) FROM miniapp_session')->fetchColumn() === 1,
    'Rejected proofs left no binding or new session');

$link->complete($webA, $proofA);
rejects(fn () => $link->complete($webA, $proofA), 'A consumed confirmation was accepted again');
$link->complete($webA, signedConfirmation($telegramA, $link->begin($webA, $telegramA), $botToken));
check((int) $pdo->query('SELECT COUNT(*) FROM identity_method')->fetchColumn() === 1,
    'Fresh confirmation of the same identity duplicated its binding');
$expired = $link->begin($webB, $telegramB);
$pdo->prepare('UPDATE identity_link_request SET expires_at = 0 WHERE challenge_hash = UNHEX(?)')
    ->execute([hash('sha256', $expired)]);
rejects(fn () => $link->complete($webB, signedConfirmation($telegramB, $expired, $botToken)),
    'Expired challenge was accepted with fresh Telegram evidence');
$link->complete($webB, signedConfirmation($telegramB, $link->begin($webB, $telegramB), $botToken));
rejects(fn () => $link->complete($webA, signedConfirmation($telegramB, $link->begin($webA, $telegramB), $botToken)),
    'A linked web principal was moved to a different customer');
rejects(fn () => $anotherIssuer->issueSession($webA), 'A method was resolved in another issuer');

$sessionA = $link->issueSession($webA);
$sessionB = $link->issueSession($webB);
check($sessionA !== $miniAppToken && $sessionA !== $sessionB
    && Auth::userFromToken($sessionA)['id'] === (string) $telegramA
    && Auth::userFromToken($miniAppToken)['id'] === (string) $telegramA
    && Auth::userFromToken($sessionB)['id'] === (string) $telegramB,
    'Web and Mini App sessions must resolve the same customer without mixing two principals');
$stored = $pdo->query('SELECT LOWER(HEX(token_hash)) FROM miniapp_session')->fetchAll(PDO::FETCH_COLUMN);
check(count($stored) === 3 && in_array(hash('sha256', $sessionA), $stored, true)
    && in_array(hash('sha256', $sessionB), $stored, true), 'Only session hashes were stored');
$pdo->prepare("UPDATE user SET User_Status = 'block' WHERE id = ?")->execute([(string) $telegramB]);
rejects(fn () => $link->issueSession($webB), 'A blocked customer received a web session');
check(Dossier::person($pdo, $debtor) === $debtorBefore && Dossier::person($pdo, $owner) === $ownerBefore,
    'Identity linking changed debtor, owner, or balance');

echo "Customer identity contract passed on " . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION)
    . ": two cross-channel customers, invalid links, replay, session isolation and unchanged dossiers.\n";
