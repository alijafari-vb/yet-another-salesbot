<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

final class PeopleFixturePdo extends PDO
{
    public ?array $statements = [];
    public bool $failNextBegin = false;
    public bool $failNextCommit = false;
    public bool $pauseBindingInsert = false;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->statements !== null) $this->statements[] = $query;
        if ($this->pauseBindingInsert && preg_match('/\AINSERT INTO admin_manual_(subscription_person|order_debtor)\b/', $query)) {
            fwrite(STDOUT, "locked\n");
            fflush(STDOUT);
            if (fgets(STDIN) !== "continue\n") throw new RuntimeException('fixture_writer_not_released');
        }
        return parent::prepare($query, $options);
    }

    public function beginTransaction(): bool
    {
        if ($this->failNextBegin) {
            $this->failNextBegin = false;
            return false;
        }
        return parent::beginTransaction();
    }

    public function commit(): bool
    {
        if ($this->failNextCommit) {
            $this->failNextCommit = false;
            return false;
        }
        return parent::commit();
    }
}

function same(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function throws(string $class, string $message, callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $error) {
        if (!$error instanceof $class || ($message !== '' && $message !== $error->getMessage())) throw $error;
        return $error;
    }
    throw new RuntimeException('Expected ' . $class . ' ' . $message);
}

function fixturePdo(): PeopleFixturePdo
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    if (!preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=(?:faoxima_plat_030_manual_sales_people|plat030_[a-zA-Z0-9_]+)(?:;charset=utf8mb4)?\z/', $dsn)) {
        throw new RuntimeException('Set an empty disposable loopback FAOXIMA_TEST_DSN');
    }
    return new PeopleFixturePdo($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

function stableOrder(int $number): string
{
    return sprintf('cd%014x', $number);
}

function stableSubscription(int $number): string
{
    return sprintf('ab%014x', $number);
}

function sourceSnapshot(PDO $pdo): array
{
    $tables = ['admin_manual_subscription' => 'id', 'admin_manual_sale' => 'id', 'admin_manual_sale_payment' => 'id',
        'admin_manual_sale_price' => 'sale_id, revision', 'invoice' => 'id_invoice'];
    $snapshot = [];
    foreach ($tables as $table => $order) {
        $snapshot[$table] = serialize($pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC));
    }
    return $snapshot;
}

function balances(int $orders, string $booked, string $paid, string $outstanding): array
{
    return compact('orders', 'booked', 'paid', 'outstanding');
}

/** Independent evidence from the same delivered and paid_at predicates as the legacy panel report. */
function legacyTotals(PDO $pdo): array
{
    [$orders, $booked, $paid, $outstanding] = $pdo->query("SELECT COUNT(*), COALESCE(SUM(amount),0),
        COALESCE(SUM(IF(paid_at IS NULL,0,amount)),0), COALESCE(SUM(IF(paid_at IS NULL,amount,0)),0)
        FROM admin_manual_sale WHERE state='delivered'")->fetch(PDO::FETCH_NUM);
    return balances((int) $orders, (string) $booked, (string) $paid, (string) $outstanding);
}

function contend(PeopleFixturePdo $pdo, string $kind, string $first, string $second): void
{
    $target = People::workflowEvidence($pdo, stableSubscription(4), $kind === 'order' ? stableOrder(20) : null);
    $command = [PHP_BINARY, __FILE__, '--writer', $kind, $first];
    $child = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    if (!is_resource($child)) throw new RuntimeException('Fixture writer unavailable');
    $call = $kind === 'subscription'
        ? static fn (string $person): bool => People::linkSubscription($pdo, stableSubscription(4), $person, 'web:main', $target)
        : static fn (string $person): bool => People::linkOrderDebtor($pdo, stableOrder(20), stableSubscription(4), $person, 'web:main', $target);
    try {
        same(fgets($pipes[1]), "locked\n", 'First writer obtains native transaction locks');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
        $error = throws(PDOException::class, '', static fn () => $call($second));
        same((int) $error->errorInfo[1], 1205, 'Contender reaches the shared row lock');
        same($pdo->inTransaction(), false, 'Timed-out contender rolls back');
    } finally {
        fwrite($pipes[0], "continue\n");
        fclose($pipes[0]);
        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        $exit = proc_close($child);
        $pdo->exec('SET SESSION innodb_lock_wait_timeout=DEFAULT');
    }
    same([$exit, $result], [0, "inserted\n"], 'First writer commits exactly one mapping');
    same($call($first), false, 'Concurrent winner can be replayed');
    $reason = $kind === 'subscription' ? 'manual_person_subscription_conflict' : 'manual_person_order_debtor_conflict';
    throws(DomainException::class, $reason, static fn () => $call($second));
}

$pdo = fixturePdo();
if (($argv[1] ?? '') === '--writer') {
    $pdo->pauseBindingInsert = true;
    $target = People::workflowEvidence($pdo, stableSubscription(4), $argv[2] === 'order' ? stableOrder(20) : null);
    $inserted = $argv[2] === 'subscription'
        ? People::linkSubscription($pdo, stableSubscription(4), $argv[3], 'web:other', $target)
        : People::linkOrderDebtor($pdo, stableOrder(20), stableSubscription(4), $argv[3], 'web:other', $target);
    echo $inserted ? "inserted\n" : "replayed\n";
    exit;
}
same($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Fixture requires an empty database');
$pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, bottype VARCHAR(32), user_info TEXT, Status VARCHAR(40))
    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
ManualSales::install($pdo);
People::install($pdo);
People::install($pdo);
$columns = $pdo->query("SELECT t.ENGINE, c.COLLATION_NAME FROM information_schema.TABLES t
    JOIN information_schema.COLUMNS c USING (TABLE_SCHEMA, TABLE_NAME)
    WHERE t.TABLE_SCHEMA=DATABASE() AND t.TABLE_NAME IN
        ('admin_manual_person','admin_manual_subscription_person','admin_manual_order_debtor')
        AND c.COLUMN_NAME IN ('id','person_id','order_id','subscription_id')")->fetchAll(PDO::FETCH_NUM);
same($columns, array_fill(0, 6, ['InnoDB', 'ascii_bin']), 'New identifiers have native exact ASCII schema');
$pdo->beginTransaction();
throws(LogicException::class, 'manual_person_schema_requires_no_transaction', static fn () => People::install($pdo));
same($pdo->inTransaction(), true, 'Schema entry point cannot implicitly commit caller work');
$pdo->rollBack();
same(People::directory($pdo), [], 'Empty directory');
same(People::dossier($pdo, stableOrder(100)), null, 'Absent person is distinct from a zero dossier');
same(People::reconcile($pdo)['active'], balances(0, '0', '0', '0'), 'Empty ledger');
$pdo->statements = [];
foreach (['', " \u{00a0}", "\xff", "name\n", "name\u{2028}", "name\u{202e}", str_repeat('ش', 121)] as $invalid) {
    throws(InvalidArgumentException::class, 'manual_person_invalid_name', static fn () => People::createPerson($pdo, $invalid));
}
throws(InvalidArgumentException::class, 'manual_person_invalid_id', static fn () => People::dossier($pdo, strtoupper(stableOrder(1))));
throws(InvalidArgumentException::class, 'manual_person_invalid_id', static fn () => People::dossier($pdo, stableOrder(1), stableSubscription(1) . ' '));
throws(InvalidArgumentException::class, 'manual_person_invalid_actor', static fn () => People::linkSubscription($pdo, stableSubscription(1), stableOrder(1), ''));
throws(InvalidArgumentException::class, 'manual_person_invalid_page', static fn () => People::directory($pdo, 100001));
throws(InvalidArgumentException::class, 'manual_person_invalid_page', static fn () => People::directory($pdo, 0, 101));
throws(InvalidArgumentException::class, 'manual_person_invalid_evidence', static fn () => People::reviewOrders($pdo, 'all'));
same($pdo->statements, [], 'Reject malformed input before SQL');
$pdo->failNextBegin = true;
throws(RuntimeException::class, 'manual_person_begin_failed', static fn () => People::createPerson($pdo, 'uncommitted'));
same(People::directory($pdo), [], 'Failed BEGIN cannot fall back to autocommitting writes');
$pdo->beginTransaction();
throws(LogicException::class, 'manual_person_nested_transaction', static fn () => People::createPerson($pdo, 'nested'));
same($pdo->inTransaction(), true, 'A nested write cannot dispose of caller work');
$pdo->rollBack();
$person = People::createPerson($pdo, '  علی‌رضا  ');
$other = People::createPerson($pdo, 'علی‌رضا');
$empty = People::createPerson($pdo, str_repeat('ش', 120));
same(ManualSales::validId($person) && $person !== $other, true, 'Independent same-name people have distinct stable IDs');
same(People::dossier($pdo, $person)['display_name'], 'علی‌رضا', 'Trim and retain legitimate Persian join control');
same(People::dossier($pdo, $empty)['active'], balances(0, '0', '0', '0'), 'Existing person with zero totals');
$directory = array_column(People::directory($pdo), 'id');
$sorted = [$person, $other, $empty];
sort($sorted, SORT_STRING);
same($directory, $sorted, 'Deterministic directory order');
same(array_column(People::directory($pdo, 1, 1), 'id'), [$sorted[1]], 'Bounded directory page');

$subscription = $pdo->prepare("INSERT INTO admin_manual_subscription
    (id,panel_code,panel_name,username,created_at) VALUES (?, 'fixture','Synthetic','legacy-name',100)");
foreach ([stableSubscription(1), stableSubscription(2), stableSubscription(3), stableSubscription(4),
    strtoupper(stableSubscription(5))] as $id) {
    $subscription->execute([$id]);
}
$order = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,admin_id,customer_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at,paid_at,subscription_id)
    VALUES (?, 'fixture', ?, 'fixture','Synthetic','legacy-name',1,30,?,1,?,100,?,?,?)");
$maximum = '18446744073709551615';
foreach ([
    [1, $maximum, 'delivered', 100, null, 1], [2, $maximum, 'delivered', 100, 100, 1], [3, '72', 'delivered', 100, null, 2],
    [4, '7', 'delivered', 100, null, 1], [5, '15', 'delivered', 100, null, 2], [6, '0', 'delivered', 100, 0, 2],
    [7, '80', 'delivered', 100, null, 9], [8, '8', 'delivered', 100, 100, null], [9, '90', 'delivered', 100, null, 3],
    [10, '100', 'review', null, null, 1], [11, '200', 'provisioning', null, null, 1], [12, '33', 'failed', null, null, 2],
    [13, '51', 'delivered', 100, 100, 2], [14, '22', 'delivered', 100, null, 1], [16, '9', 'delivered', 100, 100, 5],
    [17, '39', 'deleted', null, null, 2], [18, '0', 'delivered', 100, null, 1],
] as [$number, $amount, $state, $delivery, $paid, $sub]) {
    $id = $sub === null ? null : stableSubscription($sub);
    $order->execute([stableOrder($number), $person, $amount, $state, $delivery, $paid, $sub === 5 ? strtoupper($id) : $id]);
}
$order->execute([strtoupper(stableOrder(15)), $person, '4', 'delivered', 100, null, stableSubscription(1)]);
$pdo->prepare("INSERT INTO invoice VALUES (?, 'admin_manual_sale', '{\"synthetic\":true}', 'active')")->execute([stableOrder(3)]);
$pdo->prepare("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
    VALUES (?,1,'fixture',100,'received',51,'Synthetic receipt')")->execute([stableOrder(13)]);
$pdo->prepare("INSERT INTO admin_manual_sale_price VALUES (?,2,'fixture',110,50,51,'Synthetic price evidence')")->execute([stableOrder(13)]);
$source = sourceSnapshot($pdo);
$before = People::reconcile($pdo);
same($before['active'], legacyTotals($pdo), 'Initial reconciliation equals the legacy delivered ledger');
same($before['assigned'], balances(0, '0', '0', '0'), 'No implicit person matching using the legacy customer_id');

foreach ([1, 2, 3] as $sub) {
    same(People::linkSubscription($pdo, stableSubscription($sub), $person, 'web:first'), true, 'Initial subscription link');
}
same(People::reconcile($pdo), $before, 'Initial subscription links cannot assign old orders');
$subMapping = $pdo->query('SELECT * FROM admin_manual_subscription_person ORDER BY subscription_id')->fetchAll(PDO::FETCH_ASSOC);
same(People::linkSubscription($pdo, stableSubscription(1), $person, 'web:second'), false, 'Replayed subscription link');
throws(DomainException::class, 'manual_person_subscription_conflict', static fn () => People::linkSubscription($pdo, stableSubscription(1), $other, 'web:first'));
throws(DomainException::class, 'manual_person_subscription_missing', static fn () => People::linkSubscription($pdo, stableSubscription(5), $person, 'web:first'));
throws(DomainException::class, 'manual_person_missing', static fn () => People::linkSubscription($pdo, stableSubscription(1), stableOrder(200), 'web:first'));
same($pdo->query('SELECT * FROM admin_manual_subscription_person ORDER BY subscription_id')->fetchAll(PDO::FETCH_ASSOC),
    $subMapping, 'Subscription replay and rejection keep original actor and time');

foreach ([[1, 1, $person], [2, 1, $person], [3, 2, $person], [4, 1, $other], [6, 2, $other], [9, 3, $person],
    [13, 2, $person], [14, 1, $other]] as [$sale, $sub, $debtor]) {
    same(People::linkOrderDebtor($pdo, stableOrder($sale), stableSubscription($sub), $debtor, 'web:first'), true, 'Explicit historical debtor');
}
$orderMapping = $pdo->query('SELECT * FROM admin_manual_order_debtor ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC);
same(People::linkOrderDebtor($pdo, stableOrder(4), stableSubscription(1), $other, 'web:replay'), false, 'Replayed debtor preserves identity');
throws(DomainException::class, 'manual_person_order_debtor_conflict',
    static fn () => People::linkOrderDebtor($pdo, stableOrder(4), stableSubscription(1), $person, 'web:wrong'));
throws(DomainException::class, 'manual_person_order_subscription_mismatch',
    static fn () => People::linkOrderDebtor($pdo, stableOrder(1), stableSubscription(2), $person, 'web:wrong'));
foreach ([10, 11, 12, 17] as $number) {
    $sub = $number <= 11 ? 1 : 2;
    throws(DomainException::class, 'manual_person_order_not_delivered',
        static fn () => People::linkOrderDebtor($pdo, stableOrder($number), stableSubscription($sub), $person, 'web:first'));
}
throws(DomainException::class, 'manual_person_order_missing',
    static fn () => People::linkOrderDebtor($pdo, stableOrder(15), stableSubscription(1), $person, 'web:first'));
$pdo->failNextCommit = true;
throws(RuntimeException::class, 'manual_person_commit_failed',
    static fn () => People::linkOrderDebtor($pdo, stableOrder(5), stableSubscription(2), $person, 'web:first'));
same($pdo->inTransaction(), false, 'Rollback closes transaction after failed commit');
same($pdo->query('SELECT * FROM admin_manual_order_debtor ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC),
    $orderMapping, 'Rejected, replayed and rolled-back operations preserve bindings byte-for-byte');
same(sourceSnapshot($pdo), $source, 'Class does not mutate legacy order, subscription, invoice, payment or price rows');
People::install($pdo);
same(sourceSnapshot($pdo), $source, 'Repeated additive schema method leaves existing source bytes intact');
same($pdo->query('SELECT * FROM admin_manual_order_debtor ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC),
    $orderMapping, 'Repeated schema method preserves people bindings');
$duplicate = throws(PDOException::class, '', static fn () => $pdo->exec(
    'INSERT INTO admin_manual_order_debtor SELECT * FROM admin_manual_order_debtor LIMIT 1'));
same((int) $duplicate->errorInfo[1], 1062, 'The physical table rejects duplicate order identity');
$restricted = throws(PDOException::class, '',
    static fn () => $pdo->prepare('DELETE FROM admin_manual_person WHERE id=?')->execute([$other]));
same((int) $restricted->errorInfo[1], 1451, 'Deleting a person cannot cascade through historical debtors');

// Use the real retirement path, then inject two synthetic inconsistencies for review.
ManualSales::removeSubscription($pdo, stableSubscription(3), null);
$pdo->prepare('UPDATE admin_manual_sale SET subscription_id=? WHERE id=?')->execute([stableSubscription(1), stableOrder(13)]);
$pdo->prepare('DELETE FROM admin_manual_sale WHERE id=?')->execute([stableOrder(14)]);
$source = sourceSnapshot($pdo);
same($pdo->query('SELECT * FROM admin_manual_order_debtor ORDER BY order_id')->fetchAll(PDO::FETCH_ASSOC),
    $orderMapping, 'Retirement or source drift cannot erase a historical debtor');
throws(DomainException::class, 'manual_person_order_debtor_conflict',
    static fn () => People::linkOrderDebtor($pdo, stableOrder(13), stableSubscription(1), $person, 'web:wrong'));
$reconcile = People::reconcile($pdo);
same($reconcile['active'], balances(12, '36893488147419103476', '18446744073709551683', '18446744073709551793'), 'Exact global totals');
same($reconcile['active'], legacyTotals($pdo), 'Reconciliation preserves legacy report totals after retirement');
same($reconcile['assigned'], balances(5, '36893488147419103309', $maximum, '18446744073709551694'), 'Exact assigned partition');
same($reconcile['unassigned'], balances(7, '167', '68', '99'), 'Unassigned includes unresolved active rows without double counting');
same($reconcile['ledger'], balances(13, '36893488147419103566', '18446744073709551683', '18446744073709551883'),
    'Retained ledger adds the evidenced delivery after removing the subscription');
same($reconcile['archived'], balances(1, '90', '0', '90'), 'Retirement without prior delivery never books');
same($reconcile['ledger_assigned'], balances(6, '36893488147419103399', $maximum, '18446744073709551784'),
    'Historical debtor keeps the exact archived receivable');
same($reconcile['ledger_unassigned'], $reconcile['unassigned'], 'Unresolved ledger remains an independent partition');
same($reconcile['evidence'], ['assigned' => 5, 'unassigned' => 2, 'orphan' => 4, 'conflict' => 1,
    'retired' => 2, 'uncertain' => 2, 'failed' => 1], 'Disjoint source order evidence');
same([$reconcile['missing_order_bindings'], $reconcile['missing_subscription_bindings']], [1, 1], 'Missing binding source counts');
same(array_column(People::reviewOrders($pdo, 'retired'), 'order_id'), [stableOrder(9), stableOrder(17)], 'Retired remains reviewable');
same(array_column(People::reviewOrders($pdo, 'retired'), 'source_subscription_exists'), [0, 1],
    'Retired orders expose separate subscription evidence');
same(array_column(People::reviewOrders($pdo, 'orphan', 0, 1), 'order_id'), [strtoupper(stableOrder(15))], 'Native binary ordering and limit');
same(array_column(People::reviewOrders($pdo, 'uncertain'), 'state'), ['review', 'provisioning'], 'Uncertain delivery remains visible');
same(array_column(People::reviewOrders($pdo, 'failed'), 'state'), ['failed'], 'Failed delivery is distinct');
same(array_column(People::missingOrderBindings($pdo), 'person_id'), [$other], 'Missing order retains original debtor');
same(array_column(People::subscriptions($pdo, $person), 'evidence'), ['linked', 'linked', 'orphan'], 'Current links show missing source separately');
same(People::dossier($pdo, $person)['active'], balances(3, '36893488147419103302', $maximum, '18446744073709551687'), 'Person totals across subscriptions');
same(People::dossier($pdo, $person, stableSubscription(1))['active'],
    balances(2, '36893488147419103230', $maximum, $maximum), 'Subscription-filtered person totals');
same(People::dossier($pdo, $person, stableSubscription(3))['active'], balances(0, '0', '0', '0'), 'Retired subscription has review evidence, no active totals');
same(People::dossier($pdo, $person, stableSubscription(3))['ledger'], balances(1, '90', '0', '90'), 'Retired dossier retains the exact balance');
$historical = People::dossierSubscriptions($pdo, $other, 0, 1)[0];
same([$historical['subscription_id'], $historical['current_owner_id'], $historical['is_current_owner'], $historical['attributed']],
    [stableSubscription(1), $person, false, balances(1, '7', '0', '7')], 'Historical subscription page does not inherit current-owner orders');
same(People::dossier($pdo, $other)['active'], balances(2, '7', '0', '7'), 'Debtor is independent of current person and zero adds no paid amount');
$free = People::dossierOrders($pdo, $other, stableSubscription(2))[0];
same([$free['amount'], $free['paid_at']], ['0', '0'], 'Zero-value order retains paid_at evidence without inferring cash');
same(array_column(People::dossierOrders($pdo, $person, stableSubscription(2)), 'evidence'), ['assigned', 'conflict'],
    'Changed legacy reference is visible under the recorded subscription');
$pdo->statements = [];
$directoryLedger = People::directoryLedger($pdo);
same(count($pdo->statements), 1, 'Directory active balances use one query');
same(array_column($directoryLedger, 'id'), $sorted, 'Ledger directory uses the existing stable ordering');
foreach ($directoryLedger as $entry) {
    same($entry['active'], People::dossier($pdo, $entry['id'])['active'], 'Directory and dossier share exact active-order criteria');
}
same(array_column(People::directoryLedger($pdo, status: 'settled'), 'id'), [$empty], 'Zero active balance matches the no-debt filter');
$debtors = [$other, $person];
sort($debtors, SORT_STRING);
same(array_column(People::directoryLedger($pdo, 'علی‌رضا', 'debtor'), 'id'), $debtors, 'Debtor search preserves distinct people with the same name');
same(array_column(People::directoryLedger($pdo, 'علی‌رضا', 'debtor', 1, 1), 'id'), [$debtors[1]], 'Filtered pagination is deterministic');
same(array_column(People::directoryLedger($pdo, $person), 'id'), [$person], 'Exact immutable ID is searchable');
same(People::directoryLedger($pdo, '%_!'), [], 'Wildcard characters are treated as literal search text');
same(People::dossierOrder($pdo, $other, stableOrder(1)), null, 'Order details cannot cross person context');
same(People::dossierOrder($pdo, $other, stableOrder(4))['debtor_id'], $other, 'Details preserve historical debtor independently of subscription owner');
same(People::dossierOrder($pdo, $other, stableOrder(4))['current_owner_id'], $person, 'Details carry current ownership as a separate field');
same(People::assignmentTarget($pdo, stableSubscription(2), stableOrder(4)), null, 'Preview cannot select a foreign subscription for an order');
same(People::assignmentTarget($pdo, stableSubscription(1), stableOrder(10)), null, 'Preview excludes unresolved delivery');
same(People::assignmentTarget($pdo, stableSubscription(1), stableOrder(4))['person_id'], $other, 'Preview exposes any existing debtor without inferring an owner');
same(array_column(People::subscriptions($pdo, $person, includeDetails: true), 'username'), ['legacy-name', 'legacy-name', null],
    'Subscription display includes only evidence from the exact source row');
People::checkWorkspace($pdo);
same(array_column(People::dossierOrders($pdo, $other), 'evidence'), ['assigned', 'assigned', 'orphan'],
    'Missing source stays in historical debtor dossier');
same(sourceSnapshot($pdo), $source, 'All read models leave the source byte-identical');

$pdo->statements = [];
People::directory($pdo);
People::dossier($pdo, $person);
People::dossierOrders($pdo, $person);
People::subscriptions($pdo, $person);
People::reconcile($pdo);
People::reviewOrders($pdo, 'orphan');
People::missingOrderBindings($pdo);
same(count($pdo->statements), 7, 'Each public read uses one prepared SELECT');
same(count(array_filter($pdo->statements, static fn (string $sql): bool => str_starts_with($sql, 'SELECT '))), 7, 'Read calls issue only SELECTs');
$pdo->statements = [];
$workflow = People::workflowEvidence($pdo, stableSubscription(1), stableOrder(1));
same([$workflow['current_id'], $workflow['state'], $workflow['amount'], count($pdo->statements)],
    [$person, 'delivered', $maximum, 1], 'Operational evidence reads exact ledger and complete amount in one query');
$foreign = People::workflowEvidence($pdo, stableSubscription(2), stableOrder(1));
same([$foreign['order_id'], $foreign['debtor_id'], $foreign['amount']], [null, null, null], 'Foreign order facts cannot cross subscription');
$notDelivered = People::workflowEvidence($pdo, stableSubscription(4));
throws(DomainException::class, 'manual_person_subscription_not_delivered',
    static fn () => People::linkSubscription($pdo, stableSubscription(4), $person, 'web:preview', $notDelivered));
$order->execute([stableOrder(20), $person, '25', 'delivered', 100, null, stableSubscription(4)]);
$source = sourceSnapshot($pdo);
contend($pdo, 'order', $other, $person);
same(People::subscriptions($pdo, $other), [], 'Recording a debtor does not bind the subscription');
$beforeLink = People::dossier($pdo, $other, stableSubscription(4));
contend($pdo, 'subscription', $person, $other);
same(People::dossier($pdo, $other, stableSubscription(4)), $beforeLink, 'Later subscription linking cannot move a historical debt');
same(sourceSnapshot($pdo), $source, 'Concurrent binding paths do not change source data');

$pdo->exec('RENAME TABLE admin_manual_order_debtor TO fixture_hidden_debtors');
throws(PDOException::class, '', static fn () => People::reconcile($pdo));
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
throws(RuntimeException::class, 'manual_person_statement_failed', static fn () => People::dossier($pdo, $person));
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('RENAME TABLE fixture_hidden_debtors TO admin_manual_order_debtor');
if (($argv[1] ?? '') === '--benchmark') {
    $pdo->statements = null;
    $pdo->beginTransaction();
    $addPerson = $pdo->prepare("INSERT INTO admin_manual_person VALUES (?,'Benchmark person',100)");
    $attribute = $pdo->prepare("INSERT INTO admin_manual_order_debtor VALUES (?,?,?,'fixture',100)");
    $benchmarkPeople = [];
    for ($i = 0; $i < 100; $i++) {
        $benchmarkPeople[$i] = sprintf('ef%014x', $i);
        $addPerson->execute([$benchmarkPeople[$i]]);
    }
    for ($i = 1000; $i < 5000; $i++) {
        $order->execute([stableOrder($i), null, '1234', 'delivered', 100, $i % 2 === 0 ? 100 : null, stableSubscription(1)]);
        $attribute->execute([stableOrder($i), stableSubscription(1), $benchmarkPeople[$i % 100]]);
    }
    $pdo->commit();
    same(People::reconcile($pdo)['active'], legacyTotals($pdo), 'Large fixture legacy parity');
    $reads = [
        'legacy' => static fn () => legacyTotals($pdo),
        'directory' => static fn () => People::directoryLedger($pdo),
        'debtor' => static fn () => People::directoryLedger($pdo, status: 'debtor'),
        'settled_search' => static fn () => People::directoryLedger($pdo, 'Benchmark person', 'settled'),
        'reconcile' => static fn () => People::reconcile($pdo),
        'dossier' => static fn () => People::dossier($pdo, $person),
    ];
    $samples = [];
    for ($i = 0; $i < 35; $i++) {
        foreach ($reads as $label => $read) {
            $start = hrtime(true);
            $read();
            if ($i >= 5) $samples[$label][] = (hrtime(true) - $start) / 1000000;
        }
    }
    foreach ($samples as $label => $times) {
        sort($times);
        printf("%s median=%.3f ms p95=%.3f ms\n", $label, ($times[14] + $times[15]) / 2, $times[28]);
    }
}
echo "PLAT-030 passed exact reconciliation, separate bindings, bounded reads, rollback, and two competing-writer checks.\n";
