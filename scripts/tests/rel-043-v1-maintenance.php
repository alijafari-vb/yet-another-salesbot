<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Admin\Reporting\ManualSalesPeopleMigration;
use Faoxima\Admin\Reporting\ManualSubscriptionRename;

require_once __DIR__ . '/rel-038-install-upgrade-rehearsal.php';

const REL043_ANCHOR = 'faoxima_rel_043_v1_maintenance';
const REL043_DSN = 'mysql:host=127.0.0.1;dbname=' . REL043_ANCHOR . ';charset=utf8mb4';

function rel043Connection(array $db): PDO
{
    $pdo = new PDO(str_replace(REL043_ANCHOR, $db['name'], REL043_DSN), $db['username'], $db['password'], [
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

function rel043WriteConfig(string $stage, array $db): void
{
    $contents = "<?php\n";
    foreach (['dbname' => 'name', 'usernamedb' => 'username', 'passworddb' => 'password', 'dbhost' => 'host'] as $name => $key) {
        $contents .= '$' . $name . ' = ' . rx_format_config_value($db[$key], $name === 'passworddb' ? '"' : "'") . ";\n";
    }
    $contents .= "throw new RuntimeException('the CLI must not execute product config');\n";
    requireFixture(file_put_contents($stage . '/config.php', $contents) === strlen($contents), 'Could not stage literal fixture config.');
}

function rel043Cli(string $stage, int $exit, string $status, string ...$arguments): array
{
    $env = [];
    foreach (['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $name) {
        $setting = getenv($name);
        if ($setting !== false) {
            $env[$name] = $setting;
        }
    }
    $script = $stage . '/scripts/manual-sales-rename-maintenance.php';
    $command = [PHP_BINARY, '-d', 'open_basedir=' . $stage, '-d', 'pdo_mysql.default_socket=', '-d', 'allow_url_fopen=0',
        '-d', 'disable_functions=curl_exec,curl_multi_exec,stream_socket_client,socket_connect,fsockopen,pfsockopen',
        $script, ...$arguments];
    $output = tmpfile();
    $errors = tmpfile();
    requireFixture(is_resource($output) && is_resource($errors), 'Cannot allocate CLI output streams.');
    $process = null;
    $started = hrtime(true);
    try {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $errors], $pipes, $stage, $env);
        requireFixture(is_resource($process), 'Cannot start maintenance CLI.');
        while (($state = proc_get_status($process))['running']) {
            if (hrtime(true) - $started > 20_000_000_000) {
                proc_terminate($process, 9);
                throw new RuntimeException('Maintenance CLI exceeded 20 seconds.');
            }
            usleep(10000);
        }
        rewind($output);
        rewind($errors);
        $bytes = stream_get_contents($output, 16385);
        $result = is_string($bytes) && strlen($bytes) <= 16384 ? json_decode($bytes, true) : null;
        requireFixture($state['exitcode'] === $exit && is_array($result) && ($result['status'] ?? '') === $status
            && stream_get_contents($errors, 1) === '' && !str_contains($bytes, 'fixture:reviewer')
            && !str_contains($bytes, '9223372036854775807') && !str_contains($bytes, 'changed-name')
            && !str_contains($bytes, 'opaque-fixture-credential'),
            "Expected CLI $exit/$status, received " . $state['exitcode'] . '/' . (is_array($result) ? ($result['status'] ?? 'missing') : 'invalid')
                . ' ' . json_encode($result['rename_schema']['problems'] ?? []));
        return $result;
    } finally {
        if (is_resource($process)) {
            proc_close($process);
        }
        fclose($output);
        fclose($errors);
    }
}

function rel043Installer(string $stage, array $db, PDO $pdo, int $count): float
{
    $result = migrate($stage, $db);
    requireFixture($result['exit'] === 0 && $result['ok'] && $result['message'] === '', 'Real installer runner failed.');
    requireFixture(count(verifySchema($pdo, $db, 'REL-043 upgraded')['tables']) === $count, 'Unexpected installed table inventory.');
    return $result['ms'];
}

function rel043RejectInstaller(string $stage, array $db, PDO $pdo): void
{
    $before = schemaSnapshot($pdo);
    $failure = migrate($stage, $db);
    $diagnostics = [];
    requireFixture($failure['exit'] === 1 && !$failure['ok']
        && str_contains($failure['message'], 'Optional rename schema requires explicit remediation')
        && !rx_table_migrations_verify_ready($db, $diagnostics) && !empty($diagnostics['rename_schema'])
        && empty($diagnostics['database_error']) && schemaSnapshot($pdo) === $before,
        'Installer must report incompatible rename metadata before any schema change.');
}

function rel043History(PDO $pdo): array
{
    $result = [];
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

function rel043People(PDO $pdo): void
{
    seedIdentityFixtures($pdo);
    $result = ManualSalesPeopleMigration::run($pdo, true);
    requireFixture($result['status'] === 'applied', 'Could not stage the admitted person schema.');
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
        'Could not stage actual person and historical debtor links.');
}

function rel043Rehearse(PDO $pdo, array $db, array $limited, array $unrelated, string $stage): array
{
    $install89 = rel043Installer($stage, $db, $pdo, 89);
    $legacy = schemaSnapshot($pdo);
    $config = file_get_contents($stage . '/config.php');
    requireFixture(is_string($config) && hash('sha256', $config) === REL038_CONFIG_SHA256, 'Installer changed the pristine fixture config.');
    $resetConfig = static function () use ($stage, $config): void {
        requireFixture(file_put_contents($stage . '/config.php', $config) === strlen($config), 'Could not reset fixture config.');
    };
    requireFixture(mkdir($stage . '/scripts', 0700), 'Could not create fixture scripts directory.');
    copyFixture(dirname(__DIR__) . '/manual-sales-rename-maintenance.php', $stage . '/scripts/manual-sales-rename-maintenance.php');
    $target = '--expected-schema=' . $db['name'];

    rel043Cli($stage, 2, 'expected_schema_required', '--apply');
    rel043Cli($stage, 2, 'installation_config_incomplete', $target, '--apply');
    rel043WriteConfig($stage, $unrelated);
    rel043Cli($stage, 2, 'installation_schema_mismatch', $target, '--apply');
    rel043Cli($stage, 3, 'legacy_schema_invalid', '--expected-schema=' . $unrelated['name'], '--apply');
    requireFixture(rel043Connection($unrelated)->query('SHOW FULL TABLES')->fetchColumn() === false, 'An unrelated empty schema was modified.');
    rel043WriteConfig($stage, $db);
    file_put_contents($stage . '/config.php', "\n\$dbhost .= '.invalid';\n", FILE_APPEND);
    rel043Cli($stage, 2, 'installation_config_requires_literal_assignments', $target, '--apply');
    rel043WriteConfig($stage, $db);

    $plan = rel043Cli($stage, 0, 'plan', $target);
    requireFixture($plan['rename_schema']['state'] === 'absent'
        && $plan['pending']['status'] === 'unknown' && schemaSnapshot($pdo) === $legacy, 'Read-only plan must preserve the 89-table schema.');
    rel043People($pdo);
    $history = rel043History($pdo);
    $totals = ManualSalesPeople::reconcile($pdo);
    requireFixture($totals['active']['booked'] === '18446744073709551615' && $totals['assigned'] === $totals['active'],
        'Synthetic historical amount is not exact.');
    $resetConfig();
    $install92 = rel043Installer($stage, $db, $pdo, 92);
    $personOnly = schemaSnapshot($pdo);
    requireFixture(rel043History($pdo) === $history, 'Person-only repeat upgrade changed source rows.');

    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE admin_manual_sale SET amount=1 WHERE id='b000000000000001'");
        try {
            ManualSubscriptionRename::install($pdo);
            throw new RuntimeException('Rename schema accepted DDL inside a transaction.');
        } catch (RuntimeException $error) {
            requireFixture($error->getMessage() === 'rename_schema_requires_no_transaction' && $pdo->inTransaction(),
                'The DDL entrypoint closed the caller transaction.');
        }
    } finally {
        $pdo->rollBack();
    }
    requireFixture(rel043History($pdo) === $history && schemaSnapshot($pdo) === $personOnly, 'Rollback control changed data.');
    rel043WriteConfig($stage, $limited);
    $denied = rel043Cli($stage, 4, 'ddl_failed', $target, '--apply');
    requireFixture($denied['sqlstate'] === '42000' && $denied['ddl_may_have_committed'] === true
        && $denied['rename_schema_after']['state'] === 'absent' && schemaSnapshot($pdo) === $personOnly,
        'Denied CREATE must surface safely and observe the actual absence.');

    $pdo->exec('CREATE TABLE admin_manual_subscription_rename (id CHAR(32) PRIMARY KEY)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    rel043WriteConfig($stage, $db);
    $malformed = schemaSnapshot($pdo);
    $partial = rel043Cli($stage, 3, 'incompatible', $target, '--apply');
    requireFixture(in_array('admin_manual_subscription_rename.actor_id: missing or incompatible column', $partial['rename_schema']['problems'], true)
        && schemaSnapshot($pdo) === $malformed, 'Partial journal was silently changed.');
    $resetConfig();
    rel043RejectInstaller($stage, $db, $pdo);
    $pdo->exec('DROP TABLE admin_manual_subscription_rename');
    requireFixture(schemaSnapshot($pdo) === $personOnly, 'Fixture-only repair changed the installed schema.');

    rel043WriteConfig($stage, $db);
    $applied = rel043Cli($stage, 0, 'applied', $target, '--apply');
    requireFixture($applied['rename_schema']['state'] === 'absent' && $applied['rename_schema_after']['state'] === 'ready'
        && $applied['pending_after'] === ['status' => 'none_observed', 'attempted' => 0, 'review' => 0]
        && count(schemaSnapshot($pdo)['tables']) === 93 && rel043History($pdo) === $history,
        'Apply must add exactly the empty journal.');
    $journal = seedRenameJournal($pdo);
    $full = schemaSnapshot($pdo);
    $pending = ['status' => 'review_required', 'attempted' => 1, 'review' => 1];
    requireFixture(rel043Cli($stage, 0, 'plan', $target)['pending'] === $pending
        && rel043Cli($stage, 0, 'unchanged', $target, '--apply')['pending'] === $pending
        && schemaSnapshot($pdo) === $full, 'Repeat must report unresolved operations and keep existing DDL.');

    $pdo->exec("ALTER TABLE admin_manual_subscription_rename
        MODIFY actor_id VARCHAR(33) CHARACTER SET ascii COLLATE ascii_bin NULL,
        MODIFY state ENUM('review','attempted','rejected','confirmed') NOT NULL,
        DROP INDEX idx_amsr_panel, ADD KEY idx_amsr_panel (state,panel_id)");
    $drifted = schemaSnapshot($pdo);
    $drift = rel043Cli($stage, 3, 'incompatible', $target);
    requireFixture($drift['rename_schema']['problems'] === [
        'admin_manual_subscription_rename.actor_id: missing or incompatible column',
        'admin_manual_subscription_rename.state: missing or incompatible column',
        'admin_manual_subscription_rename: incompatible primary or secondary indexes',
    ] && $drift['pending']['status'] === 'unknown' && schemaSnapshot($pdo) === $drifted,
        'Required actor/nullability, state and index checks did not reject drift.');
    $resetConfig();
    rel043RejectInstaller($stage, $db, $pdo);
    $pdo->exec("ALTER TABLE admin_manual_subscription_rename
        MODIFY actor_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
        MODIFY state ENUM('attempted','review','rejected','confirmed') NOT NULL,
        DROP INDEX idx_amsr_panel, ADD KEY idx_amsr_panel (panel_id,state)");
    $install93 = rel043Installer($stage, $db, $pdo, 93);
    requireFixture(schemaSnapshot($pdo) === $full
        && $pdo->query('SELECT * FROM admin_manual_subscription_rename ORDER BY id')->fetchAll() === $journal
        && rel043History($pdo) === $history && ManualSalesPeople::reconcile($pdo) === $totals,
        'Upgrade changed pending rename evidence, binary metadata or historical ledger rows.');
    return ['variants' => [89, 92, 93], 'install_ms' => [$install89, $install92, $install93],
        'journal_rows' => count($journal), 'history_rows' => array_map('count', $history), 'booked' => $totals['active']['booked'],
        'pending' => $pending, 'controls' => ['invalid_config', 'wrong_schema', 'unrelated_schema', 'read_only_plan',
            'active_transaction_rollback', 'permission_denied', 'partial_schema', 'incompatible_actor_state_and_index', 'repeat_no_op']];
}

function rel043Fixture(string $root): array
{
    requireFixture(PHP_SAPI === 'cli' && getenv('FAOXIMA_TEST_DSN') === REL043_DSN
        && !is_link($root . '/config.php') && hash_file('sha256', $root . '/config.php') === REL038_CONFIG_SHA256
        && array_diff(glob($root . '/.env*') ?: [], [$root . '/.env.example']) === [],
        'Use the exact empty REL-043 loopback fixture and unconfigured tracked source.');
    foreach (array_keys(getenv()) as $key) {
        requireFixture(!preg_match('/\A(?:DB_|DATABASE_URL\z|MYSQL_(?:HOST|TCP_PORT|DATABASE|USER|PASSWORD)\z|'
            . 'MARIADB_(?:HOST|DATABASE|USER|PASSWORD)\z|RX_INSTALL_|FAOXIMA_PDO_|TELEGRAM_BOT_TOKEN\z|BOT_TOKEN\z)/', $key),
            'Unset application database, token and installer overrides.');
    }
    $user = getenv('FAOXIMA_TEST_DB_USER');
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    requireFixture(is_string($user) && $user !== '' && is_string($password) && $password !== '', 'Supply disposable service credentials.');
    $admin = rel043Connection(['name' => REL043_ANCHOR, 'username' => $user, 'password' => $password]);
    requireFixture($admin->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor must remain empty.');
    $peer = $admin->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    requireFixture(is_string($peer) && ($peer === 'localhost' || filter_var($peer, FILTER_VALIDATE_IP) !== false),
        'Expected a literal fixture database peer.');
    $suffix = bin2hex(random_bytes(6));
    $stage = sys_get_temp_dir() . '/rel043-' . $suffix;
    $schemas = $accounts = $credentials = [];
    requireFixture(mkdir($stage, 0700), 'Could not allocate private fixture staging.');
    try {
        stageInstaller($root, $stage);
        foreach (['source', 'limited', 'unrelated'] as $role) {
            $name = REL043_ANCHOR . ($role === 'unrelated' ? '_unrelated_' : '_source_') . $suffix;
            if ($role !== 'limited') {
                $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $schemas[] = $name;
            }
            $account = 'rel043_' . $role . '_' . $suffix;
            $principal = "'$account'@" . $admin->quote($peer);
            $secret = bin2hex(random_bytes(16)) . 'opaque-fixture-credential\\"$';
            $admin->exec("CREATE USER $principal IDENTIFIED BY " . $admin->quote($secret));
            $accounts[] = $principal;
            $credentials[$role] = ['host' => '127.0.0.1', 'name' => $name, 'username' => $account, 'password' => $secret];
            $schemaGrant = str_replace('_', '\\_', $name);
            $privileges = $role === 'limited' ? 'SELECT' : 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES';
            $admin->exec("GRANT $privileges ON `$schemaGrant`.* TO $principal");
        }
        $pdo = rel043Connection($credentials['source']);
        return ['php' => PHP_VERSION, 'database' => $pdo->query('SELECT VERSION()')->fetchColumn()]
            + rel043Rehearse($pdo, $credentials['source'], $credentials['limited'], $credentials['unrelated'], $stage);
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
    $result = rel043Fixture($root);
    echo 'REL-043 ', json_encode($result + ['cleanup' => 'complete'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (PDOException $error) {
    fwrite(STDERR, 'REL-043 fixture SQLSTATE ' . $error->getCode() . ' database code '
        . (int) ($error->errorInfo[1] ?? 0) . ' at fixture line ' . $error->getLine() . PHP_EOL);
    exit(1);
} catch (RuntimeException $error) {
    fwrite(STDERR, 'REL-043 ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
