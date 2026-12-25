<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualLedgerSchema;
use Faoxima\Admin\Reporting\ManualPeople;
use Faoxima\Admin\Reporting\ManualSaleService;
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
$addSubscription = static function (string $id, string $username, string $person) use ($pdo, $now): void {
    $pdo->prepare('INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at,person_id)
        VALUES (?,?,?,?,?,?)')->execute([$id, 'r1', 'Fixture', $username, $now, $person]);
};
$addOrder = static function (string $id, string $sub, string $person, int $amount, string $state = 'delivered', int $deliveredAt = 0, string $kind = 'sale') use ($pdo, $now): void {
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

// Writing stops while the shared receipt control is paused and reinstall preserves the pause.
$pausedBalance = ManualLedger::balance($pdo, $personC['id']);
\Faoxima\Admin\Reporting\ManualReceiptControl::setAccepting($pdo, false);
ManualLedgerSchema::install($pdo);
checkLedger(\Faoxima\Admin\Reporting\ManualReceiptControl::generation($pdo) === null, 'Reinstall keeps a paused write control paused');
rejectsLedger(InvalidArgumentException::class, fn () => ManualSaleService::recordPayment($pdo, '10', $personC['id'], 1000, 'pay-paused'));
checkLedger(ManualLedger::balance($pdo, $personC['id']) === $pausedBalance, 'Paused control rejects new financial writes');
\Faoxima\Admin\Reporting\ManualReceiptControl::setAccepting($pdo, true);
checkLedger(ManualSaleService::recordPayment($pdo, '10', $personC['id'], 1000, 'pay-paused')['created'], 'Resumed control accepts the retried write');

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

echo "Manual ledger: schema, append-only triggers, charge/payment/adjust/price/delete, FIFO/explicit allocation, reversal, idempotency, locks, reports, web validation/escaping/access passed.\n";
