<?php

declare(strict_types=1);

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Recovery;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\Settlement;
use Faoxima\Payments\Fulfillment\Store;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
if (!preg_match('/\Amysql:host=[a-z0-9.-]+;dbname=faoxima_core_004_[a-z0-9_]+;charset=utf8mb4\z/i', $dsn)) {
    throw new RuntimeException('Use an empty disposable faoxima_core_004_* database.');
}
$user = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
$password = (string) getenv('FAOXIMA_TEST_DB_PASSWORD');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$pdo = new PDO($dsn, $user, $password, $options);
if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('The payment identity fixture requires an empty database.');
}
echo 'CORE-004 fixtures on PHP ', PHP_VERSION, ' / ', $pdo->query('SELECT VERSION()')->fetchColumn(), PHP_EOL;

$failures = [];
$checks = 0;
function check(bool $ok, string $label): void
{
    global $checks, $failures;
    $checks++;
    if (!$ok) {
        $failures[] = $label;
        fwrite(STDERR, "FAIL: $label\n");
    }
}

function errorMessage(callable $fn): ?string
{
    try {
        $fn();
        return null;
    } catch (RuntimeException $exception) {
        return $exception->getMessage();
    }
}

function reports(PDO $pdo, string $order): array
{
    $stmt = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? ORDER BY id');
    $stmt->execute([$order]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function journal(PDO $pdo, string $order): ?array
{
    $stmt = $pdo->prepare('SELECT * FROM payment_fulfillment WHERE id_order = ?');
    $stmt->execute([$order]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

$pdo->exec("CREATE TABLE Payment_report (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_order VARCHAR(2000), id_user VARCHAR(200),
    id_invoice VARCHAR(1000), payment_Status VARCHAR(100), direct_payment_done TINYINT NULL,
    at_updated VARCHAR(200), dec_not_confirmed TEXT NULL, KEY idx_pr_id_order (id_order(191))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
if (!Schema::ensureSchema($pdo)) {
    throw new RuntimeException('Could not initialize the real fulfillment journal schema.');
}
$pdo->exec("INSERT INTO Payment_report (id_order, id_user, id_invoice, payment_Status, direct_payment_done) VALUES
    ('duplicate', 'customer-1', 'invoice-a', 'waiting', NULL),
    ('duplicate', 'customer-2', 'invoice-b', 'processing', 0),
    ('case-key', 'customer-1', 'invoice-c', 'processing', NULL),
    ('CASE-KEY', 'customer-2', 'invoice-d', 'reconciling', 0),
    ('single', 'customer-1', 'invoice-e', 'waiting', NULL),
    ('', 'customer-2', 'invoice-f', 'waiting', NULL),
    ('settlement-dupe', 'customer-1', 'invoice-g', 'processing', 0),
    ('settlement-dupe', 'customer-2', 'invoice-h', 'reconciling', 0),
    ('race-rr', 'customer-1', 'invoice-i', 'processing', 0),
    ('race-rc', 'customer-1', 'invoice-j', 'processing', 0),
    ('no-tx', 'customer-1', 'invoice-k', 'waiting', 0)");

$pdo->beginTransaction();
check(Store::lockPayment($pdo, 'absent') === null && Store::lockPayment($pdo, '') === null
    && Store::lockPayment($pdo, '  ') === null, 'Absent and blank lookup identities return no payment');
foreach (['duplicate', 'case-key'] as $order) {
    $before = reports($pdo, $order);
    check(errorMessage(fn () => Store::lockPayment($pdo, $order)) === 'payment_identity_ambiguous',
        "Lookup rejects ambiguity for $order");
    check(errorMessage(fn () => Store::setPaymentStatus($pdo, $order, 'reject', ['waiting', 'processing', 'reconciling'], 'fixture note'))
        === 'payment_identity_ambiguous', "Status write rejects ambiguity for $order");
    check(errorMessage(fn () => Store::markPaidDone($pdo, $order)) === 'payment_identity_ambiguous',
        "Completion write rejects ambiguity for $order");
    check(reports($pdo, $order) === $before, "Both matched rows remain unchanged for $order");
}
check(errorMessage(fn () => Store::setPaymentStatus($pdo, 'absent', 'reject', ['waiting'])) === 'payment_identity_missing'
    && errorMessage(fn () => Store::markPaidDone($pdo, 'absent')) === 'payment_identity_missing',
    'Both mutations reject absent identity explicitly');
$pdo->rollBack();

$noTx = reports($pdo, 'no-tx');
foreach ([
    fn () => Store::lockPayment($pdo, 'no-tx'),
    fn () => Store::setPaymentStatus($pdo, 'no-tx', 'processing', ['waiting']),
    fn () => Store::markPaidDone($pdo, 'no-tx'),
] as $mutation) {
    check(errorMessage($mutation) === 'payment_transaction_required', 'Locking and writing require a caller-owned transaction');
}
check(reports($pdo, 'no-tx') === $noTx && !$pdo->inTransaction(), 'Non-transactional calls do not change the report or start a transaction');

$valid = reports($pdo, 'single');
$pdo->beginTransaction();
check((int) (Store::lockPayment($pdo, 'SINGLE')['id'] ?? 0) === (int) $valid[0]['id'],
    'A unique legacy collation match still identifies the same row');
check(Store::setPaymentStatus($pdo, 'single', 'processing', ['waiting'], 'one row') === 1
    && Store::setPaymentStatus($pdo, 'single', 'reject', ['waiting']) === 0,
    'Unique row preserves success and wrong-status no-op results');
check(Store::markPaidDone($pdo, 'single') === 1 && Store::markPaidDone($pdo, 'single') === 0
    && reports($pdo, 'single')[0]['payment_Status'] === 'paid' && reports($pdo, 'single')[0]['dec_not_confirmed'] === 'one row',
    'Unique completion preserves paid transition, note, and repeat no-op');
$pdo->rollBack();
check(reports($pdo, 'single') === $valid, 'Caller rollback restores the original unique row');

$claim = Claims::claim($pdo, 'duplicate');
check(($claim['status'] ?? '') === 'error' && reports($pdo, 'duplicate')[0]['payment_Status'] === 'waiting'
    && journal($pdo, 'duplicate') === null, 'Real Claims rejects duplicate without changing a payment or creating a journal');
$recover = Recovery::recover($pdo, 'case-key');
check(($recover['status'] ?? '') === 'error' && journal($pdo, 'case-key') === null
    && array_column(reports($pdo, 'case-key'), 'payment_Status') === ['processing', 'reconciling'],
    'Real Recovery rejects the ambiguous legacy identifier without changing state');

$now = time();
$token = str_repeat('a', 32);
$insert = $pdo->prepare("INSERT INTO payment_fulfillment (id_order, operation_type, state, processing_token, created_at, updated_at)
    VALUES (?, 'wallet', 'claimed', ?, ?, ?)");
foreach (['settlement-dupe', 'missing-report'] as $order) {
    $insert->execute([$order, $token, $now, $now]);
}
$pdo->exec('CREATE TABLE fixture_balance (amount INT NOT NULL) ENGINE=InnoDB');
$pdo->exec('INSERT INTO fixture_balance VALUES (100)');
check(Settlement::complete($pdo, 'settlement-dupe', $token, null, [['UPDATE fixture_balance SET amount = 999']]) === 'error'
    && (int) $pdo->query('SELECT amount FROM fixture_balance')->fetchColumn() === 100
    && journal($pdo, 'settlement-dupe')['state'] === 'claimed'
    && array_column(reports($pdo, 'settlement-dupe'), 'payment_Status') === ['processing', 'reconciling'],
    'Real Settlement cannot complete duplicate payment, credit or journal');
check(Settlement::transition($pdo, 'missing-report', $token, ['claimed'], 'released', 'fixture', 'waiting', false) === 'error'
    && journal($pdo, 'missing-report')['state'] === 'claimed', 'Unresolved report identity rolls back the journal transition');

$singleClaim = Claims::claim($pdo, 'single');
$finished = Settlement::complete($pdo, 'single', (string) ($singleClaim['token'] ?? ''), ['fixture' => true]);
check(($singleClaim['status'] ?? '') === 'claimed' && $finished === 'completed'
    && reports($pdo, 'single')[0]['payment_Status'] === 'paid' && (int) reports($pdo, 'single')[0]['direct_payment_done'] === 1,
    'Real Claims and Settlement still complete one legitimate record');

$contender = new PDO($dsn, $user, $password, $options);
$contender->exec('SET SESSION innodb_lock_wait_timeout = 1');
$insertDuplicate = static fn (PDO $db, string $order): int|false => $db->exec("INSERT INTO Payment_report
    (id_order, id_user, payment_Status) VALUES (" . $db->quote($order) . ", 'contender', 'waiting')");
$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$contender->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$pdo->beginTransaction();
Store::lockPayment($pdo, 'race-rr');
$lockWait = null;
try {
    $insertDuplicate($contender, 'race-rr');
} catch (PDOException $error) {
    $lockWait = $error->errorInfo[1] ?? null;
}
check((int) $lockWait === 1205, 'Concurrent matching insert waits for the indexed REPEATABLE READ identity lock');
$pdo->rollBack();
if (count(reports($pdo, 'race-rr')) === 1) {
    $insertDuplicate($contender, 'race-rr');
}
check(count(reports($pdo, 'race-rr')) === 2, 'The same insert can succeed after releasing the transaction lock');

$pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$contender->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
$pdo->beginTransaction();
Store::lockPayment($pdo, 'race-rc');
$insertDuplicate($contender, 'race-rc');
check(errorMessage(fn () => Store::markPaidDone($pdo, 'race-rc')) === 'payment_identity_ambiguous'
    && array_column(reports($pdo, 'race-rc'), 'payment_Status') === ['processing', 'waiting'],
    'Mutation rechecks a duplicate inserted after the initial lock at READ COMMITTED');
$pdo->rollBack();

if ($failures !== []) {
    throw new RuntimeException(count($failures) . " of $checks payment identity assertions failed.");
}
echo "CORE-004 payment identity and transaction behavior passed ($checks assertions).\n";
