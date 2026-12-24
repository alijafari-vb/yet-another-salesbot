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

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
checkRoute($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty owner route database');
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
$destination = ['channel'=>'primary','destinationId'=>'centre-test','card'=>'4111111111111111',
    'holder'=>'مرکز آزمایشی','maxToman'=>1000000];
putenv('FAOXIMA_BANK_FUNDING=' . json_encode($destination, JSON_THROW_ON_ERROR));

foreach ([CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), SellerBot::schema(), SellerBotRegistry::schema(),
    SellerBotRegistry::credentialSchema(), \Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks::schema(),
    AgentShop::schema(), AgentShop::supportSchema(), \Faoxima\Orders\Checkout\SellerPlans::schema()] as $sql) {
    $db->exec($sql);
}
$db->exec('CREATE TABLE user (id BIGINT PRIMARY KEY, agent VARCHAR(10), expire BIGINT, User_Status VARCHAR(32)) ENGINE=InnoDB');
$db->exec("INSERT INTO user VALUES (420001,'n',NULL,'active'),(420002,'f',NULL,'active')");
$db->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value VARCHAR(20)) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_application (id BINARY(16) PRIMARY KEY, account_id BINARY(16) NOT NULL, source_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_shop_draft (application_id BINARY(16) PRIMARY KEY, brand TEXT NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_draft_member (application_id BINARY(16) NOT NULL, account_id BINARY(16) NOT NULL, revoked_at BIGINT UNSIGNED NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_publication (application_id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL, channel VARCHAR(64) NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE storefront_account (id BINARY(16) PRIMARY KEY, login_key VARBINARY(32) NOT NULL, password_hash VARCHAR(255) NOT NULL, revision BIGINT UNSIGNED NOT NULL DEFAULT 1) ENGINE=InnoDB');

$botTwo = '124:' . bin2hex(random_bytes(24));
$config = json_encode([
    'primary' => ['sellerId' => 21, 'botToken' => '123:' . bin2hex(random_bytes(24)),
        'webhookSecret' => hash('sha256', 'route-primary-hook'), 'paymentSigningKey' => str_repeat('a', 64),
        'offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 89000]]],
    'seller' => ['sellerId' => 22, 'botToken' => $botTwo,
        'webhookSecret' => hash('sha256', 'route-seller-hook'), 'agentSetup' => true,
        'registrationOwner' => 420001, 'identityApp' => 'FixtureShopBot', 'manualCardOnly' => true,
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

    // Eight bot destinations exist and owner chat exposes charge/status without exposing them to customers.
    $botPages = ['mainBot/agencyFund', 'mainBot/fundStatus', 'ownerBot/agencyFund', 'ownerBot/fundStatus',
        'ownerBot/creditHub', 'ownerBot/chat', 'ownerBot/payg', 'sellerBot/chat'];
    $ownerTokens = [];
    foreach ($botPages as $page) {
        checkRoute(in_array($page, NativeWorkspace::routes(), true), 'Missing bot destination ' . $page);
        $token = \Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks::issue($db, 'seller', $seller, 420001, $page);
        checkRoute(preg_match('/\Av3:[a-f0-9]{32}\z/', $token) === 1, 'Bot destination token format failed ' . $page);
        $ownerTokens[$page] = $token;
        if ($page !== 'sellerBot/chat') {
            try {
                \Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks::issue($db, 'seller', $seller, 420002, $page);
                throw new RuntimeException('Customer was issued owner token for ' . $page);
            } catch (DomainException) {
            }
        }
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
    [$customerText, $customerButtons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel, 'فروشگاه آزمایشی',
        'https://store-fixture.invalid/app/seller.php?channel=seller', 420002, 'menu');
    $customerJson = json_encode($customerButtons, JSON_UNESCAPED_UNICODE);
    checkRoute(!str_contains($customerJson, 'owner/agencyFund') && !str_contains($customerJson, 'owner/fundStatus')
        && !str_contains($customerJson, 'owner/creditHub'), 'Customer chat exposed owner destinations');

    // Real bot webhook callbacks: each rendered v3 token is consumed by the seller bot HTTP route.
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
    $botCalls = static function () use ($telegramLog): array {
        $lines = is_file($telegramLog) ? file($telegramLog, FILE_IGNORE_NEW_LINES) : [];
        return array_map(static fn (string $line): array =>
            json_decode(explode(' ', $line, 2)[1] ?? '{}', true), $lines);
    };
    try {
        $updateId = 7100;
        foreach ($botPages as $page) {
            file_put_contents($telegramLog, '');
            $sendBotCallback(420001, $ownerTokens[$page], ++$updateId);
            $call = $botCalls()[0] ?? [];
            $title = NativeWorkspace::definition($page)['title'];
            checkRoute(str_contains($call['text'] ?? '', $title), 'Bot callback opened wrong destination ' . $page);
            // Replaying the same consumed token is refused without route data.
            file_put_contents($telegramLog, '');
            $sendBotCallback(420001, $ownerTokens[$page], ++$updateId);
            $replay = $botCalls()[0] ?? [];
            checkRoute(!str_contains($replay['text'] ?? '', $title)
                && str_contains($replay['text'] ?? '', 'معتبر یا مجاز نیست'),
                'Bot callback allowed token replay for ' . $page);
        }
        // A customer cannot use an owner token or forge a token.
        foreach (['ownerBot/creditHub', 'ownerBot/agencyFund', 'mainBot/agencyFund'] as $page) {
            $token = \Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks::issue($db, 'seller', $seller, 420001, $page);
            file_put_contents($telegramLog, '');
            $sendBotCallback(420002, $token, ++$updateId);
            $denied = $botCalls()[0] ?? [];
            $title = NativeWorkspace::definition($page)['title'];
            checkRoute(!str_contains($denied['text'] ?? '', $title)
                && str_contains($denied['text'] ?? '', 'معتبر یا مجاز نیست'),
                'Customer bot callback reached owner destination ' . $page);
        }
        file_put_contents($telegramLog, '');
        $sendBotCallback(420001, 'v3:' . str_repeat('a', 32), ++$updateId);
        $forged = $botCalls()[0] ?? [];
        checkRoute(str_contains($forged['text'] ?? '', 'معتبر یا مجاز نیست'), 'Forged bot callback token was accepted');
        // sellerBot/chat is allowed to a customer of the same shop.
        $customerChat = \Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks::issue($db, 'seller', $seller, 420002, 'sellerBot/chat');
        file_put_contents($telegramLog, '');
        $sendBotCallback(420002, $customerChat, ++$updateId);
        $allowedChat = $botCalls()[0] ?? [];
        checkRoute(str_contains($allowedChat['text'] ?? '', NativeWorkspace::definition('sellerBot/chat')['title']),
            'Customer could not open sellerBot/chat with a valid token');
        $stored = $db->query('SELECT COUNT(*) FROM workspace_callback_token')->fetchColumn();
        checkRoute((int) $stored >= count($botPages), 'Workspace callback tokens were not stored server-side');
    } finally {
        proc_terminate($botServer); proc_close($botServer);
        proc_terminate($telegramServer); proc_close($telegramServer);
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
