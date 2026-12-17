<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualReceiptControl as Control;
use Faoxima\Admin\Reporting\ManualReceiptReadiness as Readiness;
use Faoxima\Admin\Reporting\ManualSaleReceipts as Receipts;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesDossier as Dossier;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema as PeopleSchema;
use Faoxima\Admin\Reporting\PanelReport;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$action = $argv[1] ?? '';
if (!in_array($action, ['seed', 'seed-installed', 'measure', 'after-restore'], true)) {
    fwrite(STDERR, "Usage: php receipt-restore-fixture.php seed|seed-installed|measure|after-restore\n");
    exit(2);
}
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
if (!preg_match('/\Amysql:host=[A-Za-z0-9._-]+;dbname=yasb_receipt_rehearsal_[a-z0-9_]+;charset=utf8mb4\z/', $dsn)) {
    throw new RuntimeException('Use a disposable yasb_receipt_rehearsal_ database.');
}
$root = getenv('YASB_REHEARSAL_ROOT') ?: dirname(__DIR__, 3);
require $root . '/src/bootstrap.php';
require $root . '/jdf.php';
restore_exception_handler();
date_default_timezone_set('Asia/Tehran');

$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$order = 'd919000000000001';
$debtor = 'b919000000000001';
$subscription = 'c919000000000001';

$verify = static function (bool $ok, string $message): void {
    if (!$ok) {
        throw new RuntimeException($message);
    }
};
$emit = static fn (array $value) => print json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
$measure = static function () use ($pdo, $verify, $order, $debtor, $subscription): array {
    $sale = ManualSales::find($pdo, $order);
    $verify($sale !== null && $sale['subscription_id'] === $subscription && (int) $sale['amount'] === 780000,
        'Expected the synthetic receipt fixture.');
    $person = Dossier::person($pdo, $debtor)['totals'];
    $service = ManualSales::subscription($pdo, $subscription);
    $day = date('Y-m-d', (int) $sale['created_at']);
    $report = static fn (string $mode): int => (int) PanelReport::load($pdo, PanelReport::filters([
        'tab' => 'manual_sales', 'manual_view' => $mode, 'period' => 'custom', 'from' => $day, 'to' => date('Y-m-d'),
    ]))['all']['net'];
    $collected = ManualSales::collected($sale);
    $outstanding = (int) $sale['amount'] - $collected + 55000;
    $verify((int) $person['collected'] === $collected && (int) $service['collected'] === $collected
        && (int) $person['outstanding'] === $outstanding && (int) $service['debt'] === $outstanding
        && $report('collected') === $collected && $report('unpaid') === $outstanding, 'Projections disagree after restore.');
    return ['paused' => Control::generation($pdo) === null, 'order_booked' => (int) $sale['amount'],
        'order_revision' => (int) $sale['payment_revision'], 'collected' => $collected,
        'order_outstanding' => (int) $sale['amount'] - $collected, 'person_outstanding' => $outstanding];
};

if ($action === 'seed' || $action === 'seed-installed') {
    if ($action === 'seed') {
        $verify($pdo->query('SHOW TABLES')->fetchColumn() === false, 'The fixture requires an empty database.');
        $pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,bottype VARCHAR(32),user_info TEXT)');
        ManualSales::install($pdo);
        PeopleSchema::install($pdo);
        Receipts::install($pdo);
    } else {
        $verify(Control::generation($pdo) === null && (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale')->fetchColumn() === 0,
            'The installed fixture requires an empty, paused receipt ledger.');
    }
    Control::setAccepting($pdo, true);
    $generation = Control::generation($pdo);
    $verify(is_string($generation), 'The fixture receipt writer is open.');
    $pdo->prepare("INSERT INTO admin_manual_person VALUES (?,'Fixture debtor',1700000000)")->execute([$debtor]);
    $pdo->prepare("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at)
        VALUES (?,'r1','Fixture','receipt-restore-fixture',1700000000)")->execute([$subscription]);
    $pdo->exec("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at)
        VALUES ('c919000000000002','r1','Fixture','unverified-legacy-fixture',1700000000)");
    $add = $pdo->prepare("INSERT INTO admin_manual_sale
        (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,paid_at,subscription_id)
        VALUES (?,'101','r1','Fixture','receipt-restore-fixture',10,10,?,2,'delivered',UNIX_TIMESTAMP(),?,?)");
    $add->execute([$order, 780000, null, $subscription]);
    $add->execute(['d919000000000002', 55000, null, $subscription]);
    // A legacy order claimed paid without a journal must stay blocked after every restore.
    $add->execute(['d919000000000003', 80000, 1700000010, 'c919000000000002']);
    $bind = $pdo->prepare("INSERT INTO admin_manual_order_debtor VALUES (?,?,?,'101',1700000000)");
    $bind->execute([$order, $subscription, $debtor]);
    $bind->execute(['d919000000000002', $subscription, $debtor]);
    Receipts::enable($pdo, $order);
    Receipts::receive($pdo, $order, '101', str_repeat('1', 32), 0, 300000, 'cash', 'Fixture receipt', $generation);
    Receipts::receive($pdo, $order, '101', str_repeat('2', 32), 1, 120000, 'card', 'Fixture second receipt', $generation);
    Receipts::reverse($pdo, $order, '101', str_repeat('3', 32), 2, 2, 'Fixture reversal', $generation);
    Control::setAccepting($pdo, false);
    $emit(['discarded_fixture_generation' => $generation, 'projection' => $measure()]);
    exit;
}

if ($action === 'measure') {
    $emit($measure());
    exit;
}

$before = $measure();
$verify($before['paused'] && $before['order_revision'] === 3 && $before['collected'] === 300000,
    'Expected the paused synthetic snapshot, before any restore exercise.');
$summary = Readiness::inspectAll($pdo, 1);
$verify($summary['pages'] === 3 && $summary['blocked_total'] === 1
    && (array) $summary['blocked_reasons'] === ['legacy_settlement_without_receipt' => 1]
    && $summary['managed_totals'] === ['booked' => '780000', 'collected' => '300000', 'outstanding' => '480000'],
    'The complete audit did not preserve the synthetic snapshot totals.');
$old = (string) getenv('YASB_REHEARSAL_OLD_GENERATION');
$verify(preg_match('/\A[a-f0-9]{32}\z/', $old) === 1, 'Provide the discarded synthetic generation.');
try {
    Receipts::receive($pdo, $order, '101', str_repeat('5', 32), 3, 40000, 'cash', 'Fixture paused form', $old);
    throw new RuntimeException('A receipt was accepted while the restored writer was paused.');
} catch (InvalidArgumentException $expected) {
    $verify($measure() === $before, 'Rejected paused write changed the snapshot.');
}
Control::setAccepting($pdo, true);
$fresh = Control::generation($pdo);
$later = (string) getenv('YASB_REHEARSAL_POST_SNAPSHOT_GENERATION');
$verify($later === '' || (preg_match('/\A[a-f0-9]{32}\z/', $later) === 1 && $later !== $old),
    'Provide a distinct generation from the discarded post-snapshot state.');
$obsolete = $later === '' ? [$old] : [$old, $later];
$verify(is_string($fresh) && !in_array($fresh, $obsolete, true), 'Restore must issue a new generation.');
foreach ($obsolete as $generation) {
    try {
        Receipts::receive($pdo, $order, '101', str_repeat('4', 32), 3, 40000, 'cash', 'Fixture stale form', $generation);
        throw new RuntimeException('Stale form was accepted after restore.');
    } catch (InvalidArgumentException $expected) {
        $verify($measure()['order_revision'] === 3, 'Rejected form changed the order.');
    }
}
$submit = static fn (): bool => Receipts::receive($pdo, $order, '101', str_repeat('4', 32),
    3, 40000, 'cash', 'Fixture post-restore receipt', $fresh);
$verify($submit() && !$submit(), 'The post-restore request should take effect once.');
$after = $measure();
$verify($after['order_revision'] === 4 && $after['collected'] === 340000, 'Expected exactly one new receipt.');
$emit(['snapshot' => $before, 'audit' => $summary, 'paused_write_rejected' => true, 'stale_form_rejected' => true, 'replay_effects' => 1,
    'after' => $after]);
