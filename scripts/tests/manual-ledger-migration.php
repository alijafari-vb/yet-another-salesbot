<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualLedgerSchema;
use Faoxima\Admin\Reporting\ManualPeople;
use Faoxima\Admin\Reporting\ManualReceiptControl;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesMigration;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkMigration(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

final class MigrationProbePDO extends PDO
{
    public static ?PDO $probe = null;
    public static bool $backupSeen = false;
    public static bool $pausedAtBackup = false;

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if (self::$probe !== null && str_contains($query, 'SELECT * FROM `admin_manual_subscription`')) {
            self::$backupSeen = true;
            if (ManualReceiptControl::generation(self::$probe) === null) {
                self::$pausedAtBackup = true;
            }
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

$pdo = new MigrationProbePDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
MigrationProbePDO::$probe = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

$pdo->exec('CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,bottype VARCHAR(32),user_info TEXT)');
ManualSales::install($pdo);
$pdo->exec('ALTER TABLE admin_manual_sale ADD COLUMN received_amount BIGINT UNSIGNED NULL');

// Legacy schema created by the previous dossier installer.
$pdo->exec("CREATE TABLE admin_manual_person (
    id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    display_name VARCHAR(120) NOT NULL,
    created_at BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE admin_manual_subscription_person (
    subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id VARCHAR(32) NOT NULL, linked_at BIGINT UNSIGNED NOT NULL,
    KEY idx_amsp_person (person_id, subscription_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE admin_manual_order_debtor (
    order_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
    subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_id VARCHAR(32) NOT NULL, linked_at BIGINT UNSIGNED NOT NULL,
    KEY idx_amod_person (person_id, order_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec('CREATE TABLE user (id VARCHAR(32) PRIMARY KEY, username VARCHAR(120))');
$pdo->exec("INSERT INTO user (id, username) VALUES ('20', 'customerx')");

$p0 = 'b000000000000001';
$p1 = 'b000000000000002';
$pdo->exec("INSERT INTO admin_manual_person VALUES ('$p0','هم‌نام',1700000000),('$p1','هم‌نام',1700000000),('b000000000000003','customerx',1700000000)");

$now = 1700001000;
$sub = $pdo->prepare('INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at) VALUES (?,?,?,?,?)');
foreach ([
    ['c000000000000001', 'sub-one'], ['c000000000000002', 'sub-two'],
    ['c000000000000003', 'sub-three'], ['c000000000000004', 'sub-four'],
] as $row) {
    $sub->execute([$row[0], 'r1', 'Fixture', $row[1], $now]);
}
$secretLink = 'https://secret.invalid/sub/SECRET-LINK-TOKEN-309';
$pdo->prepare('UPDATE admin_manual_subscription SET link=? WHERE id=?')->execute([$secretLink, 'c000000000000001']);
$pdo->exec("INSERT INTO admin_manual_subscription_person VALUES ('c000000000000001','$p1','101',1700000000)");
$pdo->exec("INSERT INTO admin_manual_order_debtor VALUES ('d000000000000011','c000000000000001','$p0','101',1700000000)");

$order = $pdo->prepare("INSERT INTO admin_manual_sale
    (id,admin_id,customer_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,paid_at,
     subscription_id,order_kind,received_amount,delivery_at)
    VALUES (?,'101',?,'r1','Fixture','fixture',10,10,?,2,?,1700001000,?,?,?,?,?)");
$orders = [
    // id, customer_id, amount, state, paid_at, sub, kind, received_amount, delivery_at
    ['d000000000000001', null, 100000, 'delivered', $now, 'c000000000000001', 'sale', null, $now],
    ['d000000000000002', null, 50000, 'delivered', null, 'c000000000000001', 'sale', 0, $now],
    ['d000000000000003', null, 70000, 'delivered', null, 'c000000000000001', 'sale', 40000, $now],
    ['d000000000000004', null, 200000, 'delivered', null, 'c000000000000001', 'debt', null, $now],
    ['d000000000000005', null, 30000, 'delivered', $now, 'c000000000000001', 'sale', null, $now],
    ['d000000000000006', '20', 80000, 'delivered', null, 'c000000000000002', 'sale', null, $now],
    ['d000000000000007', null, 40000, 'delivered', null, 'c000000000000003', 'sale', null, $now],
    ['d000000000000008', null, 50000, 'delivered', null, 'c000000000000004', 'sale', 0, $now],
    ['d000000000000009', null, 90000, 'deleted', $now, 'c000000000000001', 'sale', null, $now],
    ['d000000000000010', null, 0, 'delivered', null, 'c000000000000001', 'sale', null, $now],
    ['d000000000000011', null, 60000, 'delivered', null, 'c000000000000001', 'sale', null, $now],
];
foreach ($orders as $row) {
    $order->execute([$row[0], $row[1], $row[2], $row[3], $row[4], $row[5], $row[6], $row[7], $row[8]]);
}
$pay = $pdo->prepare('INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason) VALUES (?,?,?,?,?,?,?)');
// o2: received 30000 then reversed -30000 -> old net 0 matches received_amount 0.
$pay->execute(['d000000000000002', 1, '101', $now, 'received', 30000, 'partial']);
$pay->execute(['d000000000000002', 2, '101', $now + 1, 'reversed', -30000, 'reverse partial']);
// o3: two received rows net 40000 == received_amount 40000.
$pay->execute(['d000000000000003', 1, '101', $now, 'received', 30000, 'first']);
$pay->execute(['d000000000000003', 2, '101', $now + 1, 'received', 10000, 'second']);
// o8: discrepancy fixture (payments exceed received_amount 0).
$pay->execute(['d000000000000008', 1, '101', $now, 'received', 1000, 'bad']);
$pdo->prepare('INSERT INTO admin_manual_sale_price (sale_id,revision,actor_id,occurred_at,old_amount,new_amount,reason)
    VALUES (?,?,?,?,?,?,?)')->execute(['d000000000000001', 1, '101', $now, 90000, 100000, 'legacy price history']);

ManualLedgerSchema::install($pdo);
checkMigration(ManualLedgerSchema::ready($pdo) && !ManualLedger::active($pdo), 'Ledger installs on legacy schema including old person columns');

$ledgerCount = static fn (): int => (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_ledger')->fetchColumn();
$backupPath = sys_get_temp_dir() . '/yasb309-migration-' . bin2hex(random_bytes(4)) . '.json';

$dryBad = ManualSalesMigration::run($pdo, true);
checkMigration(!$dryBad['ok'] && !$dryBad['committed'] && $ledgerCount() === 0
    && in_array('legacy_payments_exceed_received', array_column($dryBad['discrepancies'], 'reason'), true),
    'Dry-run reports a payment discrepancy without writing');
$realBad = ManualSalesMigration::run($pdo, false, $backupPath);
$backupJson = (string) file_get_contents($backupPath);
$backupData = json_decode($backupJson, true);
$backupSubscriptions = $backupData['tables']['admin_manual_subscription'] ?? [];
$backupSub = array_values(array_filter($backupSubscriptions, static fn (array $row): bool => $row['id'] === 'c000000000000001'))[0] ?? [];
checkMigration(!$realBad['ok'] && !$realBad['committed'] && !ManualLedger::active($pdo) && $ledgerCount() === 0
    && is_file($backupPath) && isset($backupData['tables']['admin_manual_sale'])
    && (ManualReceiptControl::generation($pdo) !== null),
    'Non-zero discrepancy stops migration, rolls back ledger, restores writes and keeps a backup snapshot');
checkMigration(MigrationProbePDO::$backupSeen && MigrationProbePDO::$pausedAtBackup,
    'Migration pauses the shared write control before taking the backup snapshot');
checkMigration(!str_contains($backupJson, $secretLink) && !str_contains($backupJson, 'SECRET-LINK-TOKEN-309')
    && array_key_exists('link', $backupSub) && $backupSub['link'] === null
    && in_array('admin_manual_subscription.link', $backupData['redacted_columns'] ?? [], true)
    && (string) $pdo->query("SELECT link FROM admin_manual_subscription WHERE id='c000000000000001'")->fetchColumn() === $secretLink,
    'Backup redacts subscription access links and leaves the live subscription link intact');
if (DIRECTORY_SEPARATOR !== '\\') {
    checkMigration((fileperms($backupPath) & 0777) === 0600, 'Backup file is mode 0600 on POSIX');
}
unlink($backupPath);

$pdo->exec("UPDATE admin_manual_sale SET received_amount=1000 WHERE id='d000000000000008'");
$dry = ManualSalesMigration::run($pdo, true);
checkMigration($dry['ok'] && !$dry['committed'] && $ledgerCount() === 0 && !ManualLedger::active($pdo)
    && $dry['total']['diff'] === 0, 'Dry-run computes zero difference and commits nothing');
checkMigration(ManualPeople::find($pdo, $p1)['normalized_name'] === '', 'Dry-run leaves legacy rows untouched');

$real = ManualSalesMigration::run($pdo, false, $backupPath);
checkMigration($real['ok'] && $real['committed'] && ManualLedger::active($pdo) && $ledgerCount() > 0,
    'Migration commits after exact per-person reconciliation');
checkMigration(count(array_filter($real['people'], static fn (array $p): bool => $p['diff'] !== 0)) === 0
    && $real['total']['old_debt'] === 509000 && $real['total']['ledger_debt'] === 509000 && $real['total']['diff'] === 0,
    'Per-person and total reconciliation difference is exactly zero');

$debtByPerson = array_column($real['people'], 'ledger_debt', 'person_id');
checkMigration($debtByPerson[$p1] === 280000 && $debtByPerson[$p0] === 60000, 'Historical debtors and owners keep their balances');
$customerPerson = ManualPeople::byCreateKey($pdo, 'mig:customer:20');
$unnamedThree = ManualPeople::byCreateKey($pdo, 'mig:subscription:c000000000000003');
$unnamedFour = ManualPeople::byCreateKey($pdo, 'mig:subscription:c000000000000004');
checkMigration($customerPerson !== null && $customerPerson['display_name'] === 'customerx'
    && (int) $customerPerson['needs_naming'] === 0 && $debtByPerson[$customerPerson['id']] === 80000
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_person WHERE display_name='customerx'")->fetchColumn() === 2,
    'Customer migration creates a distinct person by customer key and never merges by name');
checkMigration($unnamedThree !== null && $unnamedFour !== null
    && str_starts_with($unnamedThree['display_name'], 'مشتری بدون نام #')
    && (int) $unnamedThree['needs_naming'] === 1 && (int) $unnamedFour['needs_naming'] === 1
    && $debtByPerson[$unnamedThree['id']] === 40000 && $debtByPerson[$unnamedFour['id']] === 49000,
    'Missing names get a flagged placeholder person per subscription');
checkMigration((int) $pdo->query("SELECT COUNT(*) FROM admin_manual_person WHERE display_name='هم‌نام'")->fetchColumn() === 2,
    'Homonyms remain separate after migration');

checkMigration(ManualPeople::find($pdo, $p1)['normalized_name'] !== ''
    && ManualSales::find($pdo, 'd000000000000001')['person_id'] === $p1
    && ManualSales::find($pdo, 'd000000000000011')['person_id'] === $p0
    && (string) $pdo->query("SELECT person_id FROM admin_manual_subscription WHERE id='c000000000000001'")->fetchColumn() === $p1,
    'Migration sets subscription owner and keeps explicit order debtor snapshots');

$debtOrderLedger = $pdo->query("SELECT kind, amount, reason FROM admin_manual_ledger WHERE order_id='d000000000000004' AND kind='manual_increase'")->fetch(PDO::FETCH_ASSOC);
checkMigration($debtOrderLedger !== false && (int) $debtOrderLedger['amount'] === 200000
    && $debtOrderLedger['reason'] === 'بدهی قبلی (مهاجرت)', 'Legacy debt order becomes manual_increase with migration reason');
$legacyPayment = $pdo->query("SELECT kind, amount, reason FROM admin_manual_ledger WHERE order_id='d000000000000005' AND kind='payment'")->fetch(PDO::FETCH_ASSOC);
checkMigration($legacyPayment !== false && (int) $legacyPayment['amount'] === -30000
    && $legacyPayment['reason'] === 'پرداخت تاریخی (مهاجرت)', 'Paid_at-only settlement becomes a historical payment row');
$reopened = $pdo->query("SELECT order_id FROM admin_manual_ledger_allocation WHERE amount>0 GROUP BY order_id HAVING SUM(amount)=40000")->fetchColumn();
checkMigration($reopened === 'd000000000000003', 'Payments are allocated to their referenced orders during migration');
checkMigration((int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE order_id='d000000000000009'")->fetchColumn() === 0,
    'Deleted legacy orders are not migrated as debt');

$countBefore = $ledgerCount();
$paymentsBefore = (int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale_payment')->fetchColumn();
$saleAmountBefore = (string) $pdo->query("SELECT GROUP_CONCAT(amount ORDER BY id) FROM admin_manual_sale")->fetchColumn();
$dryAgain = ManualSalesMigration::run($pdo, true);
$realAgain = ManualSalesMigration::run($pdo, false, $backupPath);
checkMigration($dryAgain['ok'] && !$dryAgain['committed'] && $dryAgain['created'] === 0
    && $realAgain['ok'] && $realAgain['committed'] && $realAgain['created'] === 0 && $realAgain['skipped'] > 0
    && $ledgerCount() === $countBefore && ManualReceiptControl::generation($pdo) !== null,
    'Repeated migration and dry-run are idempotent and restore the open write control');
checkMigration((int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale_payment')->fetchColumn() === $paymentsBefore
    && (string) $pdo->query("SELECT GROUP_CONCAT(amount ORDER BY id) FROM admin_manual_sale")->fetchColumn() === $saleAmountBefore,
    'Legacy financial tables remain read-only after migration');
checkMigration(ManualPeople::find($pdo, $p1)['normalized_name'] === 'هم نام', 'Legacy person rows are preserved and normalized');
if (is_file($backupPath)) {
    unlink($backupPath);
}
checkMigration((int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale_price')->fetchColumn() === 1
    && (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_ledger WHERE reason='legacy price history'")->fetchColumn() === 0,
    'Legacy price history table stays intact and is not copied as a ledger row');
checkMigration((string) $pdo->query("SELECT link FROM admin_manual_subscription WHERE id='c000000000000001'")->fetchColumn() === $secretLink,
    'Migration keeps the live subscription link usable after backup redaction');
ManualReceiptControl::setAccepting($pdo, false);
$pausedDry = ManualSalesMigration::run($pdo, true);
checkMigration($pausedDry['ok'] && !$pausedDry['committed'] && ManualReceiptControl::generation($pdo) === null,
    'Dry-run started while paused keeps the write control paused');
ManualReceiptControl::setAccepting($pdo, true);
$faultOrder = 'dfffffffffffffff';
$pdo->prepare("INSERT INTO admin_manual_sale (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,
    state,created_at,delivery_at,subscription_id,order_kind,person_id)
    VALUES (?,'101','r1','Fixture','fault',1,1,1000,0,'delivered',?,?,?,'sale',?)")
    ->execute([$faultOrder, $now, $now, 'c000000000000001', 'ffffffffffffffff']);
$faultBackup = sys_get_temp_dir() . '/yasb309-fault-' . bin2hex(random_bytes(4)) . '.json';
$faultThrown = false;
try {
    ManualSalesMigration::run($pdo, false, $faultBackup);
} catch (RuntimeException $error) {
    $faultThrown = str_contains($error->getMessage(), 'قابل انتساب');
}
checkMigration($faultThrown && ManualReceiptControl::generation($pdo) !== null
    && $ledgerCount() === $countBefore && is_file($faultBackup),
    'Unexpected migration error rolls back, restores writes and keeps the backup');
if (is_file($faultBackup)) {
    unlink($faultBackup);
}

echo "Manual ledger migration: dry-run, backup, discrepancy stop, exact zero-diff reconciliation, debt orders, historical payments, reversals, flagged people and repeat idempotency passed.\n";
