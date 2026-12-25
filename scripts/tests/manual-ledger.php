<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualLedgerSchema;
use Faoxima\Admin\Reporting\ManualPeople;
use Faoxima\Admin\Reporting\ManualReceiptControl;
use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSaleReceipts;
use Faoxima\Admin\Reporting\ManualSaleService;
use Faoxima\Admin\Reporting\ManualSalesAssignments;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesWeb;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkLedger(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

function rejectsLedger(string $class, callable $action): void
{
    try {
        $action();
    } catch (Throwable $error) {
        if ($error instanceof $class) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $class.");
}

function runLockedLedgerWorkers(PDO $pdo, string $personId, array $workerCalls): array
{
    $pdo->beginTransaction();
    try {
        $lock = $pdo->prepare('SELECT id FROM admin_manual_person WHERE id=? FOR UPDATE');
        $lock->execute([$personId]);
        checkLedger($lock->fetchColumn() !== false, 'Coordinator locked the person row');
        $workers = [];
        foreach ($workerCalls as $index => $args) {
            $process = proc_open([PHP_BINARY, __FILE__, ...$args],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            checkLedger(is_resource($process), 'Start ledger concurrency worker');
            fclose($pipes[0]);
            stream_set_timeout($pipes[1], 5);
            $ready = fgets($pipes[1]);
            checkLedger(is_string($ready) && trim($ready) === 'READY', 'Ledger concurrency worker started. ' . (string) $ready);
            $workers[] = [$process, $pipes];
            if ($index === 0) {
                usleep(150000);
            }
        }
        usleep(250000);
        $pdo->commit();
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $error;
    }
    $results = [];
    foreach ($workers as [$process, $pipes]) {
        $out = trim(stream_get_contents($pipes[1]));
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        checkLedger($code === 0 && $out !== '', 'Ledger concurrency worker finished. ' . $err . ' ' . $out);
        $decoded = json_decode($out, true);
        checkLedger(is_array($decoded), 'Ledger concurrency worker returned JSON. ' . $out . ' ' . $err);
        $results[] = $decoded;
    }
    return $results;
}

final class CountingPDO extends PDO
{
    public int $statements = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements++;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->statements++;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.');
$user = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
$password = getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '';

if (in_array($argv[1] ?? '', ['pay-worker', 'adjust-worker', 'reverse-worker', 'delete-order-worker', 'delete-sub-worker'], true)) {
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=10');
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    try {
        $mode = $argv[1];
        if ($mode === 'pay-worker') {
            [$personId, $amount, $key] = array_slice($argv, 2, 3);
            $result = ManualSaleService::recordPayment($pdo, '10', $personId, (int) $amount, $key);
            $out = ['ok' => true, 'created' => $result['created'], 'credit' => $result['credit']];
        } elseif ($mode === 'adjust-worker') {
            [$personId, $kind, $amount, $key] = array_slice($argv, 2, 4);
            $result = ManualSaleService::adjust($pdo, '10', $personId, $kind, (int) $amount, 'تست هم‌زمانی', $key, false);
            $out = ['ok' => true, 'created' => $result['created'], 'balance' => $result['balance']];
        } elseif ($mode === 'reverse-worker') {
            [$paymentId, $key] = array_slice($argv, 2, 2);
            $result = ManualSaleService::reversePayment($pdo, '10', $paymentId, $key, 'برگشت هم‌زمانی');
            $out = ['ok' => true, 'created' => $result['created']];
        } elseif ($mode === 'delete-order-worker') {
            [$orderId, $key] = array_slice($argv, 2, 2);
            $result = ManualSaleService::deleteOrder($pdo, $orderId, '10', $key, 'حذف هم‌زمان');
            $out = ['ok' => true, 'state' => $result['order']['state'] ?? null];
        } else {
            [$subscriptionId] = array_slice($argv, 2, 1);
            ManualSaleService::deleteSubscription($pdo, $subscriptionId, null, '10', 'حذف هم‌زمان');
            $out = ['ok' => true];
        }
    } catch (Throwable $error) {
        $out = ['ok' => false, 'class' => $error::class, 'message' => $error->getMessage()];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

if (($argv[1] ?? '') === 'transfer-retry-worker') {
    [$subId, $toPerson, $key] = array_slice($argv, 2, 3);
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=10');
    $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    fwrite(STDOUT, "READY\n");
    fflush(STDOUT);
    try {
        $result = ManualPeople::transferSubscription($pdo, $subId, $toPerson, '10', 'تست تغییر مالک هنگام قفل', $key);
        $out = ['ok' => true, 'changed' => $result['changed'], 'previous_person_id' => $result['previous_person_id'],
            'person_id' => $result['person_id']];
    } catch (Throwable $error) {
        $out = ['ok' => false, 'class' => $error::class, 'message' => $error->getMessage()];
    }
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    exit(0);
}

if (($argv[1] ?? '') === 'transfer-worker') {
    [$worker, $subA, $subB, $personA, $personB] = array_slice($argv, 2, 6);
    $pdo = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=10');
    for ($i = 0; $i < 6; $i++) {
        if ($worker === '1') {
            [$sub, $from, $to] = $i % 2 === 0 ? [$subA, $personA, $personB] : [$subA, $personB, $personA];
        } else {
            [$sub, $from, $to] = $i % 2 === 0 ? [$subB, $personB, $personA] : [$subB, $personA, $personB];
        }
        ManualPeople::transferSubscription($pdo, $sub, $to, '101', 'transfer race', 'worker-' . $worker . '-' . $i);
    }
    echo "DONE\n";
    exit(0);
}

$pdo = new CountingPDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,bottype VARCHAR(32),user_info TEXT)');
ManualSales::install($pdo);
ManualLedgerSchema::install($pdo);
ManualLedgerSchema::install($pdo);
checkLedger(ManualLedgerSchema::ready($pdo) && !ManualLedger::active($pdo), 'Ledger schema installs idempotently and waits for migration');
$empty = \Faoxima\Admin\Reporting\ManualSalesMigration::run($pdo, true);
checkLedger($empty['ok'] && !$empty['committed'], 'Empty dry-run is clean');
$empty = \Faoxima\Admin\Reporting\ManualSalesMigration::run($pdo, false);
checkLedger($empty['ok'] && $empty['committed'] && ManualLedger::active($pdo), 'Empty migration activates ledger');

$now = time();
$subSeq = 1;
$orderSeq = 1;
$nextSub = static function () use (&$subSeq): string { return sprintf('c%015x', $subSeq++); };
$nextOrder = static function () use (&$orderSeq): string { return sprintf('d%015x', $orderSeq++); };
$addSubscription = static function (string $id, string $username, ?string $person) use ($pdo, $now): void {
    $pdo->prepare('INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at,person_id)
        VALUES (?,?,?,?,?,?)')->execute([$id, 'r1', 'Fixture', $username, $now, $person]);
};
$addOrder = static function (string $id, string $sub, ?string $person, int $amount, string $state = 'delivered', int $deliveredAt = 0, string $kind = 'sale') use ($pdo, $now): void {
    $pdo->prepare('INSERT INTO admin_manual_sale (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,
        state,created_at,delivery_at,subscription_id,order_kind,person_id) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
        ->execute([$id, '10', 'r1', 'Fixture', 'user-' . substr($id, -4), 10, 30, $amount, 0, $state, $now,
            $deliveredAt ?: ($state === 'delivered' ? $now : null), $sub, $kind, $person]);
};

// Persian normalization, homonyms and search without N+1.
$personA = ManualPeople::create($pdo, 'علي رضايي ۱۲۳', '10', 'create-a');
checkLedger($personA['normalized_name'] === 'علی رضایی 123', 'Persian letters and digits are normalized');
$personA2 = ManualPeople::create($pdo, 'علی رضایی 123', '10');
checkLedger($personA2['id'] !== $personA['id'], 'Homonyms stay distinct and are never merged');
checkLedger(ManualPeople::create($pdo, 'علي رضايي ۱۲۳', '10', 'create-a')['id'] === $personA['id'], 'Repeated create key is idempotent');
$similar = ManualPeople::similar($pdo, 'علی رضایی ۱۲۳');
checkLedger(count($similar) === 2, 'Similar names produce a warning list');
$personB = ManualPeople::create($pdo, 'مشتری دوم', '10');
$personC = ManualPeople::create($pdo, 'مشتری سوم', '10');
checkLedger(count(ManualPeople::directory($pdo, 'علي', 'all', 'name')['items']) === 2
    && count(ManualPeople::directory($pdo, '123', 'all', 'name')['items']) === 2,
    'Persian search matches normalized spellings and digits');
$pdo->statements = 0;
$page = ManualPeople::directory($pdo, '', 'all', 'debt', 1, 8);
checkLedger(count($page['items']) === 4 && $pdo->statements <= 3, 'People directory uses a constant number of queries (no N+1)');

// Charge only on delivered order, once, with idempotency.
$subA = $nextSub();
$addSubscription($subA, 'alpha', $personA['id']);
$orderA1 = $nextOrder();
$addOrder($orderA1, $subA, $personA['id'], 100000, 'delivered', $now - 100);
$orderReview = $nextOrder();
$addOrder($orderReview, $subA, $personA['id'], 50000, 'review');
rejectsLedger(InvalidArgumentException::class, fn () => ManualLedger::charge($pdo, $orderReview, $personA['id'], 50000, '10', 'charge-review'));
checkLedger(ManualLedger::balance($pdo, $personA['id']) === 0, 'Undelivered order never charges');
$charged = ManualLedger::charge($pdo, $orderA1, $personA['id'], 100000, '10', 'charge-a1');
checkLedger($charged['created'] && ManualLedger::balance($pdo, $personA['id']) === 100000, 'Delivered order charges once');
$retry = ManualLedger::charge($pdo, $orderA1, $personA['id'], 100000, '10', 'charge-a1');
checkLedger(!$retry['created'] && ManualLedger::balance($pdo, $personA['id']) === 100000, 'Same idem key is idempotent');
rejectsLedger(InvalidArgumentException::class, fn () => ManualLedger::charge($pdo, $orderA1, $personA['id'], 100000, '10', 'charge-a1-other'));
checkLedger(ManualLedger::balance($pdo, $personA['id']) === 100000, 'A second charge for the same order is rejected');

// FIFO and explicit allocations with derived order status.
$orderA2 = $nextOrder();
$addOrder($orderA2, $subA, $personA['id'], 40000, 'delivered', $now - 50);
ManualLedger::charge($pdo, $orderA2, $personA['id'], 40000, '10', 'charge-a2');
$pdo->prepare("UPDATE admin_manual_sale SET delivery_at=? WHERE id=?")->execute([$now - 200, $orderA2]);
// orderA2 now older than orderA1 in delivery order.
$payFifo = ManualSaleService::recordPayment($pdo, '10', $personA['id'], 60000, 'pay-fifo');
checkLedger($payFifo['created'] && count($payFifo['allocations']) === 2
    && (int) $payFifo['allocations'][0]['amount'] === 40000
    && $payFifo['allocations'][0]['order_id'] === $orderA2
    && (int) $payFifo['allocations'][1]['amount'] === 20000
    && $payFifo['allocations'][1]['order_id'] === $orderA1, 'FIFO allocates the oldest open delivered order first');
$orderA2Row = ManualSales::find($pdo, $orderA2);
checkLedger(ManualLedger::orderStatus($pdo, $orderA2Row) === 'paid'
    && ManualLedger::orderStatus($pdo, ManualSales::find($pdo, $orderA1)) === 'partial'
    && ManualLedger::balance($pdo, $personA['id']) === 80000,
    'Order status is derived from allocations');
$orderA3 = $nextOrder();
$addOrder($orderA3, $subA, $personA['id'], 30000, 'delivered', $now);
ManualLedger::charge($pdo, $orderA3, $personA['id'], 30000, '10', 'charge-a3');
$explicit = ManualSaleService::recordPayment($pdo, '10', $personA['id'], 20000, 'pay-explicit', $orderA3, 'explicit ref');
checkLedger(count($explicit['allocations']) === 1 && $explicit['allocations'][0]['order_id'] === $orderA3
    && ManualLedger::orderStatus($pdo, ManualSales::find($pdo, $orderA3)) === 'partial'
    && ManualLedger::balance($pdo, $personA['id']) === 90000,
    'Explicit order reference allocates that order');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::recordPayment($pdo, '10', $personB['id'], 1000, 'pay-wrong', $orderA3));
$over = ManualSaleService::recordPayment($pdo, '10', $personA['id'], 200000, 'pay-over', $orderA1);
checkLedger((int) $over['credit'] > 0 && ManualLedger::balance($pdo, $personA['id']) < 0
    && ManualPeople::person($pdo, $personA['id'])['creditor'],
    'Overpayment becomes person credit (negative debt)');
$creditBefore = ManualLedger::balance($pdo, $personA['id']);
$paymentId = $payFifo['ledger']['id'];
$reversal = ManualSaleService::reversePayment($pdo, '10', $paymentId, 'rev-fifo', 'برگشت آزمایشی');
checkLedger($reversal['created'] && ManualLedger::balance($pdo, $personA['id']) === $creditBefore + 60000,
    'Payment reversal restores the person balance');
checkLedger(ManualLedger::orderStatus($pdo, ManualSales::find($pdo, $orderA2)) === 'unpaid',
    'Payment reversal reopens the order status');
checkLedger(ManualLedger::orderAllocated($pdo, $orderA2) === 0, 'Reversal writes compensating allocation rows');
$reversalRetry = ManualSaleService::reversePayment($pdo, '10', $paymentId, 'rev-fifo', 'برگشت آزمایشی');
checkLedger(!$reversalRetry['created'] && ManualLedger::balance($pdo, $personA['id']) === $creditBefore + 60000,
    'Repeated reversal callback is idempotent');

// Manual adjustments with creditor confirmation.
$adjustBalance = ManualLedger::balance($pdo, $personB['id']);
$inc = ManualSaleService::adjust($pdo, '10', $personB['id'], 'manual_increase', 50000, 'بدهی اولیه', 'adj-inc-1');
checkLedger($inc['created'] && $inc['balance'] === 50000 && !$inc['creditor'], 'Manual increase adds debt with reason');
checkLedger(!ManualSaleService::adjust($pdo, '10', $personB['id'], 'manual_increase', 50000, 'بدهی اولیه', 'adj-inc-1')['created'],
    'Repeated adjustment is idempotent');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::adjust($pdo, '10', $personB['id'], 'manual_decrease', 80000, 'تخفیف', 'adj-dec-no'));
checkLedger(ManualLedger::balance($pdo, $personB['id']) === 50000, 'Creditor decrease is rejected without explicit confirmation');
$dec = ManualSaleService::adjust($pdo, '10', $personB['id'], 'manual_decrease', 80000, 'تخفیف', 'adj-dec-yes', true);
checkLedger($dec['created'] && $dec['balance'] === -30000 && $dec['creditor'], 'Confirmed decrease creates creditor label');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::adjust($pdo, '10', $personB['id'], 'manual_increase', 1000, '', 'adj-no-reason'));

// Price correction writes only the difference.
$subB = $nextSub();
$addSubscription($subB, 'beta', $personB['id']);
$orderB1 = $nextOrder();
$addOrder($orderB1, $subB, $personB['id'], 80000, 'delivered', $now);
ManualLedger::charge($pdo, $orderB1, $personB['id'], 80000, '10', 'charge-b1');
$balanceBeforePrice = ManualLedger::balance($pdo, $personB['id']);
$priceUp = ManualSaleService::changePrice($pdo, '10', $orderB1, 100000, 'اصلاح قیمت', 'price-1');
checkLedger($priceUp['created'] && $priceUp['ledger']['kind'] === 'manual_increase'
    && (int) $priceUp['ledger']['amount'] === 20000 && ManualLedger::balance($pdo, $personB['id']) === $balanceBeforePrice + 20000,
    'Price increase records only the positive difference');
$priceDown = ManualSaleService::changePrice($pdo, '10', $orderB1, 70000, 'تخفیف قیمت', 'price-2');
checkLedger($priceDown['created'] && $priceDown['ledger']['kind'] === 'manual_decrease'
    && (int) $priceDown['ledger']['amount'] === -30000
    && ManualLedger::balance($pdo, $personB['id']) === $balanceBeforePrice - 10000,
    'Price decrease records only the negative difference');
checkLedger(!ManualSaleService::changePrice($pdo, '10', $orderB1, 70000, 'تخفیف قیمت', 'price-2')['created'],
    'Price retry is idempotent');

// Order deletion reverses charge and adjustments, never doubles.
$orderB2 = $nextOrder();
$addOrder($orderB2, $subB, $personB['id'], 45000, 'delivered', $now);
ManualLedger::charge($pdo, $orderB2, $personB['id'], 45000, '10', 'charge-b2');
$balanceWithB2 = ManualLedger::balance($pdo, $personB['id']);
$deleted = ManualSaleService::deleteOrder($pdo, $orderB2, '10', 'delete-1', 'حذف آزمایشی');
checkLedger($deleted['order']['state'] === 'deleted' && ManualLedger::balance($pdo, $personB['id']) === $balanceWithB2 - 45000,
    'Deleting an order posts charge_reversal');
$deletedAgain = ManualSaleService::deleteOrder($pdo, $orderB2, '10', 'delete-1', 'حذف آزمایشی');
checkLedger($deletedAgain['reversed'] === [] && ManualLedger::balance($pdo, $personB['id']) === $balanceWithB2 - 45000,
    'Repeated order deletion never adds a second reversal');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::deleteOrder($pdo, $orderReview, '10', 'delete-review'));
$directDeleteBalance = ManualLedger::balance($pdo, $personA['id']);
rejectsLedger(InvalidArgumentException::class, fn () => ManualSales::deleteOrder($pdo, $orderA1, 0));
checkLedger(ManualSales::find($pdo, $orderA1)['state'] === 'delivered'
    && ManualLedger::balance($pdo, $personA['id']) === $directDeleteBalance,
    'Direct legacy order deletion stays blocked after ledger migration and changes nothing');

// Paid-order deletion and under-allocation price cuts require explicit creditor confirmation.
$personD = ManualPeople::create($pdo, 'مشتری تأیید بستانکار', '10');
$subD = $nextSub();
$addSubscription($subD, 'paid-order', $personD['id']);
$orderD = $nextOrder();
$addOrder($orderD, $subD, $personD['id'], 60000, 'delivered', $now);
ManualLedger::charge($pdo, $orderD, $personD['id'], 60000, '10', 'charge-paid-d');
ManualSaleService::recordPayment($pdo, '10', $personD['id'], 60000, 'pay-paid-d', $orderD, 'full payment');
checkLedger(ManualLedger::orderAllocated($pdo, $orderD) === 60000 && ManualLedger::balance($pdo, $personD['id']) === 0,
    'Paid order fixture is fully allocated');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::changePrice($pdo, '10', $orderD, 50000, 'تخفیف', 'price-underpaid-d'));
checkLedger((int) ManualSales::find($pdo, $orderD)['amount'] === 60000 && ManualLedger::balance($pdo, $personD['id']) === 0,
    'Price below allocated payments is rejected without explicit creditor confirmation');
$priceConfirmed = ManualSaleService::changePrice($pdo, '10', $orderD, 50000, 'تخفیف', 'price-underpaid-d', true);
checkLedger($priceConfirmed['created'] && (int) $priceConfirmed['order']['amount'] === 50000
    && ManualLedger::balance($pdo, $personD['id']) === -10000 && ManualPeople::person($pdo, $personD['id'])['creditor'],
    'Confirmed price cut below allocated payments records a creditor balance');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::deleteOrder($pdo, $orderD, '10', 'delete-paid-d', 'حذف'));
checkLedger(ManualSales::find($pdo, $orderD)['state'] === 'delivered' && ManualLedger::balance($pdo, $personD['id']) === -10000,
    'Deleting a paid order is rejected without explicit creditor confirmation');
$deletedPaid = ManualSaleService::deleteOrder($pdo, $orderD, '10', 'delete-paid-d', 'حذف', true);
checkLedger($deletedPaid['order']['state'] === 'deleted' && ManualLedger::balance($pdo, $personD['id']) === -60000
    && ManualPeople::person($pdo, $personD['id'])['creditor'] && ManualLedger::personCredit(-60000) === 60000,
    'Confirmed paid-order deletion succeeds with creditor label');
$creditNotice = ManualSalesWeb::creditNotice(-60000, 'unpaid');
checkLedger(str_contains($creditNotice, 'بستانکار') && str_contains($creditNotice, 'اعتبار')
    && str_contains($creditNotice, '60,000') && str_contains($creditNotice, 'تخصیص'),
    'Credit notice for an unpaid order explains the person credit before collecting again');
$personE = ManualPeople::create($pdo, 'مشتری حذف اشتراک بستانکار', '10');
$subE = $nextSub();
$addSubscription($subE, 'sub-creditor', $personE['id']);
$orderE = $nextOrder();
$addOrder($orderE, $subE, $personE['id'], 30000, 'delivered', $now);
ManualLedger::charge($pdo, $orderE, $personE['id'], 30000, '10', 'charge-paid-e');
ManualSaleService::recordPayment($pdo, '10', $personE['id'], 30000, 'pay-paid-e', $orderE, 'full payment');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::deleteSubscription($pdo, $subE, null, '10', 'حذف اشتراک'));
checkLedger(ManualSales::subscription($pdo, $subE) !== null && ManualSales::find($pdo, $orderE)['state'] === 'delivered',
    'Subscription deletion with a paid order is rejected without explicit creditor confirmation');
ManualSaleService::deleteSubscription($pdo, $subE, null, '10', 'حذف اشتراک', true);
checkLedger(ManualSales::subscription($pdo, $subE) === null && ManualSales::find($pdo, $orderE, includeDeleted: true)['state'] === 'deleted'
    && ManualLedger::balance($pdo, $personE['id']) === -30000,
    'Confirmed subscription deletion reverses paid orders into creditor balance');

// Append-only database triggers and unique keys.
rejectsLedger(PDOException::class, fn () => $pdo->exec('UPDATE admin_manual_ledger SET amount=1'));
rejectsLedger(PDOException::class, fn () => $pdo->exec('DELETE FROM admin_manual_ledger'));
rejectsLedger(PDOException::class, fn () => $pdo->exec('UPDATE admin_manual_ledger_allocation SET amount=1'));
rejectsLedger(PDOException::class, fn () => $pdo->exec('DELETE FROM admin_manual_ledger_allocation'));

// Report has three distinct numbers and the accounting identity.
$report = ManualLedger::report($pdo);
$components = $report['components'];
checkLedger($report['sales_delivered'] === $components['charge'] + $components['charge_reversal']
    && $report['collections'] === -($components['payment'] + $components['payment_reversal'])
    && $report['debt'] === array_sum($components)
    && $report['debt'] === $components['charge'] + $components['charge_reversal'] + $components['payment']
        + $components['payment_reversal'] + $components['manual_increase'] + $components['manual_decrease'],
    'Report exposes delivered sales, collections, debt and the exact identity');
$allLedger = (int) $pdo->query('SELECT SUM(amount) FROM admin_manual_ledger')->fetchColumn();
$sumPeople = 0;
foreach (ManualPeople::directory($pdo, '', 'all', 'name', 1, 50)['items'] as $ledgerPerson) {
    $sumPeople += ManualLedger::balance($pdo, $ledgerPerson['id']);
}
checkLedger($allLedger === $sumPeople && $allLedger === $report['debt'], 'Debt equals SUM(amount) across people under the ledger');

// Lock ordering across cross transfers: two workers move opposite subscriptions concurrently.
$subLockA = $nextSub();
$subLockB = $nextSub();
$addSubscription($subLockA, 'lock-a', $personA['id']);
$addSubscription($subLockB, 'lock-b', $personB['id']);
$workers = [];
foreach ([['1', $subLockA, $subLockB, $personA['id'], $personB['id']],
          ['2', $subLockA, $subLockB, $personA['id'], $personB['id']]] as $args) {
    $process = proc_open([PHP_BINARY, __FILE__, 'transfer-worker', ...$args],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    checkLedger(is_resource($process), 'Start transfer worker');
    fclose($pipes[0]);
    $workers[] = [$process, $pipes];
}
foreach ($workers as [$process, $pipes]) {
    $out = trim(stream_get_contents($pipes[1]));
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
    checkLedger($code === 0 && $out === 'DONE', 'Cross transfer completed without deadlock. ' . $err);
}
checkLedger((int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger_meta WHERE meta_key LIKE 'transfer:%'")->fetchColumn() === 12,
    'Both concurrent transfer sequences recorded all idempotent ownership events');

// Older orders remain with the previous person after a transfer.
$pdo->prepare('UPDATE admin_manual_subscription SET person_id=? WHERE id=?')->execute([$personC['id'], $subA]);
checkLedger(ManualSales::find($pdo, $orderA1)['person_id'] === $personA['id']
    && ManualLedger::balance($pdo, $personC['id']) === 0,
    'Subscription transfer keeps historical order debt with the previous person');

// Ownership changed between the hint read and the lock: transfer retries with the new owner.
$personRetryFrom = ManualPeople::create($pdo, 'انتقال مالک اول', '10');
$personRetryMid = ManualPeople::create($pdo, 'انتقال مالک میانی', '10');
$personRetryTo = ManualPeople::create($pdo, 'انتقال مالک مقصد', '10');
$subRetry = $nextSub();
$addSubscription($subRetry, 'transfer-retry', $personRetryFrom['id']);
$retryKey = 'transfer-retry-key';
$pdo->beginTransaction();
$retryLock = $pdo->prepare('SELECT id FROM admin_manual_person WHERE id=? FOR UPDATE');
$retryLock->execute([$personRetryFrom['id']]);
$retryProcess = proc_open([PHP_BINARY, __FILE__, 'transfer-retry-worker', $subRetry, $personRetryTo['id'], $retryKey],
    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $retryPipes);
checkLedger(is_resource($retryProcess), 'Start transfer retry worker');
fclose($retryPipes[0]);
stream_set_timeout($retryPipes[1], 5);
$retryReady = fgets($retryPipes[1]);
checkLedger(is_string($retryReady) && trim($retryReady) === 'READY', 'Transfer retry worker started');
usleep(300000);
$pdo->prepare('UPDATE admin_manual_subscription SET person_id=? WHERE id=?')->execute([$personRetryMid['id'], $subRetry]);
$pdo->commit();
$retryOut = trim(stream_get_contents($retryPipes[1]));
$retryErr = stream_get_contents($retryPipes[2]);
fclose($retryPipes[1]);
fclose($retryPipes[2]);
$retryCode = proc_close($retryProcess);
$retryResult = json_decode($retryOut, true);
checkLedger($retryCode === 0 && is_array($retryResult) && !empty($retryResult['ok'])
    && !empty($retryResult['changed']) && $retryResult['previous_person_id'] === $personRetryMid['id']
    && $retryResult['person_id'] === $personRetryTo['id']
    && (string) $pdo->query("SELECT person_id FROM admin_manual_subscription WHERE id=" . $pdo->quote($subRetry))->fetchColumn() === $personRetryTo['id'],
    'Transfer retries after owner change and records the fresh previous owner ' . $retryOut . ' ' . $retryErr);
$retryMetaKey = 'transfer:' . substr(hash('sha256', $retryKey), 0, 32);
$retryMeta = $pdo->prepare('SELECT meta_value FROM admin_manual_ledger_meta WHERE meta_key=?');
$retryMeta->execute([$retryMetaKey]);
$retryMetaValue = json_decode((string) $retryMeta->fetchColumn(), true);
checkLedger(is_array($retryMetaValue) && ($retryMetaValue['previous_person_id'] ?? null) === $personRetryMid['id']
    && ($retryMetaValue['person_id'] ?? null) === $personRetryTo['id'],
    'Retried transfer stores the corrected previous owner in ledger metadata');

// Two real connections racing on one person: payment, manual decrease and reversal.
$personPayRace = ManualPeople::create($pdo, 'همزمانی پرداخت', '10');
$subPayRace = $nextSub();
$addSubscription($subPayRace, 'race-pay', $personPayRace['id']);
$orderPayRace = $nextOrder();
$addOrder($orderPayRace, $subPayRace, $personPayRace['id'], 100000, 'delivered', $now);
ManualLedger::charge($pdo, $orderPayRace, $personPayRace['id'], 100000, '10', 'charge-race-pay');
$racePay = runLockedLedgerWorkers($pdo, $personPayRace['id'], [
    ['pay-worker', $personPayRace['id'], '100000', 'race-pay-1'],
    ['pay-worker', $personPayRace['id'], '100000', 'race-pay-2'],
]);
$credits = array_map(static fn (array $r): int => (int) ($r['credit'] ?? -1), $racePay);
sort($credits);
checkLedger(count(array_filter($racePay, static fn (array $r): bool => !empty($r['ok']))) === 2
    && $credits === [0, 100000]
    && ManualLedger::orderAllocated($pdo, $orderPayRace) === 100000
    && ManualLedger::balance($pdo, $personPayRace['id']) === -100000
    && (int) $pdo->query("SELECT COALESCE(SUM(amount),0) FROM admin_manual_ledger_allocation WHERE order_id=" . $pdo->quote($orderPayRace))->fetchColumn() === 100000,
    'Concurrent payments on one person allocate once and leave the second as credit ' . json_encode($racePay, JSON_UNESCAPED_UNICODE));

$personDecRace = ManualPeople::create($pdo, 'همزمانی کاهش', '10');
ManualSaleService::adjust($pdo, '10', $personDecRace['id'], 'manual_increase', 100000, 'بدهی اولیه', 'race-dec-seed');
$raceDec = runLockedLedgerWorkers($pdo, $personDecRace['id'], [
    ['adjust-worker', $personDecRace['id'], 'manual_decrease', '100000', 'race-dec-1'],
    ['adjust-worker', $personDecRace['id'], 'manual_decrease', '100000', 'race-dec-2'],
]);
$okCount = count(array_filter($raceDec, static fn (array $r): bool => !empty($r['ok'])));
$rejected = array_values(array_filter($raceDec, static fn (array $r): bool => empty($r['ok'])));
checkLedger($okCount === 1 && count($rejected) === 1
    && $rejected[0]['class'] === InvalidArgumentException::class
    && str_contains((string) $rejected[0]['message'], 'بستانکار')
    && ManualLedger::balance($pdo, $personDecRace['id']) === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE person_id=" . $pdo->quote($personDecRace['id']) . " AND kind='manual_decrease'")->fetchColumn() === 1,
    'Concurrent manual decreases accept one and reject the creditor over-decrease ' . json_encode($raceDec, JSON_UNESCAPED_UNICODE));

$personRevRace = ManualPeople::create($pdo, 'همزمانی برگشت', '10');
$subRevRace = $nextSub();
$addSubscription($subRevRace, 'race-rev', $personRevRace['id']);
$orderRevRace = $nextOrder();
$addOrder($orderRevRace, $subRevRace, $personRevRace['id'], 100000, 'delivered', $now);
ManualLedger::charge($pdo, $orderRevRace, $personRevRace['id'], 100000, '10', 'charge-race-rev');
$racePayment = ManualSaleService::recordPayment($pdo, '10', $personRevRace['id'], 50000, 'race-pay-origin');
$raceRev = runLockedLedgerWorkers($pdo, $personRevRace['id'], [
    ['reverse-worker', $racePayment['ledger']['id'], 'race-rev-1'],
    ['reverse-worker', $racePayment['ledger']['id'], 'race-rev-2'],
]);
$okCount = count(array_filter($raceRev, static fn (array $r): bool => !empty($r['ok'])));
$rejected = array_values(array_filter($raceRev, static fn (array $r): bool => empty($r['ok'])));
checkLedger($okCount === 1 && count($rejected) === 1
    && $rejected[0]['class'] === InvalidArgumentException::class
    && str_contains((string) $rejected[0]['message'], 'قبلاً')
    && ManualLedger::balance($pdo, $personRevRace['id']) === 100000
    && ManualLedger::orderAllocated($pdo, $orderRevRace) === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE person_id=" . $pdo->quote($personRevRace['id']) . " AND kind='payment_reversal'")->fetchColumn() === 1,
    'Concurrent payment reversals apply once and the second is rejected cleanly ' . json_encode($raceRev, JSON_UNESCAPED_UNICODE));

// Deleting an order concurrently with a payment keeps ledger and confirmation checks serialized.
$personDelOrder = ManualPeople::create($pdo, 'هم‌زمانی حذف سفارش', '10');
$subDelOrder = $nextSub();
$addSubscription($subDelOrder, 'race-delorder', $personDelOrder['id']);
$orderDelOrder = $nextOrder();
$addOrder($orderDelOrder, $subDelOrder, $personDelOrder['id'], 100000, 'delivered', $now);
ManualLedger::charge($pdo, $orderDelOrder, $personDelOrder['id'], 100000, '10', 'charge-race-delorder');
$raceDelOrder = runLockedLedgerWorkers($pdo, $personDelOrder['id'], [
    ['pay-worker', $personDelOrder['id'], '100000', 'race-pay-delorder'],
    ['delete-order-worker', $orderDelOrder, 'race-delorder'],
]);
checkLedger(!empty($raceDelOrder[0]['ok']) && (int) ($raceDelOrder[0]['credit'] ?? -1) === 0
    && empty($raceDelOrder[1]['ok']) && $raceDelOrder[1]['class'] === InvalidArgumentException::class
    && str_contains((string) $raceDelOrder[1]['message'], 'بستانکار')
    && ManualSales::find($pdo, $orderDelOrder)['state'] === 'delivered'
    && ManualLedger::orderAllocated($pdo, $orderDelOrder) === 100000
    && ManualLedger::balance($pdo, $personDelOrder['id']) === 0,
    'Concurrent payment then unconfirmed order deletion is rejected after the person lock ' . json_encode($raceDelOrder, JSON_UNESCAPED_UNICODE));

// Deleting a subscription with an unassigned order person still locks the subscription owner first.
$personDelSub = ManualPeople::create($pdo, 'هم‌زمانی حذف اشتراک', '10');
$subDelSub = $nextSub();
$addSubscription($subDelSub, 'race-delsub', $personDelSub['id']);
$orderDelSub = $nextOrder();
$addOrder($orderDelSub, $subDelSub, $personDelSub['id'], 100000, 'delivered', $now);
$pdo->prepare('UPDATE admin_manual_sale SET person_id=NULL WHERE id=?')->execute([$orderDelSub]);
ManualLedger::charge($pdo, $orderDelSub, $personDelSub['id'], 100000, '10', 'charge-race-delsub');
$raceDelSub = runLockedLedgerWorkers($pdo, $personDelSub['id'], [
    ['pay-worker', $personDelSub['id'], '100000', 'race-pay-delsub'],
    ['delete-sub-worker', $subDelSub],
]);
checkLedger(!empty($raceDelSub[0]['ok']) && (int) ($raceDelSub[0]['credit'] ?? -1) === 100000
    && empty($raceDelSub[1]['ok']) && $raceDelSub[1]['class'] === InvalidArgumentException::class
    && str_contains((string) $raceDelSub[1]['message'], 'بستانکار')
    && ManualSales::subscription($pdo, $subDelSub) !== null
    && ManualSales::find($pdo, $orderDelSub)['state'] === 'delivered'
    && ManualLedger::balance($pdo, $personDelSub['id']) === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE order_id=" . $pdo->quote($orderDelSub) . " AND kind='charge_reversal'")->fetchColumn() === 0,
    'Concurrent payment then unconfirmed subscription deletion does not leave a stale-snapshot creditor ' . json_encode($raceDelSub, JSON_UNESCAPED_UNICODE));

// A subscription without an owner or placeholder resolves/creates and locks that placeholder before the transaction.
$subUnassigned = $nextSub();
$addSubscription($subUnassigned, 'race-unassigned', null);
$orderUnassigned = $nextOrder();
$addOrder($orderUnassigned, $subUnassigned, null, 50000, 'delivered', $now);
ManualSaleService::deleteSubscription($pdo, $subUnassigned, null, '10', 'حذف اشتراک بدون شخص');
$placeholderUnassigned = ManualPeople::byCreateKey($pdo, 'mig:subscription:' . $subUnassigned);
checkLedger($placeholderUnassigned !== null && (int) $placeholderUnassigned['needs_naming'] === 1
    && ManualSales::subscription($pdo, $subUnassigned) === null
    && ManualSales::find($pdo, $orderUnassigned, includeDeleted: true)['state'] === 'deleted',
    'Subscription deletion resolves and locks a newly created placeholder instead of false conflict');

// The legacy subscription-person link is resolved before locking too.
$pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_subscription_person (
    subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id VARCHAR(32) NOT NULL, linked_at BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB");
$personLinked = ManualPeople::create($pdo, 'مشتری پیوند قدیمی', '10');
$subLinked = $nextSub();
$addSubscription($subLinked, 'race-linked', null);
$orderLinked = $nextOrder();
$addOrder($orderLinked, $subLinked, null, 60000, 'delivered', $now);
$pdo->prepare('INSERT INTO admin_manual_subscription_person (subscription_id,person_id,actor_id,linked_at) VALUES (?,?,?,?)')
    ->execute([$subLinked, $personLinked['id'], '10', $now]);
ManualLedger::charge($pdo, $orderLinked, $personLinked['id'], 60000, '10', 'charge-race-linked');
ManualSaleService::deleteSubscription($pdo, $subLinked, null, '10', 'حذف اشتراک با پیوند قدیمی');
checkLedger(ManualSales::subscription($pdo, $subLinked) === null
    && ManualSales::find($pdo, $orderLinked, includeDeleted: true)['state'] === 'deleted'
    && ManualLedger::balance($pdo, $personLinked['id']) === 0
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE order_id=" . $pdo->quote($orderLinked) . " AND kind='charge_reversal'")->fetchColumn() === 1,
    'Subscription deletion follows the legacy subscription-person link before locking');

// Writing stops while the shared receipt control is paused and reinstall preserves the pause.
$pausedBalance = ManualLedger::balance($pdo, $personC['id']);
ManualReceiptControl::setAccepting($pdo, false);
ManualLedgerSchema::install($pdo);
checkLedger(ManualReceiptControl::generation($pdo) === null, 'Reinstall keeps a paused write control paused');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::recordPayment($pdo, '10', $personC['id'], 1000, 'pay-paused'));
rejectsLedger(InvalidArgumentException::class, fn () => ManualSales::changePayment($pdo, $orderA1, '10', (int) ManualSales::find($pdo, $orderA1)['payment_revision'], true));
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleProvisioning::registerDebt($pdo, new stdClass(), '10', str_repeat('a', 16), 'x', 1000));
rejectsLedger(InvalidArgumentException::class, fn () => ManualSalesAssignments::createPerson($pdo, 'شخص توقف', '10', bin2hex(random_bytes(16))));
checkLedger(ManualLedger::balance($pdo, $personC['id']) === $pausedBalance, 'Paused control rejects new ledger, legacy, dossier and provisioning writes');
ManualReceiptControl::setAccepting($pdo, true);
checkLedger(ManualSaleService::recordPayment($pdo, '10', $personC['id'], 1000, 'pay-paused')['created'], 'Resumed control accepts the retried write');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleReceipts::enable($pdo, $orderA1));
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleReceipts::receive($pdo, $orderA1, '10', bin2hex(random_bytes(16)), 0, 1000, 'cash', 'x', str_repeat('a', 32)));
checkLedger(str_contains((string) file_get_contents(dirname(__DIR__) . '/manual-sales.php'), 'receipts_legacy_disabled_after_ledger'),
    'Legacy receipt CLI mutations are disabled after ledger migration');

// Web validation, escaping, CSRF field and access boundary.
$saleInput = ManualSalesWeb::parseSaleInput(['person_id' => $personA['id'], 'panel' => 'r1', 'username' => 'new-user',
    'volume' => '۳۰', 'days' => '۲۰', 'price' => '۲۰۰٬۰۰۰', 'command_key' => 'web-cmd-1']);
checkLedger($saleInput['volume'] === 30 && $saleInput['days'] === 20 && $saleInput['price'] === 200000,
    'Web sale input accepts Persian digits, grouping and validates bounds');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSalesWeb::parseSaleInput(['person_id' => $personA['id'], 'panel' => 'r1',
    'username' => 'x', 'volume' => '0', 'days' => '10', 'price' => '1000', 'command_key' => 'web-cmd-2']));
rejectsLedger(InvalidArgumentException::class, fn () => ManualSalesWeb::parseAdjustInput(['kind' => 'manual_decrease', 'amount' => '1000',
    'reason' => '', 'command_key' => 'web-cmd-3']));
$malicious = '<script>alert("x")</script>';
$maliciousPerson = ManualPeople::create($pdo, $malicious, '10');
$html = ManualSalesWeb::peopleTable(ManualPeople::directory($pdo, '', 'all', 'name', 1, 50), []);
checkLedger(!str_contains($html, '<script>') && str_contains($html, '&lt;script&gt;'), 'People table escapes stored names');
$ledgerHtml = ManualSalesWeb::ledgerTable(ManualLedger::transactions($pdo, $personA['id'], '', 1, 50), static fn ($ts) => (string) $ts);
checkLedger(!str_contains($ledgerHtml, '<script>') && str_contains($ledgerHtml, 'ثبت‌کننده'), 'Ledger table escapes reasons and actors');
checkLedger(str_contains(ManualSalesWeb::similarWarning([['id' => $maliciousPerson['id'], 'display_name' => $malicious]]), '&lt;script&gt;'),
    'Similar-name warning escapes names');
$_SESSION = ['fixture' => 1];
$csrfHtml = ManualSalesWeb::csrfField();
checkLedger(str_contains($csrfHtml, 'name="_csrf"'), 'Forms include the CSRF token field');
preg_match('/value="([a-f0-9]+)"/', $csrfHtml, $csrfParts);
checkLedger(\Faoxima\Admin\Security\CsrfToken::matches($_SESSION['csrf_token'], $csrfParts[1] ?? '')
    && !\Faoxima\Admin\Security\CsrfToken::matches($_SESSION['csrf_token'], 'wrong-token'),
    'CSRF field carries the session token and rejects a mismatched token');
checkLedger(str_contains(ManualSalesWeb::threeNumbers($report), 'فروش تحویل‌شده')
    && str_contains(ManualSalesWeb::threeNumbers($report), 'وصول')
    && str_contains(ManualSalesWeb::threeNumbers($report), $report['identity']),
    'Three-number report includes labels and identity explanation');
checkLedger(PanelAccess::allows(['rule' => 'administrator'], 'manual_sales.php')
    && PanelAccess::allows(['rule' => 'administrator'], 'manual_sales_people.php')
    && !PanelAccess::allows(['rule' => 'support'], 'manual_sales.php')
    && !PanelAccess::allows(['rule' => 'support'], 'manual_sales_people.php'),
    'Manual ledger pages stay in the administrator-only access boundary');
$source = (string) file_get_contents(dirname(__DIR__, 2) . '/panel/manual_sales_ledger.php')
    . (string) file_get_contents(dirname(__DIR__, 2) . '/panel/manual_sales_people_ledger.php');
checkLedger(str_contains($source, 'ManualSalesWeb::csrfField()') && !str_contains($source, 'echo $person[\'display_name\']'),
    'Web pages render escaped fragments and CSRF-protected forms');
checkLedger(str_contains($source, 'confirm_creditor') && str_contains($source, 'بستانکار') && str_contains($source, 'اعتبار'),
    'Web order forms expose explicit creditor confirmation and person credit labels');
foreach (['manual_sales.php', 'manual_sales_people.php', 'manual_sales_ledger.php', 'manual_sales_people_ledger.php'] as $panelFile) {
    $panelSource = (string) file_get_contents(dirname(__DIR__, 2) . '/panel/' . $panelFile);
    checkLedger(str_contains($panelSource, 'fx_csrf_guard'), 'CSRF guard is called by ' . $panelFile);
}
$oldWriteSource = (string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/Reporting/ManualSales.php')
    . (string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/Reporting/ManualSaleProvisioning.php')
    . (string) file_get_contents(dirname(__DIR__, 2) . '/src/Admin/Reporting/ManualSalesAssignments.php');
checkLedger(substr_count($oldWriteSource, 'assertWritingAllowed') >= 10, 'Legacy, provisioning and dossier assignment write paths check the write pause control');

echo "Manual ledger: schema, append-only triggers, charge/payment/adjust/price/delete, FIFO/explicit allocation, reversal, idempotency, locks, reports, web validation/escaping/access passed.\n";
