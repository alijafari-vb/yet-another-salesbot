<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\OwnerReportWorkspace;
use Faoxima\Api\Runtime\SellerCreditWorkspace;
use Faoxima\Api\Runtime\SellerManagementWorkspace;
use Faoxima\Api\Runtime\SellerPlanWorkspace;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use Faoxima\Orders\Checkout\OwnerCustomers;
use Faoxima\Orders\Checkout\OwnerReport;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerPlans;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Orders\Checkout\TransferDestination;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Telegram\Runtime\SellerChatMenu;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
foreach (['http_proxy','https_proxy','HTTP_PROXY','HTTPS_PROXY','ALL_PROXY','all_proxy'] as $proxyVar) putenv($proxyVar);
putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');

function miniCheck(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function miniServe(string $router, string $logName): array
{
    $log = sys_get_temp_dir() . '/' . $logName;
    for ($attempt = 0; $attempt < 25; $attempt++) {
        $port = random_int(20000, 45000);
        $process = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2));
        if (!is_resource($process)) continue;
        for ($i = 0; $i < 40; $i++) {
            $open = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($open) { fclose($open); usleep(80000); return [$process, $port]; }
            if (!proc_get_status($process)['running']) break;
            usleep(80000);
        }
        proc_terminate($process);
        proc_close($process);
    }
    throw new RuntimeException('Cannot start test server');
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
miniCheck($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty agent Mini App database');
$sqlMode = (string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$modes = array_filter(explode(',', $sqlMode), static fn (string $mode): bool => $mode !== '');
if (!in_array('ONLY_FULL_GROUP_BY', $modes, true)) $modes[] = 'ONLY_FULL_GROUP_BY';
$sqlMode = implode(',', $modes);
$db->prepare('SET SESSION sql_mode = ?')->execute([$sqlMode]);
putenv('FAOXIMA_TEST_SQL_MODE=' . $sqlMode);
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
putenv('FAOXIMA_STAGING_TELEGRAM_TESTERS=');
putenv('YASB_DOMAIN_REGISTRY');

foreach ([CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), ...OwnerCustomers::schema(), SellerBot::schema(),
    SellerBotRegistry::schema(), SellerBotRegistry::credentialSchema(), NativeWorkspaceCallbacks::schema(),
    AgentShop::schema(), AgentShop::supportSchema(), SellerPlans::schema(), ...SellerCredit::schema(),
    ...TransferDestination::schema(), CheckoutSubscriptions::schema(), ...OwnerReport::schema(),
    ...\Faoxima\Orders\Checkout\SellerLocalPolicy::schema()] as $sql) {
    $db->exec($sql);
}
$db->exec('CREATE TABLE user (id BIGINT PRIMARY KEY, agent VARCHAR(10), expire BIGINT, User_Status VARCHAR(32)) ENGINE=InnoDB');
$db->exec("INSERT INTO user VALUES (420001,'n',NULL,'active'),(420002,'f',NULL,'active')");
$db->exec('CREATE TABLE admin (id_admin VARCHAR(500) PRIMARY KEY) ENGINE=InnoDB');
$db->exec("INSERT INTO admin VALUES ('9100')");
$db->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value VARCHAR(20)) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_application (id BINARY(16) PRIMARY KEY, account_id BINARY(16) NOT NULL, source_id BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB');
$db->exec('CREATE TABLE seller_draft_member (application_id BINARY(16) NOT NULL, account_id BINARY(16) NOT NULL, revoked_at BIGINT UNSIGNED NULL) ENGINE=InnoDB');

$token = '124:' . bin2hex(random_bytes(24));
$secret = bin2hex(random_bytes(32));
$emptyToken = '125:' . bin2hex(random_bytes(24));
$emptySecret = bin2hex(random_bytes(32));
$primaryToken = '123:' . bin2hex(random_bytes(24));
$config = json_encode([
    'primary' => ['sellerId' => 21, 'botToken' => $primaryToken,
        'webhookSecret' => hash('sha256', $primaryToken . '_hook'),
        'paymentSigningKey' => str_repeat('a', 64),
        'offers' => ['standard' => ['target' => 'primary-standard', 'finalPrice' => 89000]]],
    'seller' => ['sellerId' => 22, 'botToken' => $token, 'webhookSecret' => $secret, 'agentSetup' => true,
        'registrationOwner' => 420001, 'identityApp' => 'FixtureShopBot', 'manualCardOnly' => true,
        'brand' => ['name' => 'فروشگاه آزمایشی', 'mark' => 'آ', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'label' => 'پلن پایه', 'finalPrice' => 89000,
            'wholesalePrice' => 60000, 'renewalPrice' => 75000, 'renewalWholesalePrice' => 50000]]],
    'empty' => ['sellerId' => 23, 'botToken' => $emptyToken, 'webhookSecret' => $emptySecret, 'agentSetup' => true,
        'registrationOwner' => 420001, 'identityApp' => 'EmptyShopBot', 'manualCardOnly' => true,
        'brand' => ['name' => 'فروشگاه بدون اعتبار', 'mark' => 'ب', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 89000, 'wholesalePrice' => 60000]]],
], JSON_THROW_ON_ERROR);
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . $config);
$channels = CheckoutChannels::parse($config);
foreach (['seller' => 124, 'empty' => 125] as $name => $botId) {
    $command = SellerBotRegistry::issue($db, $name, $channels[$name], 'fixture');
    miniCheck(SellerBotRegistry::confirm($db, $name, $channels[$name], 420001, substr($command, -32)), 'Bot confirm');
}
$routes = [
    22 => ['standard' => ['driver' => 'rebecca', 'panelCode' => 'mini-seller', 'rebeccaAdminId' => 61,
        'serviceId' => 81, 'dataLimitBytes' => 10 * 1073741824, 'durationDays' => 30]],
    21 => ['primary-standard' => ['driver' => 'rebecca', 'panelCode' => 'mini-primary', 'rebeccaAdminId' => 60,
        'serviceId' => 80, 'dataLimitBytes' => 10 * 1073741824, 'durationDays' => 30]],
];
putenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES=' . json_encode($routes, JSON_THROW_ON_ERROR));
putenv('FAOXIMA_BANK_FUNDING=' . json_encode(['channel' => 'primary', 'destinationId' => 'centre-mini',
    'card' => '4111111111111111', 'holder' => 'مرکز آزمایشی', 'maxToman' => 900000000,
    'paymentLink' => 'https://pay.centre-test.invalid/charge/agency'], JSON_THROW_ON_ERROR));
SellerTransfer::register($db, 22, '420001', '4111111111111111', 'نام آزمایشی');
SellerCredit::configure($db, 22, 5000000, false);

// 1) Credit hub works without a configured credit account and details the missing setup.
$emptyCredit = SellerCreditWorkspace::read($db, 'empty', $channels, null, 420001);
miniCheck(is_array($emptyCredit) && $emptyCredit['route'] === 'owner/creditHub'
    && $emptyCredit['values']['t2'] === '۰'
    && str_contains($emptyCredit['message'], 'تنظیم نشده'), 'Credit hub still fails without a credit row');

// 2) Seller bot customer menu and combined owner menu.
$customer = SellerChatMenu::render($db, $channels, 'seller', $channels['seller'], 'فروشگاه آزمایشی',
    'https://store.example.test/app/seller.php?channel=seller', 420002, 'start');
$customerJson = json_encode($customer[1], JSON_UNESCAPED_UNICODE);
miniCheck(str_contains($customerJson, 'خرید اشتراک') && str_contains($customerJson, 'اشتراک‌ها')
    && !str_contains($customerJson, 'ورود به مدیریت') && !str_contains($customerJson, 'owner/agencyFund'),
    'Customer /start menu is missing purchase actions or leaked owner controls');
$owner = SellerChatMenu::render($db, $channels, 'seller', $channels['seller'], 'فروشگاه آزمایشی',
    'https://store.example.test/app/seller.php?channel=seller', 420001, 'start');
$ownerJson = json_encode($owner[1], JSON_UNESCAPED_UNICODE);
miniCheck(str_contains($ownerJson, 'ورود به مدیریت') && str_contains($ownerJson, 'خرید اشتراک')
    && str_contains($ownerJson, 'بازگشت به مدیریت') && !str_contains($ownerJson, 'owner/agencyFund'),
    'Owner /start menu lost either management or customer actions');

// 3) Empty plan catalog explains the exact cause and disables creation visibly.
$originalAgent = (string) $db->query('SELECT agent FROM user WHERE id=420001')->fetchColumn();
$db->exec("UPDATE user SET agent='f' WHERE id=420001");
$emptyPlans = SellerPlanWorkspace::handle($db, 'empty', $channels['empty'], '420001',
    ['route' => 'owner/products', 'phase' => 'read', 'context' => []]);
miniCheck(($emptyPlans['actions']['n5']['kind'] ?? null) === 'disabled'
    && str_contains($emptyPlans['message'], 'agent')
    && str_contains($emptyPlans['message'], 'راه‌حل')
    && str_contains($emptyPlans['message'], 'مسیر تحویل'), 'Empty plan screen did not explain missing agent/route');
$db->prepare('UPDATE user SET agent=? WHERE id=420001')->execute([$originalAgent]);
$realPlans = SellerPlanWorkspace::handle($db, 'seller', $channels['seller'], '420001',
    ['route' => 'owner/products', 'phase' => 'read', 'context' => []]);
miniCheck(($realPlans['actions']['n5']['kind'] ?? null) === 'open' && count($realPlans['repeat']['n9']) === 1,
    'Active offered rate did not allow creating/managing plans');

// 4) Owner views, orders layout and report defaults.
$manage = SellerManagementWorkspace::read($db, 'seller', $channels['seller'], 420001, time(),
    SellerManagementWorkspace::ROUTE, true, true);
miniCheck(($manage['actions']['n8']['route'] ?? null) === 'owner/ownerView'
    && ($manage['actions']['n15']['route'] ?? null) === 'owner/creditHub'
    && ($manage['actions']['n22']['route'] ?? null) === 'owner/agencyFund'
    && !str_contains(json_encode($manage['values'], JSON_UNESCAPED_UNICODE), '—'),
    'Owner manage screen kept the fake preview or dashes');
$settings = SellerManagementWorkspace::read($db, 'seller', $channels['seller'], 420001, time(),
    SellerManagementWorkspace::SETTINGS, true, true);
miniCheck(($settings['actions']['n52']['route'] ?? null) === 'owner/ownerView'
    && str_contains($settings['values']['t10'], '4111111111111111')
    && str_contains($settings['values']['t10'], 'نام آزمایشی'), 'Settings did not show card and holder');
$ownerView = SellerManagementWorkspace::read($db, 'seller', $channels['seller'], 420001, time(),
    SellerManagementWorkspace::OWNER_VIEW, true, true);
miniCheck(($ownerView['actions']['n15']['route'] ?? null) === 'owner/products'
    && count($ownerView['ownerView']['catalog']) === 1, 'Owner customer view is not real');
$report = OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/report', 'phase' => 'read', 'context' => ['days' => 7]], time());
miniCheck(str_contains($report['values']['t1'], ' تا ') && !str_contains($report['values']['t8'], '—')
    && $report['values']['t20'] !== '—' && $report['actions']['n12']['selected'] === true,
    'Report kept zero-width/default dash values');

// 5) Bank card review: only identical card+holder gives the "unchanged" message.
$bankRead = ['route' => 'owner/bank', 'phase' => 'read', 'context' => []];
ob_start();
$bankModel = \Faoxima\Orders\Checkout\TransferDestination::bank($db, 'seller', $channels['seller'], 420001, $bankRead);
$bankOutput = ob_get_clean();
$reason = static function (array $values) use ($db, $channels): string {
    try {
        TransferDestination::bank($db, 'seller', $channels['seller'], 420001,
            ['route' => 'owner/bank', 'phase' => 'review', 'context' => [],
                'reference' => '00112233-4455-4677-8899-aabbccddeeff', 'intent' => 'verify', 'slot' => 'n16',
                'values' => $values]);
        return 'ok';
    } catch (DomainException $error) {
        return $error->getMessage();
    }
};
miniCheck($reason(['cardNo' => '4111111111111112', 'holder' => 'نام آزمایشی']) === 'invalid_card', 'Invalid card reason');
miniCheck($reason(['cardNo' => '5555555555554444', 'holder' => 'نام 123']) === 'invalid_holder', 'Invalid holder reason');
miniCheck($reason(['cardNo' => '4111111111111111', 'holder' => 'نام آزمایشی']) === 'unchanged', 'Unchanged reason');
miniCheck($reason(['cardNo' => '5555555555554444', 'holder' => 'نام آزمایشی']) === 'ok', 'New card was rejected');

// 6) Linked web account receives owner workspace, credit hub and funding route.
$webCustomer = 'web:' . hash('sha256', 'mini-owner-account');
$db->prepare('INSERT INTO checkout_identity_link (tenant_id,channel,bot_id,web_customer,telegram_customer,linked_at)
    VALUES (22,?,?,?,?,?)')->execute(['seller', '124', $webCustomer, '420001', time()]);
[$server, $port] = miniServe(__DIR__ . '/fixtures/agent-miniapp-router.php', 'yasb-agent-miniapp-router.log');
$base = 'http://127.0.0.1:' . $port;
$http = static function (array $headers, string $path, ?array $body = null) use ($base): array {
    $headerLines = ['Content-Type: application/json'];
    foreach ($headers as $key => $value) $headerLines[] = $key . ': ' . $value;
    $context = stream_context_create(['http' => ['method' => $body === null ? 'GET' : 'POST',
        'header' => implode("\r\n", $headerLines), 'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
        'ignore_errors' => true, 'timeout' => 10]]);
    $raw = file_get_contents($base . $path, false, $context);
    $status = isset($http_response_header[0]) ? (int) explode(' ', $http_response_header[0])[1] : 0;
    return [$status, json_decode((string) $raw, true), (string) $raw];
};
$ownerHeaders = ['X-Test-Web-Customer' => $webCustomer, 'X-Store-View' => 'view-1'];
[$status, $brand, $brandRaw] = $http($ownerHeaders, '/api/checkout-draft.php?channel=seller&view=brand');
$workspace = $brand['obj']['workspace'] ?? [];
miniCheck($status === 200 && in_array('owner/manage', $workspace, true)
    && in_array('owner/settings', $workspace, true) && in_array('owner/creditHub', $workspace, true)
    && in_array('owner/products', $workspace, true) && in_array('owner/agencyFund', $workspace, true)
    && !str_contains($brandRaw, 'wholesalePrice'), 'Linked web owner did not receive owner workspace');
[$status, $nonOwner] = $http(['X-Test-Web-Customer' => 'web:' . hash('sha256', 'other-web'), 'X-Store-View' => 'view-2'],
    '/api/checkout-draft.php?channel=seller&view=brand');
miniCheck($status === 200 && !isset($nonOwner['obj']['workspace']), 'Unlinked web customer saw owner workspace');
[$status] = $http(['X-Test-Web-Customer' => 'web:' . hash('sha256', 'other-web'), 'X-Store-View' => 'view-2'],
    '/api/checkout-draft.php?channel=seller&workspace=1',
    ['route' => 'owner/manage', 'phase' => 'read', 'context' => []]);
miniCheck($status === 403, 'Unlinked web customer reached owner workspace');
[$status, $webCredit] = $http($ownerHeaders, '/api/checkout-draft.php?channel=seller&workspace=1',
    ['route' => 'owner/creditHub', 'phase' => 'read', 'context' => []]);
miniCheck($status === 200 && $webCredit['obj']['route'] === 'owner/creditHub'
    && ($webCredit['obj']['actions']['n19']['route'] ?? '') === 'owner/agencyFund'
    && ($webCredit['obj']['actions']['n20']['route'] ?? '') === 'owner/fundStatus',
    'Web owner credit hub or increase-credit path is not bound');
[$status, $fund] = $http($ownerHeaders, '/api/checkout-draft.php?channel=seller',
    ['route' => 'owner/agencyFund', 'funding' => true, 'phase' => 'read', 'context' => []]);
miniCheck($status === 200 && ($fund['obj']['route'] ?? null) === 'owner/agencyFund',
    'Web owner increase-credit screen failed');
[$status, $webReport] = $http($ownerHeaders, '/api/checkout-draft.php?channel=seller&workspace=1',
    ['route' => 'owner/report', 'phase' => 'read', 'context' => []]);
miniCheck($status === 200 && str_contains($webReport['obj']['values']['t1'], ' تا ')
    && ($webReport['obj']['report']['until'] - $webReport['obj']['report']['from']) >= 6 * 86400,
    'Report default range is still zero-width');
[$status, $bankBad] = $http($ownerHeaders, '/api/checkout-draft.php?channel=seller&workspace=1',
    ['route' => 'owner/bank', 'phase' => 'review', 'context' => [],
        'reference' => '00112233-4455-4677-8899-aabbccddeeff', 'intent' => 'verify', 'slot' => 'n16',
        'values' => ['cardNo' => '4111111111111112', 'holder' => 'نام آزمایشی']]);
$bankBody = $bankBad;
miniCheck($status === 409 && ($bankBody['obj']['reason'] ?? '') === 'invalid_card'
    && str_contains($bankBody['msg'] ?? '', '۱۶'), 'Bank 409 did not explain invalid card');
foreach (['owner/crm', 'owner/analytics', 'owner/payg'] as $route) {
    [$status] = $http($ownerHeaders, '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => $route, 'phase' => 'read', 'context' => []]);
    miniCheck($status === 200, 'Owner route is still a dead end: ' . $route);
}
[$status] = $http(['X-Test-Web-Customer' => $webCustomer, 'X-Store-View' => 'view-1'],
    '/api/checkout-draft.php?channel=seller&workspace=1',
    ['route' => 'owner/creditHub', 'phase' => 'read', 'context' => ['id' => 'x']]);
miniCheck($status === 400, 'Credit hub accepted an invalid context');

// 7) Bot webhook answers customers in active and inactive states.
$telegramLog = tempnam(sys_get_temp_dir(), 'yasb-mini-tg-');
putenv('NO_PROXY=127.0.0.1,localhost');
putenv('no_proxy=127.0.0.1,localhost');
putenv('OWNER_TEST_TG_LOG=' . $telegramLog);
[$tg, $tgPort] = miniServe(__DIR__ . '/fixtures/owner-customers-telegram.php', 'yasb-mini-tg.log');
putenv('OWNER_TEST_WEBHOOK_SECRET=' . $secret);
putenv('FAOXIMA_SELLER_BOT_FIXTURE_API=http://127.0.0.1:' . $tgPort);
putenv('FAOXIMA_SELLER_BOT_RELAY_ALIAS');
[$bot, $botPort] = miniServe(__DIR__ . '/fixtures/owner-customers-bot-router.php', 'yasb-mini-bot.log');
$updateId = 810000;
$send = static function (int $actor, string $text) use ($botPort, &$updateId): array {
    $update = ['update_id' => ++$updateId, 'message' => [
        'message_id' => $updateId, 'date' => time(), 'chat' => ['id' => $actor, 'type' => 'private'],
        'from' => ['id' => $actor, 'is_bot' => false, 'first_name' => 'Test'], 'text' => $text]];
    $context = stream_context_create(['http' => ['method' => 'POST',
        'header' => implode("\r\n", ['Content-Type: application/json',
            'X-Telegram-Bot-Api-Secret-Token: ' . $GLOBALS['secret']]),
        'content' => json_encode($update, JSON_THROW_ON_ERROR), 'ignore_errors' => true, 'timeout' => 10]]);
    $raw = file_get_contents('http://127.0.0.1:' . $botPort . '/api/seller-bot.php?channel=seller', false, $context);
    return $http_response_header ?? [];
};
$lastSend = static function () use ($telegramLog): array {
    $lines = is_file($telegramLog) ? file($telegramLog, FILE_IGNORE_NEW_LINES) : [];
    $payload = [];
    foreach (array_reverse($lines) as $line) {
        $raw = explode(' ', $line, 2)[1] ?? '{}';
        parse_str($raw, $data);
        if (isset($data['chat_id']) && isset($data['text'])) { $payload = $data; break; }
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['chat_id'], $decoded['text'])) { $payload = $decoded; break; }
    }
    return $payload;
};
$send(420002, '/start');
$activeReply = $lastSend();
$activeMarkup = $activeReply['reply_markup'] ?? '';
if (is_array($activeMarkup)) $activeMarkup = json_encode($activeMarkup, JSON_UNESCAPED_UNICODE);
miniCheck(str_contains((string) ($activeReply['text'] ?? ''), 'فروشگاه آزمایشی')
    && str_contains((string) $activeMarkup, 'خرید اشتراک'),
    'Active seller bot did not answer customer /start');
miniCheck(SellerBotRegistry::revoke($db, 'seller', $channels['seller'], 'fixture'), 'Revoke fixture');
file_put_contents($telegramLog, '');
$send(420002, '/start');
$inactiveReply = $lastSend();
miniCheck(str_contains((string) ($inactiveReply['text'] ?? ''), 'در حال آماده‌سازی'),
    'Inactive seller bot silently dropped customer /start');
proc_terminate($bot);
proc_close($bot);
proc_terminate($tg);
proc_close($tg);
proc_terminate($server);
proc_close($server);

echo "Agent Mini App passed: credit hub, bot menus and inactive reply, plan diagnostics, orders/report, ownerView, linked web owner, funding, bank reasons, dead routes and defaults.
";
