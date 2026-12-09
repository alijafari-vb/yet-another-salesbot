<?php

declare(strict_types=1);

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\Store;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

final class ClaimFixturePdo extends PDO
{
    public ?Closure $afterJournalInsert = null;
    public ?Closure $beforeReportWrite = null;
}

final class ClaimFixtureStatement extends PDOStatement
{
    protected function __construct(private ClaimFixturePdo $connection)
    {
    }

    public function execute(?array $params = null): bool
    {
        if (str_starts_with($this->queryString, 'UPDATE Payment_report') && $this->connection->beforeReportWrite !== null) {
            $hook = $this->connection->beforeReportWrite;
            $this->connection->beforeReportWrite = null;
            $hook($params);
        }
        $result = parent::execute($params);
        if ($result && str_starts_with($this->queryString, 'INSERT INTO payment_fulfillment')
            && $this->connection->afterJournalInsert !== null) {
            $hook = $this->connection->afterJournalInsert;
            $this->connection->afterJournalInsert = null;
            $hook();
        }
        return $result;
    }
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
if (!preg_match('/\Amysql:host=[a-z0-9.-]+;dbname=faoxima_core_007_[a-z0-9_]+;charset=utf8mb4\z/i', $dsn)) {
    throw new RuntimeException('Use an empty disposable faoxima_core_007_* database.');
}
$user = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
$password = (string) getenv('FAOXIMA_TEST_DB_PASSWORD');
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false];
$pdo = new ClaimFixturePdo($dsn, $user, $password, $options);
if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('The claim fixture requires an empty database.');
}
$contender = new PDO($dsn, $user, $password, $options);
foreach ([$pdo, $contender] as $connection) {
    $connection->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $connection->exec('SET SESSION innodb_lock_wait_timeout = 2');
}
$pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [ClaimFixtureStatement::class, [$pdo]]);
echo 'CORE-007 fixtures on PHP ', PHP_VERSION, ' / ', $pdo->query('SELECT VERSION()')->fetchColumn(), PHP_EOL;

$checks = 0;
$failures = [];
function check(bool $ok, string $test): void
{
    global $checks, $failures;
    $checks++;
    if (!$ok) {
        $failures[] = $test;
        fwrite(STDERR, "FAIL: $test\n");
    }
}
function reports(PDO $pdo, string $order): array
{
    $stmt = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? ORDER BY id');
    $stmt->execute([$order]);
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

$pdo->exec("CREATE TABLE Payment_report (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_order VARCHAR(2000),
    id_user VARCHAR(200), id_invoice VARCHAR(1000), payment_Status VARCHAR(100), direct_payment_done TINYINT NULL,
    at_updated VARCHAR(200), dec_not_confirmed TEXT NULL, KEY idx_pr_id_order (id_order(191)))
    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
if (!Schema::ensureSchema($pdo)) {
    throw new RuntimeException('Could not install the fulfillment journal fixture.');
}
$pdo->exec('CREATE TABLE wallet_ledger (id BIGINT PRIMARY KEY, amount BIGINT) ENGINE=InnoDB');
$pdo->exec("INSERT INTO Payment_report (id_order, id_user, id_invoice, payment_Status, dec_not_confirmed, at_updated) VALUES
    ('unique', '1', 'getextenduser|alice', 'waiting', 'old note', '2020/01/01 00:00:00'),
    ('Collated', '1', 'invoice-a', 'waiting', NULL, NULL),
    ('collated', '2', 'invoice-b', 'Unpaid', NULL, NULL),
    ('race', '1', 'invoice-c', 'waiting', 'main note', NULL),
    ('late', '1', 'invoice-d', 'waiting', 'main note', NULL),
    ('stale', '1', 'invoice-e', 'waiting', NULL, NULL),
    ('bound', '1', 'invoice-f', 'waiting', NULL, NULL),
    ('no-op', '1', 'invoice-g', 'waiting', NULL, NULL),
    ('ineligible', '1', 'invoice-h', 'paid', NULL, NULL),
    ('keep-note', '1', 'invoice-i', 'waiting', 'preserve this note', '2020/01/01 00:00:00')");

$collated = reports($pdo, 'collated');
$ambiguous = Claims::claim($pdo, 'COLLATED');
check(($ambiguous['error'] ?? '') === 'payment_identity_ambiguous'
    && reports($pdo, 'collated') === $collated && Store::fetch($pdo, 'collated') === null,
    'Existing case-equivalent reports are rejected without touching either customer or the journal');

$first = Claims::claim($pdo, 'UNIQUE', ['dec_not_confirmed' => 'new note', 'min_age' => 60]);
$row = reports($pdo, 'unique')[0];
$journal = Store::fetch($pdo, 'unique');
check(($first['status'] ?? '') === 'claimed' && !empty($first['token'])
    && (int) $row['id'] === (int) ($first['report']['id'] ?? 0)
    && (int) $row['id'] === (int) ($journal['payment_report_id'] ?? 0)
    && ($journal['operation_type'] ?? '') === 'getextenduser', 'Unique claim binds the journal and returned report to the locked primary key');
check($row['payment_Status'] === 'processing' && $row['dec_not_confirmed'] === 'new note'
    && strtotime($row['at_updated']) >= time() - 10 && !$pdo->inTransaction(),
    'Unique claim preserves status, note, timestamp and transaction ownership');
check(Claims::claim($pdo, 'unique')['status'] === 'busy' && Store::fetch($pdo, 'unique') === $journal,
    'Replaying a live claim preserves busy and the original journal');
check(Claims::claim($pdo, 'keep-note')['status'] === 'claimed'
    && reports($pdo, 'keep-note')[0]['dec_not_confirmed'] === 'preserve this note', 'Absent note option is unchanged');
check(Claims::claim($pdo, 'ineligible')['status'] === 'not_eligible'
    && Claims::claim($pdo, 'missing')['status'] === 'not_found', 'Ineligible and absent reports preserve their results');

$raceInsert = static function (string $order) use ($contender): void {
    $stmt = $contender->prepare("INSERT INTO Payment_report (id_order, id_user, id_invoice, payment_Status, dec_not_confirmed)
        VALUES (?, '2', 'contender', 'waiting', 'contender note')");
    $stmt->execute([$order]);
};
$pdo->afterJournalInsert = fn () => $raceInsert('RACE');
$rejected = Claims::claim($pdo, 'race', ['dec_not_confirmed' => 'should not persist']);
check(($rejected['error'] ?? '') === 'payment_identity_ambiguous'
    && array_column(reports($pdo, 'race'), 'payment_Status') === ['waiting', 'waiting']
    && array_column(reports($pdo, 'race'), 'dec_not_confirmed') === ['main note', 'contender note']
    && Store::fetch($pdo, 'race') === null && !$pdo->inTransaction(),
    'Second connection insert after journal write rejects both changes and rolls back the claim');
check(!Claims::begin($pdo, 'race', $rejected['token'] ?? null)['proceed']
    && (int) $pdo->query('SELECT COUNT(*) FROM wallet_ledger')->fetchColumn() === 0,
    'Rejected identity provides no delivery permission or credit');

$pdo->beforeReportWrite = fn () => $raceInsert('LATE');
$rejected = Claims::claim($pdo, 'late');
check(($rejected['status'] ?? '') === 'error'
    && array_column(reports($pdo, 'late'), 'payment_Status') === ['waiting', 'waiting'] && Store::fetch($pdo, 'late') === null,
    'A matching insert committed just before the UPDATE still prevents the claim');

$pdo->afterJournalInsert = static function () use ($pdo): void {
    $pdo->exec("UPDATE Payment_report SET id_order = 'moved' WHERE id_order = 'stale'");
    $pdo->exec("INSERT INTO Payment_report (id_order,id_user,payment_Status) VALUES ('stale','2','waiting')");
};
$stale = Claims::claim($pdo, 'stale');
check(($stale['error'] ?? '') === 'claim_payment_identity_changed'
    && array_column(reports($pdo, 'stale'), 'id_user') === ['1'] && reports($pdo, 'moved') === []
    && Store::fetch($pdo, 'stale') === null, 'A replacement row cannot inherit the original claim and all local changes roll back');

$old = $pdo->prepare("INSERT INTO payment_fulfillment (id_order, payment_report_id, operation_type, state, created_at, updated_at)
    VALUES ('bound', ?, 'wallet', 'released', 1, 1)");
$old->execute([$row['id']]);
$oldJournal = Store::fetch($pdo, 'bound');
$mismatch = Claims::claim($pdo, 'bound');
check(($mismatch['error'] ?? '') === 'claim_payment_identity_changed'
    && Store::fetch($pdo, 'bound') === $oldJournal && reports($pdo, 'bound')[0]['payment_Status'] === 'waiting',
    'An existing journal with a different report primary key is preserved for reconciliation');

$pdo->beforeReportWrite = static function (array $params) use ($pdo): void {
    $pdo->prepare("UPDATE Payment_report SET at_updated = ? WHERE id_order = 'no-op'")->execute([$params[1]]);
};
$noOp = Claims::claim($pdo, 'no-op', ['to' => 'waiting']);
check(($noOp['error'] ?? '') === 'claim_status_update_failed'
    && Store::fetch($pdo, 'no-op') === null && reports($pdo, 'no-op')[0]['at_updated'] === null,
    'A zero-affected-row write preserves the error and rolls back the journal and transaction');

if ($failures !== []) {
    throw new RuntimeException(count($failures) . " of $checks claim identity assertions failed.");
}
echo "CORE-007 claim identity passed ($checks assertions).\n";
