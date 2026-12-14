<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;

require_once __DIR__ . '/rel-038-install-upgrade-rehearsal.php';

const REL044_ANCHOR = 'faoxima_rel_044_v1_claim_maintenance';
const REL044_DSN = 'mysql:host=127.0.0.1;dbname=' . REL044_ANCHOR . ';charset=utf8mb4';

function rel044Connection(array $db): PDO
{
    $pdo = new PDO(str_replace(REL044_ANCHOR, $db['name'], REL044_DSN), $db['username'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES => true,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_LOCAL_INFILE => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        PDO::ATTR_TIMEOUT => 5,
    ]);
    $pdo->exec("SET SESSION lock_wait_timeout = 5, innodb_lock_wait_timeout = 5, time_zone = '+00:00'");
    requireFixture($pdo->query('SELECT DATABASE()')->fetchColumn() === $db['name'], 'Fixture schema mismatch.');
    return $pdo;
}

function rel044WriteConfig(string $stage, array $db): void
{
    $contents = "<?php\n";
    foreach (['dbname' => 'name', 'usernamedb' => 'username', 'passworddb' => 'password', 'dbhost' => 'host'] as $name => $key) {
        $contents .= '$' . $name . ' = ' . rx_format_config_value($db[$key], $name === 'passworddb' ? '"' : "'") . ";\n";
    }
    $contents .= "throw new RuntimeException('the CLI must not execute product config');\n";
    requireFixture(file_put_contents($stage . '/config.php', $contents) === strlen($contents), 'Could not stage literal fixture config.');
}

function rel044Command(string $stage, string $script, array $arguments, int $exit, string $status, string $stdin = ''): array
{
    $env = [];
    foreach (['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $name) {
        $setting = getenv($name);
        if ($setting !== false) {
            $env[$name] = $setting;
        }
    }
    $command = [PHP_BINARY, '-d', 'open_basedir=' . $stage, '-d', 'pdo_mysql.default_socket=', '-d', 'allow_url_fopen=0',
        '-d', 'disable_functions=curl_exec,curl_multi_exec,stream_socket_client,socket_connect,fsockopen,pfsockopen',
        "$stage/scripts/$script.php", ...$arguments];
    $input = tmpfile();
    $output = tmpfile();
    $errors = tmpfile();
    requireFixture(is_resource($input) && is_resource($output) && is_resource($errors), 'Cannot allocate CLI streams.');
    fwrite($input, $stdin);
    rewind($input);
    $process = null;
    $started = hrtime(true);
    try {
        $process = proc_open($command, [0 => $input, 1 => $output, 2 => $errors], $pipes, $stage, $env);
        requireFixture(is_resource($process), 'Cannot start maintenance CLI.');
        while (($processState = proc_get_status($process))['running']) {
            if (hrtime(true) - $started > 20_000_000_000) {
                proc_terminate($process, 9);
                throw new RuntimeException('Maintenance CLI exceeded 20 seconds.');
            }
            usleep(10000);
        }
        rewind($output);
        rewind($errors);
        $bytes = stream_get_contents($output, 16385);
        $report = is_string($bytes) && strlen($bytes) <= 16384 ? json_decode($bytes, true) : null;
        requireFixture($processState['exitcode'] === $exit && is_array($report)
            && ($report['code'] ?? $report['status'] ?? '') === $status
            && stream_get_contents($errors, 1) === '' && !str_contains($bytes, 'opaque-fixture-credential')
            && !str_contains($bytes, '9223372036854775807') && !str_contains($bytes, 'terms-fixture'),
            "Expected CLI $exit/$status, received " . $processState['exitcode'] . '/'
                . ($report['code'] ?? $report['status'] ?? 'invalid') . ' '
                . json_encode($report['claim_schema']['problems'] ?? []) . ' ' . json_encode($report['lease_schema']['problems'] ?? []));
        return [$report, $bytes, round((hrtime(true) - $started) / 1e6, 1)];
    } finally {
        if (is_resource($process)) {
            proc_close($process);
        }
        fclose($input);
        fclose($output);
        fclose($errors);
    }
}

function rel044Installer(string $stage, array $db, PDO $pdo, int $count): float
{
    $result = migrate($stage, $db);
    requireFixture($result['exit'] === 0 && $result['ok'] && $result['message'] === '', 'Real installer runner failed.');
    requireFixture(count(verifySchema($pdo, $db, 'REL-044 upgraded')['tables']) === $count, 'Unexpected installed table inventory.');
    return $result['ms'];
}

function rel044RejectInstaller(string $stage, array $db, PDO $pdo): void
{
    $before = schemaSnapshot($pdo);
    $failure = migrate($stage, $db);
    $diagnostics = [];
    requireFixture($failure['exit'] === 1 && !$failure['ok']
        && str_contains($failure['message'], 'Optional Rebecca claim schema requires explicit remediation')
        && !rx_table_migrations_verify_ready($db, $diagnostics) && !empty($diagnostics['claim_schema'])
        && empty($diagnostics['database_error']) && schemaSnapshot($pdo) === $before,
        'Installer must report incompatible or incomplete claim and lease metadata before any schema change.');
}

function rel044History(PDO $pdo): array
{
    $result = readFixtureRows($pdo);
    foreach ([
        'admin_manual_subscription' => 'id',
        'admin_manual_sale' => 'id',
        'admin_manual_sale_payment' => 'id',
        'admin_manual_sale_price' => 'sale_id, revision',
        'admin_manual_person' => 'id',
        'admin_manual_subscription_person' => 'subscription_id',
        'admin_manual_order_debtor' => 'order_id',
    ] as $table => $order) {
        $result[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY $order")->fetchAll();
    }
    return $result;
}

function rel044People(PDO $pdo): void
{
    seedFixtures($pdo);
    seedIdentityFixtures($pdo);
    $person = ManualSalesPeople::createPerson($pdo, 'نمونه | café 🧪');
    $pdo->exec("INSERT INTO admin_manual_sale
        (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at,paid_at,subscription_id)
        VALUES ('b000000000000001','fixture','fixture','نمونه','legacy-name',1,30,18446744073709551615,1,
            'delivered',100,110,NULL,'a000000000000001')");
    $pdo->exec("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
        VALUES ('b000000000000001',1,'fixture',115,'reversed',-51,'سابقه | café')");
    $pdo->exec("INSERT INTO admin_manual_sale_price VALUES
        ('b000000000000001',2,'fixture',120,18446744073709551614,18446744073709551615,'exact amount')");
    requireFixture(ManualSalesPeople::linkSubscription($pdo, 'a000000000000001', $person, 'fixture:operator')
        && ManualSalesPeople::linkOrderDebtor($pdo, 'b000000000000001', 'a000000000000001', $person, 'fixture:operator'),
        'Could not stage person and historical debtor links.');
}

function rel044Rehearse(PDO $pdo, array $db, array $limited, array $unrelated, string $stage): array
{
    $timings = [rel044Installer($stage, $db, $pdo, 89)];
    $legacy = schemaSnapshot($pdo);
    $pristine = file_get_contents($stage . '/config.php');
    requireFixture(is_string($pristine) && hash('sha256', $pristine) === REL038_CONFIG_SHA256, 'Installer changed the pristine fixture config.');
    $resetConfig = static function () use ($stage, $pristine): void {
        requireFixture(file_put_contents($stage . '/config.php', $pristine) === strlen($pristine), 'Could not reset fixture config.');
    };
    requireFixture(mkdir($stage . '/scripts', 0700), 'Could not create fixture scripts directory.');
    foreach (['manual-sales-people-migrate', 'manual-sales-rename-maintenance', 'rebecca-claims-maintenance', 'release-readiness'] as $script) {
        copyFixture(dirname(__DIR__) . "/$script.php", "$stage/scripts/$script.php");
    }
    $target = '--expected-schema=' . $db['name'];
    $run = static fn (int $exit, string $status, string ...$arguments): array =>
        rel044Command($stage, 'rebecca-claims-maintenance', $arguments, $exit, $status);
    $run(2, 'expected_schema_required', '--apply');
    $run(2, 'installation_config_incomplete', $target, '--apply');
    rel044WriteConfig($stage, $unrelated);
    $run(2, 'installation_schema_mismatch', $target, '--apply');
    $run(3, 'legacy_schema_invalid', '--expected-schema=' . $unrelated['name'], '--apply');
    requireFixture(rel044Connection($unrelated)->query('SHOW FULL TABLES')->fetchColumn() === false, 'An unrelated empty schema was modified.');
    rel044WriteConfig($stage, $db);
    file_put_contents($stage . '/config.php', "\n\$dbhost .= '.invalid';\n", FILE_APPEND);
    $run(2, 'installation_config_requires_literal_assignments', $target, '--apply');
    rel044WriteConfig($stage, $db);

    [$plan] = $run(0, 'plan', $target);
    requireFixture($plan['claim_schema']['state'] === 'absent' && $plan['lease_schema']['state'] === 'ready'
        && $plan['rename_schema']['state'] === 'absent' && $plan['pending'] === ['claims' => null, 'renames' => null]
        && schemaSnapshot($pdo) === $legacy, 'Read-only plan must preserve the 89-table schema.');
    rel044Command($stage, 'manual-sales-people-migrate', [$target, '--apply'], 0, 'applied');
    rel044People($pdo);
    $history = rel044History($pdo);
    $totals = ManualSalesPeople::reconcile($pdo);
    requireFixture($totals['active']['booked'] === '18446744073709551615' && $totals['assigned'] === $totals['active'],
        'Synthetic historical amount is not exact.');
    $resetConfig();
    $timings[] = rel044Installer($stage, $db, $pdo, 92);
    rel044WriteConfig($stage, $db);
    rel044Command($stage, 'manual-sales-rename-maintenance', [$target, '--apply'], 0, 'applied');
    $journal = seedRenameJournal($pdo);
    $resetConfig();
    $timings[] = rel044Installer($stage, $db, $pdo, 93);
    requireFixture(rel044History($pdo) === $history, 'Legacy and person evidence changed during upgrade.');
    $pdo->exec('ALTER TABLE renewal_lock MODIFY owner VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
    $withoutClaims = schemaSnapshot($pdo);

    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE admin_manual_sale SET amount=1 WHERE id='b000000000000001'");
        try {
            RebeccaAccountClaims::install($pdo);
            throw new RuntimeException('Claim schema accepted DDL inside a transaction.');
        } catch (RuntimeException $error) {
            requireFixture($error->getMessage() === 'rebecca_claim_install_in_transaction' && $pdo->inTransaction(),
                'The DDL entrypoint closed the caller transaction.');
        }
    } finally {
        $pdo->rollBack();
    }
    requireFixture(rel044History($pdo) === $history && schemaSnapshot($pdo) === $withoutClaims, 'Rollback control changed data.');
    rel044WriteConfig($stage, $limited);
    [$denied] = $run(4, 'ddl_failed', $target, '--apply');
    requireFixture($denied['sqlstate'] === '42000' && $denied['ddl_may_have_committed'] === true
        && $denied['after']['claim_schema']['state'] === 'absent' && schemaSnapshot($pdo) === $withoutClaims,
        'Denied CREATE must surface safely and observe actual absence.');

    rel044WriteConfig($stage, $db);
    $pdo->exec('CREATE TABLE rebecca_account_claim (owner_id VARBINARY(200) PRIMARY KEY)
        ENGINE=InnoDB DEFAULT CHARSET=ascii COLLATE=ascii_bin');
    $partial = schemaSnapshot($pdo);
    [$rejection] = $run(3, 'incompatible', $target, '--apply');
    requireFixture($rejection['claim_schema']['state'] === 'incompatible' && schemaSnapshot($pdo) === $partial,
        'Partial claim was silently repaired.');
    $resetConfig();
    rel044RejectInstaller($stage, $db, $pdo);
    $pdo->exec('DROP TABLE rebecca_account_claim');

    rel044WriteConfig($stage, $db);
    $pdo->exec('RENAME TABLE renewal_lock TO rel044_parked_lease');
    [$missingLease] = $run(3, 'incompatible', $target, '--apply');
    requireFixture($missingLease['lease_schema']['state'] === 'absent' && $missingLease['claim_schema']['state'] === 'absent',
        'Apply must require an existing lease before DDL.');
    $pdo->exec('RENAME TABLE rel044_parked_lease TO renewal_lock');
    requireFixture(schemaSnapshot($pdo) === $withoutClaims, 'Fixture metadata repair changed the installed schema.');

    $lock = 'yasb:rebecca-claim-schema:' . substr(hash('sha256', $db['name']), 0, 38);
    requireFixture($pdo->query('SELECT GET_LOCK(' . $pdo->quote($lock) . ',0)')->fetchColumn() === '1', 'Could not hold fixture advisory lock.');
    try {
        $run(0, 'plan', $target);
        $run(4, 'lock_unavailable', $target, '--apply');
        requireFixture(schemaSnapshot($pdo) === $withoutClaims, 'Contended apply changed schema.');
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($lock) . ')')->closeCursor();
    }

    [$applied, , $applyMs] = $run(0, 'applied', $target, '--apply');
    $claimPending = ['reserved' => 1, 'attempted' => 1, 'observed' => 1, 'review' => 1, 'retiring' => 1];
    $renamePending = ['attempted' => 1, 'review' => 1];
    requireFixture($applied['after']['claim_schema']['state'] === 'ready' && $applied['after']['lease_schema']['state'] === 'ready'
        && $applied['after']['pending']['claims'] === array_fill_keys(array_keys($claimPending), 0)
        && $applied['after']['pending']['renames'] === $renamePending && count(schemaSnapshot($pdo)['tables']) === 94
        && rel044History($pdo) === $history, 'Apply must add exactly the empty claim table.');
    $claimLease = seedClaimLeaseRows($pdo);
    $full = schemaSnapshot($pdo);
    [$actual, $planBytes, $planMs] = $run(0, 'plan', $target);
    [$repeat] = $run(0, 'unchanged', $target, '--apply');
    $pending = ['claims' => $claimPending, 'renames' => $renamePending];
    requireFixture($actual['pending'] === $pending && $repeat['pending'] === $pending && claimLeaseRows($pdo) === $claimLease,
        'Plan and no-op must report current counts and preserve durable records.');
    [$offline] = rel044Command($stage, 'release-readiness', ['--operator-checklist', '--maintenance-plan-stdin'],
        1, 'source_evidence_incomplete', $planBytes);
    $checklist = $offline['operator_checklist'];
    requireFixture($checklist['supplied_maintenance_plan']['pending'] === $pending
        && $checklist['supplied_maintenance_plan']['provenance'] === 'unverified_operator_input'
        && $checklist['target']['claim_schema']['status'] === 'unknown' && $checklist['target']['inspection'] === 'not_attempted',
        'Actual CLI observations must reach the offline checklist without asserting target readiness.');

    $pdo->exec('ALTER TABLE rebecca_account_claim DROP INDEX uniq_rac_account');
    [$badIndex] = $run(3, 'incompatible', $target, '--apply');
    requireFixture($badIndex['claim_schema']['problems'] === ['rebecca_account_claim: incompatible primary or secondary indexes'],
        'Missing account uniqueness was not detected.');
    $resetConfig();
    rel044RejectInstaller($stage, $db, $pdo);
    $pdo->exec('ALTER TABLE rebecca_account_claim ADD UNIQUE KEY uniq_rac_account (panel_id,provider_id)');
    $pdo->exec('ALTER TABLE renewal_lock MODIFY owner VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        ADD UNIQUE KEY fixture_invalid_owner (owner)');
    rel044WriteConfig($stage, $db);
    [$badLease] = $run(3, 'incompatible', $target, '--apply');
    requireFixture($badLease['lease_schema']['problems'] === [
        'renewal_lock.owner: missing or incompatible lease column', 'renewal_lock: incompatible lease indexes',
    ], 'Incompatible lease owner or secondary uniqueness was not detected.');
    $resetConfig();
    rel044RejectInstaller($stage, $db, $pdo);
    $pdo->exec('ALTER TABLE renewal_lock MODIFY owner VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        DROP INDEX fixture_invalid_owner');

    $timings[] = rel044Installer($stage, $db, $pdo, 94);
    requireFixture(schemaSnapshot($pdo) === $full && claimLeaseRows($pdo) === $claimLease
        && $pdo->query('SELECT * FROM admin_manual_subscription_rename ORDER BY id')->fetchAll() === $journal
        && rel044History($pdo) === $history && ManualSalesPeople::reconcile($pdo) === $totals,
        'Upgrade changed pending claims, lease/journal bytes, binary metadata or historical ledger rows.');
    return ['variants' => [89, 92, 93, 94], 'install_ms' => $timings, 'plan_ms' => $planMs, 'apply_ms' => $applyMs,
        'claim_rows' => count($claimLease['claim']),
        'lease_rows' => count($claimLease['lease']), 'journal_rows' => count($journal), 'booked' => $totals['active']['booked'],
        'pending' => $pending, 'controls' => ['invalid_config', 'wrong_schema', 'unrelated_schema', 'active_transaction',
            'permission_denied', 'partial_schema', 'missing_lease', 'incompatible_index_and_lease', 'lock_contention',
            'repeat_no_op', 'offline_unverified_plan']];
}

function rel044Fixture(string $root): array
{
    requireFixture(PHP_SAPI === 'cli' && getenv('FAOXIMA_TEST_DSN') === REL044_DSN
        && !is_link($root . '/config.php') && hash_file('sha256', $root . '/config.php') === REL038_CONFIG_SHA256
        && array_diff(glob($root . '/.env*') ?: [], [$root . '/.env.example']) === [],
        'Use the exact empty REL-044 loopback fixture and unconfigured tracked source.');
    foreach (array_keys(getenv()) as $key) {
        requireFixture(!preg_match('/\A(?:DB_|DATABASE_URL\z|MYSQL_(?:HOST|TCP_PORT|DATABASE|USER|PASSWORD)\z|'
            . 'MARIADB_(?:HOST|DATABASE|USER|PASSWORD)\z|RX_INSTALL_|FAOXIMA_PDO_|TELEGRAM_BOT_TOKEN\z|BOT_TOKEN\z)/', $key),
            'Unset application database, token and installer overrides.');
    }
    $user = getenv('FAOXIMA_TEST_DB_USER');
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    requireFixture(is_string($user) && $user !== '' && is_string($password) && $password !== '', 'Supply disposable service credentials.');
    $admin = rel044Connection(['name' => REL044_ANCHOR, 'username' => $user, 'password' => $password]);
    requireFixture($admin->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor must remain empty.');
    $peer = $admin->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    requireFixture(is_string($peer) && ($peer === 'localhost' || filter_var($peer, FILTER_VALIDATE_IP) !== false),
        'Expected a literal fixture database peer.');
    $suffix = bin2hex(random_bytes(6));
    $stage = sys_get_temp_dir() . '/rel044-' . $suffix;
    $schemas = $accounts = $credentials = [];
    requireFixture(mkdir($stage, 0700), 'Could not allocate private fixture staging.');
    try {
        stageInstaller($root, $stage);
        foreach (['source', 'limited', 'unrelated'] as $role) {
            $name = REL044_ANCHOR . ($role === 'unrelated' ? '_u_' : '_s_') . $suffix;
            if ($role !== 'limited') {
                $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $schemas[] = $name;
            }
            $account = 'rel044_' . $role . '_' . $suffix;
            $principal = "'$account'@" . $admin->quote($peer);
            $secret = bin2hex(random_bytes(16)) . 'opaque-fixture-credential\\"$';
            $admin->exec("CREATE USER $principal IDENTIFIED BY " . $admin->quote($secret));
            $accounts[] = $principal;
            $credentials[$role] = ['host' => '127.0.0.1', 'name' => $name, 'username' => $account, 'password' => $secret];
            $schemaGrant = str_replace('_', '\\_', $name);
            $privileges = $role === 'limited' ? 'SELECT' : 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES';
            $admin->exec("GRANT $privileges ON `$schemaGrant`.* TO $principal");
        }
        $pdo = rel044Connection($credentials['source']);
        return ['php' => PHP_VERSION, 'database' => $pdo->query('SELECT VERSION()')->fetchColumn()]
            + rel044Rehearse($pdo, $credentials['source'], $credentials['limited'], $credentials['unrelated'], $stage);
    } finally {
        try {
            foreach ($accounts as $account) {
                $admin->exec("DROP USER $account");
            }
        } finally {
            try {
                foreach ($schemas as $name) {
                    $admin->exec("DROP DATABASE `$name`");
                }
            } finally {
                foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS),
                    RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                    $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
                }
                rmdir($stage);
            }
        }
    }
}

try {
    $root = dirname(__DIR__, 2);
    require_once $root . '/src/bootstrap.php';
    require_once $root . '/installer/includes/helpers.php';
    $result = rel044Fixture($root);
    echo 'REL-044 ', json_encode($result + ['cleanup' => 'complete'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (PDOException $error) {
    fwrite(STDERR, 'REL-044 fixture SQLSTATE ' . $error->getCode() . ' database code '
        . (int) ($error->errorInfo[1] ?? 0) . ' at fixture line ' . $error->getLine() . PHP_EOL);
    exit(1);
} catch (RuntimeException $error) {
    fwrite(STDERR, 'REL-044 ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
