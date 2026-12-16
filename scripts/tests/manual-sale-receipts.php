<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualReceiptControl as Control;
use Faoxima\Admin\Reporting\ManualReceiptReadiness;
use Faoxima\Admin\Reporting\ManualSaleReceipts as Receipts;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesDossier as Dossier;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema as PeopleSchema;
use Faoxima\Admin\Reporting\PanelReport;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function requireReceipt(bool $ok, string $description): void
{
    if (!$ok) {
        throw new RuntimeException($description);
    }
}

function rejectsReceipt(string $type, callable $action): void
{
    try {
        $action();
    } catch (Throwable $error) {
        if ($error instanceof $type) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $type.");
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
$raceOrder = 'd000000000000003';
if (($argv[1] ?? '') === 'pause-worker') {
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
    try {
        Control::setAccepting($pdo, false);
        echo "paused\n";
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) !== 1205) {
            throw $error;
        }
        echo "waiting\n";
    }
    exit;
}
if (($argv[1] ?? '') === 'worker') {
    $generation = Control::generation($pdo);
    echo "READY\n";
    flush();
    fgets(STDIN);
    try {
        Receipts::receive($pdo, $raceOrder, '101', $argv[2], 0, 80000, 'cash', 'Race receipt', $generation);
        echo "accepted\n";
    } catch (InvalidArgumentException $error) {
        echo "refused\n";
    }
    exit;
}

$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,bottype VARCHAR(32),user_info TEXT)');
ManualSales::install($pdo);
PeopleSchema::install($pdo);
// Match the old installer conversion on an existing legacy journal.
$pdo->exec('ALTER TABLE admin_manual_sale_payment CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
Receipts::install($pdo);
requireReceipt($pdo->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
    AND TABLE_NAME='admin_manual_sale_receipt' AND COLUMN_NAME='sale_id'")->fetchColumn() === 'utf8mb4_unicode_ci',
    'Receipt migration preserves the existing payment key collation');
Receipts::install($pdo);
requireReceipt(Control::generation($pdo) === null, 'A newly installed control starts paused');
Control::setAccepting($pdo, true);
$generation = Control::generation($pdo);
Receipts::install($pdo);
Control::setAccepting($pdo, true);
requireReceipt(is_string($generation) && Control::generation($pdo) === $generation, 'Setup and repeated resume preserve the active generation');

$debtor = 'b000000000000001';
$buyer = 'b000000000000002';
$sub = 'c000000000000001';
$order = 'd000000000000001';
$unproven = 'd000000000000002';
$pdo->exec("INSERT INTO admin_manual_person VALUES ('$debtor','Fixture debtor',1700000000),('$buyer','Fixture owner',1700000000)");
$pdo->exec("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at)
    VALUES ('$sub','r1','Fixture','receipt-fixture',1700000000)");
$pdo->exec("INSERT INTO admin_manual_subscription_person VALUES ('$sub','$buyer','101',1700000000)");
$add = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,paid_at,subscription_id)
    VALUES (?,'101','r1','Fixture','receipt-fixture',10,10,?,2,'delivered',UNIX_TIMESTAMP(),?,'$sub')");
$add->execute([$order, 780000, null]);
$add->execute([$unproven, 420000, 1700000200]);
$add->execute([$raceOrder, 100000, null]);
$bind = $pdo->prepare("INSERT INTO admin_manual_order_debtor VALUES (?,'$sub','$debtor','101',1700000000)");
$bind->execute([$order]);
$bind->execute([$unproven]);
rejectsReceipt(RuntimeException::class, fn () => Receipts::enable($pdo, $raceOrder));
rejectsReceipt(DomainException::class, fn () => Receipts::enable($pdo, $unproven));
$bind->execute([$raceOrder]);

Receipts::enable($pdo, $order);
Receipts::enable($pdo, $order);
Receipts::enable($pdo, $raceOrder);
$report = static fn (string $mode): int => (int) PanelReport::load($pdo, PanelReport::filters([
    'tab' => 'manual_sales', 'manual_view' => $mode,
]))['all']['net'];
$key = static fn (): string => bin2hex(random_bytes(16));
$first = $key();
requireReceipt(Receipts::receive($pdo, $order, '101', $first, 0, 300000, 'transfer', 'Bank reference', $generation), 'First partial receipt');
requireReceipt(!Receipts::receive($pdo, $order, '101', $first, 0, 300000, 'transfer', 'Bank reference', $generation), 'Exact retry is idempotent');
rejectsReceipt(InvalidArgumentException::class, fn () => Receipts::receive($pdo, $order, '101', $first, 0, 300001, 'transfer', 'Bank reference', $generation));
rejectsReceipt(InvalidArgumentException::class, fn () => Receipts::receive($pdo, $order, '101', $key(), 1, 480001, 'cash', 'Exceeds balance', $generation));
rejectsReceipt(InvalidArgumentException::class, fn () => ManualSales::changePayment($pdo, $order, '101', 1, true));
rejectsReceipt(InvalidArgumentException::class, fn () => ManualSales::changeAmount($pdo, $order, '101', 1, 800000, 'Would change billed amount'));
rejectsReceipt(InvalidArgumentException::class, fn () => ManualSales::deleteOrder($pdo, $order, 1));
rejectsReceipt(InvalidArgumentException::class, fn () => ManualSales::ensureRemovable($pdo, $sub));

$partial = ManualSales::find($pdo, $order);
$profile = Dossier::person($pdo, $debtor);
requireReceipt(ManualSales::status($partial) === 'دریافت جزئی' && ManualSales::collected($partial) === 300000
    && $partial['paid_at'] === null && $profile['totals']['outstanding'] === '580000'
    && Dossier::person($pdo, $buyer)['totals']['outstanding'] === '0'
    && (int) ManualSales::subscription($pdo, $sub)['debt'] === 580000
    && $report('unpaid') === 580000 && $report('collected') === 300000,
    'Order, historical debtor, subscription and reports agree. Legacy flag-only settlement remains a legacy display, not a posted receipt.');

Receipts::receive($pdo, $order, '101', $key(), 1, 480000, 'card', 'Remaining balance', $generation);
requireReceipt(ManualSales::find($pdo, $order)['paid_at'] !== null && $report('collected') === 780000, 'The final payment settles the order');
rejectsReceipt(InvalidArgumentException::class, fn () => Receipts::reverse($pdo, $raceOrder, '101', $key(), 0, 1, 'Wrong order', $generation));
$reverse = $key();
requireReceipt(Receipts::reverse($pdo, $order, '102', $reverse, 2, 1, 'Reverse first receipt', $generation)
    && !Receipts::reverse($pdo, $order, '102', $reverse, 2, 1, 'Reverse first receipt', $generation), 'Specific reversal and exact retry');
rejectsReceipt(InvalidArgumentException::class, fn () => Receipts::reverse($pdo, $order, '102', $key(), 3, 1, 'Duplicate reversal', $generation));
$history = ManualSales::history($pdo, $order, withReceipts: true);
requireReceipt((int) $history[0]['amount'] === -300000 && (int) $history[0]['reverses_revision'] === 1
    && $history[0]['method'] === 'transfer' && (int) $history[1]['reversible'] === 1 && (int) $history[2]['reversible'] === 0,
    'History keeps the receipt, selected reversal and method');
requireReceipt(ManualSales::find($pdo, $order)['paid_at'] === null && $report('unpaid') === 400000, 'Reversal reopens only the specified amount');

$pdo->exec("CREATE TRIGGER reject_fixture_receipt BEFORE INSERT ON admin_manual_sale_receipt
    FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture receipt write failed'");
rejectsReceipt(PDOException::class, fn () => Receipts::receive($pdo, $order, '101', $key(), 3, 100000, 'cash', 'Rollback fixture', $generation));
$pdo->exec('DROP TRIGGER reject_fixture_receipt');
requireReceipt((int) ManualSales::find($pdo, $order)['payment_revision'] === 3 && $report('collected') === 480000,
    'Failure after appending the journal rolls back the journal and the running balance');

$pdo->beginTransaction();
try {
    requireReceipt(Control::generation($pdo, true) === $generation, 'In-flight writers hold a shared control lock');
    $process = proc_open([PHP_BINARY, __FILE__, 'pause-worker'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    requireReceipt(is_resource($process), 'Start independent pause worker');
    fclose($pipes[0]);
    $state = trim(stream_get_contents($pipes[1]));
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    requireReceipt(proc_close($process) === 0 && $state === 'waiting', 'Pause waits for the writer lock. ' . $error);
} finally {
    $pdo->commit();
}
Control::setAccepting($pdo, false);
Control::setAccepting($pdo, false);
requireReceipt(Control::generation($pdo) === null && $report('collected') === 480000, 'Paused control preserves reads');
requireReceipt(!Receipts::receive($pdo, $order, '101', $first, 0, 300000, 'transfer', 'Bank reference', $generation),
    'An exact retry of a committed receipt is acknowledged during pause');
rejectsReceipt(InvalidArgumentException::class, fn () => Receipts::receive($pdo, $order, '101', $key(), 3, 100000, 'cash', 'Paused form', $generation));
rejectsReceipt(InvalidArgumentException::class, fn () => Receipts::reverse($pdo, $order, '102', $key(), 3, 2, 'Paused reversal', $generation));
rejectsReceipt(InvalidArgumentException::class, fn () => Receipts::enable($pdo, $raceOrder));
Control::setAccepting($pdo, true);
$newGeneration = Control::generation($pdo);
requireReceipt(is_string($newGeneration) && $newGeneration !== $generation, 'Resume rotates the write generation');
rejectsReceipt(InvalidArgumentException::class, fn () => Receipts::receive($pdo, $order, '101', $key(), 3, 100000, 'cash', 'Stale form', $generation));
requireReceipt((int) ManualSales::find($pdo, $order)['payment_revision'] === 3 && $report('collected') === 480000,
    'Paused and pre-resume forms add no events');

$workers = [];
foreach ([1, 2] as $_) {
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $key()], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    requireReceipt(is_resource($process) && trim(fgets($pipes[1])) === 'READY', 'Both workers start with the same revision');
    $workers[] = [$process, $pipes];
}
foreach ($workers as [, $pipes]) {
    fwrite($pipes[0], "GO\n");
    fclose($pipes[0]);
}
$outcomes = [];
foreach ($workers as [$process, $pipes]) {
    $outcomes[] = trim(stream_get_contents($pipes[1]));
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    requireReceipt(proc_close($process) === 0, $error);
}
sort($outcomes);
requireReceipt($outcomes === ['accepted', 'refused'] && ManualSales::collected(ManualSales::find($pdo, $raceOrder)) === 80000
    && $report('unpaid') === 320000 && $report('collected') === 560000, 'Competing receipts cannot oversettle or double-count');
$readiness = ManualReceiptReadiness::inspect($pdo);
$complete = ManualReceiptReadiness::inspectAll($pdo, 1);
requireReceipt($complete['pages'] === $readiness['checked'] && $complete['managed_totals'] === $readiness['managed_totals']
    && $complete['managed_verified'] === $readiness['managed_verified'] && $complete['blocked_total'] === count($readiness['blocked']),
    'Complete audit preserves managed receipt totals across page boundaries');
requireReceipt($readiness['managed'] === 2 && $readiness['managed_verified'] === 2 && $readiness['managed_totals'] === [
    'booked' => '880000', 'collected' => '560000', 'outstanding' => '320000',
] && $readiness['blocked'] === [
    ['order' => $unproven, 'reason' => 'legacy_settlement_without_receipt'],
], 'Audit independently reconstructs managed receipts and keeps flag-only settlements separate');
$pdo->exec("UPDATE admin_manual_sale SET received_amount=479999 WHERE id='$order'");
$drift = ManualReceiptReadiness::inspect($pdo);
requireReceipt($drift['managed_verified'] === 1 && $drift['eligible'] === 0
    && in_array(['order' => $order, 'reason' => 'managed_receipt_projection_mismatch'], $drift['blocked'], true),
    'Managed balance drift is detected and excluded from verified totals');
$pdo->exec("UPDATE admin_manual_sale SET received_amount=NULL WHERE id='$order'");
$drift = ManualReceiptReadiness::inspect($pdo);
requireReceipt(in_array(['order' => $order, 'reason' => 'managed_receipt_mode_missing'], $drift['blocked'], true),
    'Receipt metadata cannot disappear into the legacy cohort if the order marker is lost');
$pdo->exec("UPDATE admin_manual_sale SET received_amount=480000 WHERE id='$order'");
$pdo->exec("UPDATE admin_manual_sale_receipt SET method='cash' WHERE sale_id='$order' AND revision=3");
$drift = ManualReceiptReadiness::inspect($pdo);
requireReceipt(in_array(['order' => $order, 'reason' => 'managed_receipt_reversal_invalid'], $drift['blocked'], true),
    'A reversal with mismatched receipt metadata fails reconciliation');

echo "M01.5c receipts: pause drain, read-only totals, replay, stale generation, reversal, concurrency and managed reconciliation passed.\n";
