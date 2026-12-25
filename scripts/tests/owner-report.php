<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\OwnerReportWorkspace;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use Faoxima\Orders\Checkout\OwnerReport;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkReport(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function refuseReport(callable $attempt): DomainException|InvalidArgumentException
{
    try {
        $attempt();
    } catch (DomainException | InvalidArgumentException $error) {
        return $error;
    }
    throw new RuntimeException('Unexpected acceptance of an invalid report action');
}

function serveReport(string $router, string $logName): array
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
    throw new RuntimeException('Cannot start report test server');
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
checkReport($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty report test database');
$sqlMode = (string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn();
$modes = array_filter(explode(',', $sqlMode), static fn (string $mode): bool => $mode !== '');
if (!in_array('ONLY_FULL_GROUP_BY', $modes, true)) $modes[] = 'ONLY_FULL_GROUP_BY';
$sqlMode = implode(',', $modes);
$db->prepare('SET SESSION sql_mode = ?')->execute([$sqlMode]);
checkReport(str_contains((string) $db->query('SELECT @@SESSION.sql_mode')->fetchColumn(), 'ONLY_FULL_GROUP_BY'),
    'ONLY_FULL_GROUP_BY was not enabled for the report test');
putenv('FAOXIMA_TEST_SQL_MODE=' . $sqlMode);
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

$botTwo = '124:' . bin2hex(random_bytes(24));
$primaryHook = hash('sha256', 'report-primary-hook');
$sellerHook = hash('sha256', 'report-seller-hook');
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
checkReport(SellerBotRegistry::confirm($db, 'seller', $seller, 420001, substr($command, -32)), 'Shop bot confirm');
SellerTransfer::register($db, 22, '420001', '4111111111111111', 'نام آزمایشی');
SellerCredit::configure($db, 22, 5000000, false);
SellerCredit::configure($db, 23, 5000000, false);

$now = time();
// Retail sale A: card payment, delivered, captured cost, then a partial refund in range.
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?,?)')->execute(['420002', 'r-a', 'getconfigafterpay|standard', 100000, 60000, $now - 2000, $now + 900]);
$draftA = (int) $db->lastInsertId();
$invoiceA = str_repeat('1', 32);
$db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')->execute([$invoiceA, $draftA, $now - 1900]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)")->execute([$invoiceA, $now - 1800]);
$db->prepare('INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at) VALUES (22,?,UNHEX(?),?,?)')
    ->execute(['card/one', $invoiceA, 100000, $now - 1850]);
$db->prepare("INSERT INTO checkout_seller_credit_hold (invoice_id,tenant_id,amount_toman,state,updated_at) VALUES (UNHEX(?),22,?, 'captured',?)")
    ->execute([$invoiceA, 60000, $now - 1800]);
$db->prepare('INSERT INTO checkout_seller_refund
    (tenant_id,receipt_reference,invoice_id,payment_id,amount_toman,wholesale_toman,recorded_at)
    VALUES (22,?,UNHEX(?),?,?,?,?)')->execute(['refund/one', $invoiceA, 'card/one', 10000, 6000, $now - 500]);

// Refund-only period later: this payment and cost capture happened before the refund window.
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?,?)')->execute(['420002', 'r-d', 'getconfigafterpay|standard', 100000, 60000, $now - 6100, $now - 5000]);
$draftD = (int) $db->lastInsertId();
$invoiceD = str_repeat('6', 32);
$db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')->execute([$invoiceD, $draftD, $now - 6100]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)")->execute([$invoiceD, $now - 6000]);
$db->prepare('INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at) VALUES (22,?,UNHEX(?),?,?)')
    ->execute(['card/d', $invoiceD, 100000, $now - 6000]);
$db->prepare("INSERT INTO checkout_seller_credit_hold (invoice_id,tenant_id,amount_toman,state,updated_at) VALUES (UNHEX(?),22,60000,'captured',?)")
    ->execute([$invoiceD, $now - 6000]);
$db->prepare('INSERT INTO checkout_seller_refund
    (tenant_id,receipt_reference,invoice_id,payment_id,amount_toman,wholesale_toman,recorded_at)
    VALUES (22,?,UNHEX(?),?,?,?,?)')->execute(['refund/d', $invoiceD, 'card/d', 10000, 6000, $now - 5000]);

// Retail sale B: wallet payment and no captured hold, so its cost is estimated from the draft.
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?,?)')->execute(['420002', 'r-b', 'getconfigafterpay|standard', 20000, 15000, $now - 1500, $now + 900]);
$draftB = (int) $db->lastInsertId();
$invoiceB = str_repeat('2', 32);
$db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')->execute([$invoiceB, $draftB, $now - 1400]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)")->execute([$invoiceB, $now - 1300]);
$db->prepare('INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at) VALUES (22,?,UNHEX(?),?,?)')
    ->execute(['wallet/' . $invoiceB, $invoiceB, 20000, $now - 1350]);

// Problem order with a pending receipt and no payment.
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?,?)')->execute(['420002', 'r-c', 'getconfigafterpay|standard', 30000, 18000, $now - 1000, $now + 900]);
$draftC = (int) $db->lastInsertId();
$invoiceC = str_repeat('3', 32);
$db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')->execute([$invoiceC, $draftC, $now - 900]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state) VALUES (UNHEX(?),'ready_for_delivery')")->execute([$invoiceC]);
$receipt = str_repeat('4', 32);
$db->prepare("INSERT INTO checkout_card_receipt (invoice_id,tenant_id,receipt_id,photo_hash,state,submitted_at)
    VALUES (UNHEX(?),22,UNHEX(?),UNHEX(?),'pending',?)")->execute([$invoiceC, $receipt, str_repeat('a', 64), $now - 800]);

// Management sale: never a retail collection.
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?,?)')->execute(['owner:420001', 'adm-1', 'getconfigafterpay|standard', 50000, 30000, $now - 1200, $now + 900]);
$draftAdmin = (int) $db->lastInsertId();
$invoiceAdmin = $ownerItem = str_repeat('a', 32);
$db->prepare('INSERT INTO checkout_owner_item (item_id,tenant_id,owner_id,request_reference,position_no,offer_key,base_name,panel_name,draft_id)
    VALUES (UNHEX(?),22,420001,?,1,?,?,?,?)')->execute([$ownerItem, 'adm-1', 'standard', 'base', 'panel-admin', $draftAdmin]);
$db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')->execute([$invoiceAdmin, $draftAdmin, $now - 1150]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)")->execute([$invoiceAdmin, $now - 1100]);
$db->prepare('INSERT INTO checkout_owner_sale (invoice_id,tenant_id,sale_toman,cost_toman,profit_toman,delivered_at)
    VALUES (UNHEX(?),22,50000,30000,20000,?)')->execute([$invoiceAdmin, $now - 1100]);

// Customer wallet reconciliation over the same period.
$db->prepare('INSERT INTO checkout_customer_wallet (tenant_id,customer_id,balance_toman) VALUES (22,?,180000)')->execute(['420002']);
$db->prepare("INSERT INTO checkout_customer_wallet_entry (tenant_id,customer_id,kind,reference_id,delta_toman,posted_at)
    VALUES (22,?,'topup','bank:report',200000,?),(22,?,'purchase',?, -20000,?)")
    ->execute(['420002', $now - 1700, '420002', 'wallet/' . $invoiceB, $now - 1350]);

// Active, expired and unobserved services in this shop.
CheckoutSubscriptions::import($db, 22, '420002', str_repeat('b', 32),
    ['status' => 'active', 'used_traffic' => 1073741824, 'data_limit' => 10737418240], $now - 600);
CheckoutSubscriptions::import($db, 22, '420002', str_repeat('c', 32), ['status' => 'expired'], $now - 500);
CheckoutSubscriptions::import($db, 22, '420002', str_repeat('d', 32), [], null);

// Foreign shop data must never enter the report.
$db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (23,?,?,?,?,?,?,?)')->execute(['420009', 'foreign', 'getconfigafterpay|standard', 777000, 500000, $now - 1000, $now + 900]);
$draftForeign = (int) $db->lastInsertId();
$invoiceForeign = str_repeat('9', 32);
$db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')->execute([$invoiceForeign, $draftForeign, $now - 950]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)")->execute([$invoiceForeign, $now - 900]);
$db->prepare('INSERT INTO checkout_seller_payment (tenant_id,payment_id,invoice_id,amount_toman,received_at) VALUES (23,?,UNHEX(?),?,?)')
    ->execute(['card/foreign', $invoiceForeign, 777000, $now - 950]);
$db->prepare("INSERT INTO checkout_seller_credit_hold (invoice_id,tenant_id,amount_toman,state,updated_at) VALUES (UNHEX(?),23,500000,'captured',?)")
    ->execute([$invoiceForeign, $now - 900]);

// Expenses of the session; fee 3000, other 7000.
// Keep the wholesale control account consistent with the captured hold and wholesale refund.
$db->exec('UPDATE checkout_seller_credit SET outstanding_toman=108000 WHERE tenant_id=22');
checkReport(OwnerReport::postExpense($db, 22, 'tg/420001', 'fee-1', 'fee', 3000, 'کارمزد درگاه', $now - 700) === 'recorded', 'Fee expense');
checkReport(OwnerReport::postExpense($db, 22, 'tg/420001', 'node-1', 'node', 5000, 'سرور آزمایشی', $now - 650) === 'recorded', 'Node expense');
checkReport(OwnerReport::postExpense($db, 22, 'tg/420001', 'sup-1', 'support', 2000, 'پشتیبانی آزمایشی', $now - 600) === 'recorded', 'Support expense');
checkReport(OwnerReport::postExpense($db, 22, 'tg/420001', 'fee-1', 'fee', 3000, 'کارمزد درگاه', $now - 700) === 'replayed', 'Expense replay');
refuseReport(fn () => OwnerReport::postExpense($db, 22, 'tg/420001', 'fee-1', 'fee', 4000, 'کارمزد درگاه', $now));
// Foreign tenant expense is isolated.
checkReport(OwnerReport::postExpense($db, 23, 'tg/420009', 'other-foreign', 'other', 99999, 'دیگر', $now - 600) === 'recorded', 'Foreign expense');

$sessionStart = $now - 3600;
$read = static fn (array $context = []) => OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/report', 'phase' => 'read', 'context' => $context], $sessionStart);

$model = $read();
$data = $model['report'];
checkReport($model['layout'] === 'v32' && $model['actions']['n11']['selected'] === true
    && $model['values']['t5'] === '۳ سفارش', 'Report shell or order count mismatch');
checkReport($data['sales']['retailGrossToman'] === 120000 && $data['sales']['refundsToman'] === 10000
    && $data['sales']['retailNetToman'] === 110000 && $data['sales']['adminSalesToman'] === 50000
    && $data['sales']['totalSalesToman'] === 160000, 'Sales reconciliation mismatch');
checkReport($data['sales']['discountsToman'] === null && $data['sales']['wholesaleRefundsToman'] === 6000,
    'Discount gap or wholesale refund mismatch');
checkReport($data['cost']['retailFinalToman'] === 54000 && $data['cost']['adminFinalToman'] === 30000
    && $data['cost']['finalToman'] === 84000 && $data['cost']['estimatedToman'] === 15000
    && $data['cost']['totalToman'] === 99000, 'Final and estimated cost split mismatch');
checkReport($data['marginToman'] === 61000 && $data['contributionToman'] === 51000,
    'Margin or contribution mismatch');
checkReport($data['expenses']['feesToman'] === 3000 && $data['expenses']['otherToman'] === 7000
    && $data['expenses']['totalToman'] === 10000 && $data['expenses']['byGroup']['node'] === 5000,
    'Expense totals mismatch');
$shares = [];
foreach ($data['allocation']['shares'] as $share) $shares[$share['key']] = $share;
checkReport(count($shares) === 3 && $shares[$invoiceA]['allocatedToman'] === 5625
    && $shares[$invoiceB]['allocatedToman'] === 1250 && $shares[$invoiceAdmin]['allocatedToman'] === 3125
    && $shares[$invoiceA]['denominator'] === 160000 && $shares[$invoiceA]['numerator'] === 900000000,
    'Cost sharing did not match net sales weights');
checkReport($data['collections']['externalReceiptsToman'] === 100000 && $data['collections']['walletTopupsToman'] === 200000
    && $data['collections']['walletPaymentsToman'] === 20000 && $data['collections']['pendingReceipts'] === 1
    && $data['sales']['adminSalesToman'] === 50000, 'Collections or management sale separation mismatch');
checkReport($data['wallets']['openingToman'] === 0 && $data['wallets']['movementsToman'] === 180000
    && $data['wallets']['currentToman'] === 180000 && $data['wallets']['gapToman'] === 0
    && $data['wallets']['giftToman'] === null, 'Wallet reconciliation mismatch');
checkReport($data['credit']['reservedToman'] === 0 && $data['credit']['reconciled'] === true,
    'Credit balance mismatch');
checkReport($data['services']['total'] === 3 && $data['services']['active'] === 1 && $data['services']['unknown'] === 1,
    'Active service counts mismatch');
checkReport($data['orders']['problemCount'] === 1 && ($data['orders']['counts']['delivered'] ?? 0) === 3
    && $data['receipts']['problemCount'] === 1 && ($data['receipts']['counts']['pending'] ?? 0) === 1,
    'Problem order or receipt counts mismatch');
checkReport(str_contains(json_encode($model, JSON_UNESCAPED_UNICODE), '777000') === false
    && !in_array($invoiceForeign, array_column($data['orderItems'], 'invoice'), true), 'Report leaked another shop');
checkReport(count($data['gaps']) >= 4 && str_contains(implode(' ', $data['gaps']), 'پیش از تخفیف'),
    'Data gap reporting mismatch');
checkReport($model['values']['t6'] === '۱۶۰٬۰۰۰' && $model['values']['t10'] === '۶۱٬۰۰۰ · ۳۸٪',
    'Formatted report values mismatch');

// Status filters keep the same shop scope.
$problem = $read(['status' => 'problem'])['report'];
checkReport(count($problem['orders']['items']) === 1 && $problem['orders']['items'][0]['invoice'] === $invoiceC
    && count($problem['receipts']['items']) === 1 && count($problem['services']['items']) === 2,
    'Problem status filter mismatch');
$pending = $read(['status' => 'pending'])['report'];
checkReport(count($pending['receipts']['items']) === 1 && $pending['receipts']['items'][0]['state'] === 'pending'
    && $pending['orders']['items'] === [] && $pending['services']['items'] === [], 'Pending status filter mismatch');
$active = $read(['status' => 'active'])['report'];
checkReport(count($active['services']['items']) === 1 && $active['services']['items'][0]['status'] === 'active',
    'Active service filter mismatch');
$seven = OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/report', 'phase' => 'read', 'context' => ['days' => 7],
        'intent' => 'biPeriod', 'slot' => 'n12', 'id' => 7, 'values' => []], $sessionStart);
checkReport($seven['actions']['n12']['selected'] === true && $seven['actions']['n11']['selected'] === false,
    'Period preset query mismatch');
refuseReport(fn () => $read(['status' => 'bogus']));
refuseReport(fn () => $read(['days' => 3]));
refuseReport(fn () => OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420002,
    ['route' => 'owner/report', 'phase' => 'read', 'context' => []], $sessionStart));

// Expense review/commit flow, replay and tenant isolation.
$expenseRead = OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/expense', 'phase' => 'read', 'context' => []], $sessionStart);
checkReport($expenseRead['values']['t1'] === '۵٬۰۰۰' && str_contains($expenseRead['message'], '۱۰٬۰۰۰'),
    'Expense screen totals mismatch');
refuseReport(fn () => OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/expense', 'phase' => 'review', 'context' => [],
        'intent' => 'biCheck', 'slot' => 'n18', 'reference' => '60000000-0000-4000-8000-000000000001',
        'values' => ['biType' => 'other', 'biN' => '0', 'biRef' => 'bad', 'biNote' => '']], $sessionStart));
$ref = '60000000-0000-4000-8000-000000000002';
$review = OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/expense', 'phase' => 'review', 'context' => [],
        'intent' => 'biCheck', 'slot' => 'n18', 'reference' => $ref,
        'values' => ['biType' => 'support', 'biN' => '1500', 'biRef' => 'sup-2', 'biNote' => 'تیکت آزمایشی']], $sessionStart);
checkReport(isset($review['token']) && $review['summary'][1]['value'] === '۱٬۵۰۰ تومان', 'Expense review mismatch');
$committed = OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/expense', 'phase' => 'commit', 'context' => [], 'reference' => $ref, 'token' => $review['token']], $sessionStart);
checkReport($committed['message'] === 'سند هزینه ثبت شد.' && $committed['values']['t2'] === '۳٬۵۰۰'
    && str_contains($committed['message'] . $committed['expenses'][0]['note'], 'تیکت آزمایشی'),
    'Expense commit mismatch');
$replayed = OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/expense', 'phase' => 'commit', 'context' => [], 'reference' => $ref, 'token' => $review['token']], $sessionStart);
checkReport($replayed['message'] === 'این سند هزینه قبلاً ثبت شده است.'
    && (int) $db->query("SELECT COUNT(*) FROM checkout_owner_expense WHERE tenant_id=22 AND reference='sup-2'")->fetchColumn() === 1
    && (int) $db->query("SELECT COALESCE(SUM(amount_toman),0) FROM checkout_owner_expense WHERE tenant_id=22")->fetchColumn() === 11500,
    'Expense replay duplicated or changed the document');
refuseReport(fn () => OwnerReportWorkspace::handle($db, 'seller', $channels['seller'], 420001,
    ['route' => 'owner/expense', 'phase' => 'review', 'context' => [],
        'intent' => 'biCheck', 'slot' => 'n18', 'reference' => '60000000-0000-4000-8000-000000000003',
        'values' => ['biType' => 'support', 'biN' => '1500', 'biRef' => 'sup-2', 'biNote' => 'تکرار مرجع']], $sessionStart));

// Refund-only period: gross zero, refund and wholesale cost reversal on the same document row.
$refundOnly = OwnerReport::report($db, 22, $now - 5500, $now - 4500, 'all');
checkReport($refundOnly['sales']['retailGrossToman'] === 0 && $refundOnly['sales']['refundsToman'] === 10000
    && $refundOnly['sales']['retailNetToman'] === -10000 && $refundOnly['cost']['finalToman'] === -6000
    && $refundOnly['marginToman'] === -4000, 'Refund-only period totals did not reconcile');
checkReport(count($refundOnly['orderItems']) === 1
    && $refundOnly['orderItems'][0]['invoice'] === $invoiceD
    && $refundOnly['orderItems'][0]['grossToman'] === 0
    && $refundOnly['orderItems'][0]['refundToman'] === 10000
    && $refundOnly['orderItems'][0]['netToman'] === -10000
    && $refundOnly['orderItems'][0]['costToman'] === -6000
    && $refundOnly['orderItems'][0]['paymentInPeriod'] === false
    && array_sum(array_column($refundOnly['orderItems'], 'netToman')) === $refundOnly['sales']['retailNetToman']
    && array_sum(array_column($refundOnly['orderItems'], 'costToman')) === $refundOnly['cost']['totalToman'],
    'Refund-only document detail did not match the period totals');

// More than 500 expense documents must all be included, with allocation equal to the ledger total.
for ($i = 0; $i < 501; $i++) {
    checkReport(OwnerReport::postExpense($db, 22, 'tg/420001', sprintf('bulk-%03d', $i), 'node', 100,
        'سند انبوه ' . $i, $now - 500 + $i) === 'recorded', 'Bulk expense ' . $i);
}
$overflow = $read()['report'];
$allocated = array_sum(array_column($overflow['allocation']['shares'], 'allocatedToman'));
checkReport($overflow['expenses']['totalToman'] === 61600
    && count($overflow['expenses']['documents']) === 505
    && $overflow['contributionToman'] === -600
    && $overflow['allocation']['allocatedToman'] === 61600 && $allocated === 61600,
    'Expense ledger or allocation silently capped documents');

// Status filters must find matching rows beyond the old 200/300 row display limits.
$lateStart = $now - 20000;
$lateEnd = $now - 14000;
$insertDraft = $db->prepare('INSERT INTO checkout_draft (tenant_id,customer_id,request_reference,operation_key,final_price,wholesale_toman,created_at,expires_at)
    VALUES (22,?,?,?,?,?,?,?)');
$insertInvoice = $db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)');
$insertDelivery = $db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)");
$insertReceipt = $db->prepare("INSERT INTO checkout_card_receipt (invoice_id,tenant_id,receipt_id,photo_hash,state,submitted_at)
    VALUES (UNHEX(?),22,UNHEX(?),UNHEX(?),'approved',?)");
for ($i = 0; $i < 301; $i++) {
    $invoiceId = sprintf('%032x', 0x800000 + $i);
    $stamp = $lateStart + $i;
    $insertDraft->execute(['420002', 'late-order-' . $i, 'getconfigafterpay|standard', 1000, 500, $stamp, $stamp + 900]);
    $lateDraft = (int) $db->lastInsertId();
    $insertInvoice->execute([$invoiceId, $lateDraft, $stamp]);
    $insertDelivery->execute([$invoiceId, $stamp]);
    if ($i < 201) {
        $insertReceipt->execute([$invoiceId, sprintf('%032x', 0x900000 + $i), str_repeat('b', 64), $stamp]);
    }
}
$pendingInvoice = sprintf('%032x', 0x800999);
$pendingStamp = $lateEnd - 10;
$insertDraft->execute(['420002', 'late-problem', 'getconfigafterpay|standard', 1000, 500, $pendingStamp, $pendingStamp + 900]);
$pendingDraft = (int) $db->lastInsertId();
$insertInvoice->execute([$pendingInvoice, $pendingDraft, $pendingStamp]);
$db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state) VALUES (UNHEX(?),'ready_for_delivery')")->execute([$pendingInvoice]);
$db->prepare("INSERT INTO checkout_card_receipt (invoice_id,tenant_id,receipt_id,photo_hash,state,submitted_at)
    VALUES (UNHEX(?),22,UNHEX(?),UNHEX(?),'pending',?)")
    ->execute([$pendingInvoice, sprintf('%032x', 0x900999), str_repeat('c', 64), $pendingStamp]);
$latePending = OwnerReport::report($db, 22, $lateStart, $lateEnd, 'pending');
checkReport($latePending['receipts']['matchedCount'] === 1 && count($latePending['receipts']['items']) === 1
    && $latePending['receipts']['items'][0]['state'] === 'pending'
    && $latePending['receipts']['items'][0]['invoice'] === $pendingInvoice,
    'Status filter ran after the receipt display cap');
$lateProblem = OwnerReport::report($db, 22, $lateStart, $lateEnd, 'problem');
checkReport($lateProblem['orders']['matchedCount'] === 1 && count($lateProblem['orders']['items']) === 1
    && $lateProblem['orders']['items'][0]['status'] === 'ready_for_delivery'
    && $lateProblem['orders']['items'][0]['invoice'] === $pendingInvoice
    && $lateProblem['receipts']['matchedCount'] === 1,
    'Status filter ran after the order display cap');
$lateAll = OwnerReport::report($db, 22, $lateStart, $lateEnd, 'all');
checkReport(count($lateAll['orders']['items']) === 300 && $lateAll['orders']['truncated'] === true
    && count($lateAll['receipts']['items']) === 200 && $lateAll['receipts']['truncated'] === true
    && str_contains(implode(' ', $lateAll['gaps']), 'ریز سفارش‌ها')
    && str_contains(implode(' ', $lateAll['gaps']), 'ریز رسیدها'),
    'Truncated detail lists did not disclose the gap');

// HTTP entry: brand advertisement, owner report read and expense commit.
$router = __DIR__ . '/fixtures/owner-customers-router.php';
putenv('FAOXIMA_TEST_DSN=' . getenv('FAOXIMA_TEST_DSN'));
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
[$server, $port] = serveReport($router, 'yasb-owner-report.log');
$base = 'http://127.0.0.1:' . $port;
$token = $seller['botToken'];
$sign = static function (int $id) use ($token, $now): string {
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
    $status = isset($http_response_header[0]) ? (int) explode(' ', $http_response_header[0])[1] : 0;
    return [$status, json_decode((string) $raw, true)];
};
try {
    [$status, $brand] = $http('GET', '/api/checkout-draft.php?channel=seller&view=brand', null, $sign(420001));
    checkReport($status === 200 && in_array('owner/report', $brand['obj']['workspace'] ?? [], true)
        && in_array('owner/expense', $brand['obj']['workspace'], true), 'Brand did not advertise report routes');
    [$status] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/report', 'phase' => 'read', 'context' => []], $sign(420002));
    checkReport($status === 403, 'Customer used the owner report');
    [$status, $httpReport] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/report', 'phase' => 'read', 'context' => ['days' => 7]], $sign(420001));
    checkReport($status === 200 && $httpReport['obj']['route'] === 'owner/report'
        && $httpReport['obj']['values']['t6'] === '۲۵۰٬۰۰۰', 'HTTP owner report failed');
    checkReport(str_contains($httpReport['obj']['values']['t13'], 'ریز رسیدها')
        && str_contains($httpReport['obj']['values']['t13'], 'ریز سفارش‌ها'),
        'Owner-visible notices hid receipt/order truncation gaps');
    $httpRef = '70000000-0000-4000-8000-000000000001';
    [$status, $httpReview] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/expense', 'phase' => 'review', 'context' => [],
            'intent' => 'biCheck', 'slot' => 'n18', 'reference' => $httpRef,
            'values' => ['biType' => 'other', 'biN' => '500', 'biRef' => 'http-1', 'biNote' => 'هزینهٔ HTTP']], $sign(420001));
    checkReport($status === 200 && isset($httpReview['obj']['token']), 'HTTP expense review failed');
    [$status, $httpCommit] = $http('POST', '/api/checkout-draft.php?channel=seller&workspace=1',
        ['route' => 'owner/expense', 'phase' => 'commit', 'context' => [], 'reference' => $httpRef,
            'token' => $httpReview['obj']['token']], $sign(420001));
    checkReport($status === 200 && str_contains($httpCommit['obj']['message'], 'ثبت شد'),
        'HTTP expense commit failed');
} finally {
    proc_terminate($server);
    proc_close($server);
}

echo "Owner report passed: period sales, cost final/estimated, expense allocation, management sale separation, collections, wallet reconciliation, active services, problem orders and receipts, status filters, tenant isolation and HTTP workspace.\n";
