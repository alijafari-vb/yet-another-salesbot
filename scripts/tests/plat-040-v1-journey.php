<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Admin\Reporting\RebeccaInventory as Inventory;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function journeySame(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . ': ' . var_export([$actual, $expected], true));
    }
}

function journeyBalance(int $orders, string $booked, string $paid, string $outstanding): array
{
    return compact('orders', 'booked', 'paid', 'outstanding');
}

function journeySnapshot(PDO $pdo): array
{
    $snapshot = [];
    foreach (['admin_manual_sale' => 'id', 'admin_manual_subscription' => 'id', 'admin_manual_person' => 'id',
        'admin_manual_order_debtor' => 'order_id', 'admin_manual_subscription_person' => 'subscription_id',
        'admin_manual_sale_payment' => 'sale_id,revision', 'admin_manual_sale_price' => 'sale_id,revision',
        'invoice' => 'id_invoice'] as $table => $order) {
        $snapshot[$table] = $pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $snapshot;
}

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

final class JourneyReadMeter extends PDO
{
    public int $preparedReads = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->preparedReads += (int) str_starts_with($query, 'SELECT ');
        return parent::prepare($query, $options);
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
journeySame(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=\d+;)?dbname=faoxima_plat_040_v1_journey(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn),
    1, 'Use a fresh disposable loopback database for PLAT-040');
$pdo = new JourneyReadMeter($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
journeySame($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Fixture requires an empty schema');
$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, bottype VARCHAR(32), user_info TEXT, Status VARCHAR(40)) ENGINE=InnoDB');
ManualSales::install($pdo);
People::install($pdo);

$debtor = People::createPerson($pdo, '  مشتری آزمایشی  ');
$owner = People::createPerson($pdo, 'مشتری آزمایشی');
$archiveDebtor = People::createPerson($pdo, 'بدهکار بایگانی');
$subscription = '1000000000000001';
$archive = '1000000000000002';
$recorded = '1000000000000003';
$different = '1000000000000004';
$missing = '1000000000000005';
$id = static fn (int $number): string => sprintf('200000000000%04x', $number);
$maximum = '18446744073709551615';
$zero = journeyBalance(0, '0', '0', '0');
$sub = $pdo->prepare("INSERT INTO admin_manual_subscription
    (id,panel_code,panel_name,username,provider_id,link,created_at)
    VALUES (?,'main','Panel','same-alias',?,'https://private-fixture.invalid/bearer',100)");
foreach ([$subscription, $archive, $recorded, $different] as $index => $localId) {
    $sub->execute([$localId, (string) ($index + 10)]);
}
$order = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,subscription_id,admin_id,customer_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at,paid_at)
    VALUES (?,?,'101',?,'main','Panel','same-alias',1,30,?,1,?,100,?,?)");
foreach ([
    [1, $subscription, $maximum, 'delivered', 100, null], [2, $subscription, '800', 'delivered', 100, null],
    [3, $subscription, '11', 'delivered', 100, null], [4, $subscription, '8', 'failed', null, null],
    [5, $subscription, '700', 'review', null, 100], [6, $subscription, '0', 'delivered', 100, 100],
    [7, $archive, '40', 'delivered', null, null], [8, $archive, '25', 'delivered', 100, 100],
    [9, $recorded, '100', 'delivered', 100, null], [10, $missing, '60', 'delivered', 100, null],
    [11, $archive, '500', 'failed', null, null],
] as [$number, $localId, $amount, $state, $delivery, $paidAt]) {
    $order->execute([$id($number), $localId, $owner, $amount, $state, $delivery, $paidAt]);
}
People::linkSubscription($pdo, $subscription, $debtor, 'fixture');
People::linkSubscription($pdo, $archive, $owner, 'fixture');
People::linkSubscription($pdo, $different, $owner, 'fixture');
foreach ([[1, $subscription, $debtor], [2, $subscription, $debtor], [6, $subscription, $owner],
    [7, $archive, $archiveDebtor], [8, $archive, $debtor], [9, $recorded, $debtor]] as [$number, $localId, $person]) {
    People::linkOrderDebtor($pdo, $id($number), $localId, $person, 'fixture');
}
// Reproduce imported reassignment and a mismatched legacy binding directly in fixture rows.
$pdo->prepare('UPDATE admin_manual_subscription_person SET person_id=? WHERE subscription_id=?')->execute([$owner, $subscription]);
$pdo->prepare('UPDATE admin_manual_sale SET subscription_id=? WHERE id=?')->execute([$different, $id(9)]);
for ($revision = 0; $revision < 9; $revision++) {
    ManualSales::changePayment($pdo, $id(2), '101', $revision, $revision % 2 === 0, 'Synthetic receipt correction');
}
ManualSales::changeAmount($pdo, $id(2), '101', 9, 900, 'Synthetic price correction');
ManualSales::changePayment($pdo, $id(2), '101', 11, true, 'Synthetic corrected receipt');
$before = People::reconcile($pdo);
journeySame($before['active'], journeyBalance(8, '18446744073709552751', '925', '18446744073709551826'), 'Delivered ledger before removal');
ManualSales::removeSubscription($pdo, $archive, null);
$snapshot = journeySnapshot($pdo);

$pdo->exec('START TRANSACTION READ ONLY');
try {
    $after = People::reconcile($pdo);
    journeySame($after['ledger'], $before['active'], 'Removal preserves the exact retained total');
    journeySame($after['active'], journeyBalance(6, '18446744073709552686', '900', '18446744073709551786'), 'Legacy active totals keep their existing definition');
    journeySame($after['archived'], journeyBalance(2, '65', '25', '40'), 'Archived delivery and payment are retained, archived failure excluded');
    journeySame($after['ledger_assigned'], journeyBalance(5, '18446744073709552580', '925', '18446744073709551655'), 'Known historical debtors cover both active and archived orders');
    journeySame($after['ledger_unassigned'], journeyBalance(3, '171', '0', '171'), 'Missing, unassigned and conflicting records reconcile independently');
    $authoritative = $pdo->query("SELECT COUNT(*) AS orders, CAST(SUM(amount) AS CHAR) AS booked,
        CAST(SUM(IF(paid_at IS NULL,0,amount)) AS CHAR) AS paid, CAST(SUM(IF(paid_at IS NULL,amount,0)) AS CHAR) AS outstanding
        FROM admin_manual_sale WHERE id IN ('" . implode("','", array_map($id, [1, 2, 3, 6, 7, 8, 9, 10])) . "')")->fetch(PDO::FETCH_ASSOC);
    journeySame($authoritative, $after['ledger'], 'Independent authoritative row set exactly matches the retained total');

    $sameName = [$owner, $debtor];
    sort($sameName, SORT_STRING);
    journeySame(array_column(People::directoryLedger($pdo, '  مشتری آزمایشی '), 'id'), $sameName, 'Normalized search keeps identical names independent');
    journeySame(array_column(People::directoryLedger($pdo, 'بدهکار بایگانی', 'debtor'), 'id'), [], 'Legacy debt filter stays active by default');
    journeySame(array_column(People::directoryLedger($pdo, 'بدهکار بایگانی', 'debtor', includeArchived: true), 'id'),
        [$archiveDebtor], 'Retained debt filter finds the archive-only debtor');
    journeySame(People::dossier($pdo, $archiveDebtor)['ledger'], journeyBalance(1, '40', '0', '40'), 'Archive-only person keeps the receivable');
    journeySame(People::dossier($pdo, $owner)['ledger'], journeyBalance(1, '0', '0', '0'), 'Current owner neither inherits old debt nor lost subscriptions');
    $subscriptions = People::dossierSubscriptions($pdo, $debtor);
    journeySame(array_column($subscriptions, 'subscription_id'), [$subscription, $archive, $recorded], 'Bounded dossier combines active and historical references');
    journeySame(People::dossierSubscriptions($pdo, $debtor, 1, 1), [$subscriptions[1]], 'Stable subscription pagination');
    journeySame([$subscriptions[0]['current_owner_id'], $subscriptions[0]['is_current_owner'], $subscriptions[0]['ledger'], $subscriptions[0]['attributed']],
        [$owner, false, journeyBalance(4, '18446744073709552526', '900', '18446744073709551626'),
            journeyBalance(2, '18446744073709552515', '900', $maximum)], 'Subscription totals and debtor-specific totals are independently exact');
    journeySame([$subscriptions[1]['current_owner_id'], $subscriptions[1]['source_exists'], $subscriptions[1]['attributed'], $subscriptions[2]['attributed']],
        [null, false, journeyBalance(1, '25', '25', '0'), $zero], 'Historical dossier retains paid archive and rejects a conflicting attribution');
    foreach ($subscriptions as $row) {
        journeySame($row['attributed'], People::dossier($pdo, $debtor, $row['subscription_id'])['ledger'], 'Subscription and filtered dossier totals agree');
    }
    journeySame(People::dossier($pdo, $debtor)['ledger'], journeyBalance(3, '18446744073709552540', '925', $maximum), 'Person total matches its actual debtor rows');

    $readsBefore = $pdo->preparedReads;
    $history = People::dossierOrderHistory($pdo, $debtor, $id(2));
    journeySame($pdo->preparedReads - $readsBefore, 1, 'Order and event page come from one statement snapshot');
    $tail = People::dossierOrderHistory($pdo, $debtor, $id(2), 1);
    journeySame([count($history['events']), $history['more'], count($tail['events']), $tail['more']], [8, true, 4, false], 'Order history uses stable bounded pages');
    $emptyHistory = People::dossierOrderHistory($pdo, $debtor, $id(1));
    journeySame([$emptyHistory['order']['order_id'], $emptyHistory['events'], $emptyHistory['more']],
        [$id(1), [], false], 'An exact order remains available with no financial journal');
    journeySame(array_column(array_slice($history['events'], 0, 3), 'amount'), ['900', '100', '-800'], 'Receipt and price changes preserve exact signed deltas');
    journeySame([$history['order']['current_owner_id'], $history['order']['debtor_id'], $history['order']['ledger']['paid'],
        People::dossierOrderHistory($pdo, $owner, $id(2))], [$owner, $debtor, '900', null], 'Only the recorded debtor can open this order in person context');
    $conflict = People::dossierOrder($pdo, $debtor, $id(9));
    journeySame([$conflict['attribution'], $conflict['current_owner_id']], ['conflict', null], 'Conflicting reference cannot open another current owner');
    journeySame(array_column(People::reviewOrders($pdo, 'unassigned'), 'order_id'), [$id(3)], 'Unmapped order is not guessed from legacy customer ID');
    journeySame(array_column(People::reviewOrders($pdo, 'orphan'), 'order_id'), [$id(10)], 'Missing subscription stays visible');
    journeySame(People::reviewOrders($pdo, 'uncertain')[0]['ledger']['basis'], 'unbooked', 'Unexpected paid marker does not book an uncertain delivery');
    journeySame(People::reviewOrders($pdo, 'failed')[0]['ledger']['booked'], '0', 'Failed delivery stays visible at zero booked');
    journeySame(array_column(ManualSales::subscriptionOrders($pdo, $subscription, filter: 'paid')['rows'], 'id'), [$id(2)], 'Paid filter skips free and uncertain orders');
    journeySame(ManualSales::subscriptionOrders($pdo, $subscription, 0, 1)['more'], true, 'Order page exposes its lookahead');
    journeySame(array_column(ManualSales::subscriptionOrders($pdo, $subscription, 1, 1)['rows'], 'id'), [$id(2)], 'Equal timestamps are ordered by stable ID');

    $local = Inventory::accountOrders($pdo, 'main', 'Panel', $archive);
    journeySame(array_column($local['rows'], 'reference'), [$id(7), $id(8), $id(11)], 'Exact inventory history preserves retired rows');
    journeySame([$local['rows'][0]['ledger']['outstanding'], $local['rows'][1]['ledger']['paid'], $local['rows'][2]['ledger']['booked']],
        ['40', '25', '0'], 'Inventory ledger agrees with archive and keeps a never-delivered order unbooked');
    journeySame(Inventory::orderEvidence($pdo, 'main', 'Panel', 'manual', $id(7))['ledger'], $local['rows'][0]['ledger'], 'Order and review share exact local ledger evidence');
    journeySame(Inventory::orderEvidence($pdo, 'other', 'Panel', 'manual', $id(7)), ['state' => 'scope_mismatch'], 'Another panel receives no order evidence');
    journeySame(str_contains(json_encode([$subscriptions, $history, $local], JSON_THROW_ON_ERROR), 'private-fixture.invalid'), false,
        'Projections omit delivery secrets');

    $samples = [];
    for ($i = 0; $i < 25; $i++) {
        $start = hrtime(true);
        People::directoryLedger($pdo, 'مشتری آزمایشی', 'debtor', includeArchived: true);
        People::dossierSubscriptions($pdo, $debtor);
        People::dossierOrderHistory($pdo, $debtor, $id(2));
        People::reconcile($pdo);
        $samples[] = (hrtime(true) - $start) / 1e6;
    }
    sort($samples);
    printf("PLAT-040 native PHP %s / %s: 11 source orders, 12 journal events, active/archive reconciliation, read-only journey median=%.3f ms p95=%.3f ms (25 samples).\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $samples[12], $samples[23]);
} finally {
    $pdo->rollBack();
}
journeySame(journeySnapshot($pdo), $snapshot, 'All dossier, search, reconciliation and inventory reads leave source rows byte-identical');
