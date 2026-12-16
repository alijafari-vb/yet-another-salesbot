<?php

declare(strict_types=1);

use Yasb\RecoverySpike\ReceiptLedger;

require dirname(__DIR__, 3) . '/src/bootstrap.php';
require __DIR__ . '/ReceiptLedger.php';

$dsn = (string) getenv('YASB_RECEIPT_FIXTURE_DSN');
if (!preg_match('/\Amysql:host=127\.0\.0\.1;dbname=yasb_recovery_receipt_fixture;charset=utf8mb4\z/', $dsn)) {
    throw new RuntimeException('Use the dedicated empty loopback fixture schema.');
}

$database = new PDO($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$ledger = new ReceiptLedger($database);
$operator = ['id_admin' => '10', 'rule' => 'administrator'];
$receive = static fn (int $tenant, int $order, string $key, int $amount): array =>
    $ledger->receive($tenant, (string) $order, $key, $amount, $operator, 'cash', 'Fixture receipt');
$reverse = static fn (int $tenant, int $order, string $key, string $receipt): array =>
    $ledger->reverse($tenant, (string) $order, $key, $receipt, $operator, 'Fixture reversal');

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

function rejects(string $reason, callable $operation): void
{
    try {
        $operation();
    } catch (DomainException $error) {
        check($error->getMessage() === $reason, 'Unexpected rejection: ' . $error->getMessage());
        return;
    }
    throw new RuntimeException('Missing rejection: ' . $reason);
}

if (($argv[1] ?? null) === 'worker') {
    echo "READY\n";
    flush();
    try {
        echo json_encode($receive(1, 202, $argv[2], 80000), JSON_THROW_ON_ERROR);
    } catch (DomainException $error) {
        echo json_encode($error->getMessage(), JSON_THROW_ON_ERROR);
    }
    exit;
}

foreach (explode(';', (string) file_get_contents(__DIR__ . '/schema.sql')) as $sql) {
    if (trim($sql) !== '') {
        $database->exec($sql);
    }
}
$database->exec("INSERT INTO manual_orders (tenant_id, id, debtor_id, billed) VALUES
    (1, '101', 208, 780000), (1, '102', 208, 420000), (1, '202', 325, 100000), (2, '101', 761, 300000)");

check($receive(1, 101, 'first', 500000) === ['recorded' => true, 'balance' => 280000], 'Initial receipt');
check($receive(1, 101, 'second', 80000) === ['recorded' => true, 'balance' => 200000], 'Second receipt');
check($receive(1, 101, 'second', 80000) === ['recorded' => false, 'balance' => 200000], 'Replay');
rejects('idempotency_conflict', fn() => $receive(1, 101, 'second', 81000));
rejects('idempotency_conflict', fn() => $receive(1, 102, 'second', 80000));
rejects('amount_exceeds_balance', fn() => $receive(1, 101, 'over', 200001));
rejects('receipt_unavailable', fn() => $reverse(1, 102, 'wrong-order', 'second'));
rejects('receipt_unavailable', fn() => $reverse(2, 101, 'cross-tenant', 'second'));
rejects('order_unavailable', fn() => $receive(2, 202, 'cross-order', 1000));
check($reverse(1, 101, 'undo', 'second') === ['recorded' => true, 'balance' => 280000], 'Reversal');
check($reverse(1, 101, 'undo', 'second') === ['recorded' => false, 'balance' => 280000], 'Reversal replay');
rejects('reversal_conflict', fn() => $reverse(1, 101, 'undo-again', 'second'));
check($receive(2, 101, 'first', 100000) === ['recorded' => true, 'balance' => 200000], 'Independent tenant key');

$workers = [];
$database->beginTransaction();
$database->query("SELECT id FROM manual_orders WHERE tenant_id=1 AND id='202' FOR UPDATE")->fetchColumn();
foreach (['concurrent-a', 'concurrent-b'] as $key) {
    $process = proc_open([PHP_BINARY, __FILE__, 'worker', $key], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Worker unavailable');
    $workers[] = [$process, $pipes];
}
foreach ($workers as [, $pipes]) {
    stream_set_timeout($pipes[1], 10);
    check(trim((string) fgets($pipes[1])) === 'READY', 'Worker failed to become ready');
}
$database->commit();
$outcomes = [];
foreach ($workers as [$process, $pipes]) {
    $outcomes[] = json_decode(stream_get_contents($pipes[1]), true, flags: JSON_THROW_ON_ERROR);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    check(proc_close($process) === 0 && $errors === '', 'Worker failed');
}
check(in_array(['recorded' => true, 'balance' => 20000], $outcomes, true), 'One competing writer must succeed');
check(in_array('amount_exceeds_balance', $outcomes, true), 'One competing writer must be rejected');
check((int) $database->query('SELECT COUNT(*) FROM receipt_events')->fetchColumn() === 5, 'Exactly five retained events');
check((int) $database->query("SELECT debtor_id FROM manual_orders WHERE tenant_id=1 AND id='101'")->fetchColumn() === 208, 'Historical debtor unchanged');

echo 'PASS: partial receipts, exact replay, rejection, append-only reversal, tenant scope and concurrent writers', PHP_EOL;
