<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutFunnel;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutRenewals;
use Faoxima\Orders\Checkout\ResellerCardPolicy;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerLocalPolicy;
use Faoxima\Orders\Checkout\StorePolicy;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Payments\Receipts\Settings;
use Faoxima\Telegram\Gateway\Notices;
use Faoxima\Telegram\Gateway\Protocol;
use Faoxima\Telegram\Gateway\Routes;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\ManagedBotRequest;
use Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Telegram\Runtime\SellerBotConnection;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function checkV103(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function serveV103(string $router, array $env): array
{
    $log = tempnam(sys_get_temp_dir(), 'v103-http-');
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:0', '-t', dirname(__DIR__, 2), $router],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2), $env);
    checkV103(is_resource($process), 'Cannot start local fixture server.');
    $deadline = microtime(true) + 10;
    $output = '';
    while (microtime(true) < $deadline) {
        $output = (string) @file_get_contents($log);
        if (preg_match('~http://127\.0\.0\.1:[0-9]+~', $output, $match)) {
            @unlink($log);
            return [$process, $match[0]];
        }
        $status = proc_get_status($process);
        if (!$status['running']) break;
        usleep(50000);
    }
    proc_terminate($process);
    @unlink($log);
    throw new RuntimeException('Fixture server did not start: ' . substr($output, -300));
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an isolated fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
checkV103($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty test database');

$schema = [
    CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), ...SellerCredit::schema(),
    ...ResellerCardPolicy::schema(), ...SellerLocalPolicy::schema(), ...TransferDestination::schema(),
    StorePolicy::schema(), CheckoutFunnel::schema(), CheckoutRenewals::schema(),
    SellerBot::schema(), SellerBotRegistry::schema(), SellerBotRegistry::credentialSchema(),
    ManagedBotRequest::schema(), AgentShop::schema(), AgentShop::supportSchema(),
    NativeWorkspaceCallbacks::schema(), \Faoxima\Orders\Checkout\SellerPlans::schema(),
    CheckoutChannelStore::schema(),
];
foreach (Settings::ddl() as $ddl) $schema[] = $ddl;
foreach ($schema as $sql) $db->exec($sql);
$db->exec('CREATE TABLE user (id BIGINT UNSIGNED PRIMARY KEY, agent VARCHAR(5), expire BIGINT NULL, User_Status VARCHAR(20), Balance BIGINT UNSIGNED NOT NULL DEFAULT 0, maxbuyagent VARCHAR(20) NULL)');
$db->exec("INSERT INTO user (id,agent,expire,User_Status,Balance) VALUES (420001,'n2',NULL,'Active',500000)");
SellerCredit::configure($db, 21, 1000000, false);
SellerCredit::configure($db, 420001, 1000000, false);

$token = '124:' . str_repeat('a', 32);
$primaryToken = '123:' . str_repeat('b', 32);
$baseConfig = json_encode([
    'primary' => [
        'sellerId' => 21, 'botToken' => $primaryToken, 'webhookSecret' => bin2hex(random_bytes(32)),
        'brand' => ['name' => 'فروشگاه اصلی', 'mark' => 'ا', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'label' => 'اشتراک ۳۰ روزه', 'finalPrice' => 89000, 'wholesalePrice' => 54000]],
    ],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$root = dirname(__DIR__, 2);
$telegramState = sys_get_temp_dir() . '/v103-tg-' . bin2hex(random_bytes(6)) . '.json';
$tokenC = '124:' . str_repeat('c', 32);
$tokens = [$token => ['id' => 124, 'username' => 'RouteFixtureBot'], $tokenC => ['id' => 124, 'username' => 'RouteFixtureBot'], $primaryToken => ['id' => 123, 'username' => 'PrimaryFixtureBot']];
$env = array_replace(getenv(), [
    'FAOXIMA_TEST_DSN' => getenv('FAOXIMA_TEST_DSN'),
    'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER'),
    'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD'),
    'FAOXIMA_PRIMARY_CHECKOUT_CHANNEL' => 'primary',
    'FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => $baseConfig,
    'FAOXIMA_SELLER_MINIAPP_URL' => 'https://store-fixture.invalid/app/seller.php',
    'FAOXIMA_STOREFRONT_WEB_ORIGIN' => 'https://store-fixture.invalid',
    'FAOXIMA_SELLER_BOT_RELAY_ALIAS' => '',
    'FAOXIMA_CHANNEL_KEY' => bin2hex(random_bytes(32)),
    'YASB_V102_TG_STATE' => $telegramState,
    'YASB_V102_TG_TOKENS' => json_encode($tokens, JSON_THROW_ON_ERROR),
    'NO_PROXY' => '127.0.0.1,localhost', 'no_proxy' => '127.0.0.1,localhost',
]);
file_put_contents($telegramState, '{}');
foreach ($env as $key => $value) if (is_string($value)) putenv($key . '=' . $value);
[$tgProcess, $tgOrigin] = serveV103($root . '/scripts/tests/fixtures/v1-02-telegram.php', $env);
putenv('FAOXIMA_SELLER_BOT_FIXTURE_API=' . $tgOrigin);

try {
    $peerKey = str_repeat('f', 64);
    $peerConfig = ['key' => $peerKey, 'channels' => ['primary'],
        'primaryMiniApp' => true, 'sellerSupport' => true, 'sellerCards' => true, 'sellerPlans' => true, 'telegramUpdates' => true];
    $capabilities = ['primaryMiniApp' => true, 'sellerSupport' => true, 'sellerCards' => true, 'sellerPlans' => true, 'telegramUpdates' => true];

    // Route registry: parity, priority, health, failover and sanitized status.
    $rejected = static function (callable $attempt, string $message): void {
        try { $attempt(); } catch (DomainException) { return; }
        throw new RuntimeException($message);
    };
    $rejected(fn () => Routes::register($db, 'bad', ['peer' => 'fixture', 'kind' => 'worker', 'priority' => 5,
        'base_url' => 'https://user:pass@edge.invalid', 'notify_url' => 'https://edge.invalid/notify'], ['fixture' => $peerConfig]),
        'A route with credentials was accepted.');
    $primaryRoute = Routes::register($db, 'worker-main', [
        'peer' => 'fixture', 'kind' => 'worker', 'priority' => 10,
        'base_url' => 'https://edge-main.invalid', 'notify_url' => 'https://edge-main.invalid/notify',
        'capabilities' => $capabilities,
    ], ['fixture' => $peerConfig]);
    checkV103($primaryRoute['state'] === 'unknown' && $primaryRoute['priority'] === 10, 'Primary route was not registered.');
    $backupRoute = Routes::register($db, 'relay-backup', [
        'peer' => 'fixture', 'kind' => 'relay', 'priority' => 20,
        'base_url' => 'https://edge-backup.invalid', 'notify_url' => 'https://edge-backup.invalid/notify',
        'capabilities' => $capabilities,
    ], ['fixture' => $peerConfig]);
    $mismatch = Routes::register($db, 'worker-wrong-flags', [
        'peer' => 'fixture', 'kind' => 'worker', 'priority' => 1,
        'base_url' => 'https://edge-wrong.invalid', 'notify_url' => 'https://edge-wrong.invalid/notify',
        'capabilities' => ['sellerSupport' => false] + $capabilities,
    ], ['fixture' => $peerConfig]);
    checkV103($mismatch['state'] === 'mismatch' && in_array('sellerSupport', $mismatch['mismatch'], true),
        'Peer/Worker capability mismatch was not detected.');
    Routes::bind($db, 'primary', 'worker-main');
    Routes::bind($db, 'primary', 'relay-backup');
    Routes::bind($db, 'primary', 'worker-wrong-flags');
    $selected = Routes::select($db, 'primary', 'fixture');
    checkV103(($selected['route'] ?? '') === 'worker-main', 'Mismatched or lower priority route was selected.');
    $health = Routes::health($db, 'fixture');
    $healthJson = json_encode($health, JSON_THROW_ON_ERROR);
    checkV103(!str_contains($healthJson, $peerKey) && !str_contains($healthJson, 'token_secret'),
        'Route health leaked a credential.');
    Routes::recordFailure($db, 'worker-main', 'route_transport', 1000);
    checkV103(Routes::select($db, 'primary', 'fixture', 1001) === null
        || Routes::select($db, 'primary', 'fixture', 1001)['route'] !== 'worker-main',
        'Failed primary route was selected during backoff.');
    $failover = Routes::select($db, 'primary', 'fixture', 1001);
    checkV103(($failover['route'] ?? '') === 'relay-backup', 'Backup route was not selected during primary backoff.');
    Routes::markUp($db, 'worker-main');
    checkV103((Routes::select($db, 'primary', 'fixture', 1001)['route'] ?? '') === 'worker-main',
        'Primary route did not recover after operator mark-up.');
    $mismatches = Routes::observeCapabilities($db, 'fixture', ['telegramUpdates' => false] + $capabilities, $peerConfig);
    checkV103($mismatches === ['telegramUpdates'], 'Runtime capability mismatch was not reported.');
    $mismatchHealth = Routes::health($db, 'fixture');
    checkV103(in_array('telegramUpdates', $mismatchHealth[0]['mismatch'] ?? [], true)
        && ($mismatchHealth[0]['state'] ?? '') === 'mismatch', 'Mismatch did not appear in health status.');
    checkV103(Routes::observeCapabilities($db, 'fixture', $capabilities, $peerConfig) === [],
        'Matching capabilities did not clear mismatch.');

    // Durable outbox: stable key, no duplicate start notice, backoff, no auto retry after claim, bounded prune.
    Notices::start($db, 'primary', 21, '123', 420001, 9001);
    Notices::start($db, 'primary', 21, '123', 420001, 9001);
    checkV103(Notices::pending($db, 'primary', 21) === ['start:9001'], 'Start notice was duplicated or lost.');
    checkV103((int) $db->query("SELECT COUNT(*) FROM checkout_gateway_notice WHERE notice_id='start:9001'")->fetchColumn() === 1,
        'Duplicate update_id created a second notice.');
    checkV103(Notices::defer($db, 'primary', 21, 'start:9001', 'route_unavailable', 2000), 'Notice was not deferred.');
    checkV103(Notices::pending($db, 'primary', 21, 2001) === [], 'Backed-off notice was returned too early.');
    checkV103(Notices::pending($db, 'primary', 21, 2003) === ['start:9001'], 'Backed-off notice was not retried later.');
    $claimed = Notices::claim($db, 'primary', 21, 'start:9001');
    checkV103(is_array($claimed) && $claimed['kind'] === 'welcome', 'Notice claim failed.');
    checkV103(Notices::claim($db, 'primary', 21, 'start:9001') === null, 'Notice was claimed twice.');
    checkV103(!Notices::defer($db, 'primary', 21, 'start:9001', 'route_down'),
        'Claimed/uncertain notice was returned to automatic retry.');
    checkV103(Notices::ack($db, 'primary', 21, 'start:9001', $claimed['claim'], 'sent'), 'Notice ack failed.');
    checkV103(Notices::ack($db, 'primary', 21, 'start:9001', $claimed['claim'], 'sent') === false, 'Notice ack replayed.');
    checkV103(Notices::prune($db, time() + 172810, 172800) === 1, 'Completed notice was not pruned.');
    checkV103((int) $db->query('SELECT COUNT(*) FROM checkout_gateway_notice')->fetchColumn() === 0,
        'Pruned notice stayed in the outbox.');

    // Dynamic V1.02 seller channel is bound to the route, gets a Worker webhook, and disappears on close.
    Routes::closeChannel($db, 'primary');
    $logo = rtrim(strtr(base64_encode(str_repeat("\0", 1152)), '+/', '-_'), '=');
    $pending = SellerBotConnection::connect($db, '420001', ['operation' => 'connect',
        'title' => 'فروشگاه مسیر', 'logo' => $logo, 'token' => $token]);
    checkV103($pending['state'] === 'pending', 'Dynamic bot connection failed.');
    $state = json_decode((string) file_get_contents($telegramState), true);
    checkV103(($state['webhooks'][$token]['url'] ?? '') ===
        'https://edge-main.invalid/webhook?channel=shop-420001',
        'Dynamic webhook did not use the active Worker route: ' . ($state['webhooks'][$token]['url'] ?? ''));
    checkV103(Routes::webhookUrl($db, 'shop-420001') === 'https://edge-main.invalid/webhook?channel=shop-420001',
        'Dynamic channel was not bound to the route registry.');
    $channel = CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001'] ?? null;
    checkV103(is_array($channel), 'Dynamic channel did not load.');
    $secret = (string) $channel['webhookSecret'];
    $registry = Routes::channelRegistry($db, CheckoutChannels::parse(CheckoutChannelStore::config($db)),
        'fixture', $peerConfig, ['capabilities' => $capabilities]);
    $entry = $registry['channels']['shop-420001'] ?? null;
    checkV103(is_array($entry) && $entry['botToken'] === $token
        && $entry['webhookTag'] === Protocol::webhookTag($peerKey, $secret)
        && !isset($entry['webhookSecret']) && !str_contains(json_encode($registry), $secret)
        && !isset($registry['channels']['primary']),
        'Route registry channel payload leaked or mismatched a credential.');
    $nonce = substr($pending['url'], strpos($pending['url'], 'start=') + 6);
    $event = json_encode(['update_id' => 101, 'message' => ['message_id' => 501, 'date' => time(),
        'chat' => ['id' => 420001, 'type' => 'private'], 'from' => ['id' => 420001, 'is_bot' => false],
        'text' => '/start ' . $nonce]], JSON_THROW_ON_ERROR);
    [$routerProcess, $origin] = serveV103($root . '/scripts/tests/fixtures/v1-02-router.php', $env);
    try {
        $client = curl_init($origin . '/api/seller-bot.php?channel=shop-420001');
        curl_setopt_array($client, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $event, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 10, CURLOPT_NOPROXY => '127.0.0.1,localhost',
            CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'X-Telegram-Bot-Api-Secret-Token: ' . $secret]]);
        curl_exec($client);
        $status = (int) curl_getinfo($client, CURLINFO_RESPONSE_CODE);
        unset($client);
        checkV103($status === 200 && SellerBotRegistry::active($db, 'shop-420001', $channel),
            'Dynamic owner confirmation failed.');
    } finally {
        proc_terminate($routerProcess);
        proc_close($routerProcess);
    }
    $suspended = SellerBotConnection::suspend($db, '420001', ['operation' => 'bot-suspend']);
    checkV103($suspended['state'] === 'suspended', 'Dynamic suspend failed.');
    $afterSuspend = Routes::channelRegistry($db, CheckoutChannels::parse(CheckoutChannelStore::config($db)),
        'fixture', $peerConfig, ['capabilities' => $capabilities]);
    checkV103(!isset($afterSuspend['channels']['shop-420001']), 'Suspended channel stayed routable.');
    $restored = SellerBotConnection::restore($db, '420001', ['operation' => 'bot-restore']);
    checkV103($restored['state'] === 'active', 'Dynamic restore failed.');
    $afterRestore = Routes::channelRegistry($db, CheckoutChannels::parse(CheckoutChannelStore::config($db)),
        'fixture', $peerConfig, ['capabilities' => $capabilities]);
    checkV103(isset($afterRestore['channels']['shop-420001']), 'Restored channel was not routable.');
    $rotated = SellerBotConnection::rotate($db, '420001', ['operation' => 'bot-rotate', 'token' => $tokenC]);
    checkV103($rotated['state'] === 'pending', 'Dynamic rotate failed.');
    $state = json_decode((string) file_get_contents($telegramState), true);
    checkV103(($state['webhooks'][$tokenC]['url'] ?? '') ===
        'https://edge-main.invalid/webhook?channel=shop-420001', 'Rotated webhook left the Worker route.');
    $newChannel = CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001'] ?? null;
    $afterRotate = Routes::channelRegistry($db, CheckoutChannels::parse(CheckoutChannelStore::config($db)),
        'fixture', $peerConfig, ['capabilities' => $capabilities]);
    checkV103(isset($afterRotate['channels']['shop-420001'])
        && $afterRotate['channels']['shop-420001']['webhookTag']
            !== Protocol::webhookTag($peerKey, $secret)
        && $newChannel['webhookSecret'] !== $secret,
        'Rotated channel did not replace its route credential.');
    $disconnected = SellerBotConnection::disconnect($db, '420001', ['operation' => 'bot-disconnect']);
    checkV103($disconnected['state'] === 'ready', 'Dynamic disconnect failed.');
    $afterDisconnect = Routes::channelRegistry($db, CheckoutChannels::parse(CheckoutChannelStore::config($db)),
        'fixture', $peerConfig, ['capabilities' => $capabilities]);
    checkV103(!isset($afterDisconnect['channels']['shop-420001'])
        && Routes::webhookUrl($db, 'shop-420001') === null,
        'Disconnected channel route stayed open.');

    echo "V1.03 core route registry, outbox backoff/locking fields, capability mismatch and dynamic channel route sync passed.\n";
} finally {
    proc_terminate($tgProcess);
    proc_close($tgProcess);
    @unlink($telegramState);
}
