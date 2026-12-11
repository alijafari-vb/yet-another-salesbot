<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\CustomerCohortReport;
use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!is_file($root . '/fixture-dates.json')) {
        http_response_code(404);
        return;
    }
    if (preg_match('~^/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+$~D', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) return false;
    $_SERVER['SCRIPT_NAME'] = $path;
    if ($path === '/fixture-dates.json') {
        header('Content-Type: application/json');
        readfile($root . $path);
    } elseif ($path === '/panel/reports.php') {
        require $root . '/panel/reports.php';
    } elseif ($path === '/panel/fixture-login.php') {
        require $root . '/src/bootstrap.php';
        require $root . '/config.php';
        Csrf::fx_session_start();
        $role = $_GET['role'] ?? 'owner';
        $name = in_array($role, ['support', 'seller'], true) ? 'fixture-' . $role : 'fixture-owner';
        PanelAccess::authenticate(WebAccess::findByUsername($pdo, $name));
        $_SESSION['__faoxima_schema_ok'] = true;
        header('Location: reports.php?tab=payments', true, 303);
    } elseif ($path === '/panel/ad_api.php') {
        // Isolate the baseline common shell from sponsor infrastructure.
        header('Content-Type: application/json');
        echo '{"ok":true,"ad":null}';
    } else {
        http_response_code(404);
    }
    return;
}

$runFixture = realpath($argv[0] ?? '') === __FILE__;
$source = ($runFixture ? getenv('FAOXIMA_COHORT_SOURCE') : false) ?: dirname(__DIR__, 2);
require $source . '/src/bootstrap.php';
require $source . '/jdf.php';
restore_exception_handler();

function cohortCheck(bool $value, string $message): void
{
    if (!$value) throw new RuntimeException($message);
}

class CohortFixtureConnection extends PDO
{
    public array $queries = [];
    public array $bindings = [];

    public function captureBindings(): void
    {
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [CohortFixtureStatement::class, [$this]]);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->queries[] = $statement;
        return parent::exec($statement);
    }
}

final class CohortFixtureStatement extends PDOStatement
{
    protected function __construct(private CohortFixtureConnection $connection)
    {
    }

    public function execute(?array $params = null): bool
    {
        $this->connection->bindings = $params ?? [];
        return parent::execute($params);
    }
}

function seedCohorts(PDO $pdo, DateTimeImmutable $asOf, int $futureDelay = 1): array
{
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE user (id VARCHAR(200) PRIMARY KEY, register VARCHAR(100), agent VARCHAR(5) DEFAULT 'f') $charset");
    $pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(200), time_sell VARCHAR(200),
        Status VARCHAR(50), name_product VARCHAR(200), price_product VARCHAR(200), discount_amount VARCHAR(200),
        discount_code VARCHAR(200), Service_location VARCHAR(200), INDEX idx_invoice_id_user (id_user(191))) $charset");
    $pdo->exec(Statistics::rx_stats_sales_history_schema());
    $pdo->exec("CREATE TABLE admin_manual_sale (id VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY) $charset");
    $pdo->exec("CREATE TABLE service_other (id INT PRIMARY KEY, id_user VARCHAR(200), type VARCHAR(50), status VARCHAR(50),
        time VARCHAR(200), price VARCHAR(200), value TEXT) $charset");
    $pdo->exec("CREATE TABLE cancel_service (id_invoice VARCHAR(200), id_user VARCHAR(200), status VARCHAR(50),
        resolved_at VARCHAR(100), refund_amount DECIMAL(20,2)) $charset");
    $pdo->exec("CREATE TABLE Payment_report (id INT PRIMARY KEY, time VARCHAR(100), at_updated VARCHAR(100), id_user VARCHAR(200),
        Payment_Status VARCHAR(30), Payment_Method VARCHAR(50), price VARCHAR(30)) $charset");
    $pdo->exec("INSERT INTO Payment_report VALUES (1,'2025/03/21 12:00:00',NULL,'fixture-existing','paid','cart to cart','45000')");
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) $charset");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-owner','administrator','synthetic',NULL,0,0),
        ('102','fixture-support','support','synthetic',NULL,0,0), ('103','fixture-seller','seller','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE marzban_panel (type VARCHAR(50)) $charset");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('rebecca')");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30)) $charset");
    $pdo->exec("INSERT INTO support_message VALUES (1,'fixture-ticket-user','Unseen','fixture-ticket-1'),
        (2,'fixture-ticket-user','Customerresponse','fixture-ticket-2')");

    $old = $asOf->modify('-50 days')->setTime(8, 0);
    $zero = $old->modify('+1 day');
    $recent = $asOf->modify('-2 days')->setTime(8, 0);
    $boundary = $asOf->modify('-30 days');
    $seven = $asOf->modify('-7 days');
    $insertUser = $pdo->prepare('INSERT INTO user (id, register) VALUES (?,?)');
    $oldIds = ['archive', 'legacy', 'before', 'outside', 'last', 'renewal', 'manual', 'trial',
        'unpaid', 'bad-snapshot', 'CAPS', 'archive-fallback', 'seven-edge', 'seven-last', 'archive-late'];
    foreach ($oldIds as $id) {
        $insertUser->execute(['fixture-' . $id, $id === 'legacy' ? $old->format('Y/m/d H:i:s') : $old->getTimestamp()]);
    }
    foreach ([
        ['zero', $zero->getTimestamp()], ['mature-boundary', $boundary->getTimestamp()],
        ['seven-boundary', $seven->getTimestamp()], ['seven-at-cutoff', $seven->getTimestamp()],
        ['seven-short', $seven->getTimestamp() + $futureDelay],
        ['recent-purchase', $recent->getTimestamp()], ['future-sale', $recent->getTimestamp()],
        ['recent-none', $recent->getTimestamp()], ['future-user', $asOf->modify('+1 hour')->getTimestamp()],
        ['missing-date', null], ['invalid-date', '2025/02/31 11:00:00'], ['ambiguous-date', '۱۴۰۴/۰۱/۰۱'],
    ] as [$id, $registration]) {
        $insertUser->execute(['fixture-' . $id, $registration]);
    }
    $writeInvoice = $pdo->prepare('INSERT INTO invoice (id_invoice, id_user, time_sell, Status, name_product) VALUES (?,?,?,?,?)');
    $writeHistory = $pdo->prepare('INSERT INTO invoice_sales_history (id_invoice, id_user, time_sell, settled_at, name_product) VALUES (?,?,?,?,?)');
    $invoice = static function (string $order, string $user, int|string $recorded, string $state = 'active', string $plan = 'Synthetic plan') use ($writeInvoice): void {
        $writeInvoice->execute(['fixture-order-' . $order, 'fixture-' . $user, $recorded, $state, $plan]);
    };
    $dayLater = $old->modify('+1 day')->getTimestamp();
    $invoice('archived', 'archive', $dayLater);
    $writeHistory->execute(['fixture-order-archived', 'fixture-archive', 'none', $dayLater, 'Synthetic plan']);
    $invoice('legacy-first', 'legacy', $old->format('Y-m-d H:i:s'));
    $invoice('legacy-second', 'legacy', $dayLater);
    $invoice('early', 'before', $old->getTimestamp() - 1);
    $invoice('outside', 'outside', $old->getTimestamp() + 30 * 86400);
    $invoice('last', 'last', $old->getTimestamp() + 30 * 86400 - 1);
    $pdo->prepare("INSERT INTO service_other VALUES (1, 'fixture-renewal', 'extend_user', 'paid', ?, '1200', '{}')")->execute([$dayLater]);
    $invoice('manual', 'manual', $dayLater);
    $pdo->exec("INSERT INTO admin_manual_sale VALUES ('fixture-order-manual')");
    $invoice('trial', 'trial', $dayLater, 'active', 'سرویس تست');
    $invoice('unpaid', 'unpaid', $dayLater, 'Unpaid');
    $invoice('unknown-time', 'unpaid', 'none');
    $invoice('invalid-purchase-time', 'unpaid', $old->format('Y/m/d') . ' 24:00:01');
    $invoice('bad-snapshot', 'bad-snapshot', $dayLater);
    $writeHistory->execute(['fixture-order-bad-snapshot', 'fixture-bad-snapshot', $dayLater, 0, 'Synthetic plan']);
    $invoice('case', 'caps', $dayLater);
    $writeHistory->execute(['fixture-order-archive-fallback', 'fixture-archive-fallback', $old->modify('+1 day')->format('Y-m-d H:i:s'), null, 'Synthetic plan']);
    $weekEnd = $old->getTimestamp() + 7 * 86400;
    $invoice('seven-edge', 'seven-edge', $weekEnd);
    $invoice('seven-last', 'seven-last', $weekEnd - 1);
    $invoice('archive-late', 'archive-late', $dayLater);
    $writeHistory->execute(['fixture-order-archive-late', 'fixture-archive-late', $dayLater, $weekEnd, 'Synthetic plan']);
    $invoice('seven-boundary', 'seven-boundary', $seven->modify('+1 hour')->getTimestamp());
    $invoice('seven-at-cutoff', 'seven-at-cutoff', $asOf->getTimestamp() + $futureDelay - 1);
    $invoice('seven-short', 'seven-short', $seven->modify('+1 hour')->getTimestamp() + $futureDelay);
    $invoice('cutoff', 'mature-boundary', $asOf->getTimestamp());
    $invoice('recent', 'recent-purchase', $recent->modify('+1 hour')->getTimestamp());
    $invoice('future', 'future-sale', $asOf->getTimestamp() + $futureDelay);
    $invoice('future-registration', 'future-user', $asOf->modify('+1 hour')->getTimestamp());
    $invoice('header-only', 'header-only', $asOf->modify('-2 minutes')->getTimestamp());
    return [
        'from' => $old->format('Y-m-d'), 'to' => $asOf->format('Y-m-d'),
        'old' => $old->format('Y-m-d'), 'zero' => $zero->format('Y-m-d'), 'recent' => $recent->format('Y-m-d'), 'seven' => $seven->format('Y-m-d'),
        'empty' => $old->modify('-2 days')->format('Y-m-d'),
    ];
}

if (!$runFixture) {
    return;
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty synthetic MariaDB/MySQL database is required.');
$pdo = new CohortFixtureConnection($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->captureBindings();
cohortCheck($pdo->query('SHOW TABLES')->fetchColumn() === false, 'Use an empty disposable cohort database');
$zone = new DateTimeZone('Asia/Tehran');

if (($argv[1] ?? '') === '--prepare-web') {
    $root = $argv[2] ?? throw new InvalidArgumentException('Choose a new directory for the browser fixture.');
    cohortCheck(mkdir($root, 0700) && mkdir($root . '/panel', 0700), 'Could not create fixture directory');
    foreach (['src', 'jdf.php', 'version'] as $entry) symlink($source . '/' . $entry, $root . '/' . $entry);
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    foreach (['reports.php', 'header.php'] as $entry) copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    file_put_contents($root . '/config.php', <<<'PHP'
<?php
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("SET time_zone = '+03:30'");
$adminnumber = '101';
PHP);
    $dates = seedCohorts($pdo, new DateTimeImmutable('-1 minute', $zone), 21600);
    if (in_array('--missing-history', $argv, true)) $pdo->exec('DROP TABLE invoice_sales_history');
    file_put_contents($root . '/fixture-dates.json', json_encode($dates, JSON_THROW_ON_ERROR));
    echo "Browser fixture prepared.\n";
    exit;
}

$filter = PanelReport::filters(['tab' => 'cohorts']);
cohortCheck($filter['tab'] === 'cohorts', 'Reports must accept the new cohort tab');
$asOf = new DateTimeImmutable('2025-04-15 12:00:00', $zone);
$baseline = in_array('--baseline', $argv, true);
$dates = seedCohorts($pdo, $asOf);
$day = static fn (string $date): DateTimeImmutable => new DateTimeImmutable($date, $zone);
$legacyCounts = static function (array $bucket): array {
    unset($bucket['mature']);
    return $bucket;
};
$legacyReport = static function (array $report) use ($legacyCounts): array {
    $report['totals'] = $legacyCounts($report['totals']);
    $report['rows'] = array_map($legacyCounts, $report['rows']);
    return $report;
};
$trace = [];
$pdo->exec("SET time_zone = '+00:00'");
$pdo->exec('START TRANSACTION READ ONLY');
$pdo->queries = [];
$report = CustomerCohortReport::load($pdo, $day($dates['from']), $day($dates['to']), $asOf->getTimestamp());
cohortCheck(count($pdo->queries) === 2 && count(array_filter($pdo->queries, static fn (string $sql): bool => str_starts_with($sql, 'SELECT'))) === 2,
    'Cohorts issue one metadata read and one aggregate read, with no writes');
cohortCheck($legacyCounts($report['totals']) === ['registered' => 23, 'withEvidence' => 10, 'fullyObserved' => 17],
    'Date validity, identity, maturity, archived precedence and one count per customer');
cohortCheck($report['monthly'] && count($report['rows']) === 3 && $report['rows'][0]['from']->format('Y-m-d') === $dates['from'],
    'Long selections use month buckets clipped to the selected dates');
$pdo->exec('COMMIT');
$trace['monthly'] = $legacyReport($report);
if (!$baseline) {
    cohortCheck($report['totals']['mature'] === [7 => ['registered' => 19, 'withEvidence' => 5],
        30 => ['registered' => 17, 'withEvidence' => 7]], 'Mature windows count their own observed registration denominators');
}

$old = CustomerCohortReport::load($pdo, $day($dates['old']), $day($dates['zero']), $asOf->getTimestamp());
cohortCheck($old['rows'][0]['registered'] === 15 && $old['rows'][0]['withEvidence'] === 7
    && $old['rows'][0]['fullyObserved'] === 15 && $old['rows'][1]['registered'] === 1 && $old['rows'][1]['withEvidence'] === 0,
    'Daily mature cohorts distinguish zero evidence from an empty group');
$recent = CustomerCohortReport::load($pdo, $day($dates['recent']), $day($dates['to']), $asOf->getTimestamp());
cohortCheck($legacyCounts($recent['totals']) === ['registered' => 3, 'withEvidence' => 1, 'fullyObserved' => 0],
    'Partial cohorts count known purchases and exclude registrations and events after the cutoff');
$zero = CustomerCohortReport::load($pdo, $day($dates['empty']), $day($dates['empty']), $asOf->getTimestamp());
cohortCheck($zero['rows'][0]['registered'] === 0 && $zero['rows'][0]['withEvidence'] === 0, 'A day without registrations is returned with explicit zeros');
$seven = CustomerCohortReport::load($pdo, $day($dates['seven']), $day($dates['seven']), $asOf->getTimestamp());
$beforeSeven = CustomerCohortReport::load($pdo, $day($dates['seven']), $day($dates['seven']), $asOf->getTimestamp() - 1);
cohortCheck(array_keys($legacyCounts($old['rows'][0])) === ['from', 'to', 'registered', 'withEvidence', 'fullyObserved'],
    'The public result only contains dates and aggregate counts');
if (!$baseline) {
    cohortCheck($old['rows'][0]['mature'] === [7 => ['registered' => 15, 'withEvidence' => 4],
        30 => ['registered' => 15, 'withEvidence' => 7]], 'A purchase exactly at seven days is excluded from that window; archive still wins');
    cohortCheck($old['rows'][1]['mature'] === [7 => ['registered' => 1, 'withEvidence' => 0],
        30 => ['registered' => 1, 'withEvidence' => 0]], 'Observed zero evidence has a nonzero denominator in each window');
    $emptyWindows = [7 => ['registered' => 0, 'withEvidence' => 0], 30 => ['registered' => 0, 'withEvidence' => 0]];
    cohortCheck($recent['totals']['mature'] === $emptyWindows && $zero['totals']['mature'] === $emptyWindows,
        'Neither a partial registration nor an empty cohort contributes a mature denominator');
    cohortCheck($seven['totals']['mature'] === [7 => ['registered' => 2, 'withEvidence' => 1],
        30 => ['registered' => 0, 'withEvidence' => 0]] && $beforeSeven['totals']['mature'] === $emptyWindows,
        'At exactly seven days the users become mature, but a purchase at that exact cutoff remains excluded');
    foreach ($old['rows'] as $row) {
        cohortCheck(array_keys($row) === ['from', 'to', 'registered', 'withEvidence', 'fullyObserved', 'mature'],
            'Window figures contain no individual-level data');
    }
}
foreach (compact('old', 'recent', 'zero', 'seven', 'beforeSeven') as $key => $snapshot) $trace[$key] = $legacyReport($snapshot);

$pdo->exec('CREATE TABLE benchmark_digits (n INT PRIMARY KEY)');
$pdo->exec('INSERT INTO benchmark_digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
$series = '(SELECT a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n AS n
    FROM benchmark_digits a CROSS JOIN benchmark_digits b CROSS JOIN benchmark_digits c
    CROSS JOIN benchmark_digits d CROSS JOIN benchmark_digits e WHERE e.n < 2) s';
$pdo->exec("INSERT INTO user (id, register) SELECT CONCAT('benchmark-', s.n), '2024-01-01 08:00:00' FROM $series");
$pdo->exec("INSERT INTO invoice (id_invoice, id_user, time_sell, Status, name_product)
    SELECT CONCAT('old-order-', s.n), CONCAT('benchmark-', s.n), '2024-01-04 10:00:00', 'active', 'Plan' FROM $series");
$pdo->exec("INSERT INTO invoice_sales_history (id_invoice, id_user, time_sell, settled_at, name_product)
    SELECT CONCAT('old-order-', s.n), CONCAT('benchmark-', s.n), '2024-01-04 10:00:00', NULL, 'Plan' FROM $series");
$pdo->query('ANALYZE TABLE user, invoice, invoice_sales_history')->fetchAll();
$pdo->queries = [];
$start = hrtime(true);
$scale = CustomerCohortReport::load($pdo, $day($dates['from']), $day($dates['to']), $asOf->getTimestamp());
$ms = (hrtime(true) - $start) / 1e6;
cohortCheck($scale['totals'] === $report['totals'] && count($pdo->queries) === 2,
    'Out-of-range history does not affect the aggregates or query budget');
$trace['outOfRange'] = $legacyReport($scale);

$registrationDate = $day($dates['old'])->setTime(8, 0);
$registration = $registrationDate->getTimestamp();
$early = $registration + 3 * 86400;
$late = $registration + 8 * 86400;
$pdo->exec("INSERT INTO user (id, register) SELECT CONCAT('benchmark-in-', s.n), '$registration' FROM $series WHERE s.n < 2000");
$pdo->exec("INSERT INTO invoice (id_invoice, id_user, time_sell, Status, name_product)
    SELECT CONCAT('in-order-', s.n), CONCAT('benchmark-in-', s.n), IF(MOD(s.n, 4) < 2, '$early', '$late'), 'active', 'Plan'
    FROM $series WHERE s.n < 2000");
$pdo->exec("INSERT INTO invoice_sales_history (id_invoice, id_user, time_sell, settled_at, name_product)
    SELECT CONCAT('in-order-', s.n), CONCAT('benchmark-in-', s.n), '$early', NULL, 'Plan'
    FROM $series WHERE s.n < 2000 AND MOD(s.n, 4) = 0");
$pdo->query('ANALYZE TABLE user, invoice, invoice_sales_history')->fetchAll();
$sample = [];
for ($run = 0; $run < 6; ++$run) {
    $pdo->queries = [];
    $start = hrtime(true);
    $loaded = CustomerCohortReport::load($pdo, $day($dates['from']), $day($dates['to']), $asOf->getTimestamp());
    if ($run > 0) $sample[] = (hrtime(true) - $start) / 1e6;
    cohortCheck(count($pdo->queries) === 2, 'In-range activity retains the two-read budget');
}
cohortCheck($legacyCounts($loaded['totals']) === ['registered' => 2023, 'withEvidence' => 2010, 'fullyObserved' => 2017],
    'In-range scale results preserve aggregate semantics');
if (!$baseline) {
    cohortCheck($loaded['totals']['mature'] === [7 => ['registered' => 2019, 'withEvidence' => 1005],
        30 => ['registered' => 2017, 'withEvidence' => 2007]], 'Large mature populations retain separate eligible counts');
}
$trace['inRange'] = $legacyReport($loaded);
$parameters = $pdo->bindings;
$explain = $pdo->prepare('EXPLAIN ' . $pdo->queries[1]);
$explain->execute($parameters);
$plan = $explain->fetchAll(PDO::FETCH_ASSOC);
$keys = array_filter(array_column($plan, 'key'));
cohortCheck(in_array('idx_invoice_id_user', $keys, true) && in_array('idx_ish_user', $keys, true), 'Purchase probes use the existing customer indexes');
sort($sample);
printf("Cohort plan on 20,000 out-of-range and 2,000 observed registrations: %s. Two reads. Out-of-range load %.2f ms, in-range median %.2f ms.\n",
    implode(', ', array_unique($keys)), $ms, $sample[2]);
if (in_array('--explain', $argv, true)) {
    echo json_encode(array_map(static fn (array $row): array => array_intersect_key($row, array_flip(['table', 'type', 'key', 'rows'])), $plan), JSON_THROW_ON_ERROR), "\n";
}

$pdo->exec('DROP TABLE admin_manual_sale');
$withoutManual = CustomerCohortReport::load($pdo, $day($dates['old']), $day($dates['old']), $asOf->getTimestamp());
cohortCheck($withoutManual['totals']['withEvidence'] === 2008,
    'Installations without the optional manual sales table still report their recorded invoices');
$trace['withoutManual'] = $legacyReport($withoutManual);
$pdo->exec('DROP TABLE invoice_sales_history');
cohortCheck(CustomerCohortReport::load($pdo, $day($dates['old']), $day($dates['old']), $asOf->getTimestamp()) === null,
    'Missing history reports unavailable and does not create schema');
cohortCheck($pdo->query("SHOW TABLES LIKE 'invoice_sales_history'")->fetchColumn() === false, 'History was not created by the report');
if (($capture = array_search('--capture', $argv, true)) !== false) {
    $path = $argv[$capture + 1] ?? throw new InvalidArgumentException('Choose an output path for the synthetic report trace.');
    cohortCheck(file_put_contents($path, json_encode($trace, JSON_THROW_ON_ERROR)) !== false, 'Could not write cohort trace');
}
echo "Customer cohorts passed: deduplication, timestamp and window boundaries, legacy/archived sources, maturity, aggregates only, read-only execution and indexed purchase probes.\n";
