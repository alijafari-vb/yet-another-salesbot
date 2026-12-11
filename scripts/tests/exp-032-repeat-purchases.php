<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\RepeatPurchaseReport;

// Reuse the real reports router, auth fixture, and tracked PDO from the existing admin report suite.
if (PHP_SAPI === 'cli-server') {
    return require __DIR__ . '/exp-016-customer-cohorts.php';
}
require __DIR__ . '/exp-016-customer-cohorts.php';

function repeatConnection(): CohortFixtureConnection
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty synthetic MariaDB/MySQL database is required.');
    $pdo = new CohortFixtureConnection($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    $pdo->exec("SET time_zone = '+03:30'");
    $pdo->captureBindings();
    return $pdo;
}

function seedRepeat(PDO $pdo, DateTimeImmutable $day): array
{
    seedCohorts($pdo, new DateTimeImmutable('2025-04-15 12:00:00', $day->getTimezone()));
    $pdo->exec('DELETE FROM invoice');
    $pdo->exec('DELETE FROM invoice_sales_history');
    $pdo->exec('DELETE FROM admin_manual_sale');
    $pdo->exec('CREATE TABLE wallet_ledger (id INT PRIMARY KEY, created_at DATETIME, id_user VARCHAR(200),
        direction VARCHAR(20), category VARCHAR(60), amount DECIMAL(20,2))');
    $pdo->exec("INSERT INTO wallet_ledger VALUES (1,'2025-03-21 12:00:00','legacy-wallet','credit','fixture',40)");
    $pdo->exec('CREATE TABLE fx_activity (id INT PRIMARY KEY, occurred_at BIGINT, user_id VARCHAR(200), actor_kind VARCHAR(20), channel VARCHAR(30))');
    $midnight = $day->getTimestamp();
    $next = $day->modify('+1 day')->getTimestamp();
    $cutoff = $day->modify('+2 days')->setTime(12, 0)->getTimestamp();
    $end = $day->modify('+3 days')->getTimestamp();
    $invoice = $pdo->prepare('INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES (?,?,?,?,?)');
    $archive = $pdo->prepare('INSERT INTO invoice_sales_history (id_invoice,id_user,time_sell,settled_at,name_product) VALUES (?,?,?,?,?)');
    $plan = 'Synthetic repeat report plan';
    foreach ([
        ['single', 'PrivateBuyerOne', $midnight], ['single-pre', 'PrivateBuyerOne', $midnight - 1],
        ['double-a', 'PrivateBuyerTwo', $next], ['double-b', 'PrivateBuyerTwo', $next + 1],
        ['triple-a', 'PrivateBuyerThree', $next + 2], ['triple-b', 'PrivateBuyerThree', $next + 3],
        ['triple-c', 'PrivateBuyerThree', $next + 4], ['triple-d', 'PrivateBuyerThree', $next + 5],
        ['case-a', 'PrivateBuyerCase', $next], ['case-b', 'privatebuyercase', $next], ['case-c', 'privatebuyercase ', $next],
        ['snapshot-duplicate', 'PrivateWrongOwner', $next], ['snapshot-owner', 'PrivateArchiveBuyer', $next + 10],
        ['masked-old', 'PrivateMaskedOld', $next], ['masked-invalid', 'PrivateMaskedInvalid', $next],
        ['masked-trial', 'PrivateMaskedTrial', $next], ['last-before-cutoff', 'PrivateBeforeCutoff', $cutoff - 1],
        ['exact-cutoff', 'PrivateCutoff', $cutoff], ['exact-range-end', 'PrivateOutside', $end],
        ['missing-buyer', null, $next], ['blank-buyer', '  ', $next], ['', 'PrivateMissingInvoice', $next],
        ['invalid-date', 'PrivateWrongDate', '2025/02/31 11:00:00'], ['absent-date', 'PrivateMissingDate', null],
        ['bad-epoch', 'PrivateBadEpoch', '0123456789'], ['manual-live', 'PrivateManual', $next],
    ] as [$order, $buyer, $time]) {
        $invoice->execute([$order, $buyer, $time, 'active', $plan]);
    }
    foreach (['unpaid', 'wallet_pending', 'processing', 'manual_review', 'Unsuccessful', 'removebyadmin'] as $status) {
        $invoice->execute(['status-' . $status, 'PrivateUnqualified', null, $status, $plan]);
    }
    $invoice->execute(['trial-live', 'PrivateTrialLive', $next, 'active', 'سرویس تست']);
    $invoice->execute(['header-notification', 'PrivateHeaderOnly', time() - 180, 'active', $plan]);
    foreach ([
        ['double-b', 'PrivateBuyerTwo', $end, $next + 1, $plan],
        ['snapshot-duplicate', 'PrivateArchiveBuyer', $end, $next, $plan],
        ['masked-old', 'PrivateMaskedOld', $next, $midnight - 1, $plan],
        ['masked-invalid', 'PrivateMaskedInvalid', $next, 0, $plan],
        ['masked-trial', 'PrivateMaskedTrial', $next, null, 'سرویس تست'],
        ['fallback', 'PrivateFallback', $day->modify('+1 day')->setTime(3, 0)->format('Y/m/d H:i:s'), null, $plan],
        ['invalid-archive', 'PrivateInvalidArchive', '2025-03-22 25:00:00', null, $plan],
        ['manual-archive', 'PrivateManualArchived', $next, null, $plan],
    ] as $values) {
        $archive->execute($values);
    }
    $pdo->exec("INSERT INTO admin_manual_sale VALUES ('manual-live'),('manual-archive')");
    $other = $pdo->prepare("INSERT INTO service_other (id,id_user,type,status,time,price,value) VALUES (?, ?, ?, ?, ?, '1','{}')");
    foreach ([['extend_user', 'paid'], ['extra_user', 'done'], ['extra_time_user', 'paid']] as $index => [$type, $status]) {
        $other->execute([$index + 200, 'PrivateNotPurchase', $type, $status, $next]);
    }
    $pdo->prepare("INSERT INTO fx_activity VALUES (1,?,'legacy-activity','admin','web')")->execute([$next]);
    return ['from' => $day->format('Y-m-d'), 'to' => $day->modify('+2 days')->format('Y-m-d'),
        'empty' => $day->modify('-2 days')->format('Y-m-d'), 'cutoff' => $cutoff,
        'jalali' => jdate('Y/m/d', $day->setTime(12, 0)->getTimestamp())];
}

function loadRepeatReadOnly(CohortFixtureConnection $pdo, DateTimeImmutable $from, DateTimeImmutable $to, int $cutoff, int $queries = 2): ?array
{
    $pdo->exec('START TRANSACTION READ ONLY');
    $pdo->queries = [];
    try {
        $data = RepeatPurchaseReport::load($pdo, $from, $to, $cutoff);
        cohortCheck(count($pdo->queries) === $queries && count(array_filter($pdo->queries,
            static fn (string $sql): bool => str_starts_with($sql, 'SELECT '))) === $queries, 'Expected only the bounded read-only SQL statements');
        return $data;
    } finally {
        $pdo->rollBack();
    }
}

function prepareRepeatWeb(string $root, string $source, array $dates): void
{
    cohortCheck(mkdir($root, 0700) && mkdir($root . '/panel', 0700) && mkdir($root . '/sessions', 0700), 'Could not create fixture directory');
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
    file_put_contents($root . '/fixture-dates.json', json_encode($dates, JSON_THROW_ON_ERROR));
}

function startRepeatWeb(string $root): array
{
    $reserved = stream_socket_server('tcp://127.0.0.1:0');
    cohortCheck(is_resource($reserved), 'Could not reserve a loopback port');
    $address = stream_socket_get_name($reserved, false);
    fclose($reserved);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-S', $address, '-t', $root, __FILE__],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'], 2 => ['file', $root . '/server.log', 'a']], $pipes);
    cohortCheck(is_resource($server), 'Could not start the report fixture');
    $url = 'http://' . $address;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (@file_get_contents($url . '/fixture-dates.json') !== false) {
            return [$server, $url];
        }
        usleep(100000);
    }
    proc_terminate($server);
    proc_close($server);
    throw new RuntimeException('The report fixture failed to start. ' . file_get_contents($root . '/server.log'));
}

function repeatBrowser(string $root, array $dates, string $mode, ?string $baseline = null): void
{
    $servers = [];
    try {
        prepareRepeatWeb($root . '/current-' . $mode, dirname(__DIR__, 2), $dates);
        [$servers[], $url] = startRepeatWeb($root . '/current-' . $mode);
        $args = ['node', __DIR__ . '/exp-032-repeat-purchases.cjs', $url, $mode];
        if ($baseline !== null) {
            prepareRepeatWeb($root . '/baseline', $baseline, $dates);
            [$servers[], $url] = startRepeatWeb($root . '/baseline');
            $args[] = $url;
        }
        $process = proc_open($args, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes);
        cohortCheck(is_resource($process), 'Could not start the native Chromium report regression');
        fpassthru($pipes[1]);
        fclose($pipes[1]);
        cohortCheck(proc_close($process) === 0, 'Native Chromium report regression failed');
    } finally {
        foreach ($servers as $server) {
            proc_terminate($server);
            proc_close($server);
        }
    }
}

function repeatBenchmark(CohortFixtureConnection $pdo, DateTimeImmutable $from, DateTimeImmutable $to, int $cutoff): void
{
    $invoice = $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES (?,?,?,'active','Fixture')");
    $archive = $pdo->prepare("INSERT INTO invoice_sales_history (id_invoice,id_user,time_sell,settled_at,name_product) VALUES (?,?,NULL,?,'Fixture')");
    $outside = $from->getTimestamp() - 1;
    $inside = $from->getTimestamp() + 1;
    $pdo->beginTransaction();
    for ($index = 0; $index < 20000; $index++) {
        $invoice->execute(['outside-i-' . $index, 'outside-' . $index, $outside]);
        $archive->execute(['outside-h-' . $index, 'outside-' . $index, $outside]);
    }
    $pdo->commit();
    foreach (['sparse' => [1200, 1], 'dense' => [6000, 8]] as $profile => [$buyers, $purchases]) {
        $pdo->beginTransaction();
        for ($buyer = 0; $buyer < $buyers; $buyer++) {
            for ($purchase = 0; $purchase < $purchases; $purchase++) {
                $identity = "$profile-$buyer-$purchase";
                $invoice->execute([$identity, "$profile-$buyer", $inside]);
                if ($purchase % 3 === 0) $archive->execute([$identity, "$profile-$buyer", $inside]);
            }
        }
        $pdo->commit();
        $times = [];
        for ($iteration = -2; $iteration < 21; $iteration++) {
            $start = hrtime(true);
            $result = loadRepeatReadOnly($pdo, $from, $to, $cutoff);
            if ($iteration >= 0) $times[] = (hrtime(true) - $start) / 1e6;
            $groups = $profile === 'sparse' ? [1 => 1206, 2 => 2, 3 => 1] : [1 => 1206, 2 => 2, 3 => 6001];
            cohortCheck($result['groups'] === $groups && $result['buyers'] === array_sum($groups), 'Large fixture aggregate drifted');
        }
        sort($times);
        printf("%s %s: median %.2f ms p95 %.2f ms, %d timed reads\n",
            $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $profile, $times[10], $times[19], count($times));
        $bindings = $pdo->bindings;
        $explain = $pdo->prepare('EXPLAIN ' . $pdo->queries[1]);
        $explain->execute($bindings);
        echo json_encode($explain->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR) . "\n";
    }
}

$pdo = repeatConnection();
cohortCheck($pdo->query('SHOW TABLES')->fetchColumn() === false, 'Use an empty disposable EXP-032 database');
$from = new DateTimeImmutable('2025-03-20', new DateTimeZone('Asia/Tehran'));
$dates = seedRepeat($pdo, $from);
$to = $from->modify('+2 days');
$cutoff = $dates['cutoff'];
$result = loadRepeatReadOnly($pdo, $from, $to, $cutoff);
cohortCheck($result === ['buyers' => 9, 'groups' => [1 => 6, 2 => 2, 3 => 1], 'repeatBuyers' => 3,
    'until' => $cutoff, 'invalidDated' => 3, 'undated' => 5], 'Exact identity, history precedence, excluded sources, cutoff and group parity');
$end = loadRepeatReadOnly($pdo, $from, $to, PHP_INT_MAX);
cohortCheck($end['groups'] === [1 => 7, 2 => 2, 3 => 1] && $end['until'] === $to->modify('+1 day')->getTimestamp(),
    'Observation is clamped by the exclusive end of the selected days');
$empty = loadRepeatReadOnly($pdo, $from, $to, PHP_INT_MIN);
cohortCheck($empty['buyers'] === 0 && $empty['invalidDated'] === 0 && $empty['undated'] === 5, 'Empty elapsed range remains distinct from undated evidence');
$zeroRepeat = loadRepeatReadOnly($pdo, $from, $from, $cutoff);
cohortCheck($zeroRepeat['buyers'] === 1 && $zeroRepeat['repeatBuyers'] === 0, 'A nonempty denominator supports a genuine zero repeat rate');
$pdo->exec('RENAME TABLE admin_manual_sale TO fixture_optional');
cohortCheck(loadRepeatReadOnly($pdo, $from, $to, $cutoff)['buyers'] === 11, 'Absent optional manual ledger follows the historical fallback');
$pdo->exec('CREATE TABLE admin_manual_sale (unexpected INT)');
cohortCheck(loadRepeatReadOnly($pdo, $from, $to, $cutoff, 1) === null, 'Incomplete manual sale source must fail closed');
$pdo->exec('DROP TABLE admin_manual_sale');
$pdo->exec('RENAME TABLE fixture_optional TO admin_manual_sale');
$pdo->exec('ALTER TABLE invoice_sales_history RENAME COLUMN settled_at TO fixture_settled_at');
cohortCheck(loadRepeatReadOnly($pdo, $from, $to, $cutoff) === null, 'Required archive column must be available');
$pdo->exec('ALTER TABLE invoice_sales_history RENAME COLUMN fixture_settled_at TO settled_at');
echo 'EXP-032 exact aggregate, evidence quality and read-only query budget passed on ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . ".\n";

if (in_array('--benchmark', $argv, true)) {
    repeatBenchmark($pdo, $from, $to, $cutoff);
    exit;
}

$root = sys_get_temp_dir() . '/faoxima-exp032-' . bin2hex(random_bytes(6));
cohortCheck(mkdir($root, 0700), 'Could not create an isolated web fixture');
try {
    repeatBrowser($root, $dates, 'normal', getenv('FAOXIMA_REPEAT_BASE') ?: null);
    $pdo->exec('RENAME TABLE invoice_sales_history TO fixture_missing_history');
    try {
        cohortCheck(loadRepeatReadOnly($pdo, $from, $to, $cutoff) === null, 'Missing archive table must be unavailable');
        repeatBrowser($root, $dates, 'unavailable');
    } finally {
        $pdo->exec('RENAME TABLE fixture_missing_history TO invoice_sales_history');
    }
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        if ($entry->isLink() || !$entry->isDir()) unlink($entry->getPathname());
        else rmdir($entry->getPathname());
    }
    rmdir($root);
}
