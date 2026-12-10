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
        $name = ($_GET['role'] ?? '') === 'support' ? 'fixture-support' : 'fixture-owner';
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

$source = getenv('FAOXIMA_COHORT_SOURCE') ?: dirname(__DIR__, 2);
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
        ('102','fixture-support','support','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE marzban_panel (type VARCHAR(50)) $charset");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('rebecca')");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30)) $charset");
    $pdo->exec("INSERT INTO support_message VALUES (1,'fixture-ticket-user','Unseen','fixture-ticket-1'),
        (2,'fixture-ticket-user','Customerresponse','fixture-ticket-2')");

    $old = $asOf->modify('-50 days')->setTime(8, 0);
    $zero = $old->modify('+1 day');
    $recent = $asOf->modify('-2 days')->setTime(8, 0);
    $boundary = $asOf->modify('-30 days');
    $insertUser = $pdo->prepare('INSERT INTO user (id, register) VALUES (?,?)');
    $oldIds = ['archive', 'legacy', 'before', 'outside', 'last', 'renewal', 'manual', 'trial',
        'unpaid', 'bad-snapshot', 'CAPS', 'archive-fallback'];
    foreach ($oldIds as $id) {
        $insertUser->execute(['fixture-' . $id, $id === 'legacy' ? $old->format('Y/m/d H:i:s') : $old->getTimestamp()]);
    }
    foreach ([
        ['zero', $zero->getTimestamp()], ['mature-boundary', $boundary->getTimestamp()],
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
    $invoice('cutoff', 'mature-boundary', $asOf->getTimestamp());
    $invoice('recent', 'recent-purchase', $recent->modify('+1 hour')->getTimestamp());
    $invoice('future', 'future-sale', $asOf->getTimestamp() + $futureDelay);
    $invoice('future-registration', 'future-user', $asOf->modify('+1 hour')->getTimestamp());
    $invoice('header-only', 'header-only', $asOf->modify('-2 minutes')->getTimestamp());
    return [
        'from' => $old->format('Y-m-d'), 'to' => $asOf->format('Y-m-d'),
        'old' => $old->format('Y-m-d'), 'zero' => $zero->format('Y-m-d'), 'recent' => $recent->format('Y-m-d'),
        'empty' => $old->modify('-2 days')->format('Y-m-d'),
    ];
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty synthetic MariaDB/MySQL database is required.');
$pdo = new CohortFixtureConnection($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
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
$dates = seedCohorts($pdo, $asOf);
$day = static fn (string $date): DateTimeImmutable => new DateTimeImmutable($date, $zone);
$pdo->exec("SET time_zone = '+00:00'");
$pdo->exec('START TRANSACTION READ ONLY');
$pdo->queries = [];
$report = CustomerCohortReport::load($pdo, $day($dates['from']), $day($dates['to']), $asOf->getTimestamp());
cohortCheck(count($pdo->queries) === 2 && count(array_filter($pdo->queries, static fn (string $sql): bool => str_starts_with($sql, 'SELECT'))) === 2,
    'Cohorts issue one metadata read and one aggregate read, with no writes');
cohortCheck($report['totals'] === ['registered' => 17, 'withEvidence' => 5, 'fullyObserved' => 14],
    'Date validity, identity, maturity, archived precedence and one count per customer');
cohortCheck($report['monthly'] && count($report['rows']) === 3 && $report['rows'][0]['from']->format('Y-m-d') === $dates['from'],
    'Long selections use month buckets clipped to the selected dates');
$pdo->exec('COMMIT');

$old = CustomerCohortReport::load($pdo, $day($dates['old']), $day($dates['zero']), $asOf->getTimestamp());
cohortCheck($old['rows'][0]['registered'] === 12 && $old['rows'][0]['withEvidence'] === 4
    && $old['rows'][0]['fullyObserved'] === 12 && $old['rows'][1]['registered'] === 1 && $old['rows'][1]['withEvidence'] === 0,
    'Daily mature cohorts distinguish zero evidence from an empty group');
$recent = CustomerCohortReport::load($pdo, $day($dates['recent']), $day($dates['to']), $asOf->getTimestamp());
cohortCheck($recent['totals'] === ['registered' => 3, 'withEvidence' => 1, 'fullyObserved' => 0],
    'Partial cohorts count known purchases and exclude registrations and events after the cutoff');
$zero = CustomerCohortReport::load($pdo, $day($dates['empty']), $day($dates['empty']), $asOf->getTimestamp());
cohortCheck($zero['rows'][0]['registered'] === 0 && $zero['rows'][0]['withEvidence'] === 0, 'A day without registrations is returned with explicit zeros');
cohortCheck(array_keys($old['rows'][0]) === ['from', 'to', 'registered', 'withEvidence', 'fullyObserved'],
    'The public result only contains dates and aggregate counts');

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
$explain = $pdo->prepare('EXPLAIN ' . $pdo->queries[1]);
$boundaries = array_map(static fn (array $row): int => $row['to']->modify('+1 day')->getTimestamp(), $scale['rows']);
$explain->execute([...$boundaries, $asOf->getTimestamp(), $asOf->getTimestamp(), $asOf->getTimestamp(),
    $day($dates['from'])->getTimestamp(), $asOf->getTimestamp()]);
$keys = array_filter(array_column($explain->fetchAll(PDO::FETCH_ASSOC), 'key'));
cohortCheck(in_array('idx_invoice_id_user', $keys, true) && in_array('idx_ish_user', $keys, true), 'Purchase probes use the existing customer indexes');
printf("Cohort plan on 20,000 extra rows per source: %s. Aggregate load %.2f ms.\n", implode(', ', array_unique($keys)), $ms);

$pdo->exec('DROP TABLE admin_manual_sale');
cohortCheck(CustomerCohortReport::load($pdo, $day($dates['old']), $day($dates['old']), $asOf->getTimestamp())['totals']['withEvidence'] === 5,
    'Installations without the optional manual sales table still report their recorded invoices');
$pdo->exec('DROP TABLE invoice_sales_history');
cohortCheck(CustomerCohortReport::load($pdo, $day($dates['old']), $day($dates['old']), $asOf->getTimestamp()) === null,
    'Missing history reports unavailable and does not create schema');
cohortCheck($pdo->query("SHOW TABLES LIKE 'invoice_sales_history'")->fetchColumn() === false, 'History was not created by the report');
echo "Customer cohorts passed: deduplication, timestamp and window boundaries, legacy/archived sources, maturity, aggregates only, read-only execution and indexed purchase probes.\n";
