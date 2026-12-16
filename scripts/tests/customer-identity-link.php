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

final class IdentityHttpClient
{
    public ?string $cookie = null;

    public function __construct(private readonly string $url) {}

    public function post(string $path, array $data, int $expected, ?string $fixtureKey = null): array
    {
        $headers = ['Content-Type: application/json'];
        if ($this->cookie !== null) {
            $headers[] = 'Cookie: ' . $this->cookie;
        }
        if ($fixtureKey !== null) {
            $headers[] = 'X-Fixture-Key: ' . $fixtureKey;
        }
        $raw = file_get_contents($this->url . $path, false, stream_context_create(['http' => [
            'method' => 'POST', 'header' => $headers, 'content' => json_encode($data, JSON_THROW_ON_ERROR),
            'ignore_errors' => true, 'timeout' => 5,
        ]]));
        check(preg_match("~^HTTP/\S+ $expected(?: |$)~", $http_response_header[0] ?? '') === 1,
            "Expected HTTP $expected for $path, got " . ($http_response_header[0] ?? 'no response'));
        foreach ($http_response_header as $header) {
            if (preg_match('/^Set-Cookie: (identity_fixture=[^;]+)/i', $header, $match) === 1) {
                $this->cookie = $match[1];
            }
        }
        return $raw === '' ? [] : json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    }
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
$pdo->exec('CREATE TABLE user (id VARCHAR(500) PRIMARY KEY, username VARCHAR(40), User_Status VARCHAR(30),
    number VARCHAR(30), verify INT) ENGINE=InnoDB DEFAULT COLLATE=utf8mb4_unicode_ci');
$pdo->exec("INSERT INTO user VALUES ('710000000001', 'same_fixture_name', 'active', 'none', 0),
    ('710000000002', 'same_fixture_name', 'active', 'none', 0)");
$pdo->exec(Auth::sessionTableDefinition());
$pdo->exec('CREATE TABLE identity_method (
    type VARBINARY(24) NOT NULL, issuer VARBINARY(191) NOT NULL, external_id VARBINARY(255) NOT NULL,
    user_id VARCHAR(32) NOT NULL, PRIMARY KEY (type, issuer, external_id)
) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE identity_link_request (
    challenge_hash BINARY(32) PRIMARY KEY, issuer VARBINARY(191) NOT NULL, external_id VARBINARY(255) NOT NULL,
    browser_hash BINARY(32) NOT NULL, expected_user_id VARCHAR(32) NOT NULL, expires_at INT UNSIGNED NOT NULL,
    confirmed TINYINT NOT NULL DEFAULT 0
) ENGINE=InnoDB');
$pdo->exec('CREATE TABLE admin (id_admin VARCHAR(40) PRIMARY KEY)');
$pdo->exec('CREATE TABLE setting (get_number VARCHAR(50), iran_number VARCHAR(50), verifystart VARCHAR(50))');
$pdo->exec("INSERT INTO setting VALUES ('off', 'off', 'off')");
$pdo->exec('CREATE TABLE channels (link VARCHAR(100) PRIMARY KEY)');
$pdo->exec('CREATE TABLE fixture_membership (user_id VARCHAR(32) PRIMARY KEY, status VARCHAR(30))');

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

$botToken = 'customer-identity-fixture-bot';
$miniAppToken = Auth::issueToken($telegramA);

$fixtureKey = bin2hex(random_bytes(32));
$sessionDir = sys_get_temp_dir() . '/yasb-identity-' . bin2hex(random_bytes(12));
check(mkdir($sessionDir, 0700), 'Could not create fixture session directory');
putenv('FAOXIMA_IDENTITY_FIXTURE_KEY=' . $fixtureKey);
$server = proc_open([PHP_BINARY, '-d', "session.save_path=$sessionDir", '-S', '127.0.0.1:0',
    '-t', __DIR__ . '/fixtures', __DIR__ . '/fixtures/customer-identity-router.php'], [2 => ['pipe', 'w']], $pipes);
putenv('FAOXIMA_IDENTITY_FIXTURE_KEY');
try {
    check(is_resource($server), 'Could not start fixture server');
    stream_set_timeout($pipes[2], 5);
    $startup = fgets($pipes[2]) ?: '';
    check(preg_match('~(http://127\.0\.0\.1:[0-9]+)~', $startup, $address) === 1, 'Fixture server did not start');
    $browserA = new IdentityHttpClient($address[1]);
    $otherBrowserA = new IdentityHttpClient($address[1]);
    $browserB = new IdentityHttpClient($address[1]);
    $webview = new IdentityHttpClient($address[1]);
    $browserA->post('/browser/login', ['subject' => $webA], 204, $fixtureKey);
    $otherBrowserA->post('/browser/login', ['subject' => $webA], 204, $fixtureKey);
    $browserB->post('/browser/login', ['subject' => $webB], 204, $fixtureKey);
    check($browserA->cookie !== null && $otherBrowserA->cookie !== null && $browserA->cookie !== $otherBrowserA->cookie,
        'Same web principal must have independent browser sessions');

    $challengeA = $browserA->post('/browser/begin', ['telegramId' => $telegramA], 201)['challenge'];
    $tryA = ['challenge' => $challengeA];
    $proofA = ['initData' => signedConfirmation($telegramA, $challengeA, $botToken)];
    $browserA->post('/browser/issue', [], 403);
    $browserA->post('/browser/redeem', $tryA, 403);
    $webview->post('/webview/confirm', ['initData' => signedConfirmation($telegramB, $challengeA, $botToken)], 403);
    $webview->post('/webview/confirm', ['initData' => signedConfirmation($telegramA, $challengeA, 'other-fixture-bot')], 403);
    $webview->post('/webview/confirm', ['initData' => signedConfirmation($telegramA, bin2hex(random_bytes(24)), $botToken)], 403);
    $anotherIssuer = new CustomerIdentityLink('https://other.example.test', $botToken);
    rejects(fn () => $anotherIssuer->confirmFromTelegram($proofA['initData']), 'Another issuer confirmed A’s request');
    $webview->post('/webview/confirm', $proofA, 204);
    check($webview->cookie === null, 'WebView approval must not create a browser session');
    $webview->post('/webview/confirm', $proofA, 403);
    $otherBrowserA->post('/browser/redeem', $tryA, 403);
    $browserB->post('/browser/redeem', $tryA, 403);
    $webview->post('/browser/redeem', $tryA, 401);
    check((int) $pdo->query('SELECT COUNT(*) FROM identity_method')->fetchColumn() === 0
        && (int) $pdo->query('SELECT COUNT(*) FROM miniapp_session')->fetchColumn() === 1,
        'Telegram confirmation and other browsers must not create a link or session');

    $pdo->exec("UPDATE setting SET get_number = 'onAuthenticationphone', verifystart = 'onverify'");
    $browserA->post('/browser/redeem', $tryA, 403);
    $pdo->exec("UPDATE user SET number = '989000000001' WHERE id = '710000000001'");
    $browserA->post('/browser/redeem', $tryA, 403);
    $pdo->exec("UPDATE user SET verify = 1 WHERE id = '710000000001'");
    $pdo->exec("INSERT INTO channels VALUES ('@identity_fixture')");
    $browserA->post('/browser/redeem', $tryA, 403);
    $pdo->exec("INSERT INTO fixture_membership VALUES ('710000000001', 'unavailable')");
    $browserA->post('/browser/redeem', $tryA, 403);
    check((int) $pdo->query('SELECT COUNT(*) FROM identity_method')->fetchColumn() === 0,
        'Customer verification and membership refusals must not bind the identity');
    $pdo->exec("UPDATE fixture_membership SET status = 'member'");
    $pdo->exec("CREATE TRIGGER fixture_fail_session BEFORE INSERT ON miniapp_session FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Fixture session write failed'");
    try {
        $browserA->post('/browser/redeem', $tryA, 500);
        check((int) $pdo->query('SELECT COUNT(*) FROM identity_method')->fetchColumn() === 0,
            'A failed session write left a partial identity link');
    } finally {
        $pdo->exec('DROP TRIGGER fixture_fail_session');
    }
    $browserA->post('/browser/redeem', $tryA, 204);
    $browserA->post('/browser/redeem', $tryA, 403);
    $webview->post('/webview/confirm', $proofA, 403);
    $otherBrowserA->post('/browser/customer', [], 401);
    check($browserA->post('/browser/customer', [], 200) === ['id' => (string) $telegramA],
        'Only the original cookie received the first customer session');

    $expire = $pdo->prepare('UPDATE identity_link_request SET expires_at = 0 WHERE challenge_hash = UNHEX(?)');
    $expired = $browserB->post('/browser/begin', ['telegramId' => $telegramB], 201)['challenge'];
    $expire->execute([hash('sha256', $expired)]);
    $webview->post('/webview/confirm', ['initData' => signedConfirmation($telegramB, $expired, $botToken)], 403);
    $expiredAfterApproval = $browserB->post('/browser/begin', ['telegramId' => $telegramB], 201)['challenge'];
    $webview->post('/webview/confirm', ['initData' => signedConfirmation($telegramB, $expiredAfterApproval, $botToken)], 204);
    $expire->execute([hash('sha256', $expiredAfterApproval)]);
    $browserB->post('/browser/redeem', ['challenge' => $expiredAfterApproval], 403);

    $pdo->exec("UPDATE setting SET get_number = 'off', verifystart = 'off'");
    $pdo->exec("INSERT INTO fixture_membership VALUES ('710000000002', 'member')");
    $challengeB = $browserB->post('/browser/begin', ['telegramId' => $telegramB], 201)['challenge'];
    $webview->post('/webview/confirm', ['initData' => signedConfirmation($telegramB, $challengeB, $botToken)], 204);
    $browserB->post('/browser/redeem', ['challenge' => $challengeB], 204);
    check($browserB->post('/browser/customer', [], 200) === ['id' => (string) $telegramB],
        'The second browser must receive its own customer session');
    $conflict = $browserA->post('/browser/begin', ['telegramId' => $telegramB], 201)['challenge'];
    $webview->post('/webview/confirm', ['initData' => signedConfirmation($telegramB, $conflict, $botToken)], 204);
    $browserA->post('/browser/redeem', ['challenge' => $conflict], 403);
    check((int) $pdo->query('SELECT COUNT(*) FROM miniapp_session')->fetchColumn() === 3
        && Auth::userFromToken($miniAppToken)['id'] === (string) $telegramA,
        'Exactly one web session per successful redemption, alongside the existing Mini App session');
    rejects(fn () => $anotherIssuer->issueSession($webA), 'A web method resolved under another issuer');

    $pdo->exec("UPDATE user SET User_Status = 'block' WHERE id = '710000000002'");
    $browserB->post('/browser/issue', [], 403);
    $otherBrowserA->post('/browser/issue', [], 204);
    check($otherBrowserA->post('/browser/customer', [], 200) === ['id' => (string) $telegramA],
        'An independently authenticated browser can subsequently sign in through an established link');
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        fclose($pipes[2]);
        proc_close($server);
    }
    foreach (glob($sessionDir . '/sess_*') ?: [] as $sessionFile) {
        unlink($sessionFile);
    }
    rmdir($sessionDir);
}
check(Dossier::person($pdo, $debtor) === $debtorBefore && Dossier::person($pdo, $owner) === $ownerBefore,
    'Identity linking changed debtor, owner, or balance');

echo 'Customer identity HTTP handoff passed on ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION)
    . ": browser binding, customer gates, replay, expiry, two accounts and unchanged dossiers.\n";
