<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\ChannelSecrets;
use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutFunnel;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutOffers;
use Faoxima\Orders\Checkout\CheckoutRenewals;
use Faoxima\Orders\Checkout\ResellerCardPolicy;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerLocalPolicy;
use Faoxima\Orders\Checkout\StorePolicy;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Payments\Receipts\ForappAccounts;
use Faoxima\Payments\Receipts\Settings;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\ManagedBotRequest;
use Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Telegram\Runtime\SellerBotConnection;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function checkV102(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function serveV102(string $router, array $env): array
{
    $log = tempnam(sys_get_temp_dir(), 'v102-http-');
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:0', '-t', dirname(__DIR__, 2), $router],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2), $env);
    checkV102(is_resource($process), 'Cannot start local fixture server.');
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

function requestV102(string $url, string $method = 'GET', ?string $body = null, array $headers = []): array
{
    $client = curl_init($url);
    curl_setopt_array($client, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_NOPROXY => '127.0.0.1,localhost',
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
        CURLOPT_CUSTOMREQUEST => $method,
    ]);
    if ($body !== null) curl_setopt($client, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($client);
    $status = (int) curl_getinfo($client, CURLINFO_RESPONSE_CODE);
    $json = json_decode((string) $raw, true);
    return [$status, is_array($json) ? $json : null, (string) $raw];
}

function initDataV102(int $id, string $token): string
{
    $fields = ['auth_date' => (string) time(), 'user' => json_encode(['id' => $id], JSON_THROW_ON_ERROR)];
    $secret = hash_hmac('sha256', $token, 'WebAppData', true);
    $fields['hash'] = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nuser={$fields['user']}", $secret);
    return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an isolated fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
checkV102($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty test database');

$schema = [
    CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), ...SellerCredit::schema(),
    ...ResellerCardPolicy::schema(), ...SellerLocalPolicy::schema(), ...TransferDestination::schema(),
    StorePolicy::schema(), CheckoutFunnel::schema(), CheckoutRenewals::schema(),
    SellerBot::schema(), SellerBotRegistry::schema(), SellerBotRegistry::credentialSchema(),
    ManagedBotRequest::schema(), AgentShop::schema(), AgentShop::supportSchema(),
    NativeWorkspaceCallbacks::schema(), \Faoxima\Orders\Checkout\SellerPlans::schema(),
    CheckoutChannelStore::schema(), ForappAccounts::schema(), ForappAccounts::auditSchema(),
];
foreach (Settings::ddl() as $ddl) $schema[] = $ddl;
foreach ($schema as $sql) $db->exec($sql);
$db->exec('CREATE TABLE user (id BIGINT UNSIGNED PRIMARY KEY, agent VARCHAR(5), expire BIGINT NULL, User_Status VARCHAR(20), Balance BIGINT UNSIGNED NOT NULL DEFAULT 0, maxbuyagent VARCHAR(20) NULL)');
$db->exec("INSERT INTO user (id,agent,expire,User_Status,Balance) VALUES (420001,'n2',NULL,'Active',500000),(420002,'n2',NULL,'Active',500000),(420003,'n2',NULL,'Active',500000)");
$db->exec('CREATE TABLE PaySetting (NamePay VARCHAR(100) PRIMARY KEY, ValuePay TEXT NOT NULL)');
$legacyKey = 'legacy-' . bin2hex(random_bytes(20));
$db->prepare('INSERT INTO PaySetting VALUES (?,?)')->execute(['sbv_api_key', $legacyKey]);

$primaryToken = '123:' . bin2hex(random_bytes(24));
$tokenA = '124:' . str_repeat('a', 32);
$tokenB = '124:' . str_repeat('b', 32);
$tokenC = '124:' . str_repeat('c', 32);
$tokenBlue = '125:' . str_repeat('d', 32);
$invalidToken = '999:' . str_repeat('z', 32);
$tokenKeyTest = '126:' . str_repeat('h', 32);
$channelEncryptionKey = bin2hex(random_bytes(32));
$envForappKey = bin2hex(random_bytes(32));
$baseConfig = json_encode([
    'primary' => [
        'sellerId' => 21, 'botToken' => $primaryToken, 'webhookSecret' => bin2hex(random_bytes(32)),
        'forappAccount' => 'env-primary', 'forappKey' => $envForappKey,
        'paymentInstructions' => 'راهنمای پرداخت محیطی فروشگاه اصلی',
        'brand' => ['name' => 'فروشگاه اصلی', 'mark' => 'ا', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'label' => 'اشتراک ۳۰ روزه', 'finalPrice' => 89000, 'wholesalePrice' => 54000]],
    ],
    'blue' => [
        'sellerId' => 22, 'botToken' => '125:' . str_repeat('e', 32), 'webhookSecret' => bin2hex(random_bytes(32)),
        'registrationOwner' => 420003, 'identityApp' => 'BlueAgentBot', 'agentSetup' => true,
        'brand' => ['name' => 'فروشگاه آبی', 'mark' => 'آ', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'label' => 'اشتراک ۳۰ روزه', 'finalPrice' => 89000, 'wholesalePrice' => 54000]],
    ],
], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
SellerCredit::configure($db, 21, 1000000, false);
SellerCredit::configure($db, 420001, 1000000, false);
SellerCredit::configure($db, 22, 1000000, false);

$root = dirname(__DIR__, 2);
$telegramState = sys_get_temp_dir() . '/v102-tg-' . bin2hex(random_bytes(6)) . '.json';
$tokens = [
    $primaryToken => ['id' => 123, 'username' => 'PrimaryFixtureBot'],
    $tokenA => ['id' => 124, 'username' => 'FixtureAgentBot'],
    $tokenB => ['id' => 124, 'username' => 'FixtureAgentBot'],
    $tokenC => ['id' => 124, 'username' => 'FixtureAgentBot'],
    $tokenBlue => ['id' => 125, 'username' => 'BlueAgentBot'],
    $invalidToken => ['id' => 999, 'username' => 'InvalidBot', 'valid' => false],
    $tokenKeyTest => ['id' => 126, 'username' => 'KeyTestBot'],
];
$env = array_replace(getenv(), [
    'FAOXIMA_TEST_DSN' => getenv('FAOXIMA_TEST_DSN'),
    'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER'),
    'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD'),
    'FAOXIMA_PRIMARY_CHECKOUT_CHANNEL' => 'primary',
    'FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => $baseConfig,
    'FAOXIMA_CHECKOUT_DELIVERY_ROUTES' => json_encode([21 => ['standard' => ['driver' => 'rebecca',
        'panelCode' => 'alpha', 'rebeccaAdminId' => 51, 'serviceId' => 71, 'durationDays' => 30,
        'dataLimitBytes' => 10737418240]]], JSON_THROW_ON_ERROR),
    'FAOXIMA_SELLER_MINIAPP_URL' => 'https://store-fixture.invalid/app/seller.php',
    'FAOXIMA_STOREFRONT_WEB_ORIGIN' => 'https://store-fixture.invalid',
    'FAOXIMA_SELLER_BOT_RELAY_ALIAS' => '',
    'FAOXIMA_CHANNEL_KEY' => $channelEncryptionKey,
    'YASB_V102_TG_STATE' => $telegramState,
    'YASB_V102_TG_TOKENS' => json_encode($tokens, JSON_THROW_ON_ERROR),
    'NO_PROXY' => '127.0.0.1,localhost', 'no_proxy' => '127.0.0.1,localhost',
]);
file_put_contents($telegramState, '{}');
foreach ($env as $key => $value) {
    if (is_string($value)) putenv($key . '=' . $value);
}
[$tgProcess, $tgOrigin] = serveV102($root . '/scripts/tests/fixtures/v1-02-telegram.php', $env);
putenv('FAOXIMA_SELLER_BOT_FIXTURE_API=' . $tgOrigin);
$env['FAOXIMA_SELLER_BOT_FIXTURE_API'] = $tgOrigin;
[$routerProcess, $origin] = serveV102($root . '/scripts/tests/fixtures/v1-02-router.php', $env);
$logo = rtrim(strtr(base64_encode(str_repeat("\0", 1152)), '+/', '-_'), '=');

try {
    // Dynamic seller bot: invalid and duplicate tokens fail closed before any channel or webhook effect.
    $rejected = static function (callable $attempt, string $message): void {
        try {
            $attempt();
        } catch (DomainException) {
            return;
        }
        throw new RuntimeException($message);
    };
    $rejected(fn () => SellerBotConnection::connect($db, '420002', ['operation' => 'connect',
        'title' => 'فروشگاه تست', 'logo' => $logo, 'token' => $invalidToken]), 'Invalid Telegram token was accepted.');
    checkV102((int) $db->query("SELECT COUNT(*) FROM checkout_dynamic_channel")->fetchColumn() === 0,
        'Invalid token created a dynamic channel.');
    $calls = json_decode((string) file_get_contents($telegramState), true)['calls'] ?? [];
    checkV102(!in_array('setWebhook', array_column($calls, 'method'), true), 'Invalid token changed a webhook.');

    $pending = SellerBotConnection::connect($db, '420001', ['operation' => 'connect',
        'title' => 'فروشگاه تست', 'logo' => $logo, 'token' => $tokenA]);
    checkV102($pending['state'] === 'pending' && str_starts_with($pending['url'], 'https://t.me/FixtureAgentBot?start=bind_'),
        'Seller bot challenge was not issued.');
    $pendingJson = json_encode($pending, JSON_UNESCAPED_UNICODE);
    checkV102(!str_contains($pendingJson, $tokenA) && !str_contains($pendingJson, 'webhookSecret')
        && !str_contains($pendingJson, 'botToken') && !str_contains($pendingJson, 'secret_token'),
        'Seller bot response leaked a credential.');
    $row = $db->query("SELECT channel,seller_id,owner_id,bot_id,payload,state,revision,token_hash
        FROM checkout_dynamic_channel WHERE channel='shop-420001'")->fetch(PDO::FETCH_ASSOC);
    checkV102($row && $row['state'] === 'pending' && (int) $row['owner_id'] === 420001
        && (int) $row['bot_id'] === 124 && (int) $row['seller_id'] === 420001
        && !str_contains((string) $row['payload'], $tokenA) && !str_contains((string) $row['payload'], 'webhookSecret'),
        'Dynamic channel credential was not encrypted at rest.');
    $state = json_decode((string) file_get_contents($telegramState), true);
    $setWebhook = array_values(array_filter($state['calls'] ?? [], static fn ($call) => $call['token'] === $tokenA && $call['method'] === 'setWebhook'));
    checkV102(count($setWebhook) === 1 && $setWebhook[0]['fields']['url'] === 'https://store-fixture.invalid/api/seller-bot.php?channel=shop-420001'
        && $setWebhook[0]['fields']['allowed_updates'] === ['message', 'callback_query']
        && preg_match('/\A[0-9a-f]{64}\z/', (string) $setWebhook[0]['fields']['secret_token']),
        'Automatic webhook registration did not match the shop.');
    $menuCalls = array_values(array_filter($state['calls'] ?? [], static fn ($call) => $call['token'] === $tokenA && $call['method'] === 'setChatMenuButton'));
    checkV102(count($menuCalls) === 1 && $menuCalls[0]['fields']['chat_id'] === 420001
        && ($menuCalls[0]['fields']['menu_button']['web_app']['url'] ?? '') === 'https://store-fixture.invalid/app/seller.php?channel=shop-420001',
        'Automatic Mini App menu was not scoped to the owner and shop.');

    $rejected(fn () => SellerBotConnection::connect($db, '420002', ['operation' => 'connect',
        'title' => 'فروشگاه دوم', 'logo' => $logo, 'token' => $tokenA]), 'Duplicate bot token connected a second shop.');
    $rejected(fn () => SellerBotConnection::connect($db, '420002', ['operation' => 'connect',
        'title' => 'فروشگاه دوم', 'logo' => $logo, 'token' => $primaryToken]), 'Primary bot token was stolen by a seller.');
    checkV102((int) $db->query('SELECT COUNT(*) FROM checkout_dynamic_channel')->fetchColumn() === 1,
        'Failed duplicates created another channel.');

    $channel = CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001'] ?? null;
    checkV102(is_array($channel) && CheckoutChannels::directSupport($channel) && !empty($channel['manualCardOnly'])
        && !isset($channel['forappKey']) && !isset($channel['forappAccount']),
        'Dynamic seller channel lost manual-only policy or isolation.');
    $secretA = $channel['webhookSecret'];
    checkV102(!str_contains(json_encode($channel), 'forapp'), 'Dynamic seller channel leaked ForUp settings.');

    // Owner confirmation through the real seller webhook; another sender cannot confirm.
    $bindNonce = substr($pending['url'], strpos($pending['url'], 'start=') + 6);
    $event = static fn (int $sender, string $text, int $update) => json_encode([
        'update_id' => $update, 'message' => ['message_id' => 500 + $update, 'date' => time(),
            'chat' => ['id' => $sender, 'type' => 'private'], 'from' => ['id' => $sender, 'is_bot' => false],
            'text' => $text],
    ], JSON_THROW_ON_ERROR);
    [$status] = requestV102($origin . '/api/seller-bot.php?channel=shop-420001', 'POST',
        $event(420002, '/start ' . $bindNonce, 100), ['X-Telegram-Bot-Api-Secret-Token: ' . $secretA]);
    checkV102($status === 200 && !SellerBotRegistry::active($db, 'shop-420001', $channel),
        'A foreign sender confirmed the shop bot.');
    [$status] = requestV102($origin . '/api/seller-bot.php?channel=shop-420001', 'POST',
        $event(420001, '/start ' . $bindNonce, 101), ['X-Telegram-Bot-Api-Secret-Token: ' . $secretA]);
    $channel = CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001'] ?? null;
    checkV102($status === 200 && SellerBotRegistry::active($db, 'shop-420001', $channel),
        'Owner did not confirm the dynamic seller bot.');
    checkV102((int) $db->query('SELECT COUNT(*) FROM seller_bot_profile WHERE bot_id=124')->fetchColumn() === 1,
        'Profile was not saved for the connected bot.');
    $listed = \Faoxima\Payments\Fulfillment\Store::tx($db,
        static fn () => \Faoxima\Orders\Checkout\AgentServices::run($db, '420001', ['operation' => 'list']));
    checkV102(($listed['shop']['state'] ?? '') === 'active' && count($listed['offers'] ?? []) === 1,
        'Existing reseller agent list did not expose the connected bot.');

    [$status, $brand] = requestV102($origin . '/api/checkout-draft.php?channel=shop-420001&view=brand', 'GET', null,
        ['X-Telegram-Init-Data: ' . initDataV102(420001, $tokenA)]);
    checkV102($status === 200 && ($brand['obj']['name'] ?? '') === 'فروشگاه تست'
        && ($brand['obj']['paymentMethod'] ?? null) === 'manual_card'
        && !str_contains(json_encode($brand, JSON_UNESCAPED_UNICODE), 'forapp'),
        'Mini App brand did not use the connected shop and manual-only policy: ' . $status . ' ' . substr(json_encode($brand, JSON_UNESCAPED_UNICODE),0,500));

    $suspended = SellerBotConnection::suspend($db, '420001', ['operation' => 'bot-suspend']);
    checkV102($suspended['state'] === 'suspended', 'Seller bot suspension failed.');
    $state = json_decode((string) file_get_contents($telegramState), true);
    checkV102(($state['webhooks'][$tokenA]['url'] ?? 'x') === '', 'Suspension did not clear the Telegram webhook.');
    checkV102(SellerBotRegistry::status($db, 'shop-420001', $channel) === 'suspended', 'Suspension state was not stored.');
    $listed = \Faoxima\Payments\Fulfillment\Store::tx($db,
        static fn () => \Faoxima\Orders\Checkout\AgentServices::run($db, '420001', ['operation' => 'list']));
    checkV102(($listed['shop']['state'] ?? '') === 'suspended', 'Agent list did not show suspended bot.');
    [$status] = requestV102($origin . '/api/checkout-draft.php?channel=shop-420001&view=brand', 'GET', null,
        ['X-Telegram-Init-Data: ' . initDataV102(420001, $tokenA)]);
    checkV102($status === 404, 'Suspended Mini App stayed available.');

    $restored = SellerBotConnection::restore($db, '420001', ['operation' => 'bot-restore']);
    checkV102($restored['state'] === 'active', 'Seller bot restore failed.');
    $state = json_decode((string) file_get_contents($telegramState), true);
    checkV102(($state['webhooks'][$tokenA]['url'] ?? '') === 'https://store-fixture.invalid/api/seller-bot.php?channel=shop-420001',
        'Restore did not re-register the webhook.');
    [$status] = requestV102($origin . '/api/checkout-draft.php?channel=shop-420001&view=brand', 'GET', null,
        ['X-Telegram-Init-Data: ' . initDataV102(420001, $tokenA)]);
    checkV102($status === 200, 'Restored Mini App did not become available.');

    $rotated = SellerBotConnection::rotate($db, '420001', ['operation' => 'bot-rotate', 'token' => $tokenB]);
    checkV102($rotated['state'] === 'pending' && str_contains($rotated['url'], 'start=bind_'), 'Rotation did not issue a fresh challenge.');
    $state = json_decode((string) file_get_contents($telegramState), true);
    checkV102(($state['webhooks'][$tokenB]['url'] ?? '') === 'https://store-fixture.invalid/api/seller-bot.php?channel=shop-420001'
        && ($state['webhooks'][$tokenA]['url'] ?? 'x') === '', 'Rotation did not replace the active webhook.');
    $channelB = CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001'] ?? null;
    $secretB = (string) ($channelB['webhookSecret'] ?? '');
    checkV102($secretB !== '' && $secretB !== $secretA, 'Rotation did not replace the webhook secret.');
    [$status] = requestV102($origin . '/api/seller-bot.php?channel=shop-420001', 'POST',
        $event(430001, '/start', 102), ['X-Telegram-Bot-Api-Secret-Token: ' . $secretA]);
    checkV102($status === 401, 'Old webhook secret survived rotation.');
    $nonceB = substr($rotated['url'], strpos($rotated['url'], 'start=') + 6);
    [$status] = requestV102($origin . '/api/seller-bot.php?channel=shop-420001', 'POST',
        $event(420001, '/start ' . $nonceB, 103), ['X-Telegram-Bot-Api-Secret-Token: ' . $secretB]);
    $channelB = CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001'] ?? null;
    checkV102($status === 200 && SellerBotRegistry::active($db, 'shop-420001', $channelB)
        && !SellerBotRegistry::active($db, 'shop-420001', $channel),
        'Rotated token was not activated or old token stayed active.');
    [$status] = requestV102($origin . '/api/checkout-draft.php?channel=shop-420001&view=brand', 'GET', null,
        ['X-Telegram-Init-Data: ' . initDataV102(420001, $tokenA)]);
    checkV102($status === 401, 'Old bot token authenticated Mini App after rotation.');

    $disconnected = SellerBotConnection::disconnect($db, '420001', ['operation' => 'bot-disconnect']);
    checkV102($disconnected['state'] === 'ready', 'Disconnect did not return to ready state.');
    $state = json_decode((string) file_get_contents($telegramState), true);
    checkV102(($state['webhooks'][$tokenB]['url'] ?? 'x') === '', 'Disconnect did not clear the webhook.');
    checkV102(!isset(CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001']),
        'Disconnected channel stayed loaded.');
    [$status] = requestV102($origin . '/api/seller-bot.php?channel=shop-420001', 'POST',
        $event(420001, '/menu', 104), ['X-Telegram-Bot-Api-Secret-Token: ' . $secretB]);
    checkV102($status === 404, 'Disconnected seller bot still accepted updates.');
    $reconnect = SellerBotConnection::connect($db, '420001', ['operation' => 'connect',
        'title' => 'فروشگاه تست', 'logo' => $logo, 'token' => $tokenC]);
    checkV102($reconnect['state'] === 'pending', 'Reconnect did not issue a challenge.');
    $channelC = CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001'] ?? null;
    $secretC = (string) ($channelC['webhookSecret'] ?? '');
    $nonceC = substr($reconnect['url'], strpos($reconnect['url'], 'start=') + 6);
    requestV102($origin . '/api/seller-bot.php?channel=shop-420001', 'POST',
        $event(420001, '/start ' . $nonceC, 105), ['X-Telegram-Bot-Api-Secret-Token: ' . $secretC]);
    $channelC = CheckoutChannels::parse(CheckoutChannelStore::config($db))['shop-420001'] ?? null;
    checkV102(SellerBotRegistry::active($db, 'shop-420001', $channelC), 'Reconnected bot did not activate.');
    $rawPayload = (string) $db->query("SELECT payload FROM checkout_dynamic_channel WHERE channel='shop-420001'")->fetchColumn();
    checkV102(!str_contains($rawPayload, $tokenC) && !str_contains($rawPayload, $secretC),
        'Reconnected credentials were stored in plaintext.');

    // Reuse an existing configured seller slot: a fresh token replaces its credential without ENV edits.
    $blue = SellerBotConnection::connect($db, '420003', ['operation' => 'connect',
        'title' => 'فروشگاه آبی', 'logo' => $logo, 'token' => $tokenBlue]);
    checkV102($blue['state'] === 'pending' && str_contains($blue['url'], 't.me/BlueAgentBot?start=bind_'),
        'Existing seller slot did not accept a self-service token.');
    $blueChannel = CheckoutChannels::parse(CheckoutChannelStore::config($db))['blue'] ?? null;
    checkV102(is_array($blueChannel) && $blueChannel['sellerId'] === 22 && $blueChannel['botToken'] === $tokenBlue
        && CheckoutChannels::directSupport($blueChannel), 'Existing slot overlay changed tenant or did not apply token.');
    $blueSecret = $blueChannel['webhookSecret'];
    $blueNonce = substr($blue['url'], strpos($blue['url'], 'start=') + 6);
    requestV102($origin . '/api/seller-bot.php?channel=blue', 'POST',
        $event(420003, '/start ' . $blueNonce, 106), ['X-Telegram-Bot-Api-Secret-Token: ' . $blueSecret]);
    $blueChannel = CheckoutChannels::parse(CheckoutChannelStore::config($db))['blue'] ?? null;
    checkV102(SellerBotRegistry::active($db, 'blue', $blueChannel), 'Existing slot token was not confirmed.');

    // Dynamic ForUp account for the primary store: create/show-once/hash, rotate invalidates old key, revoke returns to ENV fallback.
    $rejected(fn () => ForappAccounts::create($db, 'primary', 'fixture-admin', 'env-primary'), 'ENV ForUp account name was reused.');
    $created = ForappAccounts::create($db, 'primary', 'fixture-admin', 'forapp-dynamic');
    checkV102($created['account'] === 'forapp-dynamic' && preg_match('/\A[0-9a-f]{64}\z/', $created['key'])
        && $created['header'] === 'X-API-Key' && str_contains($created['callback'], '/payment/forapp.php?account=forapp-dynamic'),
        'ForUp dynamic collection was not created.');
    $stored = $db->query("SELECT account,key_hash,state,revision FROM checkout_forapp_account WHERE channel='primary'")->fetch(PDO::FETCH_ASSOC);
    checkV102($stored && $stored['state'] === 'active' && $stored['account'] === 'forapp-dynamic'
        && $stored['key_hash'] !== $created['key'] && !str_contains((string) $stored['key_hash'], $created['key']),
        'ForUp key was not stored as a hash.');
    $summary = ForappAccounts::summary($db);
    checkV102($summary['source'] === 'dynamic' && !str_contains(json_encode($summary), $created['key'])
        && !str_contains(json_encode($summary), 'key_hash'), 'ForUp summary leaked a secret.');
    $rejected(fn () => ForappAccounts::create($db, 'primary', 'fixture-admin', 'other'), 'Second active ForUp account was accepted.');
    $rejected(fn () => ForappAccounts::create($db, 'seller', 'fixture-admin', 'seller'), 'ForUp account was allowed for a seller channel.');

    $primaryInit = ['X-Telegram-Init-Data: ' . initDataV102(420001, $primaryToken)];
    [$status, $offerResponse] = requestV102($origin . '/api/checkout-draft.php?channel=primary', 'POST',
        json_encode(['offer' => 'standard', 'requestReference' => 'http-forapp-1'], JSON_THROW_ON_ERROR), $primaryInit);
    checkV102($status === 200 && isset($offerResponse['obj']['draftId']), 'Primary HTTP quote failed.');
    [$status, $invoiceResponse] = requestV102($origin . '/api/checkout-draft.php?channel=primary', 'POST',
        json_encode(['draftId' => (string) $offerResponse['obj']['draftId']], JSON_THROW_ON_ERROR), $primaryInit);
    $firstInvoiceId = (string) ($invoiceResponse['obj']['invoiceId'] ?? '');
    checkV102($status === 200 && preg_match('/\A[0-9a-f]{32}\z/', $firstInvoiceId) === 1,
        'Primary HTTP invoice failed.');
    $firstInvoice = ['invoice_id' => $firstInvoiceId];
    $draftAccount = $db->query('SELECT d.forapp_account FROM checkout_draft d JOIN checkout_seller_invoice i ON i.draft_id=d.id WHERE i.id=UNHEX(' . $db->quote($firstInvoiceId) . ')')->fetchColumn();
    checkV102($draftAccount === 'forapp-dynamic', 'Primary checkout HTTP did not load the dynamic ForUp account.');
    [$status, $primaryBrand] = requestV102($origin . '/api/checkout-draft.php?channel=primary&view=brand', 'GET', null, $primaryInit);
    checkV102($status === 200 && !str_contains(json_encode($primaryBrand, JSON_UNESCAPED_UNICODE), $created['key']),
        'Primary brand leaked the dynamic ForUp key.');
    $db->prepare('UPDATE checkout_seller_invoice SET issued_at=? WHERE id=UNHEX(?)')
        ->execute([time() - 20, $firstInvoice['invoice_id']]);
    $amount = 89000;
    $receiptBody = static fn (string $id, int $toman, int $ms) => json_encode([
        'id' => $id, 'amount' => $toman, 'unit' => 'toman', 'test' => false, 'is_deposit' => true,
        'sender' => 'Fixture bank', 'body' => 'Synthetic receipt ' . $id, 'received_at_ms' => $ms,
    ], JSON_THROW_ON_ERROR);
    $postForapp = static function (string $account, string $key, string $id, int $toman = 89000) use ($origin, $receiptBody): array {
        return requestV102($origin . '/payment/forapp.php?account=' . rawurlencode($account), 'POST',
            $receiptBody($id, $toman, (int) (microtime(true) * 1000)),
            ['X-API-Key: ' . $key, 'Idempotency-Key: ' . $id]);
    };
    [$status, $wrong] = $postForapp('forapp-dynamic', str_repeat('f', 64), 'wrong-key');
    checkV102($status === 401 && ($wrong['error'] ?? '') === 'unauthorized', 'Wrong ForUp key was accepted.');
    [$status, $accepted] = $postForapp('forapp-dynamic', $created['key'], 'dynamic-event-1');
    checkV102($status === 200 && ($accepted['payment']['status'] ?? '') === 'ready_for_delivery'
        && ($accepted['payment']['invoice_id'] ?? '') === $firstInvoice['invoice_id'],
        'Dynamic ForUp receipt did not match the primary invoice.');
    $db->prepare('UPDATE card_sms_deposit SET state=? WHERE event_id=?')->execute(['checkout_paid', 'dynamic-event-1']);
    $db->prepare('UPDATE checkout_seller_delivery SET state=? WHERE invoice_id=UNHEX(?)')->execute(['ready_for_delivery', $firstInvoice['invoice_id']]);
    [$status, $replay] = $postForapp('forapp-dynamic', $created['key'], 'dynamic-event-1');
    checkV102($status === 200 && ($replay['payment']['invoice_id'] ?? '') === $firstInvoice['invoice_id']
        && (int) $db->query("SELECT COUNT(*) FROM checkout_seller_payment WHERE invoice_id=UNHEX('" . $firstInvoice['invoice_id'] . "')")->fetchColumn() === 1,
        'ForUp replay duplicated the payment effect.');
    [$status, $envFallback] = $postForapp('env-primary', $envForappKey, 'env-event-1');
    checkV102($status === 200 && ($envFallback['payment']['status'] ?? '') === 'review',
        'ENV ForUp fallback stopped working while dynamic account was active.');

    $rejected(fn () => ForappAccounts::rotate($db, 'primary', 'fixture-admin', 99), 'Stale ForUp revision rotated the key.');
    $rotatedForapp = ForappAccounts::rotate($db, 'primary', 'fixture-admin', (int) $stored['revision']);
    checkV102($rotatedForapp['key'] !== $created['key'] && $rotatedForapp['account'] === 'forapp-dynamic',
        'ForUp rotation did not replace the key.');
    $rejected(fn () => ForappAccounts::rotate($db, 'primary', 'fixture-admin', (int) $stored['revision']), 'Replay of old revision rotated again.');
    [$status] = $postForapp('forapp-dynamic', $created['key'], 'old-key');
    checkV102($status === 401, 'Old ForUp key survived rotation.');
    $db->prepare('UPDATE checkout_draft d JOIN checkout_seller_invoice i ON i.draft_id=d.id
        SET d.expires_at=1 WHERE i.id=UNHEX(?)')->execute([$firstInvoice['invoice_id']]);
    $draftB = CheckoutOffers::quote($db,
        CheckoutChannels::parse(CheckoutChannelStore::config($db))['primary'],
        'forapp-buyer-2', 'forapp-purchase-2', 'standard', null, time() - 30);
    $secondInvoice = CheckoutInvoices::issue($db, 21, 'forapp-buyer-2', (int) $draftB['draft']['id'], time() - 29);
    $db->prepare('UPDATE checkout_seller_invoice SET issued_at=? WHERE id=UNHEX(?)')
        ->execute([time() - 20, $secondInvoice['invoice_id']]);
    [$status, $newKeyResult] = $postForapp('forapp-dynamic', $rotatedForapp['key'], 'dynamic-event-2');
    checkV102($status === 200 && ($newKeyResult['payment']['status'] ?? '') === 'ready_for_delivery'
        && ($newKeyResult['payment']['invoice_id'] ?? '') === $secondInvoice['invoice_id'],
        'Rotated ForUp key did not authenticate the next receipt.');

    $currentRevision = (int) $db->query("SELECT revision FROM checkout_forapp_account WHERE channel='primary'")->fetchColumn();
    checkV102(!ForappAccounts::revoke($db, 'primary', 'fixture-admin', $currentRevision + 7), 'Stale ForUp revoke succeeded.');
    checkV102(ForappAccounts::revoke($db, 'primary', 'fixture-admin', $currentRevision), 'ForUp revoke failed.');
    [$status] = $postForapp('forapp-dynamic', $rotatedForapp['key'], 'revoked-key');
    checkV102(in_array($status, [401, 404], true), 'Revoked ForUp account still accepted a receipt.');
    $fallback = ForappAccounts::summary($db);
    checkV102($fallback['source'] === 'env' && $fallback['account'] === 'env-primary', 'ForUp fallback did not return to ENV.');
    $audit = $db->query('SELECT action FROM checkout_forapp_account_audit ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    checkV102($audit === ['create', 'rotate', 'revoke'], 'ForUp account audit trail was incomplete.');

    // Channel encryption key is mandatory and exclusive: no fallback to APIKEY/channelKey/primary bot token.
    $dynamicBefore = (int) $db->query('SELECT COUNT(*) FROM checkout_dynamic_channel')->fetchColumn();
    $GLOBALS['APIKEY'] = 'external-api-key-must-not-be-used';
    $GLOBALS['channelKey'] = 'external-channel-key-must-not-be-used';
    foreach ([null, '', 'short', str_repeat('a', 63), base64_encode(str_repeat('x', 31)), 'not-base64!!!'] as $badKey) {
        if ($badKey === null) putenv('FAOXIMA_CHANNEL_KEY'); else putenv('FAOXIMA_CHANNEL_KEY=' . $badKey);
        $rejected(fn () => ChannelSecrets::encrypt('secret'), 'Missing or invalid channel key was accepted.');
        $rejected(fn () => CheckoutChannelStore::save($db, 'shop-key-missing', [
            'sellerId' => 420099, 'registrationOwner' => 420002,
            'botToken' => '127:' . str_repeat('g', 32), 'identityApp' => 'KeyTestBot', 'agentSetup' => true,
            'brand' => ['name' => 'کلید', 'mark' => 'ک', 'accent' => '#155e75'], 'offers' => [],
        ]), 'Dynamic channel saved without a valid channel key.');
        $rejected(fn () => SellerBotConnection::connect($db, '420002', ['operation' => 'connect',
            'title' => 'فروشگاه بی‌کلید', 'logo' => $logo, 'token' => $tokenKeyTest]),
            'Seller bot connect proceeded without a valid channel key.');
        checkV102((int) $db->query('SELECT COUNT(*) FROM checkout_dynamic_channel')->fetchColumn() === $dynamicBefore
            && (int) $db->query("SELECT COUNT(*) FROM checkout_dynamic_channel WHERE channel='shop-key-missing' OR owner_id=420002")->fetchColumn() === 0,
            'Missing channel key wrote dynamic channel data.');
    }
    $state = json_decode((string) file_get_contents($telegramState), true);
    checkV102(!in_array($tokenKeyTest, array_column($state['calls'] ?? [], 'token'), true),
        'Missing channel key reached a Telegram bot call.');
    putenv('FAOXIMA_CHANNEL_KEY=' . $channelEncryptionKey);

    // A stable channel key keeps dynamic channels decryptable when other secrets rotate.
    $stableConfig = [
        'sellerId' => 420098, 'registrationOwner' => 420002, 'botToken' => '127:' . str_repeat('g', 32),
        'webhookSecret' => bin2hex(random_bytes(32)), 'identityApp' => 'StableKeyBot', 'agentSetup' => true,
        'brand' => ['name' => 'فروشگاه پایدار', 'mark' => 'پ', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'label' => 'اشتراک', 'finalPrice' => 89000, 'wholesalePrice' => 54000]],
    ];
    CheckoutChannelStore::save($db, 'shop-key-stable', $stableConfig);
    $rotatedBase = json_decode($baseConfig, true, 8, JSON_THROW_ON_ERROR);
    $rotatedBase['primary']['botToken'] = '123:' . str_repeat('9', 32);
    $GLOBALS['APIKEY'] = 'rotated-api-key';
    $GLOBALS['channelKey'] = 'rotated-channel-key';
    $withKey = json_decode(CheckoutChannelStore::config($db, json_encode($rotatedBase, JSON_THROW_ON_ERROR)), true, 12, JSON_THROW_ON_ERROR);
    checkV102(($withKey['shop-key-stable']['botToken'] ?? '') === $stableConfig['botToken']
        && ($withKey['shop-420001']['botToken'] ?? '') === $tokenC
        && ($withKey['primary']['botToken'] ?? '') === $rotatedBase['primary']['botToken'],
        'Changing APIKEY or primary bot token removed or corrupted encrypted dynamic channels.');
    $rawStable = (string) $db->query("SELECT payload FROM checkout_dynamic_channel WHERE channel='shop-key-stable'")->fetchColumn();
    checkV102(!str_contains($rawStable, $stableConfig['botToken'])
        && str_contains(ChannelSecrets::decrypt($rawStable), $stableConfig['botToken']),
        'Dynamic channel did not stay encrypted with the stable key.');

    // Existing ENV path stays usable when the dynamic channel key is absent.
    putenv('FAOXIMA_CHANNEL_KEY');
    $fallback = CheckoutChannels::parse(CheckoutChannelStore::config($db, json_encode($rotatedBase, JSON_THROW_ON_ERROR)));
    checkV102(($fallback['primary']['botToken'] ?? '') === $rotatedBase['primary']['botToken']
        && !isset($fallback['shop-key-stable']) && !isset($fallback['shop-420001']),
        'ENV storefront did not stay healthy without a dynamic channel key.');
    putenv('FAOXIMA_CHANNEL_KEY=' . $channelEncryptionKey);
    $draftC = CheckoutOffers::quote($db,
        CheckoutChannels::parse(CheckoutChannelStore::config($db))['primary'],
        'forapp-buyer-3', 'forapp-purchase-3', 'standard', null, time() - 30);
    checkV102(($draftC['draft']['forapp_account'] ?? '') === 'env-primary', 'Primary checkout did not fall back to ENV after revoke.');

    echo "V1.02 self-service seller bot and dynamic ForUp passed: token validation, encrypted channel, owner challenge, webhook/menu, suspend/restore, rotation and disconnect, dynamic key create/rotate/revoke with ENV fallback and no double effect.\n";
} finally {
    proc_terminate($routerProcess); proc_close($routerProcess);
    proc_terminate($tgProcess); proc_close($tgProcess);
    @unlink($telegramState);
}
