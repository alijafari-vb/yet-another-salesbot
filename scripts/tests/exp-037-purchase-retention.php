<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\PurchaseRetentionReport;
use Faoxima\Admin\Reporting\RepeatPurchaseReport;

if (PHP_SAPI === 'cli-server') {
    return require __DIR__ . '/exp-016-customer-cohorts.php';
}
require __DIR__ . '/exp-016-customer-cohorts.php';

final class RetentionFixtureConnection extends CohortFixtureConnection
{
    public bool $delay = false;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->delay) {
            $query = str_replace("WHERE h.name_product", "WHERE SLEEP(2.2) = 0 AND h.name_product", $query);
        }
        return parent::prepare($query, $options);
    }
}

function retentionFixture(PDO $pdo, DateTimeImmutable $from, DateTimeImmutable $to, int $cutoff): array
{
    seedCohorts($pdo, new DateTimeImmutable('2025-03-15 12:00:00', $from->getTimezone()));
    foreach (['invoice', 'invoice_sales_history', 'admin_manual_sale'] as $table) {
        $pdo->exec("DELETE FROM $table");
    }
    $pdo->exec('CREATE TABLE wallet_ledger (id INT PRIMARY KEY, created_at DATETIME, id_user VARCHAR(200),
        direction VARCHAR(20), category VARCHAR(60), amount DECIMAL(20,2))');
    $pdo->exec("INSERT INTO wallet_ledger VALUES (1,'2025-02-01 12:00:00','fixture-wallet','credit','fixture',40)");
    $pdo->exec('CREATE TABLE fx_activity (id INT PRIMARY KEY, occurred_at BIGINT, user_id VARCHAR(200), actor_kind VARCHAR(20), channel VARCHAR(30))');
    $start = $from->getTimestamp();
    $end = $to->modify('+1 day')->getTimestamp();
    $pdo->prepare("INSERT INTO fx_activity VALUES (1,?,'fixture-activity','admin','web')")->execute([$start]);
    $pdo->prepare("UPDATE Payment_report SET time = '2025/02/01 12:00:00' WHERE id = 1")->execute();
    $day = 86400;
    $live = [
        ['prior', 'returning', $start - 1], ['first', 'returning', $start], ['repeat', 'returning', $start + 7 * $day - 1],
        ['week-first', 'week', $start], ['week-edge', 'week', $start + 7 * $day],
        ['month-first', 'month', $start], ['month-edge', 'month', $start + 30 * $day],
        ['same-first', 'same', $start + 30], ['same-other-order', 'same', $start + 30],
        ['after-end-first', 'late-repeat', $end - 1], ['after-end-repeat', 'late-repeat', $end + 1],
        ['late-buyer', 'late-buyer', $end],
        ['at-observation', 'week', $cutoff],
        ['snapshot', 'wrong-owner', $start + 2], ['snapshot-repeat', 'archive', $start + $day + 8],
        ['bad-snapshot', 'wrong-owner', $start], ['trial-snapshot', 'wrong-owner', $start],
        ['early-snapshot', 'wrong-owner', $start], ['manual', 'manual', $start],
        ['live-trial', 'trial', $start, 'active', 'سرویس تست'],
        ['nullable-status', 'null-status', $start, null], ['null-plan', 'null-plan', $start, 'active', null],
        ['missing-buyer', null, $start], ['', 'missing-order', $start],
        ['bad-date', 'invalid', '2025/02/29 12:00:01'], ['bad-epoch', 'invalid', '0123456789'], ['no-date', 'invalid', null],
        ['case-a', 'Case', $start], ['case-b', 'case', $start + 1],
        ['space-a', 'space', $start], ['space-b', 'space ', $start + 1],
    ];
    foreach (['unpaid', 'wallet_pending', 'processing', 'manual_review', 'Unsuccessful', 'removebyadmin'] as $status) {
        $live[] = ['status-' . $status, 'unqualified', $start, $status];
    }
    $archive = [
        ['SNAPSHOT', 'archive', $from->modify('+1 day')->format('Y/m/d H:i:s'), null],
        ['bad-snapshot', 'masked', $start, 0], ['trial-snapshot', 'masked', $start, null, 'سرویس تست'],
        ['early-snapshot', 'masked', $start, $start - 1], ['manual-archive', 'manual', $start, null],
        ['archive-month-first', 'almost-month', '2000/01/01 00:00:00', $start],
        ['archive-month-repeat', 'almost-month', $start + 30 * $day - 1, null],
    ];
    $manual = ['manual', 'manual-archive'];
    $invoices = $pdo->prepare('INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES (?,?,?,?,?)');
    foreach ($live as $row) {
        $invoices->execute($row + [3 => 'active', 4 => 'Synthetic retention plan']);
    }
    $history = $pdo->prepare('INSERT INTO invoice_sales_history (id_invoice,id_user,time_sell,settled_at,name_product) VALUES (?,?,?,?,?)');
    foreach ($archive as $row) {
        $history->execute($row + [4 => 'Synthetic retention plan']);
    }
    $pdo->exec("INSERT INTO admin_manual_sale VALUES ('manual'),('manual-archive')");
    $pdo->prepare("INSERT INTO service_other VALUES (2,'same','extend_user','paid',?,'1200','{}')")->execute([$start + 31]);
    return [$live, $archive, $manual];
}

/** Independent, small in-memory transcription using fixture records rather than reporting SQL. */
function retentionOracle(array $fixture, DateTimeImmutable $from, DateTimeImmutable $to, int $cutoff): array
{
    [$live, $archive, $manual] = $fixture;
    $archiveKeys = array_map('strtolower', array_column($archive, 0));
    $legacy = new DateTimeZone('+03:30');
    $start = $from->getTimestamp();
    $end = $to->modify('+1 day')->getTimestamp();
    $cutoff = min($cutoff, $end + 30 * 86400);
    $events = [];
    $badDate = $badID = 0;
    foreach (array_merge(array_map(static fn ($row) => [true, $row], $archive), array_map(static fn ($row) => [false, $row], $live)) as [$saved, $row]) {
        [$invoice, $buyer, $at, $meta, $plan] = $row + [3 => 'active', 4 => 'Synthetic retention plan'];
        if (in_array($invoice, $manual, true) || $plan === null || $plan === 'سرویس تست') {
            continue;
        }
        if (!$saved && (in_array(strtolower($invoice), $archiveKeys, true) || $meta === null
            || in_array(strtolower($meta), ['unpaid', 'wallet_pending', 'processing', 'manual_review', 'unsuccessful', 'removebyadmin'], true))) {
            continue;
        }
        $at = (string) ($saved ? ($meta ?? $at) : $at);
        if (preg_match('/\A[1-9][0-9]{8,9}\z/', $at)) {
            $epoch = (int) $at;
        } else {
            $normalized = str_replace('/', '-', $at);
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $normalized, $legacy);
            if ($parsed === false || $parsed->format('Y-m-d H:i:s') !== $normalized) {
                ++$badDate;
                continue;
            }
            $epoch = $parsed->getTimestamp();
        }
        if ($epoch < $start || $epoch >= $cutoff) {
            continue;
        }
        if (trim((string) $buyer, ' ') === '' || trim($invoice, ' ') === '') {
            ++$badID;
            continue;
        }
        $events[$buyer][$invoice] = min($events[$buyer][$invoice] ?? $epoch, $epoch);
    }
    $empty = ['buyers' => 0, 'windows' => [7 => ['observed' => 0, 'repeated' => 0], 30 => ['observed' => 0, 'repeated' => 0]]];
    $totals = $empty;
    $months = [];
    foreach ($events as $purchases) {
        sort($purchases, SORT_NUMERIC);
        $first = $purchases[0];
        if ($first >= $end) {
            continue;
        }
        $month = $from->setTimestamp($first)->format('Y-m');
        $counts = $months[$month] ?? $empty;
        ++$counts['buyers'];
        ++$totals['buyers'];
        foreach ([7, 30] as $days) {
            $deadline = $first + 86400 * $days;
            if ($deadline <= $cutoff) {
                ++$counts['windows'][$days]['observed'];
                ++$totals['windows'][$days]['observed'];
                foreach ($purchases as $purchase) {
                    if ($first < $purchase && $purchase < $deadline) {
                        ++$counts['windows'][$days]['repeated'];
                        ++$totals['windows'][$days]['repeated'];
                        break;
                    }
                }
            }
        }
        $months[$month] = $counts;
    }
    return [$months, $totals, $badID, $badDate, $cutoff, $empty];
}

function retentionRead(CohortFixtureConnection $pdo, callable $read, int $queries = 2): ?array
{
    $pdo->exec('START TRANSACTION READ ONLY');
    $pdo->queries = [];
    try {
        $result = $read($pdo);
        cohortCheck(count($pdo->queries) === $queries && count(array_filter($pdo->queries,
            static fn (string $sql): bool => preg_match('/^(SET STATEMENT max_statement_time=2 FOR )?SELECT /', $sql) === 1)) === $queries,
            'Only metadata and capped aggregate reads are expected');
        return $result;
    } finally {
        $pdo->rollBack();
    }
}

function retentionCompare(array $actual, array $expected): void
{
    [$months, $totals, $badID, $badDate, $cutoff, $empty] = $expected;
    cohortCheck([$actual['state'], $actual['totals'], $actual['invalidDated'], $actual['undated'], $actual['until']]
        === ['available', $totals, $badID, $badDate, $cutoff], 'Oracle totals, cutoff or quality mismatch: ' . json_encode($actual));
    foreach ($actual['rows'] as $row) {
        $month = $row['from']->format('Y-m');
        cohortCheck(array_intersect_key($row, $empty) === ($months[$month] ?? $empty), 'Oracle cohort mismatch: ' . $month);
        unset($months[$month]);
    }
    cohortCheck($months === [], 'Oracle cohorts missing from SQL output');
}

function retentionServe(string $root, string $source, array $dates): array
{
    cohortCheck(mkdir($root, 0700) && mkdir($root . '/panel', 0700) && mkdir($root . '/sessions', 0700), 'Could not create fixture directory');
    foreach (['src', 'jdf.php', 'version'] as $entry) symlink($source . '/' . $entry, $root . '/' . $entry);
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    foreach (['reports.php', 'header.php'] as $entry) copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    file_put_contents($root . '/config.php', <<<'CONFIG'
<?php
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("SET time_zone = '+03:30'");
$adminnumber = '101';
CONFIG);
    file_put_contents($root . '/fixture-dates.json', json_encode($dates, JSON_THROW_ON_ERROR));
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    cohortCheck(is_resource($probe), 'Could not reserve a fixture port');
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $process = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-S', $address, '-t', $root, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes);
    cohortCheck(is_resource($process), 'Could not start the PHP fixture');
    $url = 'http://' . $address;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (@file_get_contents($url . '/fixture-dates.json') !== false) return [$process, $url];
        usleep(100000);
    }
    proc_terminate($process);
    proc_close($process);
    throw new RuntimeException('The report fixture failed to start. ' . file_get_contents($root . '/server.log'));
}

function retentionBrowser(PDO $pdo, array $dates): void
{
    $root = sys_get_temp_dir() . '/yasb-exp037-' . bin2hex(random_bytes(6));
    cohortCheck(mkdir($root, 0700), 'Could not create the browser fixture');
    $baseline = getenv('FAOXIMA_RETENTION_BASE') ?: throw new RuntimeException('Provide the pinned base checkout for browser parity');
    $servers = [];
    try {
        [$servers[], $url] = retentionServe($root . '/current', dirname(__DIR__, 2), $dates);
        [$servers[], $baseUrl] = retentionServe($root . '/base', $baseline, $dates);
        $run = static function (string $mode) use ($url, $baseUrl): void {
            $browser = proc_open(['node', __DIR__ . '/exp-037-purchase-retention.cjs', $url, $mode, $baseUrl],
                [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
            cohortCheck(is_resource($browser) && proc_close($browser) === 0, 'Chromium regression failed');
        };
        $run('normal');
        $pdo->exec("DELETE FROM invoice WHERE id_invoice IN ('bad-date','bad-epoch','no-date')");
        $pdo->exec("DELETE FROM invoice_sales_history WHERE id_invoice = 'bad-snapshot'");
        $run('empty');
        $pdo->exec('RENAME TABLE invoice_sales_history TO fixture_history_unavailable');
        $run('unavailable');
        $pdo->exec('RENAME TABLE fixture_history_unavailable TO invoice_sales_history');
    } finally {
        foreach ($servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $item) {
            if ($item->isLink() || !$item->isDir()) unlink($item->getPathname());
            else rmdir($item->getPathname());
        }
        rmdir($root);
    }
}

function retentionBenchmark(CohortFixtureConnection $pdo, DateTimeImmutable $from, DateTimeImmutable $to, int $cutoff): void
{
    $live = $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES (?,?,?,'active','Fixture')");
    $archive = $pdo->prepare("INSERT INTO invoice_sales_history (id_invoice,id_user,settled_at,name_product) VALUES (?,?,?,'Fixture')");
    $start = $from->getTimestamp();
    $pdo->beginTransaction();
    for ($index = 0; $index < 20000; $index++) {
        $live->execute(["outside-i-$index", "outside-$index", $start - 1]);
        $archive->execute(["outside-h-$index", "outside-$index", $start - 1]);
    }
    $pdo->commit();
    foreach (['sparse' => [1200, 1], 'dense' => [6000, 7]] as $profile => [$buyers, $purchases]) {
        $pdo->beginTransaction();
        for ($buyer = 0; $buyer < $buyers; $buyer++) {
            for ($purchase = 0; $purchase < $purchases; $purchase++) {
                $identity = "$profile-$buyer-$purchase";
                $at = $start + ($buyer % 25) * 86400 + $purchase;
                $live->execute([$identity, "$profile-$buyer", $at]);
                if ($purchase % 3 === 0) $archive->execute([$identity, "$profile-$buyer", $at]);
            }
        }
        $pdo->commit();
        $read = static fn (PDO $pdo): ?array => PurchaseRetentionReport::load($pdo, $from, $to, $cutoff);
        for ($iteration = -2, $samples = []; $iteration < 21; $iteration++) {
            $begin = hrtime(true);
            $actual = retentionRead($pdo, $read);
            if ($iteration >= 0) $samples[] = (hrtime(true) - $begin) / 1e6;
            cohortCheck($actual['totals']['buyers'] === ($profile === 'sparse' ? 1211 : 7211), 'Unexpected benchmark cohort size');
        }
        sort($samples);
        printf("%s %s retention: median %.2f ms / p95 %.2f ms (%d reads)\n",
            $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $profile, $samples[10], $samples[19], count($samples));
        $sql = preg_replace('/^SET STATEMENT max_statement_time=2 FOR /', '', $pdo->queries[1]);
        $params = $pdo->bindings;
        $plan = $pdo->prepare('EXPLAIN ' . $sql);
        $plan->execute($params);
        foreach ($plan->fetchAll(PDO::FETCH_ASSOC) as $step) {
            printf("  %s %s, %s, estimated %s, %s\n", $step['table'], $step['type'], $step['key'], $step['rows'], $step['Extra']);
        }
    }
}

function retentionCap(CohortFixtureConnection $pdo, DateTimeImmutable $from, DateTimeImmutable $to, int $cutoff): void
{
    $pdo->exec('DELETE FROM invoice');
    $pdo->exec('DELETE FROM invoice_sales_history');
    $digits = '(SELECT 0 AS n UNION ALL SELECT 1 UNION ALL SELECT 2 UNION ALL SELECT 3 UNION ALL SELECT 4
        UNION ALL SELECT 5 UNION ALL SELECT 6 UNION ALL SELECT 7 UNION ALL SELECT 8 UNION ALL SELECT 9)';
    $pdo->prepare("INSERT INTO invoice_sales_history (id_invoice,id_user,settled_at,name_product)
        SELECT CONCAT('budget-', a.n,b.n,c.n,d.n,e.n), 'fixture-cap', ?, 'Fixture'
        FROM $digits a CROSS JOIN $digits b CROSS JOIN $digits c CROSS JOIN $digits d CROSS JOIN $digits e")
        ->execute([$from->getTimestamp()]);
    $read = static fn (PDO $pdo): ?array => PurchaseRetentionReport::load($pdo, $from, $to, $cutoff);
    cohortCheck(retentionRead($pdo, $read)['totals']['buyers'] === 1, 'Evidence cap must accept exactly 100000 rows');
    $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES ('cap-extra','extra',?,'active','Fixture')")
        ->execute([$from->getTimestamp()]);
    cohortCheck(retentionRead($pdo, $read) === ['state' => 'over_limit', 'until' => $cutoff], 'Exceeding the cap must withhold every metric');
    echo "EXP-037 bounded evidence accepts 100000 rows and withholds 100001 rows.\n";
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty synthetic MariaDB/MySQL database is required.');
$pdo = new RetentionFixtureConnection($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->captureBindings();
$pdo->exec("SET time_zone = '+00:00'");
cohortCheck($pdo->query('SHOW TABLES')->fetchColumn() === false, 'Use an empty disposable EXP-037 database');
$zone = new DateTimeZone('Asia/Tehran');
$from = new DateTimeImmutable('2025-01-31', $zone);
$to = new DateTimeImmutable('2025-02-26', $zone);
$cutoff = $from->getTimestamp() + 30 * 86400;
$fixture = retentionFixture($pdo, $from, $to, $cutoff);
$read = static fn (PDO $pdo): ?array => PurchaseRetentionReport::load($pdo, $from, $to, $cutoff);
$results = retentionRead($pdo, $read);
cohortCheck($results['totals'] === ['buyers' => 11, 'windows' => [7 => ['observed' => 10, 'repeated' => 2], 30 => ['observed' => 6, 'repeated' => 3]]]
    && $results['invalidDated'] === 2 && $results['undated'] === 4, 'Hand-computed boundaries and counts differ: ' . json_encode($results));
foreach ([PHP_INT_MIN, $from->getTimestamp(), $cutoff - 1, $cutoff, $cutoff + 1, PHP_INT_MAX] as $until) {
    $actual = retentionRead($pdo, static fn (PDO $pdo): ?array => PurchaseRetentionReport::load($pdo, $from, $to, $until));
    retentionCompare($actual, retentionOracle($fixture, $from, $to, $until));
}
cohortCheck(array_map(static fn (array $row): array => [$row['from']->format('Y-m-d'), $row['to']->format('Y-m-d')], $results['rows'])
    === [['2025-01-31', '2025-01-31'], ['2025-02-01', '2025-02-26']], 'Month boundaries are clipped to the selected dates');
$annual = retentionRead($pdo, static fn (PDO $pdo): ?array => PurchaseRetentionReport::load($pdo, $from, $from->modify('+365 days'), $cutoff));
cohortCheck(count($annual['rows']) === 13, 'A maximum 366-day selection has at most 13 cohorts');
$filter = PanelReport::filters(['tab' => 'purchase_retention', 'period' => 'custom', 'from' => '2025-01-31', 'to' => '2025-02-26']);
$dispatched = retentionRead($pdo, static fn (PDO $pdo): array => PanelReport::load($pdo, $filter));
retentionCompare($dispatched['purchase_retention'], retentionOracle($fixture, $from, $to, PHP_INT_MAX));
$repeat = retentionRead($pdo, static fn (PDO $pdo): array => PanelReport::load($pdo, ['tab' => 'repeat_purchases'] + $filter));
cohortCheck($repeat === ['repeat_purchases' => RepeatPurchaseReport::load($pdo, $from, $to)]
    && $repeat['repeat_purchases']['buyers'] === 11, 'Legacy repeat lookup keeps its reader and in-period buyer total');
foreach (array_diff(array_keys(PanelReport::TABS), ['purchase_retention']) as $tab) {
    $pdo->queries = [];
    PanelReport::load($pdo, ['tab' => $tab] + $filter);
    cohortCheck(!str_contains(implode("\n", $pdo->queries), 'buyer_windows'), 'Unexpected retention query on the legacy tab: ' . $tab);
}
$pdo->delay = true;
$timedOut = retentionRead($pdo, $read);
$pdo->delay = false;
cohortCheck($timedOut === ['state' => 'query_budget', 'until' => $cutoff], 'Native statement timeout must withhold every metric');

$pdo->exec('RENAME TABLE admin_manual_sale TO fixture_manual_sale');
$withoutManual = $fixture;
$withoutManual[2] = [];
retentionCompare(retentionRead($pdo, $read), retentionOracle($withoutManual, $from, $to, $cutoff));
$pdo->exec('CREATE TABLE admin_manual_sale (legacy_id VARCHAR(40) PRIMARY KEY)');
cohortCheck(retentionRead($pdo, $read, 1) === null, 'Incompatible manual ledger must be unavailable');
$pdo->exec('DROP TABLE admin_manual_sale');
$pdo->exec('RENAME TABLE fixture_manual_sale TO admin_manual_sale');
$pdo->exec('RENAME TABLE invoice_sales_history TO fixture_history_unavailable');
cohortCheck(retentionRead($pdo, $read) === null, 'Missing history must be unavailable');
$pdo->exec('RENAME TABLE fixture_history_unavailable TO invoice_sales_history');
echo "EXP-037 native oracle, month boundaries, identity, archive precedence, source quality, cutoffs, immature windows, and read budget passed.\n";

if (in_array('--browser', $argv, true)) {
    $recent = new DateTimeImmutable('-30 minutes', $zone);
    $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES ('private-retention-recent','private-retention-buyer',?,'active','Synthetic Plan')")
        ->execute([$recent->getTimestamp()]);
    retentionBrowser($pdo, ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'),
        'recent' => $recent->format('Y-m-d'), 'empty' => $from->modify('-45 days')->format('Y-m-d'),
        'jalali' => jdate('Y/m/d', $from->setTime(12, 0)->getTimestamp())]);
} elseif (in_array('--benchmark', $argv, true)) {
    retentionBenchmark($pdo, $from, $to, $cutoff);
}

// Model duplicate rows in historical imports even though the installed live schema has a primary key.
$beforeDuplicate = retentionRead($pdo, $read);
$pdo->exec('ALTER TABLE invoice DROP PRIMARY KEY');
$pdo->prepare("INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES ('same-first','same',?,'active','Fixture')")
    ->execute([$from->getTimestamp() + 60]);
cohortCheck(retentionRead($pdo, $read) == $beforeDuplicate, 'Repeated evidence for one invoice never adds a repeat purchase');
retentionCap($pdo, $from, $to, $cutoff);
