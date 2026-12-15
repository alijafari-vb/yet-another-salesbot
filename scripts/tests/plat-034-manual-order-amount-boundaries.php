<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Payments\Fulfillment\Store;

require_once __DIR__ . '/exp-041-manual-sales-workspace.php';

$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
workspaceCheck(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=\d+;)?dbname=faoxima_plat_034_manual_order_amount_boundaries(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn) === 1,
    'Use a fresh disposable loopback database for PLAT-034');
$pdo = new WorkspaceFixtureDb($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
workspaceSeed($pdo);
People::install($pdo);
$owner = People::createPerson($pdo, 'Synthetic subscription owner');
$debtor = People::createPerson($pdo, 'Synthetic historical debtor');
People::linkSubscription($pdo, MANUAL_KNOWN, $owner, 'fixture');
$pdo->exec('CREATE TABLE wallet_ledger (id BIGINT PRIMARY KEY, amount BIGINT NOT NULL)');
$pdo->exec('INSERT INTO wallet_ledger VALUES (1,123)');
$pdo->exec('CREATE TABLE Payment_report (id BIGINT PRIMARY KEY, payment_Status VARCHAR(30))');
$pdo->exec("INSERT INTO Payment_report VALUES (1,'synthetic')");

$zero = 'ab00000000000001';
$signedOrder = 'ab00000000000002';
$aboveOrder = 'ab00000000000003';
$unsignedOrder = 'ab00000000000004';
$signed = '9223372036854775807';
$above = '9223372036854775808';
$unsigned = '18446744073709551615';

foreach ([null, false, 1.0, -1, '', '00', ' 0', '-0', '+5', '12e0', "123\n", $above, $unsigned, str_repeat('9', 4096), []] as $invalid) {
    workspaceCheck(ManualSales::settlementAmount($invalid) === null, 'Reject invalid/nonrepresentable stored amount shape');
}
foreach ([0, '0', 120000, '120000', $signed] as $valid) {
    workspaceCheck(ManualSales::settlementAmount($valid) === (int) $valid, 'Preserve representable exact amount');
}
workspaceCheck(ManualSales::formatAmount('36893488147419103230') === '36,893,488,147,419,103,230'
    && ManualSales::formatAmount('-9223372036854775808') === '-9,223,372,036,854,775,808'
    && ManualSales::formatAmount('1e4') === 'نامشخص', 'Exact signed and aggregate display without conversion');

$seed = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at,paid_at,payment_revision)
    VALUES (?,?,'101','w1','موقعیت آزمایشی','known-fixture',1,30,?,2,'delivered',100,100,?,?)");
$receipt = $pdo->prepare("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
    VALUES (?,1,'101',100,'received',?,'Retained fixture receipt')");
foreach ([[$zero, '0', null], [$signedOrder, $signed, null], [$aboveOrder, $above, null], [$unsignedOrder, $unsigned, 100]] as [$id, $amount, $paidAt]) {
    $seed->execute([$id, MANUAL_KNOWN, $amount, $paidAt, $paidAt === null ? 0 : 1]);
    People::linkOrderDebtor($pdo, $id, MANUAL_KNOWN, $debtor, 'fixture');
}
$receipt->execute([$unsignedOrder, $signed]);
$pdo->prepare("INSERT INTO admin_manual_sale_price VALUES (?,2,'101',101,0,?,'Retained full-range evidence')")
    ->execute([$unsignedOrder, $unsigned]);
$pdo->prepare("INSERT INTO admin_manual_sale_price VALUES (?,3,'101',102,?,0,'Retained negative delta evidence')")
    ->execute([$unsignedOrder, $unsigned]);
$pdo->prepare('UPDATE admin_manual_sale SET payment_revision=3 WHERE id=?')->execute([$unsignedOrder]);

$snapshot = static function () use ($pdo): array {
    $rows = [];
    foreach (['admin_manual_sale' => 'id', 'admin_manual_sale_payment' => 'id', 'admin_manual_sale_price' => 'sale_id, revision',
        'admin_manual_subscription' => 'id', 'admin_manual_person' => 'id', 'admin_manual_subscription_person' => 'subscription_id',
        'admin_manual_order_debtor' => 'order_id', 'invoice' => 'id_invoice', 'wallet_ledger' => 'id', 'Payment_report' => 'id'] as $table => $by) {
        $rows[$table] = $pdo->query("SELECT * FROM $table ORDER BY $by")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $rows;
};
$deny = static function (callable $call, string $test) use ($pdo): void {
    $pdo->sql = [];
    try {
        $call();
        throw new RuntimeException($test . ' allowed an unrepresentable financial effect');
    } catch (InvalidArgumentException $expected) {
        workspaceCheck($expected->getMessage() === ManualSales::AMOUNT_REVIEW_REQUIRED && !$pdo->inTransaction(), $test);
        workspaceCheck(count($pdo->sql) === 1 && str_starts_with($pdo->sql[0], 'SELECT ')
            && str_ends_with($pdo->sql[0], 'FOR UPDATE'), 'Denial needs one locking read and no mutating statement');
    }
};
$before = $snapshot();
foreach ([[$aboveOrder, 0, true], [$unsignedOrder, 3, false]] as [$id, $revision, $pay]) {
    $deny(static fn () => ManualSales::changePayment($pdo, $id, '102', $revision, $pay, 'Boundary payment'), 'Payment or reverse rejected');
    $deny(static fn () => ManualSales::changePayment($pdo, $id, '102', $revision, !$pay, 'Boundary no-op'), 'Unsupported repeat rejected');
    $deny(static fn () => ManualSales::changeAmount($pdo, $id, '102', $revision, 900, 'Boundary correction'), 'Correction rejected');
}
try {
    // The adjacent recovery writer receives the lossy legacy int. The shared receipt insert must still refuse it.
    Store::tx($pdo, static function () use ($pdo, $aboveOrder): void {
        $pdo->prepare("UPDATE admin_manual_sale SET evidence='fixture-pending-effect' WHERE id=?")->execute([$aboveOrder]);
        ManualSales::writePayment($pdo, $aboveOrder, '102', 1, PHP_INT_MAX, 101, true, 'Sandbox adjacent negative control');
    });
    throw new RuntimeException('Adjacent writer accepted saturated amount');
} catch (InvalidArgumentException $expected) {
    workspaceCheck($expected->getMessage() === ManualSales::AMOUNT_REVIEW_REQUIRED, 'Shared writer refused saturated amount');
}
workspaceCheck($snapshot() === $before, 'Rejected requests leave order, audit, person, wallet, invoice and subscription bytes unchanged');

$history = ManualSales::history($pdo, $unsignedOrder);
workspaceCheck(array_map('strval', array_column($history, 'amount')) === ['-' . $unsigned, $unsigned, $signed],
    'Historical price deltas and retained receipt read without signed wraparound');
$detail = People::dossierOrderHistory($pdo, $debtor, $unsignedOrder);
workspaceCheck(array_column($detail['events'], 'amount') === ['-' . $unsigned, $unsigned, $signed]
    && $detail['order']['ledger']['paid'] === $unsigned && People::dossierOrderHistory($pdo, $owner, $unsignedOrder) === null,
    'Exact decimal history and paid balance are scoped to the historical debtor');
workspaceCheck(array_column($detail['events'], 'old_amount') === [$unsigned, '0', null]
    && array_column($detail['events'], 'new_amount') === ['0', $unsigned, null]
    && People::dossierOrderHistory($pdo, $debtor, $unsignedOrder, 1) === ['order' => $detail['order'], 'events' => [], 'more' => false],
    'Price audit columns and the empty tail retain the exact order snapshot');
$outstanding = array_column(ManualSales::subscriptionOrders($pdo, MANUAL_KNOWN, filter: 'outstanding')['rows'], 'ledger', 'id');
workspaceCheck($outstanding[$aboveOrder]['outstanding'] === $above && $outstanding[$signedOrder]['outstanding'] === $signed
    && !isset($outstanding[$zero]) && !isset($outstanding[$unsignedOrder]), 'Outstanding filter retains full decimal amounts and excludes zero and paid orders');
workspaceCheck(ManualSales::orderLedger(['state' => 'delivered', 'amount' => '18446744073709551616'])['basis'] === 'unverified',
    'Read projection fails closed for an amount beyond the recorded unsigned range');
$dossier = People::dossier($pdo, $debtor);
workspaceCheck(ManualSales::recordedPayment(ManualSales::find($pdo, $unsignedOrder)) === 'دریافت ثبت‌شده'
    && !ManualSales::shouldRecordInitialReceipt(ManualSales::find($pdo, $unsignedOrder)),
    'Previously recorded payment remains visible independently of representability');
workspaceCheck($dossier['settlement_review_orders'] === 2
    && $dossier['active']['booked'] === '36893488147419103230'
    && $dossier['active']['paid'] === $unsigned && $dossier['active']['outstanding'] === $unsigned
    && People::dossier($pdo, $owner)['settlement_review_orders'] === 0, 'Full range exact totals scoped to the historical debtor');

workspaceCheck(ManualSales::changePayment($pdo, $zero, '102', 0, true)['payment_revision'] === 0
    && ManualSales::history($pdo, $zero) === [], 'Existing free mutation is a no-op');
ManualSales::changePayment($pdo, $signedOrder, '102', 0, true, 'Signed maximum receipt');
try {
    ManualSales::changePayment($pdo, $signedOrder, '102', 0, false, 'Stale reversal');
    throw new RuntimeException('Stale reversal accepted');
} catch (InvalidArgumentException $expected) {
    workspaceCheck($expected->getMessage() !== ManualSales::AMOUNT_REVIEW_REQUIRED, 'Revision rejection keeps its existing reason');
}
ManualSales::changePayment($pdo, $signedOrder, '102', 1, false, 'Signed maximum reversal');
ManualSales::changePayment($pdo, $signedOrder, '102', 2, true, 'Signed maximum paid again');
$after = ManualSales::changeAmount($pdo, $signedOrder, '102', 3, 900, 'Accepted amount correction');
$events = ManualSales::history($pdo, $signedOrder);
workspaceCheck((int) $after['payment_revision'] === 5 && (string) $after['amount'] === '900' && $after['paid_at'] === null
    && array_column($events, 'action') === ['price', 'reversed', 'received', 'reversed', 'received']
    && array_map('strval', array_column(array_slice($events, 1), 'amount')) === ['-' . $signed, $signed, '-' . $signed, $signed]
    && (string) $events[0]['old_amount'] === $signed && $events[0]['reason'] === 'Accepted amount correction',
    'Exact positive signed maximum, receipt, reversal, and bounded new amount with exact correction history');
$final = $snapshot();
foreach (['admin_manual_subscription', 'admin_manual_person', 'admin_manual_subscription_person', 'admin_manual_order_debtor',
    'invoice', 'wallet_ledger', 'Payment_report'] as $table) {
    workspaceCheck($final[$table] === $before[$table], 'Normal finance cannot write into ' . $table);
}
printf("PLAT-034 native PHP %s / %s: exact validator, one SQL read per refusal, full-range history, adjacent writer rollback, signed maximum receive/reverse/correct, stale revision, and source parity passed.\n",
    PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
