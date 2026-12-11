<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\PurchaseRecencyReport;
use Faoxima\Admin\Reporting\RepeatPurchaseReport;
use Faoxima\Admin\Web\Pages\PanelSettings;

if (PHP_SAPI === 'cli-server') {
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (in_array($path, ['/panel/settings.php', '/panel/finance.php'], true)
        && is_file($_SERVER['DOCUMENT_ROOT'] . '/fixture-dates.json')) {
        $_SERVER['SCRIPT_NAME'] = $path;
        return require $_SERVER['DOCUMENT_ROOT'] . $path;
    }
    return require __DIR__ . '/exp-016-customer-cohorts.php';
}
require __DIR__ . '/exp-016-customer-cohorts.php';

function recencyFixture(PDO $pdo, DateTimeImmutable $from, int $cutoff): array
{
    seedCohorts($pdo, new DateTimeImmutable('2025-04-15 12:00:00', $from->getTimezone()));
    $pdo->exec('DELETE FROM invoice');
    $pdo->exec('DELETE FROM invoice_sales_history');
    $pdo->exec('DELETE FROM admin_manual_sale');
    $pdo->exec('CREATE TABLE wallet_ledger (id INT PRIMARY KEY, created_at DATETIME, id_user VARCHAR(200),
        direction VARCHAR(20), category VARCHAR(60), amount DECIMAL(20,2))');
    $pdo->exec("INSERT INTO wallet_ledger VALUES (1,'2025-03-21 12:00:00','fixture-wallet','credit','fixture',40)");
    $pdo->exec('CREATE TABLE fx_activity (id INT PRIMARY KEY, occurred_at BIGINT, user_id VARCHAR(200), actor_kind VARCHAR(20), channel VARCHAR(30))');
    $pdo->prepare("INSERT INTO fx_activity VALUES (1,?,'fixture-activity','admin','web')")->execute([$from->getTimestamp()]);
    $invoice = $pdo->prepare('INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES (?,?,?,?,?)');
    $archive = $pdo->prepare('INSERT INTO invoice_sales_history (id_invoice,id_user,time_sell,settled_at,name_product) VALUES (?,?,?,?,?)');
    $plan = 'Synthetic Recency Plan';
    $latest = [0 => [$cutoff - 7 * 86400 + 1, $cutoff - 1], 7 => [$cutoff - 7 * 86400, $cutoff - 30 * 86400 + 1],
        30 => [$cutoff - 30 * 86400, $from->getTimestamp()]];
    $matrix = [0 => [1 => 2, 2 => 1, 3 => 1], 7 => [1 => 1, 2 => 2, 3 => 1], 30 => [1 => 2, 2 => 1, 3 => 2]];
    foreach ($matrix as $age => $groups) {
        foreach ($groups as $frequency => $buyers) {
            for ($buyer = 0; $buyer < $buyers; $buyer++) {
                $id = "private-recency-buyer-$age-$frequency-$buyer";
                if ($frequency === 1 && $age === 0) $id = $buyer === 0 ? 'private-recency-buyer-Case' : 'private-recency-buyer-case';
                if ($frequency === 1 && $age === 30) $id = 'private-recency-buyer-space' . ($buyer === 0 ? '' : ' ');
                $last = $latest[$age][$age === 30 && $frequency > 1 ? 0 : $buyer];
                for ($purchase = 0; $purchase < ($frequency === 3 ? 4 : $frequency); $purchase++) {
                    $reference = "private-recency-order-$age-$frequency-$buyer-$purchase";
                    $event = $last - $purchase;
                    if ($purchase === 0 && $age === 7) {
                        $invoice->execute([$reference, 'private-recency-wrong-owner', $cutoff - 1, 'active', $plan]);
                        // Null settlement uses the validated legacy wall clock; non-null takes precedence.
                        $archive->execute([$reference, $id, $from->setTimestamp($event)->format('Y/m/d H:i:s'),
                            $buyer === 0 ? null : $event, $plan]);
                    } else {
                        $invoice->execute([$reference, $id, $event, 'active', $plan]);
                    }
                }
            }
        }
    }
    $start = $from->getTimestamp();
    foreach ([
        ['before-start', 'prior', $start - 1], ['at-cutoff', 'future', $cutoff],
        ['missing-buyer', null, $start], ['', 'missing-invoice', $start], ['bad-date', 'invalid', '2025/02/29 20:00:00'],
        ['bad-epoch', 'invalid', '0123456789'], ['no-date', 'invalid', null],
        ['archived-invalid', 'masked', $start], ['archived-trial', 'masked', $start], ['archived-outside', 'masked', $start],
        ['manual', 'manual', $start], ['header-recency', 'header', time() - 180],
    ] as [$id, $buyer, $at]) {
        $invoice->execute([$id, $buyer, $at, 'active', $plan]);
    }
    $archive->execute(['archived-invalid', 'masked', $start, 0, $plan]);
    $archive->execute(['archived-trial', 'masked', $start, null, 'سرویس تست']);
    $archive->execute(['archived-outside', 'masked', $start, $start - 1, $plan]);
    $archive->execute(['manual-archive', 'manual', $start, null, $plan]);
    $pdo->exec("INSERT INTO admin_manual_sale VALUES ('manual'),('manual-archive')");
    $invoice->execute(['excluded-live-trial', 'trial', $start, 'active', 'سرویس تست']);
    foreach (['unpaid', 'wallet_pending', 'processing', 'manual_review', 'Unsuccessful', 'removebyadmin'] as $status) {
        $invoice->execute(["status-$status", 'unqualified', null, $status, $plan]);
    }
    return $matrix;
}

function recencyRead(CohortFixtureConnection $pdo, callable $read, int $queries = 2): ?array
{
    $pdo->exec('START TRANSACTION READ ONLY');
    $pdo->queries = [];
    try {
        $data = $read($pdo);
        cohortCheck(count($pdo->queries) === $queries && count(array_filter($pdo->queries,
            static fn (string $sql): bool => str_starts_with($sql, 'SELECT '))) === $queries, 'Expected only the bounded read-only SQL statements');
        return $data;
    } finally {
        $pdo->rollBack();
    }
}

function recencyParity(array $category, array $repeat): void
{
    foreach (['groups', 'buyers', 'undated', 'invalidDated', 'until'] as $field) {
        cohortCheck($category[$field] === $repeat[$field], 'EXP-032 parity failed for ' . $field);
    }
    cohortCheck(array_sum(array_map('array_sum', $category['matrix'])) === $repeat['buyers'], 'Matrix rows must partition all buyers');
}

function recencyWeb(string $root, string $source, array $dates): array
{
    cohortCheck(mkdir($root, 0700) && mkdir($root . '/panel', 0700) && mkdir($root . '/sessions', 0700), 'Could not create fixture directory');
    foreach (['src', 'jdf.php', 'version'] as $entry) symlink($source . '/' . $entry, $root . '/' . $entry);
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    foreach (['reports.php', 'header.php', 'settings.php', 'finance.php'] as $entry) copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    file_put_contents($root . '/config.php', <<<'PHP'
<?php
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("SET time_zone = '+03:30'");
$adminnumber = '101';
PHP);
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

function recencySettingsFixture(PDO $pdo): void
{
    $settings = [];
    $pdo->exec('CREATE TABLE PaySetting (NamePay VARCHAR(150) PRIMARY KEY, ValuePay TEXT NOT NULL)');
    $insert = $pdo->prepare('INSERT INTO PaySetting VALUES (?, ?)');
    foreach (PanelSettings::sections() as [, , $store, $fields]) {
        if ($store === 'topic') continue;
        foreach ($fields as $key => [$type, , $options]) {
            $value = match ($type) {
                'select' => (string) array_key_last($options), 'flags' => '{}',
                'role_money' => '{"f":3000,"n":4000,"n2":5000}',
                'secret' => 'synthetic-private-excluded', default => '5500',
            };
            if ($store === 'setting') $settings[$key] = $value;
            else $insert->execute([$key, $value]);
        }
    }
    $columns = array_map(static fn (string $key): string => "`$key` VARCHAR(80)", array_keys($settings));
    $pdo->exec('CREATE TABLE setting (' . implode(',', $columns) . ')');
    $pdo->prepare('INSERT INTO setting VALUES (' . implode(',', array_fill(0, count($settings), '?')) . ')')->execute(array_values($settings));
    $pdo->exec('CREATE TABLE card_number (id INT PRIMARY KEY, cardnumber VARCHAR(25), namecard VARCHAR(160),
        is_active TINYINT, is_visible TINYINT, created_at INT)');
    $pdo->exec('CREATE TABLE card_whitelist (card_id INT, user_id VARCHAR(40))');
    $pdo->exec("CREATE TABLE crypto_wallets (id INT PRIMARY KEY, currency VARCHAR(20), network VARCHAR(20), wallet_address VARCHAR(255),
        label VARCHAR(255), enabled TINYINT, wallet_memo VARCHAR(255), verification_mode ENUM('automated','manual'), min_irt BIGINT, max_irt BIGINT)");
}

function recencyBrowser(PDO $pdo, array $dates): void
{
    $root = sys_get_temp_dir() . '/yasb-exp034-' . bin2hex(random_bytes(6));
    cohortCheck(mkdir($root, 0700), 'Could not create the browser fixture');
    $source = dirname(__DIR__, 2);
    $servers = [];
    try {
        recencySettingsFixture($pdo);
        [$servers[], $url] = recencyWeb($root . '/current', $source, $dates);
        $baseline = getenv('FAOXIMA_RECENCY_BASE');
        $args = ['node', __DIR__ . '/exp-034-purchase-recency.cjs', $url, 'normal'];
        if ($baseline !== false && $baseline !== '') {
            [$servers[], $baseUrl] = recencyWeb($root . '/base', $baseline, $dates);
            $args[] = $baseUrl;
        }
        $run = static function (array $command): void {
            $browser = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
            cohortCheck(is_resource($browser) && proc_close($browser) === 0, 'Chromium regression failed');
        };
        $run($args);
        $pdo->exec('RENAME TABLE invoice_sales_history TO fixture_history_unavailable');
        try {
            $run(['node', __DIR__ . '/exp-034-purchase-recency.cjs', $url, 'unavailable']);
        } finally {
            $pdo->exec('RENAME TABLE fixture_history_unavailable TO invoice_sales_history');
        }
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

function recencyBenchmark(CohortFixtureConnection $pdo, DateTimeImmutable $from, DateTimeImmutable $to, int $cutoff): void
{
    $invoice = $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,time_sell,Status,name_product) VALUES (?,?,?,'active','Fixture')");
    $archive = $pdo->prepare("INSERT INTO invoice_sales_history (id_invoice,id_user,time_sell,settled_at,name_product) VALUES (?,?,NULL,?,'Fixture')");
    $outside = $from->getTimestamp() - 1;
    $pdo->beginTransaction();
    for ($index = 0; $index < 20000; $index++) {
        $invoice->execute(["outside-i-$index", "outside-$index", $outside]);
        $archive->execute(["outside-h-$index", "outside-$index", $outside]);
    }
    $pdo->commit();
    foreach (['sparse' => [1200, 1], 'dense' => [6000, 8]] as $profile => [$buyers, $purchases]) {
        $pdo->beginTransaction();
        for ($buyer = 0; $buyer < $buyers; $buyer++) {
            for ($purchase = 0; $purchase < $purchases; $purchase++) {
                $identity = "$profile-$buyer-$purchase";
                $at = $cutoff - 1 - ($buyer % 43) * 86400 - $purchase;
                $invoice->execute([$identity, "$profile-$buyer", $at]);
                if ($purchase % 3 === 0) $archive->execute([$identity, "$profile-$buyer", $at]);
            }
        }
        $pdo->commit();
        $samples = ['repeat' => [], 'recency' => []];
        $readers = ['repeat' => RepeatPurchaseReport::load(...), 'recency' => PurchaseRecencyReport::load(...)];
        for ($iteration = -2; $iteration < 21; $iteration++) {
            foreach ($iteration % 2 === 0 ? $readers : array_reverse($readers, true) as $name => $read) {
                $start = hrtime(true);
                $results[$name] = recencyRead($pdo, static fn (PDO $pdo): ?array => $read($pdo, $from, $to, $cutoff));
                if ($iteration >= 0) $samples[$name][] = (hrtime(true) - $start) / 1e6;
                if ($name === 'recency') [$sql, $bindings] = [$pdo->queries[1], $pdo->bindings];
            }
            recencyParity($results['recency'], $results['repeat']);
            cohortCheck($results['recency']['buyers'] === ($profile === 'sparse' ? 1213 : 7213), 'Unexpected benchmark cohort size');
        }
        foreach ($samples as $name => $times) {
            sort($times);
            printf("%s %s %s: median %.2f ms / p95 %.2f ms (%d reads)\n",
                $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $profile, $name, $times[10], $times[19], count($times));
        }
        $explain = $pdo->prepare('EXPLAIN ' . $sql);
        $explain->execute($bindings);
        echo json_encode($explain->fetchAll(PDO::FETCH_ASSOC), JSON_THROW_ON_ERROR) . "\n";
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty synthetic MariaDB/MySQL database is required.');
$pdo = new CohortFixtureConnection($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->captureBindings();
$pdo->exec("SET time_zone = '+03:30'");
cohortCheck($pdo->query('SHOW TABLES')->fetchColumn() === false, 'Use an empty disposable EXP-034 database');
$zone = new DateTimeZone('Asia/Tehran');
$from = new DateTimeImmutable('2025-02-15', $zone);
$to = new DateTimeImmutable('2025-03-31', $zone);
$cutoff = $to->modify('+1 day')->getTimestamp();
$expected = recencyFixture($pdo, $from, $cutoff);
$recency = static fn (PDO $pdo): ?array => PurchaseRecencyReport::load($pdo, $from, $to, $cutoff);
$result = recencyRead($pdo, $recency);
cohortCheck($result['matrix'] === $expected && $result['groups'] === [1 => 5, 2 => 4, 3 => 4]
    && $result['invalidDated'] === 2 && $result['undated'] === 4, 'Exact matrix, archive precedence or quality counts differ: ' . json_encode($result));
foreach ([PHP_INT_MIN, $from->getTimestamp(), $cutoff - 1, $cutoff, PHP_INT_MAX] as $until) {
    $actual = recencyRead($pdo, static fn (PDO $pdo): ?array => PurchaseRecencyReport::load($pdo, $from, $to, $until));
    recencyParity($actual, recencyRead($pdo, static fn (PDO $pdo): ?array => RepeatPurchaseReport::load($pdo, $from, $to, $until)));
    cohortCheck($actual['until'] === min($until, $cutoff), 'Cutoff must be exclusive and capped at the end of the range');
    if ($until === $cutoff - 1) cohortCheck($actual['buyers'] === 12, 'A purchase exactly at an earlier cutoff is excluded');
}
$empty = recencyRead($pdo, static fn (PDO $pdo): ?array => PurchaseRecencyReport::load($pdo, $from, $to, $from->getTimestamp()));
cohortCheck($empty['buyers'] === 0 && $empty['invalidDated'] === 0 && $empty['undated'] === 4, 'An empty dated group must preserve the separate undated quality count');
$filter = PanelReport::filters(['tab' => 'purchase_recency', 'period' => 'custom', 'from' => '2025-02-15', 'to' => '2025-03-31']);
cohortCheck(recencyRead($pdo, static fn (PDO $pdo): array => PanelReport::load($pdo, $filter)) === ['purchase_recency' => $result], 'Actual report dispatch drifted');
$repeatFilter = ['tab' => 'repeat_purchases'] + $filter;
$repeatView = recencyRead($pdo, static fn (PDO $pdo): array => PanelReport::load($pdo, $repeatFilter));
recencyParity($result, $repeatView['repeat_purchases']);
if (in_array('--benchmark', $argv, true)) {
    recencyBenchmark($pdo, $from, $to, $cutoff);
    $result = recencyRead($pdo, $recency);
}

$pdo->exec('RENAME TABLE admin_manual_sale TO fixture_manual_sale');
$withoutManual = recencyRead($pdo, $recency);
cohortCheck($withoutManual['buyers'] === $result['buyers'] + 1, 'Optional manual ledger policy drifted');
recencyParity($withoutManual, recencyRead($pdo, static fn (PDO $pdo): ?array => RepeatPurchaseReport::load($pdo, $from, $to, $cutoff)));
$pdo->exec('CREATE TABLE admin_manual_sale (legacy_id VARCHAR(40) PRIMARY KEY)');
cohortCheck(recencyRead($pdo, $recency, 1) === null, 'Incompatible manual ledger must be unavailable');
$pdo->exec('DROP TABLE admin_manual_sale');
$pdo->exec('RENAME TABLE fixture_manual_sale TO admin_manual_sale');
echo "EXP-034 exact nine-cell, repeat-purchase parity, observations, quality and query budget passed.\n";

if (in_array('--browser', $argv, true)) {
    cohortCheck(!in_array('--benchmark', $argv, true), 'Run the browser and benchmark on separate fresh databases');
    recencyBrowser($pdo, [
        'from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d'), 'empty' => $from->modify('-2 days')->format('Y-m-d'),
        'jalali' => jdate('Y/m/d', $from->setTime(12, 0)->getTimestamp()),
    ]);
}
$pdo->exec('RENAME TABLE invoice_sales_history TO fixture_history_unavailable');
cohortCheck(recencyRead($pdo, $recency) === null, 'Missing history must be unavailable');
