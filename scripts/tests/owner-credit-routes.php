<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\BankFundingWorkspace;
use Faoxima\Api\Runtime\SellerCreditWorkspace;
use Faoxima\Api\Runtime\SellerManagementWorkspace;
use Faoxima\Orders\Checkout\BankFunding;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Orders\Checkout\OwnerCustomers;
use Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks;
use Faoxima\Telegram\Keyboard\NativeWorkspace;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Telegram\Runtime\SellerChatMenu;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkRoute(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function copyTree(string $source, string $target): void
{
    if (is_dir($source)) {
        if (!is_dir($target) && !mkdir($target, 0700, true)) throw new RuntimeException("Cannot create fixturedir");
        foreach (scandir($source) as $name) {
            if ($name === "." || $name === "..") continue;
            copyTree($source . "/" . $name, $target . "/" . $name);
        }
        return;
    }
    if (!copy($source, $target)) throw new RuntimeException("Cannot copy fixture file " . basename($source));
}

function removeTree(string $path): void
{
    if (!file_exists($path)) return;
    if (is_dir($path)) {
        foreach (scandir($path) as $name) {
            if ($name === "." || $name === "..") continue;
            removeTree($path . "/" . $name);
        }
        @rmdir($path);
        return;
    }
    @unlink($path);
}

function serveRoute(string $router, string $logName): array
{
    $log = sys_get_temp_dir() . '/' . $logName;
    for ($attempt = 0; $attempt < 25; $attempt++) {
        $port = random_int(20000, 45000);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2));
        if (!is_resource($process)) continue;
        $ready = false;
        for ($i = 0; $i < 40; $i++) {
            $open = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($open) { fclose($open); $ready = true; break; }
            if (!proc_get_status($process)['running']) break;
            usleep(80000);
        }
        if ($ready) { usleep(80000); return [$process, $port]; }
        proc_terminate($process);
        proc_close($process);
    }
    throw new RuntimeException('Cannot start owner route test server');
}

function serveApp(string $docroot, string $prepend, string $logName): array
{
    $log = sys_get_temp_dir() . '/' . $logName;
    for ($attempt = 0; $attempt < 25; $attempt++) {
        $port = random_int(20000, 45000);
        $process = proc_open([PHP_BINARY, '-d', 'auto_prepend_file=' . $prepend, '-d', 'display_errors=0',
            '-t', $docroot, '-S', '127.0.0.1:' . $port],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $docroot);
        if (!is_resource($process)) continue;
        $ready = false;
        for ($i = 0; $i < 40; $i++) {
            $open = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($open) { fclose($open); $ready = true; break; }
            if (!proc_get_status($process)['running']) break;
            usleep(80000);
        }
        if ($ready) { usleep(80000); return [$process, $port]; }
        proc_terminate($process);
        proc_close($process);
    }
    throw new RuntimeException('Cannot start full index.php test server');
}

function prepareIndexApp(string $root): string
{
    $dir = sys_get_temp_dir() . '/yasb-owner-index-' . bin2hex(random_bytes(8));
    if (!mkdir($dir, 0700, true)) throw new RuntimeException('Cannot create full index fixture directory');
    foreach (['index.php', 'botapi.php', 'jdf.php', 'function.php', 'version'] as $file) {
        if (!copy($root . '/' . $file, $dir . '/' . $file)) throw new RuntimeException('Cannot copy ' . $file);
    }
    copyTree($root . '/src', $dir . '/src');
    copyTree($root . '/lib', $dir . '/lib');
    file_put_contents($dir . '/config.php', <<<'PHP'
<?php
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
$mode = getenv('FAOXIMA_TEST_SQL_MODE');
if ($mode !== false && $mode !== '') $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($mode));
$connect = null;
$dbname = ''; $usernamedb = ''; $passworddb = ''; $dbhost = ''; $dsn = '';
$APIKEY = (string) getenv('YASB_OWNER_APIKEY');
$adminnumber = '9100';
$domainhosts = 'fixture.invalid';
$usernamebot = 'FixtureMainBot';
$telegramCurlTimeout = 4;
$telegramStrictIpValidation = false;
$GLOBALS['pdo'] = $pdo;
$GLOBALS['connect'] = $connect;
$GLOBALS['APIKEY'] = $APIKEY;
$GLOBALS['adminnumber'] = $adminnumber;
$GLOBALS['domainhosts'] = $domainhosts;
$GLOBALS['usernamebot'] = $usernamebot;
$GLOBALS['telegramCurlTimeout'] = $telegramCurlTimeout;
$GLOBALS['telegramStrictIpValidation'] = $telegramStrictIpValidation;
PHP);
    file_put_contents($dir . '/prepend.php', <<<'PHP'
<?php
$_SERVER['HTTPS'] = 'on';
function faoxima_apply_curl_proxy(CurlHandle $handle, string $service): void
{
    if ($service !== 'telegram') return;
    $url = curl_getinfo($handle, CURLINFO_EFFECTIVE_URL);
    if (is_string($url) && preg_match('~\\Ahttps://api\\.telegram\\.org/bot[^/]+/([A-Za-z]+)\\z~', $url, $match)) {
        curl_setopt($handle, CURLOPT_URL, rtrim((string) getenv('YASB_OWNER_TG_RELAY'), '/') . '/?method=' . $match[1]);
    }
}
PHP);
    return $dir;
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
checkRoute($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty owner route database');
$sqlMode = (string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$modes = array_filter(explode(',', $sqlMode), static fn (string $mode): bool => $mode !== '');
if (!in_array('ONLY_FULL_GROUP_BY', $modes, true)) $modes[] = 'ONLY_FULL_GROUP_BY';
$sqlMode = implode(',', $modes);
$db->prepare('SET SESSION sql_mode = ?')->execute([$sqlMode]);
checkRoute(str_contains((string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn(), 'ONLY_FULL_GROUP_BY'),
    'ONLY_FULL_GROUP_BY was not enabled for the owner route test');
putenv('FAOXIMA_TEST_SQL_MODE=' . $sqlMode);
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
$destination = ['channel'=>'primary','destinationId'=>'centre-test','card'=>'4111111111111111',
    'holder'=>'مرکز آزمایشی','maxToman'=>1000000,
    'paymentLink'=>'https://pay.centre-test.invalid/charge/agency'];
putenv('FAOXIMA_BANK_FUNDING=' . json_encode($destination, JSON_THROW_ON_ERROR));

foreach ([CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), ...OwnerCustomers::schema(), SellerBot::schema(),
    SellerBotRegistry::schema(), SellerBotRegistry::credentialSchema(), NativeWorkspaceCallbacks::schema(),
    AgentShop::schema(), AgentShop::supportSchema(), \Faoxima\Orders\Checkout\SellerPlans::schema()] as $sql) {
    $db->exec($sql);
}
$db->exec('CREATE TABLE user (id BIGINT PRIMARY KEY, agent VARCHAR(10), expire BIGINT, User_Status VARCHAR(32)) ENGINE=InnoDB');
$db->exec("INSERT INTO user VALUES (420001,'n',NULL,'active'),(420002,'f',NULL,'active')");
$db->exec('CREATE TABLE admin (id_admin VARCHAR(500) PRIMARY KEY) ENGINE=InnoDB');
$db->exec("INSERT INTO admin VALUES ('9100')");
$db->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value VARCHAR(20)) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_application (id BINARY(16) PRIMARY KEY, account_id BINARY(16) NOT NULL, source_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_shop_draft (application_id BINARY(16) PRIMARY KEY, brand TEXT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_draft_member (application_id BINARY(16) NOT NULL, account_id BINARY(16) NOT NULL, revoked_at BIGINT UNSIGNED NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_publication (application_id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, channel VARCHAR(64) NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE storefront_account (id BINARY(16) PRIMARY KEY, login_key VARBINARY(32) NOT NULL, password_hash VARCHAR(255) NOT NULL, revision BIGINT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB');
$db->exec('CREATE TABLE processed_updates (update_id BIGINT UNSIGNED PRIMARY KEY, processed_at INT UNSIGNED NOT NULL, KEY idx_processed_updates_time (processed_at)) ENGINE=InnoDB');

$primaryBotToken = '123:' . bin2hex(random_bytes(24));
$botTwo = '124:' . bin2hex(random_bytes(24));
$config = json_encode([
    'primary' => ['sellerId' => 21, 'botToken' => $primaryBotToken,
        'webhookSecret' => hash('sha256', $primaryBotToken . '_faoxima_webhook_secret'),
        'paymentSigningKey' => str_repeat('a', 64),
        'offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 89000]]],
    'seller' => ['sellerId' => 22, 'botToken' => $botTwo,
        'webhookSecret' => hash('sha256', 'route-seller-hook'), 'agentSetup' => true,
        'registrationOwner' => 420001, 'identityApp' => 'FixtureShopBot', 'manualCardOnly' => true,
        'allowCardSetup' => true, 'allowPlans' => true,
        'brand' => ['name' => 'فروشگاه آزمایشی', 'mark' => 'آ', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 89000, 'wholesalePrice' => 60000]]],
], JSON_THROW_ON_ERROR);
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . $config);
$channels = CheckoutChannels::parse($config);
$seller = $channels['seller'];
$command = SellerBotRegistry::issue($db, 'seller', $seller, 'fixture');
checkRoute(SellerBotRegistry::confirm($db, 'seller', $seller, 420001, substr($command, -32)), 'Shop bot confirm');
SellerTransfer::register($db, 22, '420001', '4111111111111111', 'نام آزمایشی');
SellerCredit::configure($db, 22, 5000000, false);
SellerCredit::configure($db, 21, 5000000, false);

$now = time();
// One real tenant order for the shared orders tab and role isolation.
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?,?)')->execute(['420002', 'route-order', 'getconfigafterpay|standard', 50000, 30000, $now - 100, $now + 900]);
$draftOrder = (int) $db->lastInsertId();
$invoiceOrder = str_repeat('1', 32);
$db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')->execute([$invoiceOrder, $draftOrder, $now - 90]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)")->execute([$invoiceOrder, $now - 80]);
$db->prepare('INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at) VALUES (22,?,UNHEX(?),?,?)')
    ->execute(['card/route-order', $invoiceOrder, 50000, $now - 85]);
// A second, still open order so the problem filter must actually change the list.
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?,?)')->execute(['420002', 'route-order-open', 'getconfigafterpay|standard', 70000, 40000, $now - 70, $now + 900]);
$draftOpen = (int) $db->lastInsertId();
$invoiceOpen = str_repeat('7', 32);
$db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')
    ->execute([$invoiceOpen, $draftOpen, $now - 60]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state) VALUES (UNHEX(?),'ready_for_delivery')")
    ->execute([$invoiceOpen]);

// Owner's own personal subscription for owner/ownerView.
CheckoutSubscriptions::import($db, 22, '420001', str_repeat('2', 32),
    ['status' => 'active', 'used_traffic' => 1073741824, 'data_limit' => 10737418240], $now - 60);

// Web authority rows for the browser funding routes.
$webAccount = str_repeat('3', 32);
$appRef = str_repeat('4', 32);
$db->prepare("INSERT INTO storefront_account (id,login_key,password_hash) VALUES (UNHEX(?),'route-web','x')")->execute([$webAccount]);
$db->prepare('INSERT INTO seller_application (id,account_id,source_id) VALUES (UNHEX(?),UNHEX(?),21)')->execute([$appRef, $webAccount]);
$db->prepare("INSERT INTO seller_shop_draft (application_id,brand) VALUES (UNHEX(?),'فروشگاه آزمایشی')")->execute([$appRef]);
$db->prepare('INSERT INTO seller_draft_member (application_id,account_id) VALUES (UNHEX(?),UNHEX(?))')->execute([$appRef, $webAccount]);
$db->prepare("INSERT INTO seller_publication (application_id,tenant_id,channel) VALUES (UNHEX(?),22,'seller')")->execute([$appRef]);
$db->prepare('INSERT INTO seller_membership (application_id,tenant_id) VALUES (UNHEX(?),22)')->execute([$appRef]);

$router = __DIR__ . '/fixtures/owner-customers-router.php';
putenv('FAOXIMA_TEST_DSN=' . getenv('FAOXIMA_TEST_DSN'));
[$server, $port] = serveRoute($router, 'yasb-owner-credit-routes.log');
$base = 'http://127.0.0.1:' . $port;
$token = $seller['botToken'];
$sign = static function (int $id) use ($token): string {
    $fields = ['auth_date' => (string) time(), 'user' => json_encode(['id' => $id], JSON_THROW_ON_ERROR)];
    $secret = hash_hmac('sha256', $token, 'WebAppData', true);
    $fields['hash'] = hash_hmac('sha256', 'auth_date=' . $fields['auth_date'] . "\nuser=" . $fields['user'], $secret);
    return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
};
$http = static function (string $method, string $url, ?array $body, ?string $initData) use ($base): array {
    $headers = ['Content-Type: application/json'];
    if ($initData !== null) $headers[] = 'X-Telegram-Init-Data: ' . $initData;
    $context = stream_context_create(['http' => ['method' => $method, 'header' => implode("\r\n", $headers),
        'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        'ignore_errors' => true, 'timeout' => 8]]);
    $raw = file_get_contents($base . $url, false, $context);
    $status = isset($http_response_header[0]) ? (int) explode(' ', $http_response_header[0])[1] : 0;
    return [$status, json_decode((string) $raw, true), (string) $raw];
};
$workspace = static fn (array $body, int $actor = 420001) => $http('POST',
    '/api/checkout-draft.php?channel=seller&workspace=1', $body, $sign($actor));

try {
    [$status, $brand, $brandRaw] = $http('GET', '/api/checkout-draft.php?channel=seller&view=brand', null, $sign(420001));
    $routes = $brand['obj']['workspace'] ?? [];
    foreach (['owner/manage', 'owner/settings', 'owner/ownerView', 'owner/orders', 'owner/creditHub',
        'owner/agencyFund', 'owner/fundStatus', 'owner/report'] as $route) {
        checkRoute($status === 200 && in_array($route, $routes, true), 'Brand did not advertise ' . $route);
    }
    foreach (['owner/manage', 'owner/settings', 'owner/ownerView', 'owner/orders'] as $route) {
        [$status, $model] = $workspace(['route' => $route, 'phase' => 'read', 'context' => []]);
        checkRoute($status === 200 && ($model['obj']['route'] ?? null) === $route, 'Owner route failed: ' . $route);
        if ($route === 'owner/ownerView') {
            checkRoute(($model['obj']['ownerView']['active'] ?? null) === 1, 'OwnerView did not scope own subscription');
            checkRoute(($model['obj']['actions']['n13']['kind'] ?? null) === 'disabled'
                && ($model['obj']['actions']['n15']['kind'] ?? null) === 'disabled'
                && ($model['obj']['actions']['n16']['route'] ?? null) === 'owner/manage'
                && str_contains($model['obj']['message'] ?? '', 'غیرفعال'),
                'OwnerView buy/renew buttons did not disable or explain themselves');
        }
        if ($route === 'owner/orders') {
            checkRoute(count($model['obj']['rows'] ?? []) === 2, 'Owner orders tab missed a tenant order');
        }
    }
    [$status, $filteredOrders] = $workspace(['route' => 'owner/orders', 'phase' => 'read', 'context' => [],
        'intent' => 'inb3', 'slot' => 'n8', 'id' => 'problem', 'values' => []]);
    checkRoute($status === 200 && ($filteredOrders['obj']['orders']['status'] ?? null) === 'problem'
        && ($filteredOrders['obj']['orders']['matchedCount'] ?? null) === 1
        && count($filteredOrders['obj']['rows'] ?? []) === 1
        && ($filteredOrders['obj']['actions']['n8']['selected'] ?? false) === true
        && str_contains($filteredOrders['obj']['rows'][0]['value'] ?? '', 'نیازمند بررسی'),
        'Owner orders problem filter click did not return a filtered list');
    [$status] = $workspace(['route' => 'owner/orders', 'phase' => 'read', 'context' => [],
        'intent' => 'inb3', 'slot' => 'n8', 'id' => 'unknown', 'values' => []]);
    checkRoute($status === 400, 'Owner orders accepted an unknown filter');
    [$status, $creditBefore] = $workspace(['route' => 'owner/creditHub', 'phase' => 'read', 'context' => []]);
    checkRoute($status === 200 && ($creditBefore['obj']['route'] ?? null) === 'owner/creditHub', 'Owner creditHub failed');
    [$status, $fundBefore] = $http('POST', '/api/checkout-draft.php?channel=seller',
        ['route' => 'owner/fundStatus', 'funding' => true, 'phase' => 'read', 'context' => []], $sign(420001));
    checkRoute($status === 200 && ($fundBefore['obj']['route'] ?? null) === 'owner/fundStatus'
        && ($fundBefore['obj']['message'] ?? '') === 'درخواستی ثبت نشده است.', 'Owner fundStatus read failed');

    // Customer cannot reach any owner route or wholesale price.
    [$status, $customerBrand, $customerRaw] = $http('GET', '/api/checkout-draft.php?channel=seller&view=brand', null, $sign(420002));
    checkRoute($status === 200 && !isset($customerBrand['obj']['workspace'])
        && !str_contains($customerRaw, 'wholesalePrice') && !str_contains($customerRaw, '30000'),
        'Customer brand leaked owner workspace or wholesale rate');
    [$status, $offers, $offersRaw] = $http('GET', '/api/checkout-draft.php?channel=seller&view=offers', null, $sign(420002));
    checkRoute($status === 200 && is_array($offers['obj'] ?? null) && !str_contains($offersRaw, 'wholesalePrice'),
        'Customer offers leaked wholesale rate');
    foreach (['owner/manage', 'owner/settings', 'owner/ownerView', 'owner/orders', 'owner/creditHub',
        'owner/report'] as $route) {
        [$status] = $workspace(['route' => $route, 'phase' => 'read', 'context' => []], 420002);
        checkRoute($status === 403, 'Customer reached owner route: ' . $route);
    }
    foreach (['owner/agencyFund', 'owner/fundStatus'] as $route) {
        [$status] = $http('POST', '/api/checkout-draft.php?channel=seller',
            ['route' => $route, 'funding' => true, 'phase' => 'read', 'context' => []], $sign(420002));
        checkRoute($status === 403, 'Customer reached owner funding route: ' . $route);
    }

    // Owner charges the central destination; the customer cannot reuse the owner token.
    $ref = 'b0000000-0000-4000-8000-000000000001';
    [$status, $preview] = $http('POST', '/api/checkout-draft.php?channel=seller',
        ['route' => 'owner/agencyFund', 'funding' => true, 'phase' => 'review', 'context' => [],
            'reference' => $ref, 'intent' => 'wcCreate', 'slot' => 'n57',
            'values' => ['wAmount' => 25000, 'method' => 'manual']], $sign(420001));
    checkRoute($status === 200 && isset($preview['obj']['token']), 'Owner agency funding review failed');
    $commitBody = ['route' => 'owner/agencyFund', 'funding' => true, 'phase' => 'commit', 'context' => [],
        'reference' => $ref, 'token' => $preview['obj']['token']];
    [$status] = $http('POST', '/api/checkout-draft.php?channel=seller', $commitBody, $sign(420002));
    checkRoute($status === 403, 'Customer reused owner funding review');
    [$status, $pending] = $http('POST', '/api/checkout-draft.php?channel=seller', $commitBody, $sign(420001));
    $funding = $pending['obj']['funding'] ?? null;
    checkRoute($status === 200 && ($funding['status'] ?? null) === 'pending'
        && ($funding['card'] ?? null) === '4111111111111111'
        && ($funding['destination'] ?? null) === 'centre-test', 'Owner agency funding commit failed');
    checkRoute(BankFunding::verify($db, 21, $funding['id'], 'bank:owner-route', 'centre-test', 25000, time()) === 'recorded',
        'Central verifier did not post the owner account charge');

    [$status, $creditAfter] = $workspace(['route' => 'owner/creditHub', 'phase' => 'read', 'context' => []]);
    $rowsAfter = $creditAfter['obj']['rows'] ?? [];
    checkRoute($status === 200 && SellerCredit::statement($db, 22)['prepaidToman'] === 25000
        && SellerCredit::statement($db, 22)['reconciled'] === true
        && ($creditAfter['obj']['values']['t13'] ?? '') === '۲۵٬۰۰۰ تومان پیش‌پرداخت'
        && count($rowsAfter) >= 1 && str_contains($rowsAfter[0]['label'], 'شارژ پیش‌پرداخت')
        && str_contains($rowsAfter[0]['value'], '۲۵٬۰۰۰'),
        'Credit hub did not show the shared ledger detail');
    [$status, $fundAfter] = $http('POST', '/api/checkout-draft.php?channel=seller',
        ['route' => 'owner/fundStatus', 'funding' => true, 'phase' => 'read', 'context' => []], $sign(420001));
    checkRoute($status === 200 && ($fundAfter['obj']['values']['t3'] ?? '') === 'وصول تأییدشده'
        && count($fundAfter['obj']['rows'] ?? []) === 1
        && ($fundAfter['obj']['fundingStatus']['history'][0]['state'] ?? '') === 'paid',
        'Owner fundStatus did not show the paid central charge');

    // Browser routes use the same shop credit and the same central destination.
    $webChannels = $channels;
    $webChannels['seller']['publicationSource'] = 'primary';
    $webOwner = ['account' => ['id' => $webAccount, 'revision' => 1], 'view' => 'route-view'];
    $webFunding = BankFundingWorkspace::handle($db, 'primary', $webChannels, 'web:' . $webAccount, $webOwner, null,
        ['route' => 'web/agencyFund', 'funding' => true, 'phase' => 'read', 'context' => []]);
    checkRoute(($webFunding['route'] ?? null) === 'web/agencyFund'
        && ($webFunding['funding']['status'] ?? null) === 'paid'
        && ($webFunding['funding']['amountToman'] ?? null) === 25000
        && str_contains($webFunding['values']['t3'] ?? '', '۵٬۰۲۵٬۰۰۰'), 'Web agencyFund route failed');
    $webStatus = BankFundingWorkspace::handle($db, 'primary', $webChannels, 'web:' . $webAccount, $webOwner, null,
        ['route' => 'web/fundStatus', 'funding' => true, 'phase' => 'read', 'context' => []]);
    checkRoute(($webStatus['route'] ?? null) === 'web/fundStatus'
        && count($webStatus['rows'] ?? []) === 1, 'Web fundStatus route failed');
    checkRoute(in_array(BankFunding::AGENCY_WEB, BankFundingWorkspace::routes($db, 'primary', $webChannels,
        'web:' . $webAccount, $webOwner, null), true), 'Web agency route was not advertised');
    $foreignWeb = ['account' => ['id' => str_repeat('f', 32), 'revision' => 1], 'view' => 'bad'];
    checkRoute(BankFundingWorkspace::handle($db, 'primary', $webChannels, 'web:foreign', $foreignWeb, null,
        ['route' => 'web/agencyFund', 'funding' => true, 'phase' => 'read', 'context' => []]) === null,
        'Unauthenticated web owner read agency funding');

    // Eight bot destinations exist and real menus issue their v3 tokens.
    $botPages = ['mainBot/agencyFund', 'mainBot/fundStatus', 'ownerBot/agencyFund', 'ownerBot/fundStatus',
        'ownerBot/creditHub', 'ownerBot/chat', 'ownerBot/payg', 'sellerBot/chat'];
    foreach ($botPages as $page) {
        checkRoute(in_array($page, NativeWorkspace::routes(), true), 'Missing bot destination ' . $page);
    }
    $menuChannel = $seller;
    $menuChannel['allowPlans'] = true;
    $menuChannel['allowCardSetup'] = true;
    [$ownerText, $ownerButtons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel, 'فروشگاه آزمایشی',
        'https://store-fixture.invalid/app/seller.php?channel=seller', 420001, 'menu');
    $ownerUrls = array_column(array_merge(...$ownerButtons), 'web_app', 'text');
    checkRoute(isset($ownerUrls['شارژ حساب نمایندگی'], $ownerUrls['پیگیری شارژ نمایندگی'])
        && str_contains($ownerUrls['شارژ حساب نمایندگی']['url'], 'workspace=owner/agencyFund')
        && str_contains($ownerUrls['پیگیری شارژ نمایندگی']['url'], 'workspace=owner/fundStatus'),
        'Owner chat omitted charge or status destinations');
    $buttonMap = static function (array $rows): array {
        $map = [];
        foreach ($rows as $row) {
            foreach ($row as $button) {
                if (isset($button['text'], $button['callback_data'])) $map[$button['text']] = $button['callback_data'];
            }
        }
        return $map;
    };
    $ownerMap = $buttonMap($ownerButtons);
    $ownerTokenByLabel = [
        'خانهٔ مدیریت' => 'ownerBot/chat', 'اعتبار نمایندگی (بات)' => 'ownerBot/creditHub',
        'شارژ حساب نمایندگی (بات)' => 'ownerBot/agencyFund', 'پیگیری شارژ (بات)' => 'ownerBot/fundStatus',
        'مصرف و هزینه (بات)' => 'ownerBot/payg',
    ];
    $tokens = [];
    foreach ($ownerTokenByLabel as $label => $route) {
        $token = $ownerMap[$label] ?? null;
        checkRoute(is_string($token) && preg_match('/\Av3:[a-f0-9]{32}\z/', $token) === 1,
            'Real owner menu did not issue v3 token for ' . $route);
        $tokens[$route] = $token;
    }
    [$customerText, $customerButtons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel, 'فروشگاه آزمایشی',
        'https://store-fixture.invalid/app/seller.php?channel=seller', 420002, 'menu');
    $customerMap = $buttonMap($customerButtons);
    $customerJson = json_encode($customerButtons, JSON_UNESCAPED_UNICODE);
    checkRoute(!str_contains($customerJson, 'owner/agencyFund') && !str_contains($customerJson, 'owner/fundStatus')
        && !str_contains($customerJson, 'owner/creditHub'), 'Customer chat exposed owner destinations');
    $tokens['sellerBot/chat'] = $customerMap['خانهٔ فروشگاه'] ?? null;
    checkRoute(is_string($tokens['sellerBot/chat'])
        && preg_match('/\Av3:[a-f0-9]{32}\z/', $tokens['sellerBot/chat']) === 1,
        'Real customer menu did not issue sellerBot/chat token');

    $telegramLog = tempnam(sys_get_temp_dir(), 'yasb-owner-credit-tg-');
    $proxy = [getenv('NO_PROXY'), getenv('no_proxy')];
    putenv('NO_PROXY=127.0.0.1,localhost');
    putenv('no_proxy=127.0.0.1,localhost');
    putenv('OWNER_TEST_TG_LOG=' . $telegramLog);
    [$telegramServer, $telegramPort] = serveRoute(__DIR__ . '/fixtures/owner-customers-telegram.php', 'yasb-owner-credit-tg.log');
    putenv('OWNER_TEST_WEBHOOK_SECRET=' . $seller['webhookSecret']);
    putenv('FAOXIMA_SELLER_BOT_FIXTURE_API=http://127.0.0.1:' . $telegramPort);
    $relayAlias = getenv('FAOXIMA_SELLER_BOT_RELAY_ALIAS', true);
    putenv('FAOXIMA_SELLER_BOT_RELAY_ALIAS=');
    [$botServer, $botPort] = serveRoute(__DIR__ . '/fixtures/owner-customers-bot-router.php', 'yasb-owner-credit-bot.log');
    putenv('OWNER_TEST_TG_API=http://127.0.0.1:' . $telegramPort);
    putenv('YASB_OWNER_TG_RELAY=http://127.0.0.1:' . $telegramPort);
    putenv('YASB_OWNER_APIKEY=' . $primaryBotToken);
    $legacyApp = prepareIndexApp(dirname(__DIR__, 2));
    [$legacyServer, $legacyPort] = serveApp($legacyApp, $legacyApp . '/prepend.php', 'yasb-owner-credit-index.log');
    $botCalls = static function () use ($telegramLog): array {
        $lines = is_file($telegramLog) ? file($telegramLog, FILE_IGNORE_NEW_LINES) : [];
        return array_map(static function (string $line): array {
            $raw = explode(' ', $line, 2)[1] ?? '{}';
            $payload = json_decode($raw, true);
            if (!is_array($payload)) {
                parse_str($raw, $payload);
            }
            if (isset($payload['reply_markup']) && is_string($payload['reply_markup'])) {
                $markup = json_decode($payload['reply_markup'], true);
                if (is_array($markup)) $payload['reply_markup'] = $markup;
            }
            return $payload;
        }, $lines);
    };
    $sendBotCallback = static function (int $actor, string $data, int $updateId) use ($botPort, $seller): void {
        $from = ['id' => $actor, 'is_bot' => false, 'first_name' => 'Fixture'];
        $message = ['message_id' => 100 + $updateId, 'date' => time(),
            'chat' => ['id' => $actor, 'type' => 'private'], 'from' => $from, 'text' => 'old'];
        $update = ['update_id' => $updateId, 'callback_query' => ['id' => (string) (9000 + $updateId),
            'from' => $from, 'message' => $message, 'chat_instance' => 'fixture', 'data' => $data]];
        $context = stream_context_create(['http' => ['method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Telegram-Bot-Api-Secret-Token: " . $seller['webhookSecret'],
            'content' => json_encode($update, JSON_THROW_ON_ERROR), 'ignore_errors' => true, 'timeout' => 8]]);
        @file_get_contents('http://127.0.0.1:' . $botPort . '/?channel=seller', false, $context);
        $status = isset($http_response_header[0]) ? (int) explode(' ', $http_response_header[0])[1] : 0;
        checkRoute($status === 200, 'Bot callback HTTP route failed');
    };
    $sendLegacy = static function (array $update) use ($legacyPort, $channels): void {
        $context = stream_context_create(['http' => ['method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Telegram-Bot-Api-Secret-Token: " . $channels['primary']['webhookSecret'],
            'content' => json_encode($update, JSON_THROW_ON_ERROR), 'ignore_errors' => true, 'timeout' => 15]]);
        @file_get_contents('http://127.0.0.1:' . $legacyPort . '/index.php', false, $context);
        $status = isset($http_response_header[0]) ? (int) explode(' ', $http_response_header[0])[1] : 0;
        checkRoute($status === 200, 'Full index.php main bot route failed with HTTP ' . $status);
    };
    $sendCallbackFor = static function (string $page, int $actor, string $data, int $updateId)
        use ($sendBotCallback, $sendLegacy): void {
        if (str_starts_with($page, 'mainBot/')) {
            $from = ['id' => $actor, 'is_bot' => false, 'first_name' => 'Fixture'];
            $message = ['message_id' => 200 + $updateId, 'date' => time(),
                'chat' => ['id' => $actor, 'type' => 'private'], 'from' => $from, 'text' => 'old'];
            $sendLegacy(['update_id' => $updateId, 'callback_query' => ['id' => (string) (9500 + $updateId),
                'from' => $from, 'message' => $message, 'chat_instance' => 'fixture', 'data' => $data]]);
        } else {
            $sendBotCallback($actor, $data, $updateId);
        }
    };
    try {
        // MainBot menu command goes through the legacy webhook handler and issues real v3 tokens.
        file_put_contents($telegramLog, '');
        $sendLegacy(['update_id' => 7000, 'message' => ['message_id' => 7000, 'date' => time(),
            'chat' => ['id' => 9100, 'type' => 'private'],
            'from' => ['id' => 9100, 'is_bot' => false, 'first_name' => 'Owner'],
            'text' => '/agencyfund']]);
        $menuCall = $botCalls()[0] ?? [];
        $mainMenu = $buttonMap($menuCall['reply_markup']['inline_keyboard'] ?? []);
        $mainLabels = NativeWorkspace::definition('mainBot/agencyFund')['actions'];
        $tokens['mainBot/agencyFund'] = $mainMenu[$mainLabels['wcAmount']] ?? null;
        $tokens['mainBot/fundStatus'] = $mainMenu[$mainLabels['agency']] ?? null;
        checkRoute(is_string($tokens['mainBot/agencyFund']) && is_string($tokens['mainBot/fundStatus'])
            && str_starts_with($tokens['mainBot/agencyFund'], 'v3:')
            && str_starts_with($tokens['mainBot/fundStatus'], 'v3:'),
            'Legacy mainBot menu did not issue both mainBot v3 tokens');
        $expectedData = [
            'ownerBot/agencyFund' => 'تومان', 'ownerBot/fundStatus' => 'مقصد مرکزی',
            'ownerBot/creditHub' => 'اعتبار قابل استفاده', 'ownerBot/chat' => 'مدیریت فروشگاه',
            'ownerBot/payg' => 'اعتبار قابل استفاده', 'sellerBot/chat' => 'خوش آمدید',
            'mainBot/agencyFund' => 'اعتبار قابل استفاده', 'mainBot/fundStatus' => 'درخواست شارژی',
        ];
        $updateId = 7100;
        foreach ($botPages as $page) {
            checkRoute(isset($tokens[$page]), 'No real menu token for ' . $page);
            file_put_contents($telegramLog, '');
            $actor = $page === 'sellerBot/chat' ? 420002 : (str_starts_with($page, 'mainBot/') ? 9100 : 420001);
            $sendCallbackFor($page, $actor, $tokens[$page], ++$updateId);
            $call = $botCalls()[0] ?? [];
            $title = NativeWorkspace::definition($page)['title'];
            $buttons = $buttonMap($call['reply_markup']['inline_keyboard'] ?? []);
            $titleOk = in_array($page, ['ownerBot/chat', 'sellerBot/chat'], true)
                || str_contains($call['text'] ?? '', $title);
            checkRoute($titleOk
                && str_contains($call['text'] ?? '', $expectedData[$page])
                && count($buttons) > 0
                && count(array_filter($buttons, static fn (string $data): bool => str_starts_with($data, 'v3:'))) > 0,
                'Bot callback did not return real data and operational buttons for ' . $page);
            // Replaying the same consumed token is refused without route data.
            file_put_contents($telegramLog, '');
            $sendCallbackFor($page, $actor, $tokens[$page], ++$updateId);
            $replay = $botCalls()[0] ?? [];
            checkRoute(!str_contains($replay['text'] ?? '', $title)
                && str_contains($replay['text'] ?? '', 'معتبر یا مجاز نیست'),
                'Bot callback allowed token replay for ' . $page);
        }
        // Both bots advance the real charge steps: amount, method, review and central pending commit.
        $botReply = static function (string $page, int $actor, string $data, int &$updateId)
            use ($telegramLog, $botCalls, $sendCallbackFor): array {
            file_put_contents($telegramLog, '');
            $sendCallbackFor($page, $actor, $data, ++$updateId);
            return $botCalls()[0] ?? [];
        };
        $initialOwnerPage = static function (int &$updateId)
            use ($db, $channels, $menuChannel, $buttonMap, $botReply): array {
            [, $buttons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel, 'فروشگاه آزمایشی',
                'https://store-fixture.invalid/app/seller.php?channel=seller', 420001, 'menu');
            $token = $buttonMap($buttons)['شارژ حساب نمایندگی (بات)'] ?? '';
            checkRoute(is_string($token) && str_starts_with($token, 'v3:'), 'Owner menu missing charge token');
            return $botReply('ownerBot/agencyFund', 420001, $token, $updateId);
        };
        $initialMainPage = static function (int &$updateId)
            use ($telegramLog, $botCalls, $sendLegacy): array {
            file_put_contents($telegramLog, '');
            $id = ++$updateId;
            $sendLegacy(['update_id' => $id, 'message' => ['message_id' => 7000 + $id, 'date' => time(),
                'chat' => ['id' => 9100, 'type' => 'private'],
                'from' => ['id' => 9100, 'is_bot' => false, 'first_name' => 'Owner'], 'text' => '/agencyfund']]);
            return $botCalls()[0] ?? [];
        };
        $chargeFlow = static function (string $page, int $actor, callable $initialPage) use (
            &$updateId, $botReply, $buttonMap, $db
        ): void {
            $button = static function (array $reply, string $needle) use ($buttonMap, $page): string {
                foreach ($buttonMap($reply['reply_markup']['inline_keyboard'] ?? []) as $label => $data) {
                    if (str_contains($label, $needle)) return $data;
                }
                throw new RuntimeException('Missing charge button ' . $needle . ' on ' . $page);
            };
            $click = static function (array $reply, string $needle, string $expect) use (
                $button, $page, $actor, &$updateId, $botReply
            ): array {
                $next = $botReply($page, $actor, $button($reply, $needle), $updateId);
                checkRoute(str_contains($next['text'] ?? '', $expect), 'Charge step missed ' . $expect . ' on ' . $page);
                return $next;
            };
            // Entry 1: amount button opens amount step, then advances through method and review steps.
            $amountStep = $click($initialPage($updateId), 'انتخاب مبلغ', 'مرحلهٔ انتخاب مبلغ شارژ');
            $amountLabels = array_keys($buttonMap($amountStep['reply_markup']['inline_keyboard'] ?? []));
            checkRoute(str_contains(implode(' ', $amountLabels), '۵۰٬۰۰۰ تومان'),
                'Amount step omitted presets on ' . $page);
            $methodStep = $click($amountStep, '۵۰٬۰۰۰', 'مرحلهٔ انتخاب روش پرداخت');
            checkRoute(str_contains($methodStep['text'] ?? '', '۵۰٬۰۰۰ تومان'), 'Method step lost chosen amount on ' . $page);
            $click($methodStep, 'کارت‌به‌کارت', 'مرحلهٔ بازبینی شارژ');
            // Entry 2: method button opens method step, then carries the method through amount and review.
            $methodFirst = $click($initialPage($updateId), 'کارت‌به‌کارت', 'مرحلهٔ انتخاب روش پرداخت');
            $amountAfterMethod = $click($methodFirst, 'کارت‌به‌کارت', 'مرحلهٔ انتخاب مبلغ شارژ');
            $click($amountAfterMethod, '۵۰٬۰۰۰', 'مرحلهٔ بازبینی شارژ');
            // Entry 3: review button without amount redirects to the real amount step.
            $click($initialPage($updateId), 'بازبینی شارژ', 'مرحلهٔ انتخاب مبلغ شارژ');
            // Full flow reaches a real funding review and a pending central request without self-approval.
            $full = $click($initialPage($updateId), 'انتخاب مبلغ', 'مرحلهٔ انتخاب مبلغ شارژ');
            $full = $click($full, '۵۰٬۰۰۰', 'مرحلهٔ انتخاب روش پرداخت');
            $full = $click($full, 'کارت‌به‌کارت', 'مرحلهٔ بازبینی شارژ');
            $confirm = $click($full, 'بازبینی شارژ', 'بازبینی نهایی');
            checkRoute(str_contains($confirm['text'] ?? '', 'مرکز آزمایشی')
                && str_contains($confirm['text'] ?? '', '۵۰٬۰۰۰ تومان')
                && str_contains($confirm['text'] ?? '', 'کارت‌به‌کارت (تأیید دستی)'),
                'Review summary missed destination, amount or method on ' . $page);
            $beneficiary = $page === 'mainBot/agencyFund' ? '21' : '22';
            $read = $db->prepare("SELECT LOWER(HEX(id)) AS id,state,tenant_id,requester,amount_toman,destination_id
                FROM checkout_bank_funding WHERE tenant_id=21 AND purpose='agency' AND beneficiary=?
                AND amount_toman=50000 AND state='review' ORDER BY expires_at DESC, id DESC LIMIT 1");
            $read->execute([$beneficiary]);
            $reviewRow = $read->fetch(PDO::FETCH_ASSOC);
            checkRoute($reviewRow && $reviewRow['state'] === 'review'
                && $reviewRow['destination_id'] === 'centre-test' && $reviewRow['requester'] === (string) $actor,
                'Charge review did not create a real pending-review row on ' . $page);
            $creditBefore = SellerCredit::statement($db, (int) $beneficiary);
            $pending = $click($confirm, 'تأیید نهایی', 'در انتظار تأیید وصول بانکی');
            $pendingButtons = array_merge(...($pending['reply_markup']['inline_keyboard'] ?? [[]]));
            checkRoute(str_contains($pending['text'] ?? '', 'اعتباری به حساب اضافه نمی‌شود')
                && str_contains($pending['text'] ?? '', '4111111111111111')
                && str_contains($pending['text'] ?? '', 'https://pay.centre-test.invalid/charge/agency')
                && in_array('https://pay.centre-test.invalid/charge/agency',
                    array_column($pendingButtons, 'url'), true),
                'Pending charge omitted full destination card or payment link on ' . $page);
            $pendingRead = $db->prepare('SELECT LOWER(HEX(id)) AS id,state FROM checkout_bank_funding WHERE id=UNHEX(?)');
            $pendingRead->execute([$reviewRow['id']]);
            $pendingRow = $pendingRead->fetch(PDO::FETCH_ASSOC);
            $creditAfter = SellerCredit::statement($db, (int) $beneficiary);
            checkRoute($pendingRow && $pendingRow['state'] === 'pending'
                && $pendingRow['id'] === $reviewRow['id']
                && $creditAfter['prepaidToman'] === $creditBefore['prepaidToman']
                && $creditAfter['purchaseCapacityToman'] === $creditBefore['purchaseCapacityToman'],
                'Bot charge commit did not stay pending until central verification on ' . $page);
        };
        $chargeFlow('ownerBot/agencyFund', 420001, $initialOwnerPage);
        $chargeFlow('mainBot/agencyFund', 9100, $initialMainPage);
        // The legacy main bot resolves its owner from the admin table, not a test-injected owner id.
        file_put_contents($telegramLog, '');
        $strangerId = ++$updateId;
        $sendLegacy(['update_id' => $strangerId, 'message' => ['message_id' => 7000 + $strangerId, 'date' => time(),
            'chat' => ['id' => 9101, 'type' => 'private'],
            'from' => ['id' => 9101, 'is_bot' => false, 'first_name' => 'Stranger'], 'text' => '/agencyfund']]);
        $stranger = $botCalls()[0] ?? [];
        checkRoute(!isset($stranger['reply_markup']['inline_keyboard'])
            && str_contains($stranger['text'] ?? '', 'در دسترس نیست'),
            'Legacy mainBot allowed a non-admin charge menu');
        // MainBot fund status shows the pending charge, then held receipt, then verified state.
        $sendFundStatus = static function () use (&$updateId, $sendLegacy, $telegramLog, $botCalls): array {
            file_put_contents($telegramLog, '');
            $id = ++$updateId;
            $sendLegacy(['update_id' => $id, 'message' => ['message_id' => 7000 + $id, 'date' => time(),
                'chat' => ['id' => 9100, 'type' => 'private'],
                'from' => ['id' => 9100, 'is_bot' => false, 'first_name' => 'Owner'], 'text' => '/fundstatus']]);
            return $botCalls()[0] ?? [];
        };
        $mainStatus = $sendFundStatus();
        checkRoute(str_contains($mainStatus['text'] ?? '', '50,000')
            && str_contains($mainStatus['text'] ?? '', 'در انتظار وصول بانکی'),
            'MainBot fund status did not show the pending charge state');
        $pendingMainId = $db->query("SELECT LOWER(HEX(id)) FROM checkout_bank_funding
            WHERE tenant_id=21 AND purpose='agency' AND beneficiary='21' AND state='pending' ORDER BY id DESC LIMIT 1")
            ->fetchColumn();
        checkRoute(is_string($pendingMainId) && $pendingMainId !== '', 'No shared pending mainBot request to verify');
        $db->prepare('UPDATE checkout_bank_funding SET expires_at=? WHERE id=UNHEX(?)')
            ->execute([time() - 10, $pendingMainId]);
        checkRoute(BankFunding::verify($db, 21, $pendingMainId, 'bank:mainbot-late', 'centre-test', 50000, time()) === 'held',
            'Late mainBot receipt was not held for central review');
        $heldStatus = $sendFundStatus();
        $heldLine = '';
        foreach (explode("\n", (string) ($heldStatus['text'] ?? '')) as $line) {
            if (str_contains($line, substr($pendingMainId, -8))) $heldLine = $line;
        }
        checkRoute(str_contains($heldLine, 'وصول کامل') && str_contains($heldLine, 'در صف بررسی مرکز')
            && !str_contains($heldLine, 'دریافت جزئی'),
            'MainBot fund status did not show the full held receipt state separately');
        checkRoute(BankFunding::verify($db, 21, $pendingMainId, 'bank:mainbot-late', 'centre-test', 50000, time(), true) === 'recorded',
            'Central verifier did not post the mainBot charge');
        $paidStatus = $sendFundStatus();
        checkRoute(str_contains($paidStatus['text'] ?? '', 'تأییدشده'),
            'MainBot fund status did not show the confirmed state');
        // Partial receipt (10,000 of 50,000) on a fresh mainBot request: partial label, received/remaining, unchanged credit.
        $chargeFlow('mainBot/agencyFund', 9100, $initialMainPage);
        $partialMainId = $db->query("SELECT LOWER(HEX(id)) FROM checkout_bank_funding
            WHERE tenant_id=21 AND purpose='agency' AND beneficiary='21' AND state='pending'
            ORDER BY expires_at DESC, id DESC LIMIT 1")->fetchColumn();
        checkRoute(is_string($partialMainId) && $partialMainId !== '', 'No pending mainBot request for partial receipt');
        $creditBeforePartial = SellerCredit::statement($db, 21);
        checkRoute(BankFunding::verify($db, 21, $partialMainId, 'bank:main-partial', 'centre-test', 10000, time(), false, true) === 'held',
            'Partial mainBot receipt was not recorded as held');
        $creditAfterPartial = SellerCredit::statement($db, 21);
        checkRoute($creditAfterPartial['prepaidToman'] === $creditBeforePartial['prepaidToman']
            && $creditAfterPartial['purchaseCapacityToman'] === $creditBeforePartial['purchaseCapacityToman']
            && $creditAfterPartial['outstandingToman'] === $creditBeforePartial['outstandingToman'],
            'Partial mainBot receipt changed shop credit before central settlement');
        $partialStatus = $sendFundStatus();
        $partialLine = '';
        foreach (explode("\n", (string) ($partialStatus['text'] ?? '')) as $line) {
            if (str_contains($line, substr($partialMainId, -8))) $partialLine = $line;
        }
        checkRoute(str_contains($partialLine, 'دریافت جزئی')
            && str_contains($partialLine, '10,000')
            && str_contains($partialLine, '40,000')
            && !str_contains($partialLine, 'وصول کامل'),
            'MainBot fund status did not separate partial receipt and remaining amount');
        // Partial receipt on the ownerBot pending charge: same distinction and unchanged credit.
        $ownerPartialId = $db->query("SELECT LOWER(HEX(id)) FROM checkout_bank_funding
            WHERE tenant_id=21 AND purpose='agency' AND beneficiary='22' AND state='pending'
            ORDER BY expires_at DESC, id DESC LIMIT 1")->fetchColumn();
        checkRoute(is_string($ownerPartialId) && $ownerPartialId !== '', 'No pending ownerBot request for partial receipt');
        $ownerCreditBefore = SellerCredit::statement($db, 22);
        checkRoute(BankFunding::verify($db, 21, $ownerPartialId, 'bank:owner-partial', 'centre-test', 10000, time(), false, true) === 'held',
            'Partial ownerBot receipt was not recorded as held');
        $ownerCreditAfter = SellerCredit::statement($db, 22);
        checkRoute($ownerCreditAfter['prepaidToman'] === $ownerCreditBefore['prepaidToman']
            && $ownerCreditAfter['purchaseCapacityToman'] === $ownerCreditBefore['purchaseCapacityToman'],
            'Partial ownerBot receipt changed shop credit before central settlement');
        [, $statusOwnerButtons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel,
            'فروشگاه آزمایشی', 'https://store-fixture.invalid/app/seller.php?channel=seller', 420001, 'menu');
        $statusOwnerToken = $buttonMap($statusOwnerButtons)['پیگیری شارژ (بات)'] ?? '';
        checkRoute(is_string($statusOwnerToken) && str_starts_with($statusOwnerToken, 'v3:'),
            'Owner menu missing fresh fund status token');
        $ownerStatus = $botReply('ownerBot/fundStatus', 420001, $statusOwnerToken, $updateId);
        $ownerPartialLine = '';
        foreach (explode("\n", (string) ($ownerStatus['text'] ?? '')) as $line) {
            if (str_contains($line, substr($ownerPartialId, -8))) $ownerPartialLine = $line;
        }
        checkRoute(str_contains($ownerPartialLine, 'دریافت جزئی')
            && str_contains($ownerPartialLine, '۱۰٬۰۰۰')
            && str_contains($ownerPartialLine, '۴۰٬۰۰۰')
            && !str_contains($ownerPartialLine, 'وصول کامل'),
            'OwnerBot fund status did not separate partial receipt and remaining amount');
        // A customer cannot use an owner token or forge a token.
        [$freshOwnerText, $freshOwnerButtons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel,
            'فروشگاه آزمایشی', 'https://store-fixture.invalid/app/seller.php?channel=seller', 420001, 'menu');
        $freshOwner = $buttonMap($freshOwnerButtons);
        $ownerToken = $freshOwner['شارژ حساب نمایندگی (بات)'] ?? '';
        file_put_contents($telegramLog, '');
        $sendBotCallback(420002, $ownerToken, ++$updateId);
        $denied = $botCalls()[0] ?? [];
        checkRoute(!str_contains($denied['text'] ?? '', NativeWorkspace::definition('ownerBot/agencyFund')['title'])
            && str_contains($denied['text'] ?? '', 'معتبر یا مجاز نیست'),
            'Customer bot callback reached owner destination');
        file_put_contents($telegramLog, '');
        $sendBotCallback(420001, 'v3:' . str_repeat('a', 32), ++$updateId);
        $forged = $botCalls()[0] ?? [];
        checkRoute(str_contains($forged['text'] ?? '', 'معتبر یا مجاز نیست'), 'Forged bot callback token was accepted');
        // Tenant mismatch is refused even with a real menu token.
        [$freshCustomerText, $freshCustomerButtons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel,
            'فروشگاه آزمایشی', 'https://store-fixture.invalid/app/seller.php?channel=seller', 420002, 'menu');
        $tenantToken = $buttonMap($freshCustomerButtons)['خانهٔ فروشگاه'] ?? '';
        $db->prepare('UPDATE workspace_callback_token SET tenant_id=99 WHERE token_hash=UNHEX(?)')
            ->execute([hash('sha256', substr($tenantToken, 3))]);
        file_put_contents($telegramLog, '');
        $sendBotCallback(420002, $tenantToken, ++$updateId);
        $mismatch = $botCalls()[0] ?? [];
        checkRoute(!str_contains($mismatch['text'] ?? '', 'خوش آمدید')
            && str_contains($mismatch['text'] ?? '', 'معتبر یا مجاز نیست'),
            'Callback token with mismatched tenant was accepted');
        // A blocked customer gets a neutral reply even with a valid v3 token.
        $db->prepare("INSERT INTO checkout_customer_control (tenant_id,customer_id,blocked,reason,revision,actor,request_id,updated_at)
            VALUES (22,'420002',1,'آزمون مسدودی',1,'420001',UNHEX(?),?)")
            ->execute([str_repeat('9', 32), time()]);
        [$blockedText, $blockedButtons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel,
            'فروشگاه آزمایشی', 'https://store-fixture.invalid/app/seller.php?channel=seller', 420002, 'menu');
        $blockedToken = $buttonMap($blockedButtons)['خانهٔ فروشگاه'] ?? '';
        file_put_contents($telegramLog, '');
        $sendBotCallback(420002, $blockedToken, ++$updateId);
        $blocked = $botCalls()[0] ?? [];
        checkRoute(!str_contains($blocked['text'] ?? '', 'خوش آمدید')
            && !isset($blocked['reply_markup']['inline_keyboard'])
            && str_contains($blocked['text'] ?? '', 'در دسترس نیست'),
            'Blocked customer received data or menu from a valid v3 token');
        $stored = $db->query('SELECT COUNT(*) FROM workspace_callback_token')->fetchColumn();
        checkRoute((int) $stored >= count($botPages), 'Workspace callback tokens were not stored server-side');
    } finally {
        proc_terminate($botServer); proc_close($botServer);
        proc_terminate($legacyServer); proc_close($legacyServer);
        proc_terminate($telegramServer); proc_close($telegramServer);
        if (isset($legacyApp)) removeTree($legacyApp);
        putenv('FAOXIMA_SELLER_BOT_RELAY_ALIAS' . ($relayAlias === false ? '' : '=' . $relayAlias));
        putenv('NO_PROXY' . ($proxy[0] === false ? '' : '=' . $proxy[0]));
        putenv('no_proxy' . ($proxy[1] === false ? '' : '=' . $proxy[1]));
        @unlink($telegramLog);
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}

echo "Owner credit routes passed: five management tabs, ownerView, owner orders, central charge and shared ledger, fund status, web/agencyFund aliases, eight bot destinations, customer 403 and wholesale-rate isolation.\n";
