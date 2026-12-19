<?php
/** Direct 1.3.5 -> 2.7-rc1 smoke: disposable synthetic CI database only. */
declare(strict_types=1);

const LEGACY_SHA = '982cf2369627f01ce38d8914611f33ec9371f25e';
const CANDIDATE_SHA = 'fdf4eb3785790c59f45ed2717248847bc8994185';
const SCHEMA = 'faoxima_staging_legacy_upgrade';
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
if (getenv('GITHUB_ACTIONS') !== 'true' || $dsn !== 'mysql:host=127.0.0.1;dbname=' . SCHEMA . ';charset=utf8mb4') {
    throw new RuntimeException('This test is limited to its disposable synthetic GitHub Actions schema');
}
$dbUser = getenv('FAOXIMA_TEST_DB_USER') ?: '';
$dbPassword = getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '';
if ($dbUser === '' || $dbPassword === '') {
    throw new RuntimeException('Missing synthetic CI DB credentials');
}
$db = new PDO($dsn, $dbUser, $dbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_STRINGIFY_FETCHES => true]);
if ((int)$db->query('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn() !== 0) {
    throw new RuntimeException('Fixture schema is not empty');
}
$repo = dirname(__DIR__, 2);
$work = sys_get_temp_dir() . '/yasb-legacy-upgrade-' . bin2hex(random_bytes(8));
if (!mkdir($work, 0700)) {
    throw new RuntimeException('Unable to allocate fixture workspace');
}
$env = array_merge(getenv(), [
    'YASB_BENCH_SCHEMA' => SCHEMA, 'YASB_BENCH_USER' => $dbUser,
    'MYSQL_PWD' => $dbPassword, 'YASB_BENCH_DB_HOST' => '127.0.0.1',
    'TELEGRAM_BOT_TOKEN' => '', 'TELEGRAM_ADMIN_ID' => '', 'FAOXIMA_DOCKER_ENV' => '',
]);

function runCommand(array $cmd, string $cwd, array $env, string $log): void {
    $p = proc_open($cmd, [0 => ['file', '/dev/null', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $cwd, $env);
    if (!is_resource($p) || proc_close($p) !== 0) {
        throw new RuntimeException('Synthetic step failed: ' . $cmd[0] . ' ' . ($cmd[1] ?? '') . "\n" . substr((string)@file_get_contents($log), -3000));
    }
}

function configure(string $root): void {
    $path = $root . '/config.php';
    $cfg = (string)file_get_contents($path);
    $map = ['dbname' => 'YASB_BENCH_SCHEMA', 'usernamedb' => 'YASB_BENCH_USER', 'passworddb' => 'MYSQL_PWD', 'dbhost' => 'YASB_BENCH_DB_HOST'];
    foreach ($map as $var => $key) {
        $pattern = '/^\\$' . $var . "\\s*= '';$/m";
        $cfg = preg_replace_callback($pattern, static fn() => '$' . $var . " = (string) getenv('" . $key . "');", $cfg, -1, $count);
        if ($count !== 1 || !is_string($cfg)) {
            throw new RuntimeException('Unexpected fixture config template');
        }
    }
    file_put_contents($path, $cfg);
    chmod($path, 0600);
}

function projection(PDO $db): array {
    $queries = [
        'users' => "SELECT id, username, Balance FROM `user` WHERE id IN ('9000000001','9000000002') ORDER BY id",
        'invoices' => "SELECT id_invoice,id_user,username,Service_location,price_product,Volume,Volume_unit,Service_time,Status FROM invoice WHERE id_invoice IN ('legacy-fixture-1','legacy-fixture-2') ORDER BY id_invoice",
        'payments' => "SELECT id_user,id_order,id_invoice,price,payment_Status,Payment_Method FROM Payment_report WHERE id_order IN ('legacy-paid','legacy-pending') ORDER BY id_order",
        'wallet' => "SELECT id_user,direction,amount,balance_after,category,id_order,fulfillment_key FROM wallet_ledger WHERE id_user IN ('9000000001','9000000002') ORDER BY id",
        'sales' => "SELECT id_user,id_invoice,Service_location,kind,amount,source FROM sale_ledger WHERE id_invoice IN ('legacy-fixture-1','legacy-fixture-2') ORDER BY id",
        'fulfillment' => "SELECT id_order,operation_type,state,attempt_count FROM payment_fulfillment WHERE id_order='legacy-pending'",
    ];
    $result = [];
    foreach ($queries as $name => $sql) {
        $result[$name] = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
    return $result;
}

function catalog(PDO $db): array {
    return $db->query("SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME,ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC);
}

function cleanup(string $path): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (new FilesystemIterator($path, FilesystemIterator::SKIP_DOTS) as $entry) {
            cleanup($entry->getPathname());
        }
        rmdir($path);
    } else {
        unlink($path);
    }
}

try {
    $log = $work . '/fixture.log';
    // Fetch only the exact, known project commits in a disposable runner checkout.
    runCommand(['git','fetch','--no-tags','--depth=1','origin',LEGACY_SHA,CANDIDATE_SHA], $repo, $env, $log);
    foreach (['legacy' => LEGACY_SHA, 'candidate' => CANDIDATE_SHA] as $name => $sha) {
        $root = $work . '/' . $name;
        mkdir($root, 0700);
        runCommand(['git','archive','--format=tar','--output=' . $work . '/' . $name . '.tar',$sha], $repo, $env, $log);
        runCommand(['tar','-xf',$work . '/' . $name . '.tar','-C',$root], $repo, $env, $log);
        configure($root);
    }
    runCommand([PHP_BINARY,'table.php'], $work . '/legacy', $env, $log);
    $db->exec("INSERT INTO `user` (id,username,Balance) VALUES ('9000000001','fixture_alfa',120000),('9000000002','fixture_beta',75000)");
    $db->exec("INSERT INTO invoice (id_invoice,id_user,username,Service_location,name_product,price_product,Volume,Volume_unit,Service_time,notifctions,Status) VALUES ('legacy-fixture-1','9000000001','fixture_account_a','fixture-panel','fixture-plan','60000','10','GB','30','','active'),('legacy-fixture-2','9000000002','fixture_account_b','fixture-panel','fixture-plan','40000','5','GB','30','','active')");
    $db->exec("INSERT INTO Payment_report (id_user,id_order,id_invoice,price,payment_Status,Payment_Method) VALUES ('9000000001','legacy-paid','legacy-fixture-1','60000','paid','fixture'),('9000000002','legacy-pending','legacy-fixture-2','40000','pending','fixture')");
    $db->exec("INSERT INTO wallet_ledger (id_user,direction,amount,balance_after,category,id_order,fulfillment_key) VALUES ('9000000001','credit',180000,180000,'fixture','legacy-credit','legacy-fixture-credit'),('9000000001','debit',60000,120000,'fixture','legacy-paid','legacy-fixture-debit'),('9000000002','credit',75000,75000,'fixture','legacy-credit-b','legacy-fixture-credit-b')");
    $db->exec("INSERT INTO sale_ledger (id_user,id_invoice,Service_location,kind,amount,source,created_at) VALUES ('9000000001','legacy-fixture-1','fixture-panel','buy',60000,'bot','1700000000')");
    $db->exec("INSERT INTO payment_fulfillment (id_order,operation_type,state,attempt_count,created_at,updated_at) VALUES ('legacy-pending','purchase','pending',0,1700000000,1700000000)");
    $before = projection($db);
    if (array_map('count', $before) !== ['users'=>2,'invoices'=>2,'payments'=>2,'wallet'=>3,'sales'=>1,'fulfillment'=>1]) {
        throw new RuntimeException('Synthetic legacy fixture was not fully seeded');
    }
    runCommand([PHP_BINARY,'table.php'], $work . '/candidate', $env, $log);
    if (projection($db) !== $before) {
        throw new RuntimeException('Direct upgrade changed fixture ownership, financial records, or pending state');
    }
    $afterCatalog = catalog($db);
    if ((int)$db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='invoice' AND COLUMN_NAME='pricing_snapshot'")->fetchColumn() !== 1) {
        throw new RuntimeException('Candidate pricing snapshot schema missing');
    }
    runCommand([PHP_BINARY,'table.php'], $work . '/candidate', $env, $log);
    if (projection($db) !== $before || catalog($db) !== $afterCatalog) {
        throw new RuntimeException('Direct installer replay changed schema or financial projections');
    }
    echo "Direct 1.3.5 -> 2.7-rc1 synthetic upgrade: fixture ownership, wallet, payment, sales, pending fulfillment and schema replay verified.\n";
} finally {
    cleanup($work);
}
