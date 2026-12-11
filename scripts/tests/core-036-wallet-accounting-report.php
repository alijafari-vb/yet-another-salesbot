<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\ReportViewContext;
use Faoxima\Admin\Reporting\WalletAccountingReport as Wallet;
use Faoxima\Admin\Web\Support\AdRedirect;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Orders\Accounting\RecordedWalletEvidence;
use Faoxima\Payments\Fulfillment\WalletSchema;

$checkout = getenv('CORE036_CHECKOUT') ?: dirname(__DIR__, 2);
require_once $checkout . '/src/bootstrap.php';
require_once $checkout . '/jdf.php';
restore_exception_handler();

const FIXTURE_DB = 'faoxima_core_036_wallet_accounting_report';
const MAX_AMOUNT = '9223372036854775807';

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

final class WalletProbe extends PDO
{
    public array $queries = [];
    public bool $delay = false;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        if ($this->delay) {
            $query = str_replace('WHERE created_at >=', 'WHERE SLEEP(1.2) = 0 AND created_at >=', $query);
        }
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->queries[] = $statement;
        return parent::exec($statement);
    }
}

function database(bool $absent = false, ?string $user = null, ?string $password = null): WalletProbe
{
    $dsn = getenv('FAOXIMA_TEST_DSN');
    $expected = 'mysql:host=127.0.0.1;dbname=' . FIXTURE_DB . ';charset=utf8mb4';
    if ($dsn !== $expected) {
        throw new InvalidArgumentException('Use the isolated CORE-036 loopback database.');
    }
    $pdo = new WalletProbe(
        $absent ? str_replace(FIXTURE_DB, FIXTURE_DB . '_absent', $dsn) : $dsn,
        $user ?? getenv('FAOXIMA_TEST_DB_USER'), $password ?? getenv('FAOXIMA_TEST_DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC],
    );
    $pdo->exec("SET time_zone = '+03:30'");
    $pdo->queries = [];
    return $pdo;
}

function dateFixture(string $ymd = '2025-11-12'): DateTimeImmutable
{
    return new DateTimeImmutable($ymd, new DateTimeZone('Asia/Tehran'));
}

function setUp(WalletProbe $pdo, bool $absent = false): void
{
    same(false, $pdo->query('SHOW FULL TABLES')->fetchColumn(), 'Fixture schema must start empty');
    $pdo->exec('CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255), iplogin TEXT, last_ticket_seen INT) ENGINE=InnoDB');
    $pdo->exec("INSERT INTO admin VALUES
        ('101', 'fixture-admin', 'administrator', 'fixture-hash', NULL, 0),
        ('102', 'fixture-support', 'support', 'fixture-hash', NULL, 0),
        ('103', 'fixture-seller', 'seller', 'fixture-hash', NULL, 0)");
    $pdo->exec('CREATE TABLE marzban_panel (type VARCHAR(50)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE support_message (id INT, Tracking VARCHAR(30), status VARCHAR(30)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE user (id VARCHAR(200) PRIMARY KEY, Balance INT NOT NULL DEFAULT 0, register VARCHAR(100), agent VARCHAR(5)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE invoice (time_sell VARCHAR(60), Status VARCHAR(50), name_product VARCHAR(100)) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE Payment_report (id INT PRIMARY KEY, time VARCHAR(60), at_updated VARCHAR(60), id_user VARCHAR(30),
        Payment_Status VARCHAR(30), Payment_Method VARCHAR(50), price VARCHAR(30)) ENGINE=InnoDB');
    $start = dateFixture()->getTimestamp();
    $payment = $pdo->prepare("INSERT INTO Payment_report VALUES (1, ?, ?, 'fixture-payer', 'paid', 'cart to cart', '45000')");
    $payment->execute([(string) $start, (string) $start]);
    if ($absent) {
        return;
    }
    $pdo->exec(WalletSchema::walletDefinition()['table']);
    $insert = $pdo->prepare("INSERT IGNORE INTO wallet_ledger
        (id_user, direction, amount, balance_after, category, description, id_order, created_at)
        VALUES ('private-fixture-customer', ?, ?, ?, ?, 'private-fixture-description', 'private-fixture-order', FROM_UNIXTIME(?))");
    foreach ([
        [$start - 1, 'credit', '4321', 0, 'purchase'],
        [$start, 'credit', MAX_AMOUNT, 2147483647, 'admin_credit'],
        [$start + 1, 'credit', MAX_AMOUNT, null, 'admin_credit'],
        [$start + 2, 'debit', MAX_AMOUNT, 2147483648, 'purchase'],
        [$start + 3, 'debit', MAX_AMOUNT, -2147483649, 'purchase'],
        [$start + 4, 'debit', MAX_AMOUNT, 0, 'private-fixture-category'],
        [$start + 5, 'debit', '1', null, 'PURCHASE'],
        [$start + 6, 'debit', '1', -2147483648, 'purchase'],
        [$start + 7, 'credit', '9007199254740993', 0, 'gift_code'],
        [$start + 8, 'credit', '-1', 0, 'refund'],
        [$start + 9, '', '2', 0, 'admin_credit'],
        [dateFixture('2025-11-13')->getTimestamp(), 'credit', '100', 0, 'topup_card'],
    ] as [$stamp, $direction, $amount, $balance, $category]) {
        $insert->execute([$direction, $amount, $balance, $category, $stamp]);
    }

    // One of each fixed category in a separate period for integration parity with the offline report.
    foreach ([
        'admin_credit', 'admin_debit', 'admin_gift', 'affiliate_commission', 'agent_request',
        'cashback', 'checkout', 'checkout_credit', 'gift_code', 'lottery', 'purchase',
        'referral_gift', 'refund', 'service_action', 'topup_card', 'topup_crypto', 'topup_gateway',
        'transfer_in', 'transfer_out', 'private-fixture-unknown',
    ] as $key) {
        $insert->execute(['credit', '11', 0, $key, $start - 864000]);
    }
}

function addVolume(PDO $pdo): void
{
    // Exactly 100,000 rows on the first day and one on the next.
    $stamp = dateFixture('2025-12-01')->getTimestamp();
    $digits = '(SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4'
        . ' UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
    $sample = $pdo->prepare("INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, created_at)
        SELECT 'private-volume', 'credit', 1, 0, 'admin_credit', FROM_UNIXTIME(?)
        FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d CROSS JOIN $digits e");
    $sample->execute([$stamp]);
    $sample = $pdo->prepare("INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, created_at)
        VALUES ('private-volume', 'credit', 1, 0, 'admin_credit', FROM_UNIXTIME(?))");
    $sample->execute([$stamp + 86400]);
}

final class FixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function browserPrepare(string $root, string $checkout): void
{
    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) {
        throw new RuntimeException('Use a new fixture directory.');
    }
    foreach (['src', 'jdf.php', 'version'] as $name) {
        symlink($checkout . '/' . $name, $root . '/' . $name);
    }
    foreach (['lib', 'css', 'js', 'fonts', 'logo'] as $name) {
        symlink($checkout . '/panel/' . $name, $root . '/panel/' . $name);
    }
    foreach (['reports.php', 'header.php'] as $name) {
        copy($checkout . '/panel/' . $name, $root . '/panel/' . $name);
    }
    file_put_contents($root . '/config.php', '<?php $pdo = browserDatabase(); $adminnumber = "101";');
    file_put_contents($root . '/.core036-fixture', '');
}

function browserDatabase(): WalletProbe
{
    $pdo = database(($_GET['fixture'] ?? '') === 'absent');
    $trace = getenv('CORE036_TRACE') ?: throw new RuntimeException('Provide an isolated trace file.');
    register_shutdown_function(static function () use ($trace, $pdo): void {
        // Query shapes only. No bound values or HTTP inputs are recorded.
        $entry = [http_response_code(), $pdo->queries];
        file_put_contents($trace, json_encode($entry, JSON_THROW_ON_ERROR) . "\n", FILE_APPEND | LOCK_EX);
    });
    return $pdo;
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        || !is_file($root . '/.core036-fixture')) {
        http_response_code(404);
        return true;
    }
    if ($path === '/fixture-session' && $_SERVER['REQUEST_METHOD'] === 'GET') {
        [$id, $username, $rule] = match ($_GET['role'] ?? '') {
            'support' => ['102', 'fixture-support', 'support'],
            'seller' => ['103', 'fixture-seller', 'seller'],
            default => ['101', 'fixture-admin', 'administrator'],
        };
        Csrf::fx_session_start();
        PanelAccess::authenticate(['id_admin' => $id, 'username' => $username, 'rule' => $rule, 'password_hash' => 'fixture-hash']);
        $_SESSION['__faoxima_schema_ok'] = 1;
        header('Content-Type: application/json');
        echo json_encode(['csrf' => Csrf::fx_csrf_token()], JSON_THROW_ON_ERROR);
        return true;
    }
    if ($path === '/panel/reports.php') {
        class_alias(FixtureAdGate::class, AdRedirect::class);
        $_SERVER['SCRIPT_NAME'] = '/panel/reports.php';
        require $root . '/panel/reports.php';
        return true;
    }
    if (preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._-]+\z~', $path)) {
        return false;
    }
    http_response_code(404);
    return true;
}

$action = $argv[1] ?? '';
if ($action === '--prepare-web') {
    browserPrepare($argv[2], $checkout);
    exit;
}
$pdo = database();
if ($action === '--init-web') {
    setUp($pdo);
    setUp(database(true), true);
    addVolume($pdo);
    exit;
}

setUp($pdo);
$day = dateFixture();
$start = $day->getTimestamp();
$end = dateFixture('2025-11-13')->getTimestamp();
$before = $pdo->query('SELECT * FROM wallet_ledger ORDER BY id')->fetchAll();
$pdo->queries = [];
$report = Wallet::load($pdo, $day, $day);
$queries = $pdo->queries;
same(2, count($queries), 'One schema check and one statement for wallet aggregation');
same([true, true, true], [
    str_contains($queries[1], 'FROM_UNIXTIME(?)'),
    str_contains($queries[1], 'LIMIT ?'),
    str_contains($queries[1], 'max_statement_time') || str_contains($queries[1], 'MAX_EXECUTION_TIME'),
], 'Fixed-offset range, qualifying row cap and server time cap');
same($end, $report['until'], 'End of selected day is excluded');
same('partial', $report['state'], 'Movement and balance evidence has gaps');
same([
    'row_count' => 10, 'credit' => '18455751272964292607', 'debit' => '27670116110564327423',
    'net' => '-9214364837600034816', 'missing_balance_after' => 2, 'malformed_balance_after' => 2, 'malformed_movement' => 2,
], $report['summary'], 'Integer oracle: 2 × (2^63-1) + (2^53+1) credits, 3 × (2^63-1) + 2 debits');
$categories = array_column($report['categories'], null, 'category');
same(['admin_credit', 'gift_code', 'other', 'purchase', 'refund'], array_keys($categories), 'Unknown and case-variant labels collapse');
same('18446744073709551614', $categories['admin_credit']['credit'], 'Category total over 64-bit');
same('9007199254740993', $categories['gift_code']['credit'], 'Category total over binary64 exact range');
same('-18446744073709551615', $categories['purchase']['net'], 'Negative category total over 64-bit');
same(['9223372036854775808', 2], [$categories['other']['debit'], $categories['other']['row_count']], 'Unknown evidence is counted without source labels');
same(false, str_contains(json_encode($report, JSON_THROW_ON_ERROR), 'private-fixture'), 'Aggregate result excludes identifiers and notes');
same('−۹٬۲۱۴٬۳۶۴٬۸۳۷٬۶۰۰٬۰۳۴٬۸۱۶', ReportViewContext::walletAmount($report['summary']['net']), 'Display preserves sign and all digits');
same('۱۸٬۴۵۵٬۷۵۱٬۲۷۲٬۹۶۴٬۲۹۲٬۶۰۷', ReportViewContext::walletAmount($report['summary']['credit']), 'Exact display above signed 64-bit');

$cut = Wallet::load($pdo, $day, $day, $start + 5);
same([$start + 5, 5, '18446744073709551614', '27670116110564327421'], [
    $cut['until'], $cut['summary']['row_count'], $cut['summary']['credit'], $cut['summary']['debit'],
], 'Explicit observation excludes the exact cutoff second and includes the start second');
same($report, Wallet::load($pdo, $day, $day, $end + 100, 10), 'Inclusive budget at the selected day end');
$over = Wallet::load($pdo, $day, $day, maxRows: 9);
same(['unavailable', 'aggregation_limit', null, []], [$over['state'], $over['reason'], $over['summary'], $over['categories']], 'Withhold all totals when over budget');
$emptyDay = dateFixture('2025-11-10');
$empty = Wallet::load($pdo, $emptyDay, $emptyDay);
same(['available', 0, '0', []], [$empty['state'], $empty['summary']['row_count'], $empty['summary']['net'], $empty['categories']], 'Known empty report');
same(0, Wallet::load($pdo, $day, $day, $start)['summary']['row_count'], 'Empty observation interval');
$after = Wallet::load($pdo, dateFixture('2025-11-13'), dateFixture('2025-11-13'));
same(['available', '100'], [$after['state'], $after['summary']['credit']], 'Complete period after the exclusive previous day end');
$pdo->exec("SET time_zone = 'SYSTEM'");
same($report, Wallet::load($pdo, $day, $day), 'Exact legacy epoch fallback in a named timezone session');
$pdo->exec("SET time_zone = '+00:00'");
same($report, Wallet::load($pdo, $day, $day), 'Same stored TIMESTAMP instants at a different fixed offset');
$pdo->exec("SET time_zone = '+03:30'");

$pdo->delay = true;
$delayed = Wallet::load($pdo, $day, $day);
$pdo->delay = false;
same(['query_budget', null], [$delayed['reason'], $delayed['summary']], 'Native statement timeout withholds results');

$reader = 'core036_' . bin2hex(random_bytes(6));
$account = "'$reader'@'%'";
$password = 'fixture-' . bin2hex(random_bytes(16));
$pdo->exec("CREATE USER $account IDENTIFIED BY " . $pdo->quote($password));
try {
    $pdo->exec('GRANT SELECT ON `' . FIXTURE_DB . "`.wallet_ledger TO $account");
    $pdo->exec('GRANT SELECT ON `' . FIXTURE_DB . "`.`user` TO $account");
    $readOnly = database(user: $reader, password: $password);
    $offline = RecordedWalletEvidence::inspect($readOnly);
    $wide = Wallet::load($pdo, dateFixture('2025-11-01'), dateFixture('2025-11-14'));
    same(20, count($offline['categories']), 'All admitted CLI categories plus private fallback are covered');
    unset($wide['until']);
    same($offline, $wide, 'Category allowlist and recorded movement parity with the real offline CLI loader');
    same('read_only_account_required', RecordedWalletEvidence::inspect($pdo)['reason'], 'Offline CLI still denies the fixture writer');
} finally {
    $pdo->exec("DROP USER $account");
}

$filter = PanelReport::filters(['tab' => 'wallet_accounting', 'period' => 'custom', 'from' => '2025-11-12', 'to' => '2025-11-12',
    'kind' => 'private-fixture-kind', 'dimension' => ['private-fixture-dimension']]);
same($report, PanelReport::load($pdo, $filter)['wallet_accounting'], 'Actual report dispatch uses period evidence only');
same($before, $pdo->query('SELECT * FROM wallet_ledger ORDER BY id')->fetchAll(), 'Reader leaves original rows untouched');
foreach ([
    static fn () => Wallet::load($pdo, $day, $day->modify('+366 days')),
    static fn () => PanelReport::filters(['tab' => 'wallet_accounting', 'period' => 'custom', 'from' => ['bad'], 'to' => '2025-11-12']),
    static fn () => PanelReport::filters(['tab' => 'wallet_accounting', 'period' => 'custom', 'from' => '2025-02-29', 'to' => '2025-03-01']),
    static fn () => PanelReport::load($pdo, $filter, 1),
    static fn () => PanelReport::downloadRecords($pdo, $filter, ''),
    static fn () => PanelReport::downloadCsv($filter, []),
] as $reject) {
    $pdo->queries = [];
    try {
        $reject();
        throw new RuntimeException('Invalid range or detail/export request was accepted');
    } catch (InvalidArgumentException) {
        same([], $pdo->queries, 'Rejected input issues no report reads');
    }
}

$pdo->exec('ALTER TABLE wallet_ledger CHANGE created_at created_at TIMESTAMP NULL');
same('unsupported_snapshot_schema', Wallet::load($pdo, $day, $day)['reason'], 'Reject unsupported timestamp provenance');
$pdo->exec('ALTER TABLE wallet_ledger CHANGE created_at created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
$pdo->exec('RENAME TABLE wallet_ledger TO fixture_hidden_wallet_ledger');
same('unsupported_snapshot_schema', Wallet::load($pdo, $day, $day)['reason'], 'Missing source is unavailable');
$pdo->exec('RENAME TABLE fixture_hidden_wallet_ledger TO wallet_ledger');

if ($action === '--benchmark') {
    addVolume($pdo);
    $volume = dateFixture('2025-12-01');
    $broad = Wallet::load($pdo, $volume, $volume->modify('+1 day'));
    same(['aggregation_limit', null], [$broad['reason'], $broad['summary']], 'Real source exceeds the hard limit by one');
    $legacy = PanelReport::filters(['tab' => 'wallet', 'period' => 'custom', 'from' => '2025-12-01', 'to' => '2025-12-01']);
    foreach (['legacy' => static fn () => PanelReport::load($pdo, $legacy),
        'accounting' => static fn () => Wallet::load($pdo, $volume, $volume)] as $label => $operation) {
        $timings = [];
        for ($i = 0; $i < 6; $i++) {
            $pdo->queries = [];
            $started = hrtime(true);
            $result = $operation();
            if ($i > 0) $timings[] = (hrtime(true) - $started) / 1000000;
        }
        $count = $label === 'legacy' ? (int) $result['all']['quantity'] : $result['summary']['row_count'];
        same(100000, $count, 'Hard budget is inclusive');
        sort($timings);
        $statements = $pdo->queries;
        $sql = $label === 'legacy' ? $statements[2] : $statements[1];
        $sql = preg_replace('/^SET STATEMENT max_statement_time=1 FOR /', '', $sql);
        $plan = $pdo->prepare('EXPLAIN ' . $sql);
        $params = [$legacy['start'], $legacy['end']];
        if ($label === 'accounting') $params[] = RecordedWalletEvidence::MAX_ROWS + 1;
        foreach ($params as $i => $value) $plan->bindValue($i + 1, $value, PDO::PARAM_INT);
        $plan->execute();
        $access = [];
        foreach ($plan->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $access[] = [$row['select_type'], $row['table'], $row['type'], $row['key'], $row['rows']];
        }
        printf("%s 100000 rows: %d reads, %.1f ms median (%.1f–%.1f), plan %s\n", $label, count($statements), $timings[2],
            min($timings), max($timings), json_encode($access, JSON_THROW_ON_ERROR));
    }
}

printf("CORE-036 native wallet accounting passed (PHP %s, %s).\n", PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
