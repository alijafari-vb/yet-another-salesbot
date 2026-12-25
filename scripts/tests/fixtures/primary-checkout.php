<?php

declare(strict_types=1);

use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Telegram\Gateway\Notices;

function check(bool $valid, string $message): void
{
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

$app = realpath($argv[1] ?? '');
$upgrade = isset($argv[2]) ? realpath($argv[2]) : null;
$database = getenv('YASB_PRIMARY_FIXTURE_DB');
check($app !== false && !is_dir("$app/.git") && is_file("$app/table.php")
    && is_string($database) && preg_match('/\Ayasb_primary_[a-z0-9_]+\z/', $database), 'Use a disposable archive and fixture database');
$lab = dirname($app);
if ($upgrade !== null) {
    check($upgrade !== false && $upgrade !== $app && dirname($upgrade) === $lab
        && !is_dir("$upgrade/.git") && is_file("$upgrade/table.php"), 'Use a second disposable archive for the upgrade');
}
require "$app/src/bootstrap.php";
$host = '127.0.0.1';
$username = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
$password = getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO("mysql:host=$host;dbname=$database;charset=utf8mb4", $username, $password);
check($pdo->query('SHOW TABLES')->fetchColumn() === false, 'Fixture database must be empty');
$botKey = '123:' . bin2hex(random_bytes(24));
$webhookSecret = hash('sha256', $botKey . '_faoxima_webhook_secret');
$sellerBotKey = '124:' . bin2hex(random_bytes(24));
$sellerWebhookSecret = bin2hex(random_bytes(32));
$forappKey = bin2hex(random_bytes(32));
$webSubjectKey = bin2hex(random_bytes(32));
$vars = ['dbname' => $database, 'usernamedb' => $username, 'passworddb' => $password, 'dbhost' => $host, 'APIKEY' => $botKey,
    'adminnumber' => '9100', 'domainhosts' => 'fixture.invalid', 'usernamebot' => 'PrimaryFixtureBot'];
$config = file_get_contents("$app/config.php");
foreach ($vars as $name => $value) {
    $config = preg_replace_callback('/^(\$' . $name . '\s*=\s*)\'\';/m',
        static fn (array $match): string => $match[1] . var_export($value, true) . ';', $config, 1, $changes);
    check($changes === 1, 'Expected empty configuration for ' . $name);
}
file_put_contents("$app/config.php", $config);

$servers = [];
function server(string $cwd, string $name, array $args = [], ?string $router = null): string
{
    global $servers, $lab;
    $log = "$lab/$name.log";
    $command = [PHP_BINARY, ...$args, '-S', '127.0.0.1:0'];
    if ($router !== null) {
        $command[] = $router;
    }
    $process = proc_open($command, [2 => ['file', $log, 'a']], $pipes, $cwd);
    check(is_resource($process), "Could not start $name");
    $servers[$name] = $process;
    for ($i = 0; $i < 100; $i++) {
        if (preg_match('~http://127\.0\.0\.1:\d+~', file_get_contents($log) ?: '', $address)) {
            return $address[0];
        }
        usleep(25000);
    }
    throw new RuntimeException("No listener for $name");
}
function cli(string ...$args): array
{
    global $app, $lab;
    $process = proc_open([PHP_BINARY, ...$args], [1 => ['pipe', 'w'], 2 => ['file', "$lab/cli.log", 'a']], $pipes, $app);
    check(is_resource($process), 'Could not start installer or delivery CLI');
    $out = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    return [proc_close($process), $out];
}

try {
    mkdir("$lab/telegram", 0700);
    $relayScript = <<<'PHP'
<?php
$method = strtolower($_GET['method'] ?? '');
$payload = $_POST;
if (isset($_GET['provision'])) {
    $fields = json_decode((string) file_get_contents('php://input'), true);
    $fields = is_array($fields) ? $fields : [];
    $statePath = __DIR__ . '/managed-bot-state.json';
    $state = is_file($statePath) ? json_decode((string) file_get_contents($statePath), true) : [];
    $id = strstr($_GET['provision'], ':', true) ?: '';
    $state[$id] ??= ['webhook' => ['url' => '', 'pending_update_count' => 0], 'menu' => ['type' => 'default'],
        'menuChatId' => null, 'defaultMenu' => ['type' => 'default']];
    $stored = $state[$id];
    $save = static function () use (&$state, $statePath): void {
        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    };
    $result = match ($_GET['provision']) {
        '123:getMe' => ['id' => 123, 'is_bot' => true, 'can_manage_bots' => true],
        '123:getManagedBotToken' => (int) ($fields['user_id'] ?? 0) === 124
            ? getenv('YASB_FIXTURE_MANAGED_TOKEN') : null,
        '124:getMe' => ['id' => 124, 'is_bot' => true, 'username' => 'FixtureAgentBot'],
        '124:getWebhookInfo' => $stored['webhook'],
        '124:setWebhook' => (static function (array $fields) use (&$state, $save): bool {
            $url = $fields['url'] ?? null;
            if (!is_string($url)) return false;
            if ($url !== '') {
                if (!preg_match('~\Ahttps://[^/]+/webhook\?channel=seller\z~', $url)
                    || !is_string($fields['secret_token'] ?? null)
                    || !preg_match('/\A[0-9a-f]{64}\z/', $fields['secret_token'])
                    || ($fields['allowed_updates'] ?? null) !== ['message', 'callback_query']) return false;
                $state['124']['webhook'] = ['url' => $url, 'pending_update_count' => 0];
                $state['124']['secret'] = $fields['secret_token'];
                $state['124']['allowed'] = $fields['allowed_updates'];
            } else {
                $state['124']['webhook'] = ['url' => '', 'pending_update_count' => 0];
                unset($state['124']['secret'], $state['124']['allowed']);
            }
            $save();
            return true;
        })($fields),
        '124:setChatMenuButton' => (static function (array $fields) use (&$state, $save): bool {
            if (($fields['chat_id'] ?? null) !== 420001) return false;
            $menu = $fields['menu_button'] ?? null;
            if (!is_array($menu) || !in_array($menu['type'] ?? null, ['default', 'commands', 'web_app'], true)) return false;
            if (($menu['type'] ?? null) === 'web_app' && (($menu['text'] ?? null) !== 'باز کردن فروشگاه'
                || ($menu['web_app']['url'] ?? null) !== 'https://store-fixture.invalid/app/seller.php?channel=seller')) {
                return false;
            }
            $state['124']['menu'] = $menu;
            $state['124']['menuChatId'] = $fields['chat_id'];
            $save();
            return true;
        })($fields),
        '124:getChatMenuButton' => (($fields['chat_id'] ?? null) === 420001 ? $stored['menu'] : null),
        default => null,
    };
    header('Content-Type: application/json');
    echo json_encode(['ok' => $result !== null, 'result' => $result], JSON_THROW_ON_ERROR);
    exit;
}
if ($method === '' && preg_match('~\A/bot(124|125):[a-f0-9]+/(sendMessage|answerCallbackQuery)\z~', $_SERVER['REQUEST_URI'], $parts)) {
    $method = ($parts[1] === '124' ? 'seller:' : 'second:') . strtolower($parts[2]);
    $payload = json_decode(file_get_contents('php://input'), true, 16, JSON_THROW_ON_ERROR);
}
if (is_file(__DIR__ . '/offline')) {
    http_response_code(503);
    exit;
}
if ($method === 'sendmessage' && is_file(__DIR__ . '/fail-next-send')) {
    unlink(__DIR__ . '/fail-next-send');
    http_response_code(500);
    echo '{"ok":false,"description":"Fixture failure before send"}';
    exit;
}
file_put_contents(__DIR__ . '/calls.jsonl', json_encode([$method, $payload], JSON_THROW_ON_ERROR) . PHP_EOL, FILE_APPEND | LOCK_EX);
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'result' => ['message_id' => 999, 'id' => 123, 'username' => 'PrimaryFixtureBot']]);
PHP;
    file_put_contents("$lab/telegram/index.php", $relayScript);
    putenv('YASB_FIXTURE_MANAGED_TOKEN=' . $sellerBotKey);
    $relay = server("$lab/telegram", 'telegram', router: "$lab/telegram/index.php");
    putenv('YASB_PRIMARY_RELAY=' . $relay);
    putenv('FAOXIMA_SELLER_BOT_FIXTURE_API=' . $relay);
    // Keep regression coverage of the rollback shell. Design scenarios opt in via ui=design.
    putenv('YASB_STOREFRONT_UI=legacy');
    putenv('FAOXIMA_SELLER_MINIAPP_URL=https://store-fixture.invalid/app/seller.php');
    putenv("YASB_PRIMARY_WEB_LOGIN=$webSubjectKey");
    file_put_contents("$lab/prepend.php", <<<'PHP'
<?php
$_SERVER['HTTPS'] = 'on';
if (hash_equals(getenv('YASB_PRIMARY_WEB_LOGIN'), $_SERVER['HTTP_X_FIXTURE_LOGIN'] ?? '')) {
    $_SERVER['FAOXIMA_AUTHENTICATED_SUBJECT'] = 'browser-only-fixture';
    $_SERVER['FAOXIMA_AUTHENTICATED_SELLER'] = '21';
}
function faoxima_apply_curl_proxy(CurlHandle $handle, string $service): void {
    $url = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
    if ($service === 'panel' && preg_match('~\Ahttps://api\.telegram\.org/bot(123|124):[a-f0-9]+/(getMe|getManagedBotToken|getWebhookInfo|setWebhook|setChatMenuButton|getChatMenuButton)\z~', $url, $parts)) {
        curl_setopt($handle, CURLOPT_URL, getenv('YASB_PRIMARY_RELAY') . '/?provision=' . $parts[1] . ':' . $parts[2]);
    } elseif ($service === 'telegram' && preg_match('~\Ahttps://api\.telegram\.org/bot[^/]+/([A-Za-z]+)\z~', $url, $parts)) {
        curl_setopt($handle, CURLOPT_URL, getenv('YASB_PRIMARY_RELAY') . '/?method=' . $parts[1]);
    }
}
PHP);
    $channels = ['primary' => ['sellerId' => 21, 'botToken' => $botKey, 'forappAccount' => 'primary',
        'webhookSecret' => $webhookSecret,
        'forappKey' => $forappKey, 'paymentInstructions' => 'راهنمای پرداخت آزمایشی فروشگاه',
        'brand' => ['name' => 'فروشگاه آزمایشی', 'mark' => 'آ', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'label' => 'اشتراک ۳۰ روزه', 'finalPrice' => 89000,
            'wholesalePrice' => 54000, 'renewalPrice' => 45000, 'renewalWholesalePrice' => 28000]]]];
    $channels['primary']['offers']['standard']['agentPrices'] = ['n2' => ['wholesalePrice' => 49000, 'renewalWholesalePrice' => 26000]];
    $channels['seller'] = ['sellerId' => 22, 'botToken' => $sellerBotKey, 'webhookSecret' => $sellerWebhookSecret,
        'brand' => ['name' => 'فروشندهٔ آزمایشی', 'mark' => 'ف', 'accent' => '#155e75'],
        'offers' => $channels['primary']['offers']];
    if ($upgrade === null) {
        $channels['primary']['customerWallet'] = $channels['seller']['customerWallet'] = true;
        $channels['primary']['supportKey'] = bin2hex(random_bytes(32));
        $channels['seller']['supportKey'] = bin2hex(random_bytes(32));
        $channels['seller'] += ['registrationOwner' => 420001, 'reportKey' => bin2hex(random_bytes(32)), 'forappAccount' => 'seller',
            'forappKey' => bin2hex(random_bytes(32))];
    }
    $channels['coast'] = ['sellerId' => 23, 'webOnly' => true, 'managedOwner' => 420001,
        'offers' => $channels['primary']['offers']];
    $routes = [21 => ['standard' => ['driver' => 'rebecca', 'panelCode' => 'alpha', 'rebeccaAdminId' => 51,
        'serviceId' => 71, 'durationDays' => 30, 'dataLimitBytes' => 10737418240]]];
    $routes[22] = ['standard' => ['driver' => 'rebecca', 'panelCode' => 'beta', 'rebeccaAdminId' => 52,
        'serviceId' => 72, 'durationDays' => 30, 'dataLimitBytes' => 10737418240]];
    putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
    putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
    putenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES=' . json_encode($routes, JSON_THROW_ON_ERROR));
    $gatewayKey = random_bytes(32);
    $gatewayPeers = [
        'stage-peer' => ['key' => bin2hex($gatewayKey), 'channels' => ['primary', 'seller'], 'primaryMiniApp' => true, 'telegramUpdates' => true],
        'checkout-peer' => ['key' => bin2hex($gatewayKey), 'channels' => ['primary']],
    ];
    putenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS=' . json_encode($gatewayPeers, JSON_THROW_ON_ERROR));
    putenv('FAOXIMA_STAGING_PRIMARY_MINIAPP_TESTERS=["420001"]');
    putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS={"primary":["420001","9100"],"seller":["420001","420002"]}');
    [$code] = cli('-d', "auto_prepend_file=$lab/prepend.php", 'table.php');
    check($code === 0, 'Install fixture failed');
    \Faoxima\Orders\Checkout\SellerCredit::configure($pdo, 21, 1000000, false);
    $statePath = "$lab/rebecca.json";
    file_put_contents($statePath, json_encode(['alpha' => ['accounts' => [], 'creates' => 0, 'readUnavailable' => false, 'loseRenewalReply' => true],
        'beta' => ['accounts' => [], 'creates' => 0, 'readUnavailable' => false],
        'gamma' => ['accounts' => [], 'creates' => 0, 'readUnavailable' => false]], JSON_THROW_ON_ERROR));
    file_put_contents("$statePath.release", '');
    putenv("FAOXIMA_MARZBAN_FIXTURE_STATE=$statePath");
    $provider = server($app, 'rebecca', router: "$app/scripts/tests/fixtures/checkout-rebecca.php");
    $pdo->prepare("INSERT INTO marzban_panel (code_panel,type,status,url_panel,username_panel,
        version_panel,conecton,api_key,on_hold_test) VALUES ('alpha','rebecca','active',?,'alpha','0','offconecton','fixture-alpha','0')")->execute([$provider]);
    putenv('FAOXIMA_STOREFRONT_WEB_ISSUER=primary-fixture');
    // PHP in the fixture sees TLS from the private ingress. The synthetic HTTPS origin is the browser's Origin header.
    putenv('FAOXIMA_STOREFRONT_WEB_ORIGIN=https://store-fixture.invalid');
    putenv('FAOXIMA_STAGING_WORKER_ORIGIN=https://edge-fixture.invalid');
    $fourEntry = $upgrade === null && getenv('YASB_FOUR_ENTRY') === '1';
    if ($fourEntry) {
        $bankSigningKey = bin2hex(random_bytes(32));
        $channels['primary']['paymentSigningKey'] = $bankSigningKey;
        putenv('FAOXIMA_BANK_FUNDING=' . json_encode(['channel'=>'primary','destinationId'=>'centre-test',
            'card'=>'4111111111111111','holder'=>'مرکز آزمایشی','maxToman'=>1_000_000], JSON_THROW_ON_ERROR));
        $gatewayPeers['stage-peer']['sellerSupport'] = true;
        $gatewayPeers['stage-peer']['sellerPlans'] = true;
        $gatewayPeers['cards-peer'] = ['key' => bin2hex(random_bytes(32)), 'channels' => ['seller'], 'sellerCards' => true, 'telegramUpdates' => true];
        $gatewayPeers['limited-peer'] = ['key' => bin2hex(random_bytes(32)), 'channels' => ['seller']];
        putenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS=' . json_encode($gatewayPeers, JSON_THROW_ON_ERROR));
        $channels['seller'] += ['agentSetup' => true, 'chatReceipts' => true, 'identityApp' => 'FixtureAgentBot'];
        $channels['second'] = ['sellerId' => 24, 'registrationOwner' => 420002, 'identityApp' => 'SecondFixtureBot',
            'botToken' => '125:' . bin2hex(random_bytes(24)), 'webhookSecret' => bin2hex(random_bytes(32))] + $channels['seller'];
        unset($channels['second']['supportKey'], $channels['second']['reportKey'], $channels['second']['forappAccount'], $channels['second']['forappKey']);
        $routes[24] = ['standard' => ['panelCode' => 'gamma', 'rebeccaAdminId' => 53, 'serviceId' => 73] + $routes[22]['standard']];
        putenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES=' . json_encode($routes, JSON_THROW_ON_ERROR));
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
        putenv('YASB_MANUAL_SELLER=' . json_encode(['origin' => 'https://store-fixture.invalid',
            'channel' => 'primary', 'seller' => 21, 'feeToman' => 0, 'wholesaleToman' => 54000, 'faoximaBotId' => '123']));
    }
    $base = server($app, 'http', ['-d', "auto_prepend_file=$lab/prepend.php", '-d', 'display_errors=0']);
    $base = str_replace('127.0.0.1', 'localhost', $base);
    $browser = curl_init();
    $sessionCookie = null;
    $parallelGateway = null;
    $request = static function (string $path, int $status, ?array $body = null, array $headers = [], ?CurlHandle $client = null) use (&$base, $browser, &$sessionCookie, &$parallelGateway): array {
        if ($client === $browser && $sessionCookie !== null) {
            $headers[] = 'Cookie: ' . $sessionCookie;
        }
        $client ??= curl_init();
        curl_setopt_array($client, [CURLOPT_URL => $base . $path, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15,
            CURLOPT_NOPROXY => 'localhost,127.0.0.1',
            CURLOPT_HTTPHEADER => ['Host: store-fixture.invalid', 'Content-Type: application/json', ...$headers], CURLOPT_CUSTOMREQUEST => $body === null ? 'GET' : 'POST']);
        if ($client === $browser) {
            // The local PHP ingress emulates TLS. Check the cookie's policy, then forward it over loopback.
            curl_setopt($client, CURLOPT_HEADERFUNCTION, static function (CurlHandle $client, string $line) use (&$sessionCookie): int {
                if (preg_match('/\ASet-Cookie: (__Host-yasb_storefront_[0-9a-f]{32}=[^;\r\n]+).*/i', $line, $match)
                    && stripos($line, '; secure') !== false && stripos($line, '; HttpOnly') !== false
                    && stripos($line, '; SameSite=Strict') !== false) {
                    $sessionCookie = $match[1];
                }
                return strlen($line);
            });
        }
        if ($body !== null) {
            curl_setopt($client, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
        } else {
            curl_setopt($client, CURLOPT_POSTFIELDS, null);
        }
        if ($parallelGateway !== null && $path === '/api/checkout-gateway.php') {
            $parallelGateway($client, $path);
            return [];
        }
        $raw = curl_exec($client);
        $actual = curl_getinfo($client, CURLINFO_RESPONSE_CODE);
        check($actual === $status, "Expected $status from $path, got $actual " . curl_error($client));
        return json_decode((string) $raw, true) ?? [];
    };
    $id = 420001;
    $proof = static function (int $id, ?string $token = null, ?int $issuedAt = null) use ($botKey): string {
        $botKey = $token ?? $botKey;
        $fields = ['auth_date' => $issuedAt ?? time(), 'user' => json_encode(['id' => $id])];
        $key = hash_hmac('sha256', $botKey, 'WebAppData', true);
        $fields['hash'] = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nuser={$fields['user']}", $key);
        return 'X-Telegram-Init-Data: ' . http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    };
    $updates = 4100;
    $makeUpdate = static function (int $customer, string $input, string $type = 'private') use (&$updates): array {
        $update = ++$updates;
        $from = ['id' => $customer, 'is_bot' => false, 'first_name' => 'Fixture', 'language_code' => 'fa'];
        $base = ['message_id' => 999, 'chat' => ['id' => $customer, 'type' => $type], 'date' => time()];
        return (str_starts_with($input, 'ys:') || in_array($input, ['acceptrule', 'requestagent'], true))
            ? ['update_id' => $update, 'callback_query' => ['id' => (string) $update, 'from' => $from,
                'message' => $base + ['text' => 'Fixture message'], 'chat_instance' => 'fixture', 'data' => $input]]
            : ['update_id' => $update, 'message' => $base + ['from' => $from, 'text' => $input]];
    };
    $postUpdate = static function (array $update, int $status = 200, ?string $secret = null) use ($request, $webhookSecret): void {
        $request('/index.php', $status, $update, ['X-Telegram-Bot-Api-Secret-Token: ' . ($secret ?? $webhookSecret)]);
    };
    $edgeUpdate = static function (array $update, int $status = 200, string $channel = 'primary', string $peer = 'stage-peer') use ($request, $gatewayKey, $gatewayPeers): void {
        if ($peer === 'cards-peer') $gatewayKey = hex2bin($gatewayPeers[$peer]['key']);
        $packet = json_encode(['version' => 1, 'time' => time(), 'nonce' => '12345678-0000-4000-8000-0123456789ab',
            'kind' => 'telegram-update', 'channel' => $channel, 'data' => ['update' => json_encode($update, JSON_THROW_ON_ERROR)]], JSON_THROW_ON_ERROR);
        $mac = hash_hmac('sha256', "yasb-gateway-v1\ncore\n$peer\n$packet", $gatewayKey);
        $request('/api/checkout-gateway.php', $status, compact('peer', 'packet', 'mac'));
    };
    $messages = static function () use ($lab): array {
        $rows = is_file("$lab/telegram/calls.jsonl") ? file("$lab/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES) : [];
        return array_values(array_map(static fn ($row) => $row[1], array_filter(array_map(
            static fn ($row) => json_decode($row, true, 16, JSON_THROW_ON_ERROR), $rows),
            static fn ($row) => $row[0] === 'sendmessage')));
    };
    $last = static fn () => array_slice($messages(), -1)[0] ?? [];
    $button = static function (array $message, string $action): string {
        $rows = json_decode($message['reply_markup'] ?? '{}', true)['inline_keyboard'] ?? [];
        foreach ($rows as $row) {
            foreach ($row as $item) {
                if (str_starts_with($item['callback_data'] ?? '', "ys:$action:")) {
                    return $item['callback_data'];
                }
            }
        }
        throw new RuntimeException("No checkout button for $action in the last response");
    };
    $invoice = static function (array $message): string {
        check(preg_match('/\b[0-9a-f]{32}\b/', $message['text'] ?? '', $id) === 1, 'Bot did not return an invoice');
        return $id[0];
    };
    $mini = '/api/checkout-draft.php?channel=primary';
    $web = '/api/storefront.php?channel=primary';
    $origin = 'Origin: https://store-fixture.invalid';
    $session = $request("$web&session=start", 200, [], [$origin, 'X-Fixture-Login: ' . $webSubjectKey], $browser);
    check(($session['status'] ?? false) === true && $sessionCookie !== null, 'Web login did not issue a secure session');
    $webOffers = $request("$web&view=offers", 200, null, [], $browser)['obj'];

    $postUpdate($makeUpdate($id, '/shop'), 403, 'invalid');
    $postUpdate($makeUpdate($id, 'acceptrule'));
    $edgeUpdate($makeUpdate($id, '/shop'), 404, 'primary', 'checkout-peer');
    $edgeUpdate($makeUpdate($id + 1, '/shop'), 403);
    if (!$fourEntry) {
        $created = static function () use ($makeUpdate, $id): array {
            $event = $makeUpdate($id, '');
            unset($event['message']['text']);
            $event['message']['managed_bot_created'] = ['bot' => ['id' => 803001, 'is_bot' => true, 'first_name' => 'Coast']];
            return $event;
        };
        $edgeUpdate($makeUpdate($id, '/createbot coast'));
        $keyboard = json_decode($last()['reply_markup'] ?? '{}', true);
        check(isset($keyboard['keyboard'][0][0]['request_managed_bot']['request_id']), 'Missing managed bot keyboard');
        $edgeUpdate($created());
        $stale = $button($last(), 'bind');
        $edgeUpdate($makeUpdate($id, $button($last(), 'abort')));
        $edgeUpdate($makeUpdate($id, '/createbot coast'));
        $edgeUpdate($created());
        $accept = $button($last(), 'bind');
        $edgeUpdate($makeUpdate($id, $stale));
        $registered = static fn () => (int) $pdo->query("SELECT COUNT(*) FROM seller_bot_registry WHERE channel='coast'
            AND tenant_id=23 AND bot_id=803001 AND owner_id=420001 AND confirmed_at IS NOT NULL")->fetchColumn();
        check($registered() === 0, 'Canceled confirmation registered a bot');
        $edgeUpdate($makeUpdate($id, $accept));
        check($registered() === 1, 'Managed bot owner confirmation missing');
        $edgeUpdate($makeUpdate($id, $accept));
        check($registered() === 1, 'Duplicate managed bot');
        echo "Managed bot keyboard, cancellation, stale approval and confirmed owner passed.\n";
        $primaryShop = $makeUpdate($id, '/shop');
        $edgeUpdate($primaryShop);
        check(str_contains($last()['text'] ?? '', 'فروشگاه آزمایشی'), 'Main webhook did not show the catalog. Last text: ' . ($last()['text'] ?? '(none)'));

        $catalog = $last();
        $bindSeller = static function (array $seller) use ($pdo, $edgeUpdate, $makeUpdate, $id): void {
            $command = SellerBotRegistry::issue($pdo, 'seller', $seller, 'fixture');
            $edgeUpdate($makeUpdate($id, $command), 200, 'seller');
            check(SellerBotRegistry::active($pdo, 'seller', $seller), 'Owner could not enable seller');
        };
        if ($upgrade === null) $bindSeller($channels['seller']);
        $sellerMenu = $makeUpdate($id, '/menu');
        $sellerMenu['update_id'] = $primaryShop['update_id'];
        $edgeUpdate($sellerMenu, 200, 'seller');
        $edgeUpdate($sellerMenu, 200, 'seller');
        $sellerHelp = $makeUpdate($id, 'ys:fixture');
        $sellerHelp['callback_query']['data'] = 'seller:help';
        $edgeUpdate($sellerHelp, 200, 'seller');
        $edgeUpdate($sellerHelp, 200, 'seller');
        $sellerCalls = array_values(array_filter(array_map(static fn ($row) => json_decode($row, true, 16, JSON_THROW_ON_ERROR),
            file("$lab/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES)), static fn ($row) => str_starts_with($row[0], 'seller:')));
        check(array_column($sellerCalls, 0) === ['seller:sendmessage', 'seller:answercallbackquery'],
            'Seller menu and callback must each send exactly once for their bot');
        $sellerMenu = array_merge(...$sellerCalls[0][1]['reply_markup']['inline_keyboard']);
        check(count($sellerMenu) === 1
            && str_ends_with($sellerMenu[0]['web_app']['url'] ?? '', '&section=transfer&workspace=owner/manage')
            && !isset($sellerMenu[0]['callback_data'])
            && !str_contains(json_encode($sellerCalls[0][1], JSON_UNESCAPED_UNICODE), 'plans:list')
            && !str_contains(json_encode($sellerCalls[0][1], JSON_UNESCAPED_UNICODE), 'admin')
            && str_contains($sellerCalls[0][1]['text'] ?? '', 'وب‌اپ'),
            'Owner seller menu must be limited to the web app link');
    }
    $legacySession = static fn (int $buyer): string => $request('/api/verify.php', 200, [], [$proof($buyer)])['token'];
    $gatewayRequest = static function (string $method, array $payload, string $token, int $status, string $peer = 'stage-peer')
        use ($request, $gatewayKey): array {
        $packet = json_encode(['version' => 1, 'time' => time(), 'nonce' => '12345678-0000-4000-8000-0123456789ab',
            'kind' => 'primary-miniapp', 'channel' => 'primary', 'data' => compact('method', 'payload', 'token')], JSON_THROW_ON_ERROR);
        $mac = hash_hmac('sha256', "yasb-gateway-v1\ncore\n$peer\n$packet", $gatewayKey);
        return $request('/api/checkout-gateway.php', $status, compact('peer', 'packet', 'mac'));
    };
    $buyerSession = $legacySession($id);
    $countries = ['actions' => 'countries'];
    check($gatewayRequest('GET', $countries, $buyerSession, 200) ===
        $request('/api/miniapp.php?actions=countries', 200, null, ['Authorization: Bearer ' . $buyerSession]),
        'The primary Mini App Gateway must return the original catalog response');
    $gatewayRequest('GET', $countries, str_repeat('0', 64), 401);
    $gatewayRequest('GET', $countries, $buyerSession, 404, 'checkout-peer');
    $gatewayRequest('GET', ['actions' => 'user_info'], $buyerSession, 404);
    $gatewayRequest('POST', ['actions' => 'purchase'], $buyerSession, 400);
    $gatewayRequest('GET', $countries, $legacySession($id + 1), 403);

    if ($upgrade === null) {
        $agentStatus = ['actions' => 'agent_status'];
        $agent = $gatewayRequest('GET', $agentStatus, $buyerSession, 200);
        check(isset($agent['obj']['state']) && $agent['obj'] ===
            $request('/api/miniapp.php?actions=agent_status', 200, null, ['Authorization: Bearer ' . $buyerSession])['obj'],
            'Primary agent state must match on both authenticated routes');
        $gatewayRequest('GET', $agentStatus, $buyerSession, 404, 'checkout-peer');
        $gatewayRequest('GET', $agentStatus, $legacySession($id + 1), 403);
        $gatewayRequest('POST', $agentStatus, $buyerSession, 404);
        $gatewayRequest('POST', ['actions' => 'agent_apply', 'user_id' => (string) $id], $buyerSession, 400);
    }

    if ($fourEntry) {
        require __DIR__ . '/four-entry.php';
        require __DIR__ . '/agent-services.php';
        require __DIR__ . '/bank-funding-agency.php';
        require __DIR__ . '/agent-brand-reconnect.php';
        return;
    }
    $miniOffers = $request("$mini&view=offers", 200, null, [$proof($id)])['obj'];
    check($webOffers === $miniOffers && $miniOffers[0]['finalPrice'] === 89000, 'Catalog mismatch');
    $sources = $pdo->query('SELECT source FROM checkout_funnel_entry WHERE tenant_id = 21 AND viewed_at IS NOT NULL ORDER BY source')
        ->fetchAll(PDO::FETCH_COLUMN);
    check($sources === ['web', 'telegram'], 'Independent web account and native first touch must retain their sources after Mini App access');
    $request("$web&export=seller-funnel", 404, null, [], $browser);
    $request("$web&export=seller-cohorts", 404, null, [], $browser);
    $edgeUpdate($makeUpdate($id, $button($catalog, 'q')));
    $buyQuote = $last();
    check(str_contains($buyQuote['text'], '89,000'), 'Bot purchase price mismatch');
    $payButton = $button($buyQuote, 'p');
    $click = $makeUpdate($id, $payButton);
    touch("$lab/telegram/fail-next-send");
    $edgeUpdate($click, 503);
    check((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn() === 1,
        'Bot API failure lost the durable invoice');
    $edgeUpdate($click);
    $buyInvoice = $last();
    $bought = $invoice($buyInvoice);
    $num = count($messages());
    $postUpdate($click);
    check(count($messages()) === $num, 'Repeated webhook produced a second response');
    $draft = substr($payButton, strlen('ys:p:'));
    check($request($mini, 200, ['draftId' => $draft], [$proof($id)])['obj']['invoiceId'] === $bought,
        'Mini App must resume the same bot invoice');
    $request("$mini&invoiceId=$bought", 404, null, [$proof($id + 1)]);
    $request("$web&invoiceId=$bought", 404, null, [], $browser);
    $postUpdate($makeUpdate($id + 1, 'acceptrule'));
    $postUpdate($makeUpdate($id + 1, 'ys:o:' . $bought));
    check(!str_contains($last()['text'] ?? '', $bought), 'Bot exposed another customer invoice');

    $settle = static function (string $invoice, int $amount, string $event, ?callable $cutover = null,
        string $account = 'primary') use ($request, $channels): void {
        $forappKey = $channels[$account]['forappKey'];
        $tenant = (string) $channels[$account]['sellerId'];
        usleep(1050000);
        $body = ['id' => $event, 'amount' => $amount, 'unit' => 'toman', 'test' => false, 'is_deposit' => true,
            'sender' => 'Fixture bank', 'body' => "Synthetic receipt $event", 'received_at_ms' => (int) (microtime(true) * 1000)];
        $pay = static fn () => $request('/payment/forapp.php?account=' . $account, 200, $body,
            ['X-API-Key: ' . $forappKey, 'Idempotency-Key: ' . $event])['payment'];
        $matched = $pay();
        check($matched === ['status' => 'ready_for_delivery', 'invoice_id' => $invoice],
            'Forapp did not match the invoice for ' . $event . ' ' . ($matched['status'] ?? '') . ' ' . ($matched['reason'] ?? ''));
        if ($cutover !== null) {
            $cutover($invoice);
            check($pay() === $matched, 'The same verified payment did not resume after the upgrade');
        }
        [$first, $detail] = cli('scripts/checkout-delivery.php', $tenant, $invoice);
        if ($first === 3) {
            check((json_decode($detail, true)['status'] ?? '') === 'retry', 'Expected a controlled provider retry');
        }
        [$code, $out] = cli('scripts/checkout-delivery.php', $tenant, $invoice);
        check($code === 0 && (json_decode($out, true)['status'] ?? '') === 'delivered', 'Delivery failed');
        check($pay() === ['status' => 'delivered', 'invoice_id' => $invoice], 'Forapp replay was not idempotent');
    };
    $cutover = null;
    if ($upgrade !== null) {
        $cutover = static function (string $invoice) use (&$app, &$base, &$servers, $upgrade, $config, $lab,
            $request, $mini, $web, $proof, $id, $browser, $webOffers, $pdo): void {
            $paid = $request("$mini&invoiceId=$invoice", 200, null, [$proof($id)])['obj'];
            check($paid['status'] === 'ready_for_delivery' && $paid['finalPrice'] === 89000,
                'Cutover requires a paid invoice waiting for its delivery worker');
            proc_terminate($servers['http']);
            proc_close($servers['http']);
            unset($servers['http']);
            $app = $upgrade;
            file_put_contents("$app/config.php", $config);
            [$code] = cli('-d', "auto_prepend_file=$lab/prepend.php", 'table.php');
            check($code === 0, 'Upgrade installer failed');
            $base = str_replace('127.0.0.1', 'localhost', server($app, 'http-upgraded', [
                '-d', "auto_prepend_file=$lab/prepend.php", '-d', 'display_errors=0',
            ]));
            $resumed = $request("$mini&invoiceId=$invoice", 200, null, [$proof($id)])['obj'];
            check($resumed === $paid && (int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn() === 1,
                'The paid order or unique payment changed while the worker was stopped');
            check($request("$web&view=offers", 200, null, [], $browser)['obj'] === $webOffers,
                'The existing storefront session or catalog did not survive the upgrade');
            $request("$mini&invoiceId=$invoice", 404, null, [$proof($id + 1)]);
        };
    }
    $settle($bought, 89000, 'bot-buy', $cutover);
    if ($upgrade === null) {
        $postUpdate($makeUpdate($id, '/services'));
        check($button($last(), 'o') === 'ys:o:' . $bought, 'Primary service list must open the purchased service');
    }
    $postUpdate($makeUpdate($id, 'ys:o:' . $bought));
    $delivered = $last();
    if ($upgrade === null) {
        $markup = json_decode($delivered['reply_markup'], true, 16, JSON_THROW_ON_ERROR);
        check(end($markup['inline_keyboard'])[0]['web_app']['url'] ===
            "https://store-fixture.invalid/app/seller.php?channel=primary&section=orders&invoice=$bought",
            'Primary bot must open the specific order');
    }
    check(str_contains($delivered['text'], 'سرویس تحویل شد.'), 'The native bot did not display delivery');
    $postUpdate($makeUpdate($id, $button($delivered, 'r')));
    $renewQuote = $last();
    check(str_contains($renewQuote['text'], '45,000'), 'Bot renewal price mismatch');
    $postUpdate($makeUpdate($id, $button($renewQuote, 'p')));
    $renewed = $invoice($last());
    $before = json_decode(file_get_contents($statePath), true)['alpha']['accounts'][$bought];
    $settle($renewed, 45000, 'bot-renew');
    $postUpdate($makeUpdate($id, 'ys:o:' . $renewed));
    $renewDelivery = $last();
    $miniRenew = $request("$mini&invoiceId=$renewed", 200, null, [$proof($id)])['obj'];
    check($miniRenew['renewalOf'] === $bought && $miniRenew['status'] === 'delivered' && $miniRenew['finalPrice'] === 45000,
        'Mini App renewal differs from bot');
    $after = json_decode(file_get_contents($statePath), true)['alpha']['accounts'][$bought];
    check($after['id'] === $before['id'] && $after['data_limit'] === $before['data_limit']
        && $after['expire'] - $before['expire'] === 30 * 86400, 'Bot renewal changed the provider account or applied twice');

    $webIssue = static function (array $quote, int $amount) use ($request, $origin, $web, $browser): string {
        $draft = $request($web, 200, $quote, [$origin], $browser)['obj'];
        check($draft['finalPrice'] === $amount, 'Web quote price differs from bot');
        return $request($web, 200, ['draftId' => $draft['draftId']], [$origin], $browser)['obj']['invoiceId'];
    };
    $webBuy = $webIssue(['requestReference' => 'web-buy', 'offer' => 'standard'], 89000);
    $primaryInvoiceBody = $request("$web&invoiceId=$webBuy", 200, null, [], $browser)['obj'];
    check(($primaryInvoiceBody['paymentMethod'] ?? null) !== 'manual_card'
        && ($primaryInvoiceBody['paymentInstructions'] ?? '') === 'راهنمای پرداخت آزمایشی فروشگاه',
        'Primary checkout lost its configured collection instructions');
    usleep(1050000);
    if ($upgrade === null) {
        $issued = $pdo->prepare('SELECT issued_at FROM checkout_seller_invoice WHERE id=UNHEX(?)');
        $issued->execute([$webBuy]);
        $second = (int) $issued->fetchColumn();
        foreach (['boundary' => [89000,$second,'ambiguous_amount'], 'short' => [88999,$second+1,'no_matching_invoice']] as $key => [$value,$observed,$reason]) {
            $event = ['id' => $key, 'amount' => $value, 'unit' => 'toman', 'test' => false, 'is_deposit' => true,
                'sender' => 'Fixture bank', 'body' => "Synthetic hold $key", 'received_at_ms' => $observed * 1000];
            $hold = static fn () => $request('/payment/forapp.php?account=primary', 200, $event,
                ['X-API-Key: ' . $forappKey, 'Idempotency-Key: ' . $key])['payment'];
            check($hold() === ['status'=>'review','reason'=>$reason] && $hold()['status'] === 'review', 'Uncertain deposit credited');
        }
        echo "Primary overlap in issue second and short deposit remained in review on replay.\n";
    }
    $collision = $request('/payment/forapp.php?account=primary', 200, ['id' => 'collision', 'amount' => 89000,
        'unit' => 'toman', 'test' => false, 'is_deposit' => true, 'sender' => 'Fixture bank', 'body' => 'Synthetic ambiguous receipt',
        'received_at_ms' => (int) (microtime(true) * 1000)], ['X-API-Key: ' . $forappKey, 'Idempotency-Key: collision']);
    check($collision['payment'] === ['status' => 'review', 'reason' => 'ambiguous_amount'], 'Ambiguous receipt was not held');
    // Advance the observation window for the prior synthetic bot invoices before testing overlapping prices.
    $expire = $pdo->prepare('UPDATE checkout_draft d JOIN checkout_seller_invoice i ON i.draft_id = d.id
        SET d.expires_at = ? WHERE i.id IN (UNHEX(?), UNHEX(?))');
    $expire->execute([time() - 1, $bought, $renewed]);
    $settle($webBuy, 89000, 'web-buy');
    $webBefore = json_decode(file_get_contents($statePath), true)['alpha']['accounts'][$webBuy];
    $webRenew = $webIssue(['requestReference' => 'web-renew', 'offer' => 'standard', 'renewalOf' => $webBuy], 45000);
    $settle($webRenew, 45000, 'web-renew');
    $webResult = $request("$web&invoiceId=$webRenew", 200, null, [], $browser)['obj'];
    check($webResult['finalPrice'] === $miniRenew['finalPrice'] && $webResult['status'] === $miniRenew['status']
        && $webResult['renewalOf'] === $webBuy, 'Web fulfillment diverges from Mini App or native bot');
    $state = json_decode(file_get_contents($statePath), true)['alpha'];
    $webAfter = $state['accounts'][$webBuy];
    check($webAfter['id'] === $webBefore['id'] && $webAfter['expire'] - $webBefore['expire'] === 30 * 86400, 'Web renewal diverges');
    check($state['creates'] === 2 && $state['renewals'] === 2, 'Unexpected provider effect count');
    check((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn() === 4, 'Money was lost or counted twice');
    $credit = \Faoxima\Orders\Checkout\SellerCredit::statement($pdo, 21);
    check($credit['outstandingToman'] === 164000 && $credit['reservedToman'] === 0 && $credit['reconciled'],
        'Wholesale ledger did not match the four invoices');
    $from = (int) $pdo->query('SELECT MIN(entered_at) FROM checkout_funnel_entry WHERE tenant_id = 21')->fetchColumn();
    $asOf = time() + 1;
    $funnel = \Faoxima\Orders\Checkout\CheckoutFunnel::report($pdo, 21, $from, $asOf, $asOf, null);
    check(array_column($funnel['stages'], 'count') === [2, 2, 2, 2, 2, 2]
        && $funnel['events'] === ['quotes' => 4, 'invoices' => 4, 'verifiedPayments' => 4, 'deliveries' => 4],
        'Each real renewal must advance its original channel actor once in the funnel');

    $pdo->exec("UPDATE marzban_panel SET name_panel = 'Legacy fixture', Methodextend = 'ریست حجم و زمان'
        WHERE code_panel = 'alpha'");
    $pdo->exec("INSERT INTO product (code_product, name_product, price_product, Volume_constraint, Service_time,
        Location, agent, one_buy_status, hide_panel)
        VALUES ('legacy-renewal', 'Legacy fixture plan', '1200', '1', '14', 'Legacy fixture', 'all', '0', '[]')");
    $pdo->prepare("INSERT INTO invoice (id_invoice, id_user, username, Service_location, time_sell, name_product,
        price_product, Volume, Service_time, notifctions, Status)
        VALUES ('legacy-fixture', ?, ?, 'Legacy fixture', ?, 'Legacy fixture plan', '1200', '1', '7', '{}', 'active')")
        ->execute([$id, $bought, time()]);
    $preview = $gatewayRequest('POST', ['actions' => 'service_renew_preview', 'order_id' => 'legacy-fixture',
        'username' => $bought, 'product_code' => 'legacy-renewal'], $buyerSession, 200)['obj'];
    check($preview['payable'] === 1200, 'Legacy renewal preview must accept a stored string price with no customer discount');
    $pdo->exec('START TRANSACTION READ ONLY');
    try {
        check(\Faoxima\Services\Renewal\ReservationStore::ensureSchema($pdo) && $pdo->inTransaction(),
            'An installed renewal schema must be accepted without implicit commit or DDL');
    } finally {
        $pdo->exec('ROLLBACK');
    }

    if (($evidence = getenv('YASB_PRIMARY_EVIDENCE')) !== false) {
        $proofMessages = [];
        foreach ([$catalog, $buyInvoice, $delivered, $renewQuote, $renewDelivery] as $entry) {
            $text = preg_replace('~https?://[^\s]+~', 'اشتراک آزمایشی', $entry['text']);
            $text = preg_replace('/\b[0-9a-f]{32}\b/', 'نمونه آزمایشی', $text);
            $keyboard = json_decode($entry['reply_markup'], true)['inline_keyboard'];
            $proofMessages[] = ['text' => $text, 'buttons' => array_column(array_merge(...$keyboard), 'text')];
        }
        file_put_contents($evidence, json_encode($proofMessages, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
    if (($evidence = getenv('YASB_PRIMARY_PARITY_RESULT')) !== false) {
        file_put_contents($evidence, json_encode([
            'cutover' => $upgrade !== null,
            'projection' => [
                'purchase_toman' => $miniOffers[0]['finalPrice'],
                'renewal_toman' => $webResult['finalPrice'],
                'payment_count' => (int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn(),
                'retail_collected_toman' => (int) $pdo->query('SELECT SUM(amount_toman) FROM checkout_seller_payment')->fetchColumn(),
                'wholesale_outstanding_toman' => $credit['outstandingToman'],
                'wholesale_reserved_toman' => $credit['reservedToman'],
                'provider_creates' => $state['creates'],
                'provider_renewals' => $state['renewals'],
                'retained_term_days' => intdiv($webAfter['expire'] - $webBefore['expire'], 86400),
                'checkout_events' => $funnel['events'],
            ],
        ], JSON_THROW_ON_ERROR));
    }
    if ($upgrade === null) {
        \Faoxima\Orders\Checkout\SellerCredit::configure($pdo, 22, 1000000, false);
        $lastSeller = static function () use ($lab): array {
            $calls = array_map(static fn ($row) => json_decode($row, true, 16, JSON_THROW_ON_ERROR),
                file("$lab/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES));
            $calls = array_values(array_filter($calls, static fn ($row) => $row[0] === 'seller:sendmessage'));
            return $calls[array_key_last($calls)][1];
        };
        $nativeSeller = static function (string $command) use ($id, $makeUpdate, $edgeUpdate): void {
            $edgeUpdate($makeUpdate($id, $command), 200, 'seller');
        };
        $sellerBrand = $request('/api/checkout-draft.php?channel=seller&view=brand', 200, null,
            [$proof($id, $sellerBotKey)])['obj'];
        $sellerBrandJson = json_encode($sellerBrand, JSON_UNESCAPED_UNICODE);
        check(($sellerBrand['paymentMethod'] ?? null) === 'manual_card'
            && !str_contains($sellerBrandJson, 'forapp')
            && !str_contains($sellerBrandJson, $channels['seller']['forappKey'])
            && !str_contains($sellerBrandJson, 'paymentSigningKey')
            && !str_contains($sellerBrandJson, 'راهنمای پرداخت آزمایشی فروشگاه'),
            'Seller brand must advertise only manual card payment');
        $nativeSeller('/setcard 4111111111111111 نام دیگر');
        $sellerCardHint = $lastSeller();
        check(str_contains($sellerCardHint['text'], 'وب‌اپ مدیریت')
            && str_ends_with($sellerCardHint['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '',
                'workspace=owner/settings')
            && !str_contains(json_encode($sellerCardHint, JSON_UNESCAPED_UNICODE), '4111'),
            'Seller bot /setcard did not point to the web app');
        $request('/api/checkout-draft.php?channel=seller&card=register', 200,
            ['card' => '4111111111111111', 'holder' => 'نام آزمایشی'], [$proof($id, $sellerBotKey)]);
        $nativeSeller('/shop');
        $sellerCatalog = $lastSeller();
        $nativeSeller($button(['reply_markup' => json_encode($sellerCatalog['reply_markup'], JSON_THROW_ON_ERROR)], 'q'));
        $sellerQuote = $lastSeller();
        $nativeSeller($button(['reply_markup' => json_encode($sellerQuote['reply_markup'], JSON_THROW_ON_ERROR)], 'p'));
        $sellerInvoice = $invoice($lastSeller());
        $sellerInvoiceBody = $request('/api/checkout-draft.php?channel=seller&invoiceId=' . $sellerInvoice, 200, null,
            [$proof($id, $sellerBotKey)])['obj'];
        $sellerInvoiceJson = json_encode($sellerInvoiceBody, JSON_UNESCAPED_UNICODE);
        check(($sellerInvoiceBody['paymentMethod'] ?? null) === 'manual_card'
            && str_contains($sellerInvoiceBody['paymentInstructions'] ?? '', 'کارت‌به‌کارت')
            && !str_contains($sellerInvoiceJson, 'forapp')
            && !str_contains($sellerInvoiceJson, $channels['seller']['forappKey'])
            && !str_contains($sellerInvoiceJson, 'راهنمای پرداخت آزمایشی فروشگاه')
            && !isset($sellerInvoiceBody['walletToman']),
            'Seller invoice must advertise only manual card payment');
        $notice = $pdo->prepare("SELECT channel, tenant_id, state, kind FROM checkout_gateway_notice WHERE invoice_id=UNHEX(?)");
        $notice->execute([$sellerInvoice]);
        $queued = $notice->fetchAll(PDO::FETCH_ASSOC);
        check(count($queued) === 1 && $queued[0]['channel'] === 'seller' && (int) $queued[0]['tenant_id'] === 22
            && $queued[0]['state'] === 'pending' && $queued[0]['kind'] === 'purchase',
            'Seller native order through Worker must reserve a notice in its own channel');
        check(\Faoxima\Telegram\Gateway\Notices::pending($pdo, 'seller', 22) === [],
            'The notice must wait for actual fulfillment');
        $gateway = static function (string $kind, array $data, int $status, string $channel = 'seller') use ($gatewayKey, $request): array {
            $peer = 'stage-peer';
            $packet = json_encode(['version' => 1, 'time' => time(), 'nonce' => '12345678-0000-4000-8000-0123456789ab',
                'kind' => $kind, 'channel' => $channel, 'data' => $data], JSON_THROW_ON_ERROR);
            $mac = hash_hmac('sha256', "yasb-gateway-v1\ncore\n$peer\n$packet", $gatewayKey);
            return $request('/api/checkout-gateway.php', $status, compact('peer', 'packet', 'mac'))['obj'] ?? [];
        };
        $pdo->exec("UPDATE setting SET statusagentrequest='onrequestagent',agentreqprice='0'");
        $quote = $gatewayRequest('GET', ['actions' => 'agent_status'], $buyerSession, 200)['obj'];
        check($quote['state'] === 'agent-eligible', 'Expected open main application');
        $application = ['actions' => 'agent_apply', 'terms' => $quote['terms'], 'fee' => '0', 'description' => 'fixture'];
        $gatewayRequest('POST', $application, $buyerSession, 200);
        $gatewayRequest('POST', $application, $buyerSession, 200);
        $agentQueue = \Faoxima\Telegram\Gateway\AgentNotices::pending($pdo);
        check(count($agentQueue) === 1, 'Expected one main administrator alert after retry');
        $agentNotice = ['id' => $agentQueue[0]];
        $gateway('notice-claim', $agentNotice, 404, 'seller');
        $grant = $gateway('notice-claim', $agentNotice, 200, 'primary');
        check($grant['kind'] === 'agent' && $grant['chatId'] === 9100, 'Main admin recipient');
        $gateway('notice-claim', $agentNotice, 409, 'primary');
        $gateway('notice-ack', $agentNotice + ['claim' => $grant['claim'], 'outcome' => 'sent'], 200, 'primary');
        check(\Faoxima\Telegram\Gateway\AgentNotices::pending($pdo) === [], 'Agent alert repeated');

        $gateway('start', ['chatId' => $id, 'updateId' => 90001], 200);
        $welcome = ['id' => 'start:90001'];
        $grant = $gateway('notice-claim', $welcome, 200);
        $ack = $welcome + ['claim' => $grant['claim'], 'outcome' => 'sent'];
        $request('/payment/forapp.php?account=seller', 404, ['id' => 'seller-card'], ['X-API-Key: ' . $channels['seller']['forappKey']]);
        $card = static function (string $action, array $data = [], int $status = 200, int $actor = 420001)
            use ($request, $proof, &$channels): array {
            return $request('/api/checkout-draft.php?channel=seller&card=' . $action, $status, $data,
                [$proof($actor, $channels['seller']['botToken'])])['obj'] ?? [];
        };
        $photo = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nWQAAAAASUVORK5CYII=';
        $card('inbox', [], 403, $id + 1);
        $card('upload', ['invoice' => $sellerInvoice, 'photo' => 'not-image'], 409, $id);
        $card('upload', ['invoice' => str_repeat('f', 32), 'photo' => $photo], 409, $id);
        $card('upload', ['invoice' => $sellerInvoice, 'photo' => $photo], 409, $id + 1);
        $card('approve', ['receipt' => str_repeat('a', 32), 'amount' => '89000', 'tracking' => '12345678'], 403, $id + 1);
        $upload = ['invoice' => $sellerInvoice, 'photo' => $photo];
        $card('upload', $upload);
        $card('upload', $upload);
        $card('upload', ['invoice' => $sellerInvoice, 'photo' => base64_encode(base64_decode($photo) . "\0")], 409, $id);
        $nativeSeller('/menu');
        check(str_contains(json_encode($lastSeller()['reply_markup'], JSON_UNESCAPED_UNICODE), 'بررسی رسیدها (1)'), 'Missing owner notification');
        $nativeSeller('ys:o:' . $sellerInvoice);
        check(str_contains($lastSeller()['text'], 'عکس رسید در انتظار'), 'Missing shared receipt state');
        $first = $card('inbox')['items'][0]['receipt'];
        $noticeId = 'receipt:' . $first;
        check(Notices::pendingReceipts($pdo, 22) === [$noticeId], 'One notice per upload');
        $receiptGrant = $gateway('notice-claim', ['id' => $noticeId], 200);
        check($receiptGrant['chatId'] === 420001 && $receiptGrant['kind'] === 'receipt', 'Receipt routed to wrong owner');
        $gateway('notice-claim', ['id' => $noticeId], 409);
        $gateway('notice-ack', ['id' => $noticeId, 'claim' => $receiptGrant['claim'], 'outcome' => 'sent'], 200);
        check(Notices::pendingReceipts($pdo, 22) === [], 'Receipt notice still queued');
        check($card('photo', ['receipt' => $first])['photo'] === $photo, 'Missing photo');
        $expiry = $pdo->prepare('SELECT d.id,d.expires_at FROM checkout_draft d JOIN checkout_seller_invoice i
            ON i.draft_id=d.id WHERE i.id=UNHEX(?)');
        $expiry->execute([$sellerInvoice]);
        [$draftId, $originalExpiry] = $expiry->fetch(PDO::FETCH_NUM);
        $clock = $pdo->prepare('UPDATE checkout_draft SET expires_at=? WHERE id=?');
        $clock->execute([1, $draftId]);
        check((int) $card('inbox')['items'][0]['is_expired'] === 1 && $card('photo', ['receipt' => $first])['expired'],
            'An expired receipt must stay visible for reconciliation');
        $card('approve', ['receipt' => $first, 'amount' => '89000', 'tracking' => '12345678'], 409);
        $clock->execute([$originalExpiry, $draftId]);
        $card('reject', ['receipt' => $first]);
        $card('upload', $upload);
        $second = $card('inbox')['items'][0]['receipt'];
        $amount = ['amount' => '89000', 'tracking' => '12345678'];
        $card('approve', ['receipt' => $first] + $amount, 409);
        $card('approve', ['receipt' => $second, 'amount' => '88000'] + $amount, 409);
        $sellerStatus = static fn () => \Faoxima\Orders\Checkout\CheckoutInvoices::find($pdo, 22, (string) $id, $sellerInvoice)['state'];
        check($sellerStatus() === 'awaiting_payment', 'Only owner can approve exact amount');
        $card('approve', ['receipt' => $second] + $amount);
        $card('approve', ['receipt' => $second] + $amount);
        $card('photo', ['receipt' => $second], 409);
        check($sellerStatus() === 'ready_for_delivery', 'Owner approval did not queue delivery');
        check(SellerBotRegistry::revoke($pdo, 'seller', $channels['seller'], 'fixture'), 'Seller did not stop');
        $gateway('notice-ack', $ack, 409, 'primary');
        $gateway('notice-ack', ['claim' => str_repeat('0', 32)] + $ack, 409);
        $gateway('notice-ack', $ack, 200);
        $gateway('notice-ack', $ack, 409);
        $before = filesize("$lab/telegram/calls.jsonl");
        $nativeSeller('/menu');
        $nativeSeller('/orders');
        clearstatcache();
        check(filesize("$lab/telegram/calls.jsonl") === $before, 'Disconnected seller sent replies');

        $pdo->prepare("INSERT INTO marzban_panel (code_panel,type,status,url_panel,username_panel,
            version_panel,conecton,api_key,on_hold_test) VALUES ('beta','rebecca','active',?,'beta','0','offconecton','fixture-beta','0')")->execute([$provider]);
        // A disabled seller cannot approve payments. Approval happened before disconnection.
        [$delivered, $detail] = cli('scripts/checkout-delivery.php', '22', $sellerInvoice);
        if ($delivered === 3) [$delivered, $detail] = cli('scripts/checkout-delivery.php', '22', $sellerInvoice);
        check($delivered === 0 && (json_decode($detail, true)['status'] ?? '') === 'delivered', 'Manual delivery failed');
        $purchase = ['id' => $sellerInvoice];
        $gateway('notice-claim', $purchase, 404);
        putenv('FAOXIMA_CHECKOUT_GATEWAY_NOTIFY=http://127.0.0.1:1/notify');
        [$exit, $output] = cli('scripts/checkout-gateway-notify.php', 'stage-peer', 'seller');
        check($exit === 0 && (json_decode($output, true)['paused'] ?? false), 'Disconnected dispatcher must pause');
        check(Notices::pending($pdo, 'seller', 22) === [$sellerInvoice], 'Purchase notification lost during pause');

        $oldBase = $base;
        $channels['seller']['botToken'] = '124:' . bin2hex(random_bytes(24));
        $channels['seller']['webhookSecret'] = bin2hex(random_bytes(32));
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
        $base = server($app, 'reconnected', ['-d', "auto_prepend_file=$lab/prepend.php", '-d', 'display_errors=0']);
        $bindSeller($channels['seller']);
        $nativeSeller('/menu');
        check(($lastSeller()['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? null)
            === 'https://store-fixture.invalid/app/seller.php?channel=seller&section=transfer&workspace=owner/manage',
            'Wrong reconnected owner menu');
        $nativeSeller('/orders');
        $open = $button(['reply_markup' => json_encode($lastSeller()['reply_markup'], JSON_THROW_ON_ERROR)], 'o');
        check($open === 'ys:o:' . $sellerInvoice, 'Order history did not survive rotation');
        $nativeSeller($open);
        check(str_contains($lastSeller()['text'], $sellerInvoice) && str_contains($lastSeller()['text'], 'سرویس تحویل شد'),
            'Reconnected order must show completed delivery');
        $nativeSeller('/renew');
        $serviceList = $lastSeller();
        $serviceAction = $button(['reply_markup' => json_encode($serviceList['reply_markup'], JSON_THROW_ON_ERROR)], 'o');
        check($serviceAction === $open && str_contains($serviceList['text'], 'حجم:'), 'Wrong seller service summary');
        $nativeSeller($serviceAction);
        $renew = $button(['reply_markup' => json_encode($lastSeller()['reply_markup'], JSON_THROW_ON_ERROR)], 'r');
        $nativeSeller($renew);
        check(str_contains($lastSeller()['text'], '45,000'), 'Seller renewal quote differs from primary');
        echo "Primary and seller service lookup and explicit renewal quote passed.\n";
        $otherView = null;
        foreach (['primary' => 123, 'seller' => 124] as $shop => $bot) {
            $send = static function (string $input, ?array $prompt = null) use ($makeUpdate, $id, $shop, $edgeUpdate, $last, $lastSeller): array {
                $event = $makeUpdate($id, $input);
                if ($prompt) $event['message']['reply_to_message'] = $prompt;
                $edgeUpdate($event, 200, $shop);
                if ($shop === 'primary') return $last();
                $out = $lastSeller();
                $out['reply_markup'] = json_encode($out['reply_markup'] ?? [], JSON_THROW_ON_ERROR);
                return $out;
            };
            $asPrompt = static fn (array $out) => ['message_id' => 101, 'from' => ['id' => $bot, 'is_bot' => true],
                'chat' => ['id' => $id, 'type' => 'private'], 'text' => $out['text']];
            if ($shop === 'primary') {
                \Faoxima\Payments\Fulfillment\Store::tx($pdo, static fn () =>
                    \Faoxima\Orders\Checkout\CustomerWallet::verifiedTopUp($pdo, 21, (string) $id, 'fixture-credit', 11000));
                check(str_contains($send('/storewallet')['text'], '11,000 تومان'), 'Primary wallet missing');
            }
            $list = $send('/tickets');
            $prompt = $send($button($list, 't:new'));
            check(json_decode($prompt['reply_markup'], true)['force_reply'] ?? false, 'Missing support prompt');
            $createdTicket = $send("Connection $shop\nSynthetic message", $asPrompt($prompt));
            $view = $button($createdTicket, 't:view');
            $ticket = substr($view, -32);
            $endpoint = "/api/checkout-draft.php?channel=$shop&tickets=customer&ticketId=$ticket";
            $auth = [$proof($id, $channels[$shop]['botToken'])];
            $request($endpoint, 404, null, [$proof($id + 1, $channels[$shop]['botToken'])]);
            $thread = $request($endpoint, 200, null, $auth)['obj'];
            check($thread['subject'] === "Connection $shop" && count($thread['messages']) === 1, 'Chat ticket missing in Mini App');
            if ($otherView) check(str_contains($send($otherView)['text'], 'در دسترس نیست'), 'Cross-shop ticket visible');
            $otherView = $view;
            $request($endpoint, 200, ['id' => bin2hex(random_bytes(16)), 'body' => 'Mini App reply'], $auth);
            $read = $send($view);
            check(str_contains($read['text'], 'Mini App reply'), 'Chat missed Mini App reply');
            check(str_contains($send($button($read, 't:view'))['text'], "Connection $shop"), 'Missing earlier message');
            $replyPrompt = $asPrompt($send($button($read, 't:reply')));
            $send('Chat reply', $replyPrompt);
            $confirm = $send($button($read, 't:ask'));
            $send($button($confirm, 't:close'));
            $send('Late reply', $replyPrompt);
            $thread = $request($endpoint, 200, null, $auth)['obj'];
            check($thread['closed'] && array_column($thread['messages'], 'body') ===
                ["Connection $shop\nSynthetic message", 'Mini App reply', 'Chat reply'], 'Ticket closure or transcript mismatch');
        }
        echo "Primary and seller chat ticket creation, Mini App replies, older messages, isolation and closure passed.\n";
        $renewal = $send($button($send($renew), 'p'));
        $renewalId = $invoice($renewal);
        check(str_contains($renewal['text'], 'کارت‌به‌کارت') && str_contains($renewal['text'], '1111')
            && !str_contains($renewal['reply_markup'], 'ys:x:'), 'Manual seller transfer only');
        $card('upload', ['invoice' => $renewalId, 'photo' => $photo]);
        $receipt = $card('inbox')['items'][0]['receipt'];
        $card('approve', ['receipt' => $receipt, 'amount' => '45000', 'tracking' => '12345678'], 409);
        $card('approve', ['receipt' => $receipt, 'amount' => '45000', 'tracking' => '12345679']);
        check(\Faoxima\Orders\Checkout\CheckoutInvoices::find($pdo, 22, (string) $id, $renewalId)['state'] === 'ready_for_delivery'
            && \Faoxima\Orders\Checkout\CustomerWallet::balance($pdo, 21, (string) $id) === 11000, 'Manual renewal');
        echo "Seller manual card approval, renewal, reference reuse rejection and primary wallet separation passed.\n";
        $newBase = $base;
        $base = $oldBase;
        $gateway('notice-claim', $purchase, 404);
        $base = $newBase;
        $gateway('notice-claim', $purchase, 409, 'primary');
        $delivery = $gateway('notice-claim', $purchase, 200);
        check($delivery['chatId'] === $id && $delivery['kind'] === 'purchase', 'Wrong notice destination');
        $gateway('notice-claim', $purchase, 409);
        $gateway('notice-ack', $purchase + ['claim' => $delivery['claim'], 'outcome' => 'sent'], 200);
        $gateway('notice-claim', $purchase, 409);
        check(Notices::pending($pdo, 'seller', 22) === [], 'Completed notification is still pending');
        echo "Seller reconnect passed: scoped menu, delivered invoice, paused dispatch, in-flight ack and single notice claim.\n";
        require __DIR__ . "/owner-conversation.php";

    }
    echo "Primary checkout parity passed: native Telegram webhook, Mini App, independent web, two buys, two renewals, four Forapp receipts, 164000 toman reconciled.\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    foreach (["$lab/http.log", "$lab/http-upgraded.log", "$lab/cli.log", "$app/error_log", "$lab/telegram.log"] as $file) {
        if (is_file($file)) {
            fwrite(STDERR, implode('', array_slice(file($file), -10)));
        }
    }
    $failed = true;
} finally {
    foreach ($servers as $process) {
        proc_terminate($process);
        proc_close($process);
    }
}

exit(empty($failed) ? 0 : 1);
