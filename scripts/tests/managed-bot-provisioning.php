<?php

declare(strict_types=1);

use Faoxima\Telegram\Runtime\ManagedBotProvisioning;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an isolated fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: null, getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '');
$db->exec('SET NAMES utf8mb4 COLLATE utf8mb4_general_ci');
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', SellerBotRegistry::schema()));
$db->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', SellerBotRegistry::credentialSchema()));
$db->exec('CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, agent VARCHAR(5), User_Status VARCHAR(20), expire VARCHAR(40))
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
$db->exec("INSERT INTO user VALUES ('42','n','active',NULL),('42-other','n','active',NULL)");
$db->exec("INSERT INTO seller_bot_registry (bot_id, tenant_id, channel, owner_id, requested_by, confirmed_at)
    VALUES (124,22,'seller',42,'managed-bot',UTC_TIMESTAMP())");
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["42"],"seller":["42"]}');
putenv('FAOXIMA_STAGING_PRIMARY_MINIAPP_TESTERS=["42"]');

function requireProvisioning(bool $valid): void
{
    if (!$valid) throw new RuntimeException('Unexpected managed bot provisioning state');
}

$offer = ['offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 91000]]];
$channels = [
    'primary' => ['sellerId' => 21, 'botToken' => '101:fixture-primary',
        'webhookSecret' => str_repeat('a', 64)] + $offer,
    'seller' => ['sellerId' => 22, 'webOnly' => true, 'managedOwner' => 42] + $offer,
];
$calls = [];
$api = [
    '101:fixture-primary:getMe' => ['id' => 101, 'is_bot' => true, 'can_manage_bots' => true],
    '101:fixture-primary:getManagedBotToken' => '124:fixture-child',
    '124:fixture-child:getMe' => ['id' => 124, 'is_bot' => true, 'username' => 'FixtureAgentBot'],
    '124:fixture-child:getWebhookInfo' => ['url' => '', 'pending_update_count' => 0],
];
$provider = static function (string $token, string $method, array $fields) use (&$calls, &$api): mixed {
    $calls[] = [$method, $fields];
    return $api[$token . ':' . $method] ?? null;
};
$origin = 'https://store.fixture.test';
$miniApp = $origin . '/app/seller.php';
$prepare = static fn (array $candidate = []) => ManagedBotProvisioning::prepare($db,
    json_encode($candidate ?: $channels, JSON_THROW_ON_ERROR), $origin, $miniApp, $provider);
$rejected = static function (callable $attempt): void {
    try {
        $attempt();
    } catch (DomainException) {
        return;
    }
    throw new RuntimeException('Unexpectedly prepared an invalid managed bot');
};

$bundle = $prepare();
$seller = $bundle['coreChannel']['seller'];
requireProvisioning($calls === [['getMe', []], ['getManagedBotToken', ['user_id' => 124]], ['getMe', []], ['getWebhookInfo', []]]);
requireProvisioning($seller['registrationOwner'] === 42 && $seller['sellerId'] === 22 && $seller['agentSetup'] === true
    && $seller['identityApp'] === 'FixtureAgentBot' && !isset($seller['webOnly']) && !isset($seller['managedOwner'])
    && $bundle['workerChannel']['seller']['webhookSecret'] === $seller['webhookSecret']
    && array_keys($bundle['workerChannel']) === ['seller']);

foreach ([
    ['101:fixture-primary:getMe', ['id' => 102, 'is_bot' => true, 'can_manage_bots' => true], 1],
    ['101:fixture-primary:getMe', ['id' => 101, 'is_bot' => true, 'can_manage_bots' => false], 1],
    ['101:fixture-primary:getManagedBotToken', '125:another-fixture', 2],
    ['124:fixture-child:getMe', ['id' => 125, 'is_bot' => true, 'username' => 'FixtureAgentBot'], 3],
    ['124:fixture-child:getWebhookInfo', ['url' => 'https://already.fixture.test/webhook'], 4],
] as [$key, $reply, $expectedCalls]) {
    $previous = $api[$key];
    $api[$key] = $reply;
    $calls = [];
    $rejected($prepare);
    requireProvisioning(count($calls) === $expectedCalls);
    $api[$key] = $previous;
}

$calls = [];
$rejected(static fn () => ManagedBotProvisioning::prepare($db, json_encode($channels, JSON_THROW_ON_ERROR),
    $origin, 'https://other.fixture.test/app/seller.php', $provider));
putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["42"],"seller":["43"]}');
$rejected($prepare);
putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["42"],"seller":["42"]}');
$bad = ['seller' => ['managedOwner' => 43] + $channels['seller']] + $channels;
$rejected(static fn () => $prepare($bad));
$db->exec("UPDATE user SET expire='not-an-expiry' WHERE id='42'");
$rejected($prepare);
$db->exec("UPDATE user SET expire=NULL WHERE id='42'");
$db->exec("UPDATE user SET id='42 ' WHERE id='42'");
$rejected($prepare);
$db->exec("UPDATE user SET id='42' WHERE id='42 '");
$other = ['other' => ['sellerId' => 23, 'botToken' => '124:elsewhere'] + $offer] + $channels;
$rejected(static fn () => $prepare($other));
requireProvisioning($calls === []);

$rejected(static fn () => ManagedBotProvisioning::prepare($db, json_encode($channels, JSON_THROW_ON_ERROR),
    $origin, $miniApp, static function ($token, $method, $fields) use ($db, $provider) {
        $reply = $provider($token, $method, $fields);
        if ($method === 'getWebhookInfo') $db->exec("UPDATE seller_bot_registry SET requested_by='fixture-admin'");
        return $reply;
    }));
$db->exec("UPDATE seller_bot_registry SET requested_by='managed-bot'");
$stmt = $db->prepare('INSERT INTO seller_bot_credential (bot_id,token_hash,webhook_hash,activated_at,revoked_at)
    VALUES (124,?,?,UTC_TIMESTAMP(),UTC_TIMESTAMP())');
$stmt->execute([random_bytes(32), random_bytes(32)]);
$calls = [];
$rejected($prepare);
requireProvisioning($calls === []);
echo "Managed staging preparation passed: exact reservation, verified manager and child, existing webhook and stale or revoked binding denied.\n";
