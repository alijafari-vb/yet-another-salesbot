<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\CustomerCohortReport;
use Faoxima\Admin\Reporting\Statistics;

require __DIR__ . '/exp-016-customer-cohorts.php';

// Frozen pre-optimization loader from ad8307e5edb2e1bc8900cb5cd0470c706b3c24c2.
// A local copy keeps exact full output parity executable in shallow CI checkouts.
final class Rel031BaselineCohortReport
{
    public const SHORT_OBSERVATION_DAYS = 7;
    public const OBSERVATION_DAYS = 30;
    // The existing application connection interprets legacy wall-clock values at +03:30.
    private const LEGACY_OFFSET_SECONDS = 12600;

    /**
     * The selected range applies to registration, and the observation cutoff is exclusive.
     * Return null when a required source is missing. This report never initializes sales history.
     */
    public static function load(PDO $pdo, DateTimeImmutable $from, DateTimeImmutable $to, ?int $observedUntil = null): ?array
    {
        if ($from > $to || $from->diff($to)->days > 365) {
            throw new InvalidArgumentException('بازهٔ ثبت‌نام حداکثر ۳۶۶ روز است.');
        }
        $observedUntil ??= time();
        $monthly = $from->diff($to)->days > 45;
        $rows = [];
        $empty = ['registered' => 0, 'withEvidence' => 0, 'fullyObserved' => 0, 'mature' => [
            self::SHORT_OBSERVATION_DAYS => ['registered' => 0, 'withEvidence' => 0],
            self::OBSERVATION_DAYS => ['registered' => 0, 'withEvidence' => 0],
        ]];
        $totals = $empty;
        $boundaryTests = [];
        $boundaries = [];
        for ($start = $from; $start <= $to; $start = $end->modify('+1 day')) {
            $end = $monthly ? min($start->modify('last day of this month'), $to) : $start;
            $index = count($rows);
            $rows[] = ['from' => $start, 'to' => $end] + $empty;
            $boundaryTests[] = "WHEN r.registered_at < ? THEN $index";
            $boundaries[] = $end->modify('+1 day')->getTimestamp();
        }

        try {
            $columns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_manual_sale' AND COLUMN_NAME = 'id'");
            $hasManualSales = $columns->fetchColumn() !== false;
            $columns->closeCursor();
            $excludeManual = static fn (string $alias): string => !$hasManualSales ? '' :
                " AND NOT EXISTS (SELECT 1 FROM admin_manual_sale m WHERE m.id = CONVERT($alias.id_invoice USING ascii) COLLATE ascii_bin)";
            $historyTime = self::eventTime('COALESCE(h.settled_at, h.time_sell)');
            $invoiceTime = self::eventTime('i.time_sell');
            $registration = self::eventTime('u.register');
            $invoiceEligible = Statistics::rx_stats_historical_sale_predicate('i');
            $shortDays = self::SHORT_OBSERVATION_DAYS;
            $longDays = self::OBSERVATION_DAYS;
            $shortWindow = $shortDays * 86400;
            $longWindow = $longDays * 86400;
            $bucket = implode(' ', $boundaryTests);
            $evidence = static fn (string $until): string => "(EXISTS (
                        SELECT 1 FROM invoice_sales_history h
                        WHERE h.id_user = r.id AND BINARY h.id_user = BINARY r.id
                            AND h.name_product <> 'سرویس تست'
                            AND $historyTime >= r.registered_at
                            AND $historyTime < $until"
                            . $excludeManual('h') . "
                    ) OR EXISTS (
                        SELECT 1 FROM invoice i
                        WHERE i.id_user = r.id AND BINARY i.id_user = BINARY r.id
                            AND $invoiceEligible
                            AND $invoiceTime >= r.registered_at
                            AND $invoiceTime < $until
                            AND NOT EXISTS (SELECT 1 FROM invoice_sales_history snapshot
                                WHERE snapshot.id_invoice = i.id_invoice)"
                            . $excludeManual('i') . '))';
            $knownEvidence = $evidence("LEAST(r.registered_at + $longWindow, clock.observed_until)");
            $shortEvidence = $evidence("r.registered_at + $shortWindow");
            // Group by maturity so the legacy evidence count also supplies the mature 30-day numerator.
            $sql = "SELECT CASE $bucket END AS bucket_key,
                    CASE WHEN r.registered_at + $longWindow <= clock.observed_until THEN $longDays
                        WHEN r.registered_at + $shortWindow <= clock.observed_until THEN $shortDays
                        ELSE 0 END AS maturity,
                    COUNT(*) AS registered,
                    SUM(CASE WHEN $knownEvidence THEN 1 ELSE 0 END) AS with_evidence,
                    SUM(CASE WHEN r.registered_at + $shortWindow <= clock.observed_until AND $shortEvidence
                        THEN 1 ELSE 0 END) AS short_evidence
                FROM (SELECT u.id, $registration AS registered_at FROM user u) r
                CROSS JOIN (SELECT CAST(? AS SIGNED) AS observed_until) clock
                WHERE r.id <> '' AND r.registered_at >= ? AND r.registered_at < ?
                GROUP BY bucket_key, maturity";
            $statement = $pdo->prepare($sql);
            $statement->execute([
                ...$boundaries, $observedUntil,
                $from->getTimestamp(), min($observedUntil, $boundaries[array_key_last($boundaries)]),
            ]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $result) {
                $index = (int) $result['bucket_key'];
                self::addCounts($rows[$index], $result);
                self::addCounts($totals, $result);
            }
        } catch (PDOException $error) {
            if (in_array((string) $error->getCode(), ['42S02', '42S22'], true)) {
                return null;
            }
            throw $error;
        }

        return compact('rows', 'totals', 'monthly', 'observedUntil');
    }

    private static function addCounts(array &$bucket, array $result): void
    {
        $registered = (int) $result['registered'];
        $evidence = (int) $result['with_evidence'];
        $maturity = (int) $result['maturity'];
        $bucket['registered'] += $registered;
        $bucket['withEvidence'] += $evidence;
        if ($maturity >= self::SHORT_OBSERVATION_DAYS) {
            $bucket['mature'][self::SHORT_OBSERVATION_DAYS]['registered'] += $registered;
            $bucket['mature'][self::SHORT_OBSERVATION_DAYS]['withEvidence'] += (int) $result['short_evidence'];
        }
        if ($maturity === self::OBSERVATION_DAYS) {
            $bucket['fullyObserved'] += $registered;
            $bucket['mature'][self::OBSERVATION_DAYS]['registered'] += $registered;
            $bucket['mature'][self::OBSERVATION_DAYS]['withEvidence'] += $evidence;
        }
    }

    private static function eventTime(string $column): string
    {
        $date = "REPLACE($column, '/', '-')";
        $offset = self::LEGACY_OFFSET_SECONDS;
        return "CASE WHEN CHAR_LENGTH($column) IN (9,10) AND $column REGEXP '^[1-9][0-9]{8,9}$'
            THEN CAST($column AS SIGNED)
            WHEN CHAR_LENGTH($column) = 19 AND $column REGEXP
                '^[1-9][0-9]{3}[-/](0[1-9]|1[0-2])[-/](0[1-9]|[12][0-9]|3[01]) ([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$'
            THEN CASE WHEN CAST(SUBSTRING($column, 9, 2) AS UNSIGNED)
                <= DAY(LAST_DAY(CONCAT(LEFT($date, 7), '-01')))
                THEN TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', $date) - $offset END
            END";
    }
}

const SCALE_DB = 'faoxima_rel_031_cohort_scale';

function scaleConnection(): CohortFixtureConnection
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    $user = getenv('FAOXIMA_TEST_DB_USER');
    if (!preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . SCALE_DB . ';charset=utf8mb4\z/', $dsn, $match)
        || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
        || $user === false || $user === '') {
        throw new RuntimeException('Use the empty ' . SCALE_DB . ' fixture database on loopback.');
    }
    $pdo = new CohortFixtureConnection($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    $pdo->captureBindings();
    return $pdo;
}

/** Only the test populates data. Reads use the unchanged legacy schema and indexes. */
function scaleSeed(CohortFixtureConnection $pdo, string $profile, int $begin, int $end): void
{
    $series = "SELECT a.n + 10*b.n + 100*c.n + 1000*d.n + 10000*e.n AS n
        FROM scale_digits a CROSS JOIN scale_digits b CROSS JOIN scale_digits c
        CROSS JOIN scale_digits d CROSS JOIN scale_digits e";
    $start = match ($profile) {
        'dense' => '2025-02-18 08:00:00',
        'sparse' => '2025-02-01 08:00:00',
        'recent' => '2025-04-04 08:00:00',
        'outside' => '2023-12-01 08:00:00',
    };
    $registered = $profile === 'outside'
        ? "IF(MOD(s.n, 2) = 0, '$start', '2025-05-01 08:00:00')"
        : "DATE_ADD('$start', INTERVAL MOD(s.n, 5) DAY)";
    $epoch = "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', $registered) - 12600";
    $pdo->exec("INSERT INTO user (id, register)
        SELECT CONCAT('$profile-', s.n), CASE MOD(s.n, 4) WHEN 0 THEN CAST(($epoch) AS CHAR)
          WHEN 1 THEN DATE_FORMAT($registered, '%Y/%m/%d %H:%i:%s') WHEN 2 THEN CAST($registered AS CHAR)
          ELSE DATE_FORMAT($registered, '%Y-%m-%d %H:%i:%s') END
        FROM ($series) s WHERE s.n >= $begin AND s.n < $end");
    $fanout = $profile === 'dense' ? '1' : ($profile === 'sparse' ? 'MOD(s.n, 13) = 0' : 'd.n < 2');
    $buy = "($epoch + CASE d.n WHEN 0 THEN -1 WHEN 1 THEN 0 WHEN 2 THEN 604799 WHEN 3 THEN 604800
        WHEN 4 THEN 2591999 WHEN 5 THEN 2592000 WHEN 6 THEN 1 ELSE 691200 END)";
    $wall = "TIMESTAMPADD(SECOND, $buy + 12600, '1970-01-01 00:00:00')";
    $time = "CASE MOD(s.n + d.n, 5) WHEN 0 THEN DATE_FORMAT($wall, '%Y/%m/%d %H:%i:%s')
             WHEN 1 THEN CAST($wall AS CHAR) WHEN 2 THEN '2025/02/30 12:00:00' ELSE CAST($buy AS CHAR) END";
    $order = "CONCAT('$profile-order-', s.n, '-', d.n)";
    $product = "IF(MOD(s.n + d.n, 13) = 0, 'سرویس تست', 'Fixture plan')";
    $pdo->exec("INSERT INTO invoice (id_invoice, id_user, time_sell, Status, name_product)
        SELECT $order, IF(MOD(s.n, 23) = 0, CONCAT(UPPER('$profile'), '-', s.n), CONCAT('$profile-', s.n)),
            $time, IF(MOD(s.n + d.n, 7) = 0, 'Unpaid', 'active'), $product
        FROM ($series) s CROSS JOIN scale_digits d WHERE s.n >= $begin AND s.n < $end AND ($fanout)");
    $pdo->exec("INSERT INTO invoice_sales_history (id_invoice, id_user, time_sell, settled_at, name_product)
        SELECT $order, CONCAT('$profile-', s.n), $time,
            CASE MOD(s.n % 5 + d.n, 4) WHEN 0 THEN NULL WHEN 1 THEN 0 ELSE ($buy + 86400) END, $product
        FROM ($series) s CROSS JOIN scale_digits d WHERE s.n >= $begin AND s.n < $end AND ($fanout) AND MOD(s.n + d.n, 3) = 0");
    $pdo->exec("INSERT INTO admin_manual_sale (id) SELECT $order FROM ($series) s CROSS JOIN scale_digits d
        WHERE s.n >= $begin AND s.n < $end AND ($fanout) AND MOD(s.n + d.n, 17) = 0");
}

/** Capture the result, native prepared statement and actual bindings for EXPLAIN. */
function scaleRead(CohortFixtureConnection $pdo, string $loader, array $window): array
{
    $pdo->queries = $pdo->bindings = [];
    $start = hrtime(true);
    $report = $loader::load($pdo, ...$window);
    $ms = (hrtime(true) - $start) / 1e6;
    cohortCheck(count($pdo->queries) === 2
        && count(array_filter($pdo->queries, static fn (string $sql): bool => str_starts_with($sql, 'SELECT'))) === 2,
        'Report uses one metadata SELECT and one aggregate SELECT without writes');
    return [$report, $ms, $pdo->queries[1], $pdo->bindings];
}

function scalePlan(CohortFixtureConnection $pdo, string $sql, array $params): array
{
    $statement = $pdo->prepare('EXPLAIN ' . $sql);
    $statement->execute($params);
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    $expectedAccess = ['i' => 'idx_invoice_id_user', 'h' => 'idx_ish_user'];
    $indexed = [];
    foreach ($rows as $row) {
        $table = $row['table'];
        if (isset($expectedAccess[$table])) {
            cohortCheck($row['key'] === $expectedAccess[$table] && in_array($row['type'], ['ref', 'eq_ref'], true),
                'Purchase evidence must use indexed lookups per customer');
            $indexed[$table] = true;
        }
    }
    cohortCheck(count($indexed) === 2, 'Explain includes both purchase evidence sources');
    $fields = array_flip(['select_type', 'table', 'type', 'key', 'key_len', 'ref', 'rows', 'filtered', 'Extra']);
    return array_map(static fn (array $row): array => array_intersect_key($row, $fields), $rows);
}

function scaleParity(mixed $baseline, mixed $candidate, string $label): void
{
    cohortCheck(json_encode($baseline, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION)
        === json_encode($candidate, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
        'Full baseline result differs for ' . $label);
}

function scaleQuantiles(array $times): array
{
    sort($times, SORT_NUMERIC);
    return [$times[intdiv(count($times), 2)], $times[(int) ceil(0.95 * count($times)) - 1]];
}

function scaleMeasure(CohortFixtureConnection $pdo, string $label, array $window, int $repetitions, bool $explain): void
{
    $loaders = [Rel031BaselineCohortReport::class, CustomerCohortReport::class];
    $times = [[], []];
    $pdo->exec('START TRANSACTION READ ONLY');
    try {
        for ($round = 0; $round < $repetitions + 2; $round++) {
            $results = [];
            for ($offset = 0; $offset < 2; $offset++) {
                $index = ($round + $offset) % 2;
                $results[$index] = scaleRead($pdo, $loaders[$index], $window);
                if ($round >= 2) {
                    $times[$index][] = $results[$index][1];
                }
            }
            scaleParity($results[0][0], $results[1][0], $label);
        }
        $baseline = scalePlan($pdo, $results[0][2], $results[0][3]);
        $candidate = scalePlan($pdo, $results[1][2], $results[1][3]);
    } finally {
        $pdo->exec('ROLLBACK');
    }
    [$bMedian, $bP95] = scaleQuantiles($times[0]);
    [$cMedian, $cP95] = scaleQuantiles($times[1]);
    printf("%s (%d registrations, %d repetitions) baseline %.2f/%.2f ms, candidate %.2f/%.2f ms (median/p95), two SELECTs.\n",
        $label, $results[1][0]['totals']['registered'], $repetitions, $bMedian, $bP95, $cMedian, $cP95);
    if ($explain) {
        echo json_encode(['case' => $label, 'baseline' => $baseline, 'candidate' => $candidate], JSON_THROW_ON_ERROR), "\n";
    }
}

if (PHP_SAPI !== 'cli' || $argc > 3 || array_diff(array_slice($argv, 1), ['--benchmark', '--explain']) !== []) {
    exit(2);
}
$mode = in_array('--benchmark', $argv, true);
$explain = in_array('--explain', $argv, true);
$pdo = scaleConnection();
cohortCheck($pdo->query('SELECT DATABASE()')->fetchColumn() === SCALE_DB
    && $pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Use the exact empty REL-031 fixture database');
try {
    $zone = new DateTimeZone('Asia/Tehran');
    $asOf = new DateTimeImmutable('2025-04-15 12:00:00', $zone);
    $day = static fn (string $date): DateTimeImmutable => new DateTimeImmutable($date, $zone);
    $dates = seedCohorts($pdo, $asOf);
    $pdo->exec("SET time_zone = '+00:00'");
    $window = static fn (string $from, string $to, ?int $cutoff = null): array => [$day($from), $day($to), $cutoff ?? $asOf->getTimestamp()];
    foreach ([
        'legacy monthly' => $window($dates['from'], $dates['to']),
        'observed zero' => $window($dates['zero'], $dates['zero']),
        'empty' => $window($dates['empty'], $dates['empty']),
        'not mature' => $window($dates['recent'], $dates['to']),
        'exact 7-day cutoff' => $window($dates['seven'], $dates['seven']),
        'exact 30-day cutoff' => $window('2025-03-16', '2025-03-16'),
        'just short of 30 days' => $window('2025-03-16', '2025-03-16', $asOf->getTimestamp() - 1),
        'just short of 7 days' => $window($dates['seven'], $dates['seven'], $asOf->getTimestamp() - 1),
        'earliest supported clock' => $window($dates['from'], $dates['to'], PHP_INT_MIN),
        'latest supported clock' => $window($dates['from'], $dates['to'], PHP_INT_MAX),
    ] as $label => $case) {
        scaleParity(scaleRead($pdo, Rel031BaselineCohortReport::class, $case)[0], scaleRead($pdo, CustomerCohortReport::class, $case)[0], $label);
    }
    $pdo->exec('CREATE TABLE scale_digits (n INT PRIMARY KEY)');
    $pdo->exec('INSERT INTO scale_digits VALUES (0),(1),(2),(3),(4),(5),(6),(7),(8),(9)');
    $sizes = $mode ? [[4000, 1000, 250, 150], [20000, 6000, 1000, 750]] : [[600, 150, 50, 25], [2500, 700, 160, 100]];
    $profiles = ['outside', 'dense', 'sparse', 'recent'];
    $previous = array_fill(0, 4, 0);
    foreach ($sizes as $counts) {
        foreach ($profiles as $index => $profile) {
            scaleSeed($pdo, $profile, $previous[$index], $counts[$index]);
        }
        $previous = $counts;
        $pdo->query('ANALYZE TABLE user, invoice, invoice_sales_history, admin_manual_sale')->fetchAll();
        $label = implode('/', $counts);
        scaleMeasure($pdo, "$label sparse", $window('2025-02-01', '2025-02-05'), $mode ? 21 : 5, $explain);
        scaleMeasure($pdo, "$label dense", $window('2025-02-18', '2025-02-22'), $mode ? 21 : 5, $explain);
        scaleMeasure($pdo, "$label mixed", $window('2025-02-01', '2025-04-15'), $mode ? 21 : 5, $explain);
    }

    $pdo->exec('DROP TABLE admin_manual_sale');
    $full = $window('2025-02-01', '2025-04-15');
    $withoutManual = scaleRead($pdo, CustomerCohortReport::class, $full)[0];
    cohortCheck(is_array($withoutManual), 'Optional manual-sale table may be absent');
    scaleParity(scaleRead($pdo, Rel031BaselineCohortReport::class, $full)[0], $withoutManual, 'optional manual-sale absence');
    $pdo->exec('ALTER TABLE invoice CHANGE name_product fixture_removed_column VARCHAR(200)');
    $missingColumn = scaleRead($pdo, CustomerCohortReport::class, $full)[0];
    scaleParity(scaleRead($pdo, Rel031BaselineCohortReport::class, $full)[0], $missingColumn, 'required column missing');
    cohortCheck($missingColumn === null, 'Required column remains unavailable');
    $pdo->exec('ALTER TABLE invoice CHANGE fixture_removed_column name_product VARCHAR(200)');
    $pdo->exec('DROP TABLE invoice_sales_history');
    $missingTable = scaleRead($pdo, CustomerCohortReport::class, $full)[0];
    scaleParity(scaleRead($pdo, Rel031BaselineCohortReport::class, $full)[0], $missingTable, 'required table missing');
    cohortCheck($missingTable === null && $pdo->query("SHOW TABLES LIKE 'invoice_sales_history'")->fetchColumn() === false,
        'Missing required table stays missing');
    printf("REL-031 PHP %s / SQL %s: full parity, read-only plans and missing-source behavior passed.\n",
        PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
} finally {
    foreach (['scale_digits', 'admin_manual_sale', 'invoice_sales_history', 'invoice', 'user', 'service_other', 'cancel_service',
        'Payment_report', 'admin', 'marzban_panel', 'support_message'] as $table) {
        $pdo->exec("DROP TABLE IF EXISTS `$table`");
    }
}
