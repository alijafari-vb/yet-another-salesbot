<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\OwnerCustomerWorkspace;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use Faoxima\Orders\Checkout\CustomerWallet;
use Faoxima\Orders\Checkout\OwnerCustomers;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\ChatReceipt;
use Faoxima\Telegram\Runtime\CheckoutConversation;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkCustomers(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function refuseCustomers(callable $attempt): DomainException|InvalidArgumentException
{
    try {
        $attempt();
    } catch (DomainException | InvalidArgumentException $error) {
        return $error;
    }
    throw new RuntimeException('Unexpected acceptance of an invalid customer action');
}

/** Start a PHP built-in router on a free localhost port, retrying ports the OS refuses to bind. */
function serveCustomers(string $router, string $logName, array $env = []): array
{
    $log = sys_get_temp_dir() . '/' . $logName;
    $previous = [];
    foreach ($env as $key => $value) {
        $previous[$key] = getenv($key);
        putenv($key . '=' . $value);
    }
    for ($attempt = 0; $attempt < 25; $attempt++) {
        $port = random_int(20000, 45000);
        // Pass the environment through the inherited process block: an explicit env array can
        // break Winsock binding in the PHP built-in server on Windows.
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
    foreach ($previous as $key => $value) {
        putenv($value === false ? $key : $key . '=' . $value);
    }
    throw new RuntimeException('Cannot start customer test server ' . $logName);
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
checkCustomers($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty customer test database');
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');

foreach ([CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), SellerBot::schema(), SellerBotRegistry::schema(),
    SellerBotRegistry::credentialSchema(), AgentShop::schema(), AgentShop::supportSchema(),
    \Faoxima\Orders\Checkout\SellerPlans::schema()] as $sql) {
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
$primaryHook = hash('sha256', 'primary-hook-fixture');
$sellerHook = hash('sha256', 'seller-hook-fixture');
$config = json_encode([
    'primary' => ['sellerId' => 21, 'botToken' => '123:' . bin2hex(random_bytes(24)), 'webhookSecret' => $primaryHook,
        'offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 89000]]],
    'seller' => ['sellerId' => 22, 'botToken' => $botTwo, 'webhookSecret' => $sellerHook, 'agentSetup' => true,
        'registrationOwner' => 420001, 'identityApp' => 'FixtureShopBot', 'manualCardOnly' => true,
        'brand' => ['name' => 'فروشگاه آزمایشی', 'mark' => 'آ', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 89000, 'wholesalePrice' => 60000]]],
], JSON_THROW_ON_ERROR);
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . $config);
$channels = CheckoutChannels::parse($config);
$seller = $channels['seller'];
$command = SellerBotRegistry::issue($db, 'seller', $seller, 'fixture');
checkCustomers(SellerBotRegistry::confirm($db, 'seller', $seller, 420001, substr($command, -32)), 'Shop bot confirm');
SellerTransfer::register($db, 22, '420001', '4111111111111111', 'نام آزمایشی');
SellerCredit::configure($db, 22, 500000, false);
checkCustomers(OwnerCustomerWorkspace::available($db, 22) === false, 'Empty directory should not expose the workspace yet');

// Seed two customers of this storefront and a foreign one in another tenant.
$db->exec("INSERT INTO checkout_customer_wallet (tenant_id,customer_id,balance_toman) VALUES (22,'420002',140000),(23,'420009',999999)");
$db->exec("INSERT INTO checkout_customer_wallet_entry (tenant_id,customer_id,kind,reference_id,delta_toman,posted_at)
    VALUES (22,'420002','topup','bank:one',200000,UNIX_TIMESTAMP()-3600),(22,'420002','purchase','wallet/abc',-60000,UNIX_TIMESTAMP()-1800)");
$now = time();
$invoice = str_repeat('1', 32);
CheckoutSubscriptions::import($db, 22, '420002', $invoice,
    ['status' => 'active', 'used_traffic' => 3221225472, 'data_limit' => 10737418240, 'expire' => $now + 86400], $now);
CheckoutSubscriptions::import($db, 22, '420002', str_repeat('b', 32), ['status' => 'expired'], $now - 60);
CheckoutSubscriptions::import($db, 22, '420002', str_repeat('c', 32), [], null);
CheckoutSubscriptions::import($db, 23, '420009', str_repeat('d', 32), ['status' => 'active'], $now);
$draftId = 0;
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?)')->execute(['420002', 'req-1', 'getconfigafterpay|standard', 89000, $now, $now + 900]);
$draftId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)")
    ->execute([$invoice, $draftId, $now]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)")
    ->execute([$invoice, $now]);
$db->prepare("INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at) VALUES (22,?,UNHEX(?),?,?)")
    ->execute(['wallet/' . $invoice, $invoice, 89000, $now]);
checkCustomers(OwnerCustomers::resendLink($db, 22, '420002', $invoice) === null,
    'Delivered subscription without a recorded link must not invent a link');

$read = static fn (string $route, array $context = []) => OwnerCustomerWorkspace::handle(
    $db, 'seller', $channels['seller'], 420001, ['route' => $route, 'phase' => 'read', 'context' => $context]);

// Directory: search, filters and tenant scope.
$model = $read('owner/people');
checkCustomers($model['layout'] === 'v32' && $model['values']['t1'] === 'مشتری ۰۰۰۲'
    && $model['values']['t2'] === '420002' && $model['values']['t4'] === '۱۴۰٬۰۰۰', 'Directory did not show the real customer');
checkCustomers(str_contains($model['values']['t3'], '۳ اشتراک') && $model['actions']['n14']['id'] === '420002'
    && $model['inputs']['gfinder']['value'] === '', 'Directory subscription count or row action mismatch');
checkCustomers(($model['states']['n21']['hidden'] ?? false) === true, 'Unused directory rows must stay hidden');
checkCustomers(str_contains(json_encode($model), '420009') === false, 'Directory leaked another shop customer');
$active = $read('owner/people', ['filter' => 'active']);
$blocked = $read('owner/people', ['filter' => 'blocked']);
checkCustomers($active['actions']['n10']['selected'] === true && $blocked['values'] === []
    && str_contains($blocked['message'], 'پیدا نشد'), 'Directory filters did not split active and blocked customers');
$searched = $read('owner/people', ['q' => '0002']);
$missing = $read('owner/people', ['q' => '9999']);
checkCustomers($searched['inputs']['gfinder']['value'] === '0002' && $searched['values']['t2'] === '420002'
    && $missing['values'] === [], 'Directory search did not match the real ID only');
$filtered = $read('owner/people', ['q' => '0009']);
checkCustomers($filtered['values'] === [], 'Directory search crossed the tenant');
$request = ['route' => 'owner/people', 'phase' => 'read', 'context' => [], 'intent' => 'peopleFilter', 'slot' => 'n11',
    'id' => 'blocked', 'values' => ['gfinder' => '0002']];
$viaFilter = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, $request);
checkCustomers($viaFilter['actions']['n11']['selected'] === true && $viaFilter['values'] === [], 'Blocked tab query failed');

// Customer file: usage, private note, ledger and scoping.
$file = $read('owner/customer', ['id' => '420002']);
checkCustomers($file['values']['t1'] === 'مشتری ۰۰۰۲' && $file['values']['t2'] === 'فعال'
    && $file['values']['t5'] === '۱۴۰٬۰۰۰ تومان' && $file['values']['t6'] === '۳ اشتراک'
    && str_contains($file['values']['t8'], '۳ گیگابایت') && str_contains($file['values']['t8'], '۱۰ گیگابایت')
    && str_contains($file['values']['t10'], '۲ ردیف اخیر') && str_contains($file['values']['t11'], '۱'),
    'Customer file usage, balance or counts mismatch');
checkCustomers($file['values']['t13'] === 'مسدود کردن' && $file['inputs']['memo3']['value'] === ''
    && $file['actions']['n43']['dialog'] === 'owner/clientOrders3' && $file['actions']['n47']['dialog'] === 'owner/direct3'
    && $file['actions']['n51']['dialog'] === 'owner/block3', 'Customer file actions mismatch');
refuseCustomers(fn () => $read('owner/customer', ['id' => '420009']));
refuseCustomers(fn () => $read('owner/customer', ['id' => '999999']));
refuseCustomers(fn () => $read('owner/customer', []));

// Private note: review, commit, replay and isolation.
$privateBody = 'یادداشت خصوصی آزمایشی: پیگیری تمدید';
$reference = sprintf('%08x-%04x-%04x-%04x-%012x', random_int(1, 0xffffffff), random_int(1, 0xffff), random_int(1, 0xffff), random_int(1, 0xffff), random_int(1, 0xffffffffffff));
$noteReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'memoSave3', 'slot' => 'n30', 'id' => 0, 'reference' => $reference, 'values' => ['memo3' => $privateBody],
]);
checkCustomers(strlen($noteReview['token']) === 48 && $noteReview['summary'][0]['value'] === 'مشتری ۰۰۰۲'
    && $noteReview['summary'][1]['value'] === 'ذخیرهٔ یادداشت خصوصی', 'Note review mismatch');
checkCustomers($read('owner/customer', ['id' => '420002'])['inputs']['memo3']['value'] === '', 'Review stored the note early');
$noteCommit = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => $reference, 'token' => $noteReview['token'],
]);
checkCustomers($noteCommit['message'] === 'یادداشت خصوصی ذخیره شد.'
    && $read('owner/customer', ['id' => '420002'])['inputs']['memo3']['value'] === $privateBody, 'Private note not saved');
$noteReplay = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => $reference, 'token' => $noteReview['token'],
]);
checkCustomers($noteReplay['message'] === 'این درخواست قبلاً ثبت شده است.', 'Note replay was not idempotent');
checkCustomers((int) $db->query("SELECT COUNT(*) FROM checkout_customer_action WHERE kind='note'")->fetchColumn() === 1,
    'Note replay duplicated the audit entry');
$auditLine = OwnerCustomers::audit($db, 22, '420002')[0];
checkCustomers($auditLine['kind'] === 'note' && $auditLine['state'] === 'done' && $auditLine['actor'] === 'tg/420001'
    && $auditLine['request'] === str_replace('-', '', $reference), 'Audit entry mismatch');
checkCustomers(OwnerCustomers::audit($db, 23, '420002') === [], 'Audit crossed the tenant');
$staleRef = '00000001-0002-0003-0004-000000000005';
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'memoSave3', 'slot' => 'n30', 'id' => 0, 'reference' => $staleRef, 'values' => ['memo3' => 'دیگر'],
]));
$fresh = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'memoSave3', 'slot' => 'n30', 'id' => 1, 'reference' => $staleRef, 'values' => ['memo3' => 'دیگر'],
]);
checkCustomers(isset($fresh['token']), 'Fresh note revision review failed');
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'], 'reference' => $staleRef,
    'token' => str_repeat('0', 48),
]));

// Messages: Telegram customer receives the exact text; a non-Telegram customer is skipped; failure is audited.
$sent = [];
$fake = static function (string $chat, string $text, string $kind) use (&$sent): array {
    $sent[] = [$chat, $text, $kind];
    return ['ok' => true];
};
$messageReference = '10000000-0000-4000-8000-000000000001';
$msgReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'dm3', 'slot' => 'n8', 'id' => '420002', 'reference' => $messageReference,
    'values' => ['msg3' => 'سلام از مدیریت فروشگاه'], 'dialog' => 'owner/direct3',
    'source' => ['intent' => 'direct3', 'slot' => 'n47'],
]);
checkCustomers($sent === [], 'Review sent the message early');
$msgCommit = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => $messageReference, 'token' => $msgReview['token'],
], $fake);
checkCustomers($msgCommit['message'] === 'پیام ارسال شد.' && $sent === [['420002', 'سلام از مدیریت فروشگاه', 'message']],
    'Owner message did not reach the customer bot chat');
$msgReplay = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => $messageReference, 'token' => $msgReview['token'],
], $fake);
checkCustomers($msgReplay['message'] === 'این درخواست قبلاً ثبت شده است.' && count($sent) === 1,
    'Message replay sent a second Telegram message');
$warningReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'dm3', 'slot' => 'n8', 'id' => '420002', 'reference' => '10000000-0000-4000-8000-000000000002',
    'values' => ['msg3' => 'پیام ناموفق'], 'dialog' => 'owner/direct3',
    'source' => ['intent' => 'direct3', 'slot' => 'n47'],
]);
$failing = static fn (string $chat, string $text, string $kind): array => ['ok' => false];
$msgFailed = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => '10000000-0000-4000-8000-000000000002', 'token' => $warningReview['token'],
], $failing);
checkCustomers($msgFailed['message'] === 'ارسال پیام ناموفق بود.', 'Failed message was reported as sent');
checkCustomers((int) $db->query("SELECT COUNT(*) FROM checkout_customer_action WHERE kind='message' AND state='done'")->fetchColumn() === 1
    && (int) $db->query("SELECT COUNT(*) FROM checkout_customer_action WHERE kind='message' AND state='failed'")->fetchColumn() === 1,
    'Message outcomes were not audited');

// Block, filter and unblock with audit and reason validation.
$blockReference = '20000000-0000-4000-8000-000000000001';
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'doBlock', 'slot' => 'n12', 'id' => 'block', 'reference' => $blockReference,
    'values' => ['blockWhy' => '   '], 'dialog' => 'owner/block3', 'source' => ['intent' => 'block3', 'slot' => 'n51'],
]));
$blockReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'doBlock', 'slot' => 'n12', 'id' => 'block', 'reference' => $blockReference,
    'values' => ['blockWhy' => 'سوءاستفاده آزمایشی'], 'dialog' => 'owner/block3',
    'source' => ['intent' => 'block3', 'slot' => 'n51'],
]);
checkCustomers($blockReview['summary'][2]['value'] === 'سوءاستفاده آزمایشی', 'Block review did not show the reason');
$blockCommit = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => $blockReference, 'token' => $blockReview['token'],
]);
checkCustomers($blockCommit['message'] === 'مشتری مسدود شد.' && OwnerCustomers::blocked($db, 22, '420002')
    && !OwnerCustomers::blocked($db, 23, '420002'), 'Customer block was not scoped to this shop');
checkCustomers($read('owner/people', ['filter' => 'active'])['values'] === []
    && $read('owner/people', ['filter' => 'blocked'])['values']['t2'] === '420002', 'Blocked filter mismatch');
checkCustomers($read('owner/customer', ['id' => '420002'])['values']['t2'] === 'مسدود'
    && $read('owner/customer', ['id' => '420002'])['values']['t13'] === 'رفع مسدودی', 'Blocked file mismatch');
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420002, [
    'route' => 'owner/customer', 'phase' => 'read', 'context' => ['id' => '420002'],
]));
$unblockReference = '20000000-0000-4000-8000-000000000002';
$unblockReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'doBlock', 'slot' => 'n12', 'id' => 'unblock', 'reference' => $unblockReference,
    'values' => ['blockWhy' => ''], 'dialog' => 'owner/block3', 'source' => ['intent' => 'block3', 'slot' => 'n51'],
]);
$unblockCommit = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => $unblockReference, 'token' => $unblockReview['token'],
]);
checkCustomers($unblockCommit['message'] === 'مسدودی مشتری برداشته شد.' && !OwnerCustomers::blocked($db, 22, '420002'),
    'Unblock did not restore the customer');

// Resend: refuses records without a recorded link, then resends a verified delivered subscription.
$subs = $read('owner/caseSubs', ['id' => '420002']);
checkCustomers(count($subs['repeat']['n14']) === 3 && str_contains($subs['repeat']['n14'][0]['values']['t5'], '۳ گیگابایت')
    && str_contains($subs['repeat']['n14'][0]['values']['t5'], '۱۰ گیگابایت'), 'Subscription usage rows mismatch');
checkCustomers($subs['repeat']['n14'][0]['values']['t6'] === 'فعال' && $subs['repeat']['n14'][1]['values']['t6'] === 'منقضی'
    && $subs['repeat']['n14'][2]['values']['t6'] === 'نامعلوم'
    && $subs['repeat']['n14'][2]['values']['t5'] === ' · مصرف نامعلوم', 'Unknown or expired usage was not labelled');
$money = $read('owner/caseMoney', ['id' => '420002']);
checkCustomers($money['values']['t2'] === '۱۴۰٬۰۰۰ تومان' && count($money['repeat']['n20']) === 2
    && $money['repeat']['n20'][0]['values']['t7'] === '−۶۰٬۰۰۰ تومان' || $money['repeat']['n20'][0]['values']['t7'] === '-۶۰٬۰۰۰ تومان',
    'Wallet ledger view mismatch');
$ledgerModel = $read('owner/caseMoney', ['id' => '420002'])['repeat']['n20'];
checkCustomers(array_column(array_column($ledgerModel, 'values'), 't4') === ['خرید از کیف پول', 'شارژ کیف پول'],
    'Ledger order or labels mismatch');
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/caseSubs', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'caseSelect', 'slot' => 'n14', 'id' => str_repeat('a', 32),
    'reference' => '30000000-0000-4000-8000-000000000001', 'values' => [],
]));
$db->exec("CREATE TABLE IF NOT EXISTS checkout_seller_delivery_result (
    invoice_id BINARY(16) PRIMARY KEY,
    subscription_url TEXT NULL,
    FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
) ENGINE=InnoDB");
$db->prepare("INSERT INTO checkout_seller_delivery_result (invoice_id,subscription_url) VALUES (UNHEX(?),?)")
    ->execute([$invoice, 'https://panel.example/sub/verified-fixture-link']);
checkCustomers(OwnerCustomers::resendLink($db, 22, '420002', $invoice) === 'https://panel.example/sub/verified-fixture-link'
    && OwnerCustomers::resendLink($db, 23, '420002', $invoice) === null, 'Link readback crossed the tenant');
$resendReference = '30000000-0000-4000-8000-000000000002';
$resendReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/caseSubs', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'caseSelect', 'slot' => 'n14', 'id' => $invoice, 'reference' => $resendReference, 'values' => [],
]);
checkCustomers($resendReview['summary'][3]['value'] === 'ارسال دوبارهٔ لینک اشتراک'
    && $resendReview['summary'][2]['value'] === '۳ گیگابایت از ۱۰ گیگابایت', 'Resend review did not show verified usage');
$sent = [];
$resendCommit = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/caseSubs', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => $resendReference, 'token' => $resendReview['token'],
], $fake);
checkCustomers($resendCommit['message'] === 'لینک اشتراک دوباره ارسال شد.'
    && $sent === [['420002', 'https://panel.example/sub/verified-fixture-link', 'resend']],
    'Resend did not deliver the verified link once');

// Operators without Telegram identity are skipped rather than invented.
$db->exec("INSERT INTO checkout_customer_wallet (tenant_id,customer_id,balance_toman) VALUES (22,'web:1111111111111111111111111111111111111111111111111111111111111111',25000)");
$webId = 'web:' . str_repeat('1', 64);
$webReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => $webId],
    'intent' => 'dm3', 'slot' => 'n8', 'id' => $webId, 'reference' => '40000000-0000-4000-8000-000000000001',
    'values' => ['msg3' => 'برای حساب وب'], 'dialog' => 'owner/direct3', 'source' => ['intent' => 'direct3', 'slot' => 'n47'],
]);
$sent = [];
$webCommit = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => $webId],
    'reference' => '40000000-0000-4000-8000-000000000001', 'token' => $webReview['token'],
], $fake);
checkCustomers($webCommit['message'] === 'مشتری کانال تلگرام ندارد؛ پیام ارسال نشد.' && $sent === [], 'Web-only customer was messaged');

// Bulk message: only Telegram customers of this storefront, max 20, skipped when nothing changed.
$db->exec("INSERT INTO checkout_customer_wallet (tenant_id,customer_id,balance_toman) VALUES (22,'420003',0)");
$sent = [];
$broadcast = $read('owner/broadcast');
checkCustomers($broadcast['actions']['n12']['kind'] === 'review' && $broadcast['inputs']['audience']['value'] === 'active', 'Broadcast form mismatch');
$bulkReference = '50000000-0000-4000-8000-000000000001';
$bulkReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'review', 'context' => [],
    'intent' => 'preview', 'slot' => 'n12', 'reference' => $bulkReference,
    'values' => ['audience' => 'active', 'msg' => 'پیام همگانی آزمایشی'],
]);
checkCustomers($bulkReview['summary'][1]['value'] === 2 && $bulkReview['summary'][2]['value'] === 'پیام همگانی آزمایشی', 'Broadcast preview mismatch');
$bulkCommit = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'commit', 'context' => [],
    'reference' => $bulkReference, 'token' => $bulkReview['token'],
], $fake);
checkCustomers($bulkCommit['message'] === '۲ پیام ارسال شد، ۰ ناموفق و ۰ بدون کانال تلگرام.'
    && count($sent) === 2 && array_column($sent, 0) === ['420002', '420003'] && !in_array('420009', array_column($sent, 0), true)
    && !in_array($webId, array_column($sent, 0), true), 'Bulk message audience or delivery mismatch');
checkCustomers((int) $db->query("SELECT COUNT(*) FROM checkout_customer_action WHERE kind='bulk_message' AND state='done'")->fetchColumn() === 2
    && (int) $db->query("SELECT COUNT(*) FROM checkout_customer_action WHERE kind='bulk_message' AND customer_id LIKE 'web:%'")->fetchColumn() === 0,
    'Bulk audit rows mismatch');
$failReference = '50000000-0000-4000-8000-000000000002';
$bulkFailReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'review', 'context' => [],
    'intent' => 'preview', 'slot' => 'n12', 'reference' => $failReference,
    'values' => ['audience' => 'active', 'msg' => 'پیام دوم'],
]);
$bulkFailCommit = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'commit', 'context' => [],
    'reference' => $failReference, 'token' => $bulkFailReview['token'],
], $failing);
checkCustomers($bulkFailCommit['message'] === '۰ پیام ارسال شد، ۲ ناموفق و ۰ بدون کانال تلگرام.', 'Bulk failures were reported as sent');
$bulkReplay = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'commit', 'context' => [],
    'reference' => $failReference, 'token' => $bulkFailReview['token'],
], $fake);
checkCustomers($bulkReplay['message'] === 'این درخواست قبلاً ثبت شده است.' && count($sent) === 2, 'Bulk replay sent again');

// Mid-request crash: the worker dies while sending the second recipient. The repeated request must
// resume only that recipient after its short sender lease expires, never the already delivered one.
$crashReference = '51000000-0000-4000-8000-000000000001';
$crashReview = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'review', 'context' => [],
    'intent' => 'preview', 'slot' => 'n12', 'reference' => $crashReference,
    'values' => ['audience' => 'active', 'msg' => 'پیام نیمه‌کاره'],
]);
$crashPayload = tempnam(sys_get_temp_dir(), 'yasb-crash-');
file_put_contents($crashPayload, json_encode(['route' => 'owner/broadcast', 'phase' => 'commit', 'context' => [],
    'reference' => $crashReference, 'token' => $crashReview['token']], JSON_THROW_ON_ERROR));
$crashProcess = proc_open([PHP_BINARY, __DIR__ . '/fixtures/owner-customers-bulk-crash.php', $crashPayload],
    [1 => ['file', sys_get_temp_dir() . '/yasb-owner-customers-crash.log', 'a'],
        2 => ['file', sys_get_temp_dir() . '/yasb-owner-customers-crash.log', 'a']], $crashPipes);
checkCustomers(is_resource($crashProcess), 'Cannot start the crash fixture');
$crashExit = proc_close($crashProcess);
unlink($crashPayload);
checkCustomers($crashExit === 9, 'Crash fixture did not die mid-delivery');
$crashId = str_replace('-', '', $crashReference);
$afterCrash = OwnerCustomers::actions($db, 22, $crashId);
checkCustomers(count($afterCrash) === 2 && $afterCrash[0]['customer'] === '420002' && $afterCrash[0]['state'] === 'done'
    && $afterCrash[1]['customer'] === '420003' && $afterCrash[1]['state'] === 'skipped'
    && str_starts_with($afterCrash[1]['detail'], 'sending:'), 'Mid-request crash state mismatch');
checkCustomers((int) $db->query("SELECT COUNT(*) FROM checkout_customer_review WHERE tenant_id=22 AND request_id=UNHEX('$crashId')")->fetchColumn() === 1,
    'A pending delivery lost its review draft');
// While the sender lease is fresh a concurrent retry must not send anything.
$sent = [];
$crashBusy = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'commit', 'context' => [],
    'reference' => $crashReference, 'token' => $crashReview['token'],
], $fake);
checkCustomers($crashBusy['message'] === 'این درخواست قبلاً ثبت شده است.' && $sent === []
    && OwnerCustomers::pendingExists($db, 22, $crashId), 'Fresh lease was double-sent');
// A wrong token cannot use an expired-but-retained draft to resume someone else's delivery.
$wrongToken = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'commit', 'context' => [],
    'reference' => $crashReference, 'token' => str_repeat('0', 48),
], $fake);
checkCustomers($wrongToken['message'] === 'این درخواست قبلاً ثبت شده است.' && $sent === [],
    'A foreign token resumed a pending delivery');
// Simulate the lease and review token expiring, as after a killed worker or an API timeout:
// the retained draft lets only 420003 resume, and the already delivered 420002 is untouched.
$db->prepare('UPDATE checkout_customer_action SET detail=? WHERE tenant_id=22 AND request_id=UNHEX(?) AND customer_id=?')
    ->execute(['sending:1', $crashId, '420003']);
$db->prepare('UPDATE checkout_customer_review SET expires_at=1 WHERE tenant_id=22 AND request_id=UNHEX(?)')->execute([$crashId]);
$crashRetry = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'commit', 'context' => [],
    'reference' => $crashReference, 'token' => $crashReview['token'],
], $fake);
checkCustomers($crashRetry['message'] === '۲ پیام ارسال شد، ۰ ناموفق و ۰ بدون کانال تلگرام.'
    && $sent === [['420003', 'پیام نیمه‌کاره', 'bulk_message']], 'Mid-request retry did not resume only the unfinished recipient');
$crashFinal = OwnerCustomers::actions($db, 22, $crashId);
checkCustomers(array_column($crashFinal, 'state') === ['done', 'done']
    && !OwnerCustomers::pendingExists($db, 22, $crashId)
    && (int) $db->query("SELECT COUNT(*) FROM checkout_customer_review WHERE tenant_id=22 AND request_id=UNHEX('$crashId')")->fetchColumn() === 0,
    'Finished retry left pending rows or review draft');
$crashReplay = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'commit', 'context' => [],
    'reference' => $crashReference, 'token' => $crashReview['token'],
], $fake);
checkCustomers($crashReplay['message'] === 'این درخواست قبلاً ثبت شده است.' && count($sent) === 1,
    'Completed crash retry sent again');
// A blocked customer is never part of a broadcast, even with the all-audience option.
OwnerCustomers::block($db, 22, '420003', 'tg/420001', '51000000000040008000000000000002', true, 'آزمون پیام همگانی');
$reachable = OwnerCustomers::audience($db, 22, 'all');
checkCustomers($reachable === ['420002'], 'Blocked customer stayed in the broadcast audience');
OwnerCustomers::block($db, 22, '420003', 'tg/420001', '51000000000040008000000000000003', false, '');

// Validation and authority guards.
refuseCustomers(fn () => $read('owner/people', ['filter' => 'deleted']));
refuseCustomers(fn () => $read('owner/customer', ['id' => str_repeat('9', 200)]));
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'review', 'context' => [],
    'intent' => 'preview', 'slot' => 'n12', 'reference' => '60000000-0000-4000-8000-000000000001',
    'values' => ['audience' => 'all', 'msg' => ''],
]));
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/broadcast', 'phase' => 'review', 'context' => [],
    'intent' => 'preview', 'slot' => 'n12', 'reference' => 'not-a-uuid',
    'values' => ['audience' => 'all', 'msg' => 'x'],
]));
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420002'],
    'reference' => '70000000-0000-4000-8000-000000000001', 'token' => 'short',
]));
// A review bound to one customer cannot be committed against another.
$boundRef = '70000000-0000-4000-8000-000000000002';
$bound = OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'review', 'context' => ['id' => '420002'],
    'intent' => 'memoSave3', 'slot' => 'n30', 'id' => 1, 'reference' => $boundRef, 'values' => ['memo3' => 'مرز'],
]);
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/customer', 'phase' => 'commit', 'context' => ['id' => '420003'],
    'reference' => $boundRef, 'token' => $bound['token'],
]));
// Foreign shop identity cannot read or write this customer.
refuseCustomers(fn () => OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, [
    'route' => 'owner/people', 'phase' => 'read', 'context' => ['filter' => 'all'], 'extra' => true,
]));
// HTTP entry through the real storefront endpoint: owner workspace, brand advertisement and customer block.
$router = __DIR__ . '/fixtures/owner-customers-router.php';
putenv('FAOXIMA_TEST_DSN=' . getenv('FAOXIMA_TEST_DSN'));
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
[$server, $port] = serveCustomers($router, 'yasb-owner-customers.log');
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
        'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR), 'ignore_errors' => true, 'timeout' => 8]]);
    $raw = file_get_contents($base . $url, false, $context);
    $bestand = isset($http_response_header[0]) ? (int) explode(' ', $http_response_header[0])[1] : 0;
    return [$bestand, json_decode((string) $raw, true)];
};
try {
    [$status, $brand] = $http('GET', '/api/checkout-draft.php?channel=seller&view=brand', null, $sign(420001));
    checkCustomers($status === 200 && in_array('owner/people', $brand['obj']['workspace'] ?? [], true)
        && in_array('owner/customer', $brand['obj']['workspace'], true), 'Owner brand did not advertise customer routes');
    [$status] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/people', 'context' => [], 'phase' => 'read'], $sign(420002));
    checkCustomers($status === 403, 'Customer used the owner customer workspace');
    [$status, $people] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/people', 'context' => [], 'phase' => 'read'], $sign(420001));
    checkCustomers($status === 200 && $people['obj']['route'] === 'owner/people' && $people['obj']['layout'] === 'v32'
        && $people['obj']['values']['t2'] === '420002', 'HTTP owner directory failed');
    $ref = '80000000-0000-4000-8000-000000000001';
    [$status, $reviewed] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/customer', 'context' => ['id' => '420002'], 'phase' => 'review',
            'intent' => 'doBlock', 'slot' => 'n12', 'id' => 'block', 'reference' => $ref,
            'values' => ['blockWhy' => 'مسدودی از مسیر HTTP'], 'dialog' => 'owner/block3',
            'source' => ['intent' => 'block3', 'slot' => 'n51']], $sign(420001));
    checkCustomers($status === 200 && isset($reviewed['obj']['token']), 'HTTP block review failed');
    [$status, $committed] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/customer', 'context' => ['id' => '420002'], 'phase' => 'commit', 'reference' => $ref,
            'token' => $reviewed['obj']['token']], $sign(420001));
    checkCustomers($status === 200 && $committed['obj']['message'] === 'مشتری مسدود شد.'
        && OwnerCustomers::blocked($db, 22, '420002'), 'HTTP block commit failed');
    [$status] = $http('GET', '/api/checkout-draft.php?channel=seller&view=brand', null, $sign(420002));
    checkCustomers($status === 403, 'Blocked customer retained storefront access');
    [$status] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/people', 'context' => [], 'phase' => 'read'], $sign(420002));
    checkCustomers($status === 403, 'Blocked customer reached the workspace');
    [$status] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/people', 'context' => [], 'phase' => 'read'], $sign(999999));
    checkCustomers($status === 403, 'Unknown Telegram account reached the owner workspace');
    $unblockRef = '80000000-0000-4000-8000-000000000002';
    [$status, $reviewed] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/customer', 'context' => ['id' => '420002'], 'phase' => 'review',
            'intent' => 'doBlock', 'slot' => 'n12', 'id' => 'unblock', 'reference' => $unblockRef,
            'values' => ['blockWhy' => ''], 'dialog' => 'owner/block3',
            'source' => ['intent' => 'block3', 'slot' => 'n51']], $sign(420001));
    [$status, $committed] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/customer', 'context' => ['id' => '420002'], 'phase' => 'commit', 'reference' => $unblockRef,
            'token' => $reviewed['obj']['token']], $sign(420001));
    checkCustomers($status === 200 && !OwnerCustomers::blocked($db, 22, '420002'), 'HTTP unblock commit failed');
    [$status] = $http('GET', '/api/checkout-draft.php?channel=seller&view=brand', null, $sign(420002));
    checkCustomers($status === 200, 'Unblocked customer did not regain storefront access');
    [$status] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/broadcast', 'context' => [], 'phase' => 'review', 'intent' => 'preview', 'slot' => 'n12',
            'reference' => '80000000-0000-4000-8000-000000000003', 'values' => ['audience' => 'active', 'msg' => '']], $sign(420001));
    checkCustomers($status === 400, 'HTTP broadcast accepted an empty message');
    // Chat purchase path: a blocked customer gets a neutral reply and no chat effect (/shop, callbacks, receipts).
    $telegramLog = tempnam(sys_get_temp_dir(), 'yasb-tg-');
    [$telegramMock, $telegramPort] = serveCustomers(__DIR__ . '/fixtures/owner-customers-telegram.php', 'yasb-owner-customers-tg.log',
        ['OWNER_TEST_TG_LOG' => $telegramLog]);
    // One more ephemeral router for SellerBot with a known webhook secret and the local mock API origin.
    $botSecret = $sellerHook;
    [$botServer, $botPort] = serveCustomers(__DIR__ . '/fixtures/owner-customers-bot-router.php', 'yasb-owner-customers-bot.log', [
        'OWNER_TEST_WEBHOOK_SECRET' => $botSecret,
        'FAOXIMA_SELLER_BOT_FIXTURE_API' => 'http://127.0.0.1:' . $telegramPort,
    ]);
    $botUpdate = static function (int $actor, string $text, ?string $callback = null, int $updateId = 1) use ($botPort, $botSecret): array {
        $from = ['id' => $actor, 'is_bot' => false, 'first_name' => 'Fixture'];
        $chat = ['id' => $actor, 'type' => 'private'];
        $message = ['message_id' => 100 + $updateId, 'date' => time(), 'chat' => $chat];
        $update = $callback === null
            ? ['update_id' => $updateId, 'message' => $message + ['from' => $from, 'text' => $text]]
            : ['update_id' => $updateId, 'callback_query' => ['id' => (string) (900 + $updateId), 'from' => $from,
                'message' => $message + ['text' => 'old'], 'chat_instance' => 'fixture', 'data' => $callback]];
        return [$updateId, $update];
    };
    $sendBot = static function (array $update) use ($botPort, $botSecret): int {
        $context = stream_context_create(['http' => ['method' => 'POST',
            'header' => "Content-Type: application/json\r\nX-Telegram-Bot-Api-Secret-Token: $botSecret",
            'content' => json_encode($update, JSON_THROW_ON_ERROR), 'ignore_errors' => true, 'timeout' => 8]]);
        @file_get_contents('http://127.0.0.1:' . $botPort . '/?channel=seller', false, $context);
        return isset($http_response_header[0]) ? (int) explode(' ', $http_response_header[0])[1] : 0;
    };
    $telegramCalls = static function () use ($telegramLog): array {
        $lines = is_file($telegramLog) ? file($telegramLog, FILE_IGNORE_NEW_LINES) : [];
        return array_map(static fn (string $line): array => [
            'path' => explode(' ', $line, 2)[0], 'payload' => json_decode(explode(' ', $line, 2)[1] ?? '{}', true)], $lines);
    };
    try {
        // Block the customer through the existing owner HTTP flow first.
        $blockRef2 = '80000000-0000-4000-8000-000000000004';
        [$status, $reviewed] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
            ['route' => 'owner/customer', 'context' => ['id' => '420002'], 'phase' => 'review',
                'intent' => 'doBlock', 'slot' => 'n12', 'id' => 'block', 'reference' => $blockRef2,
                'values' => ['blockWhy' => 'مسدودی مسیر چت'], 'dialog' => 'owner/block3',
                'source' => ['intent' => 'block3', 'slot' => 'n51']], $sign(420001));
        [$status, $committed] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
            ['route' => 'owner/customer', 'context' => ['id' => '420002'], 'phase' => 'commit', 'reference' => $blockRef2,
                'token' => $reviewed['obj']['token']], $sign(420001));
        checkCustomers($status === 200 && OwnerCustomers::blocked($db, 22, '420002'), 'Chat gate setup block failed');
        // Dashboard counters before the blocked chat attempts.
        $before = [
            'drafts' => (int) $db->query('SELECT COUNT(*) FROM checkout_draft WHERE tenant_id=22')->fetchColumn(),
            'invoices' => (int) $db->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn(),
            'holds' => (int) $db->query('SELECT COUNT(*) FROM checkout_seller_credit_hold WHERE tenant_id=22')->fetchColumn(),
            'reserved' => (int) $db->query('SELECT COALESCE(SUM(reserved_toman),0) FROM checkout_seller_credit WHERE tenant_id=22')->fetchColumn(),
            'notices' => (int) $db->query('SELECT COUNT(*) FROM checkout_gateway_notice WHERE tenant_id=22')->fetchColumn(),
        ];
        $seq = 500;
        $blockedReplies = [];
        // /shop command, quote callback (ys:q:), issue callback (ys:p:), orders and services callbacks.
        foreach ([[$botUpdate(420002, '/shop', null, ++$seq)], [$botUpdate(420002, '', 'ys:c:0', ++$seq)],
            [$botUpdate(420002, '', 'ys:q:' . substr(hash('sha256', 'standard'), 0, 32), ++$seq)],
            [$botUpdate(420002, '', 'ys:s:0', ++$seq)]] as [$entry]) {
            [$id, $update] = $entry;
            $countBefore = count($telegramCalls());
            $httpStatus = $sendBot($update);
            $new = array_slice($telegramCalls(), $countBefore);
            $messages = array_values(array_filter($new, static fn (array $c): bool => str_contains($c['path'], '/sendMessage')));
            checkCustomers($httpStatus === 200 && count($messages) === 1
                && $messages[0]['payload']['text'] === CheckoutConversation::UNAVAILABLE
                && !isset($messages[0]['payload']['reply_markup']), 'Blocked chat command was not neutrally refused');
            checkCustomers(!str_contains(json_encode($messages), 'پلن') && !str_contains(json_encode($messages), 'فاکتور')
                && !str_contains(json_encode($messages), 'مسدود'), 'Blocked reply leaked menu, invoice or block status');
            $blockedReplies[] = $messages[0]['payload']['text'];
        }
        $after = [
            'drafts' => (int) $db->query('SELECT COUNT(*) FROM checkout_draft WHERE tenant_id=22')->fetchColumn(),
            'invoices' => (int) $db->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn(),
            'holds' => (int) $db->query('SELECT COUNT(*) FROM checkout_seller_credit_hold WHERE tenant_id=22')->fetchColumn(),
            'reserved' => (int) $db->query('SELECT COALESCE(SUM(reserved_toman),0) FROM checkout_seller_credit WHERE tenant_id=22')->fetchColumn(),
            'notices' => (int) $db->query('SELECT COUNT(*) FROM checkout_gateway_notice WHERE tenant_id=22')->fetchColumn(),
        ];
        checkCustomers($after === $before, 'Blocked chat commands created drafts, invoices or holds');
        // Chat receipt (photo reply) is refused too, and the primary bot path shares the same guard.
        $chatDraft = $db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,created_at,expires_at)
            VALUES (22,?,?,?,?,?,?)');
        $chatDraft->execute(['420002', 'req-chat', 'getconfigafterpay|standard', 89000, time(), time() + 900]);
        $chatInvoice = str_repeat('e', 32);
        $db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')
            ->execute([$chatInvoice, (int) $db->lastInsertId(), time()]);
        $openReceipt = ChatReceipt::accept($db, $channels['seller'],
            ['chatId' => 420002, 'invoice' => $chatInvoice, 'botId' => '124', 'updateId' => 99001, 'photo' => 'AAAA'], true);
        checkCustomers($openReceipt === false, 'Blocked customer could submit a chat receipt');
        $openCheck = ChatReceipt::accept($db, $channels['seller'],
            ['chatId' => 420002, 'invoice' => $chatInvoice, 'botId' => '124', 'updateId' => 99002, 'photo' => 'AAAA'], false);
        checkCustomers($openCheck === false && (int) $db->query('SELECT COUNT(*) FROM seller_bot_updates WHERE update_id IN (99001,99002)')->fetchColumn() === 0,
            'Blocked chat receipt check touched receipt state');
        // Unblocked customer still gets the normal shop catalog on the same path.
        $unblockRef2 = '80000000-0000-4000-8000-000000000005';
        [$status, $reviewed] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
            ['route' => 'owner/customer', 'context' => ['id' => '420002'], 'phase' => 'review',
                'intent' => 'doBlock', 'slot' => 'n12', 'id' => 'unblock', 'reference' => $unblockRef2,
                'values' => ['blockWhy' => ''], 'dialog' => 'owner/block3',
                'source' => ['intent' => 'block3', 'slot' => 'n51']], $sign(420001));
        [$status, $committed] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
            ['route' => 'owner/customer', 'context' => ['id' => '420002'], 'phase' => 'commit', 'reference' => $unblockRef2,
                'token' => $reviewed['obj']['token']], $sign(420001));
        checkCustomers($status === 200 && !OwnerCustomers::blocked($db, 22, '420002'), 'Chat gate teardown unblock failed');
        $countBefore = count($telegramCalls());
        [$id, $update] = $botUpdate(420002, '/shop', null, ++$seq);
        checkCustomers($sendBot($update) === 200, 'Unblocked chat command failed');
        $new = array_slice($telegramCalls(), $countBefore);
        $messages = array_values(array_filter($new, static fn (array $c): bool => str_contains($c['path'], '/sendMessage')));
        checkCustomers(count($messages) === 1 && $messages[0]['payload']['text'] !== CheckoutConversation::UNAVAILABLE
            && isset($messages[0]['payload']['reply_markup']), 'Unblocked customer lost the chat catalog');
        // Authoritative cancel/retry check: after the crash retry no old pending rows remain.
        checkCustomers((int) $db->query("SELECT COUNT(*) FROM checkout_customer_action WHERE state='skipped' AND detail LIKE 'sending:%'")->fetchColumn() === 0,
            'Stale sender leases remained after delivery');
    } finally {
        proc_terminate($botServer);
        proc_close($botServer);
        proc_terminate($telegramMock);
        proc_close($telegramMock);
        @unlink($telegramLog);
    }
} finally {
    proc_terminate($server);
    proc_close($server);
}
echo "Owner customer workspace passed: directory search and filters, usage, wallet ledger, private note, message, block and unblock, resend, bulk message, replay, tenant isolation, audit and HTTP storefront enforcement.\n";
