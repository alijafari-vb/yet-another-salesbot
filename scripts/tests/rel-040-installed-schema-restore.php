<?php

declare(strict_types=1);

use Faoxima\Admin\Activity\ActivityContext;
use Faoxima\Admin\Activity\ActivitySources;
use Faoxima\Cron\Backup\BackupArtifactManifest;
use Faoxima\Cron\Backup\BackupRuntime;

const REL040_ANCHOR = 'faoxima_rel_040_installed_schema_restore';
const REL040_CONFIG_SHA256 = '6793240cc90a38636aeaaab84007640d2a3cea80a40ae6d89dc9d26e6d787994';
const REL040_SQL_LIMIT = 8 * 1024 * 1024;

// Installer staging and result protocol follow REL-038/039. No application config enters the child.
function requireFixture(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function copyFixture(string $from, string $to): void
{
    requireFixture(!is_link($from), 'Fixture source must be a regular file or directory.');
    if (is_dir($from)) {
        requireFixture(mkdir($to, 0700), 'Could not create fixture directory.');
        foreach (new FilesystemIterator($from) as $entry) {
            copyFixture($entry->getPathname(), $to . '/' . $entry->getFilename());
        }
    } else {
        requireFixture(is_file($from) && copy($from, $to), 'Could not stage installer source.');
    }
}

function stageInstaller(string $root, string $stage): void
{
    foreach (['installer', 'installer/includes'] as $directory) {
        requireFixture(mkdir($stage . '/' . $directory, 0700), 'Could not stage runner directory.');
    }
    foreach (['config.php', 'function.php', 'botapi.php', 'table.php', 'text.json',
        'installer/includes/migration_runner.php', 'src', 'lib'] as $path) {
        copyFixture($root . '/' . $path, $stage . '/' . $path);
    }
    requireFixture(hash_file('sha256', $stage . '/config.php') === REL040_CONFIG_SHA256, 'Staged config is not the tracked fixture.');
    // PHP permits replacements for disabled built-ins. Let the real transport handle a local failure.
    $offline = <<<'OFFLINE'
<?php
function curl_exec(CurlHandle $handle): false
{
    return false;
}
function curl_multi_exec(CurlMultiHandle $handle, mixed &$running): int
{
    $running = 0;
    return CURLM_INTERNAL_ERROR;
}
OFFLINE;
    requireFixture(file_put_contents($stage . '/offline.php', $offline) !== false, 'Could not stage offline guard.');
}

function migrate(string $stage, array $db): array
{
    $env = [
        'RX_INSTALL_ROOT' => $stage,
        'RX_INSTALL_RUNNER_KEY' => bin2hex(random_bytes(24)),
        'DB_HOST' => $db['host'], 'DB_NAME' => $db['name'], 'DB_USER' => $db['username'], 'DB_PASS' => $db['password'],
    ];
    // Pass the PHP CLI's loader settings for unpacked local runtimes, not application settings.
    foreach (['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $setting) {
        $value = getenv($setting);
        if ($value !== false) {
            $env[$setting] = $value;
        }
    }
    $disabled = 'curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect,socket_sendto,'
        . 'dns_get_record,gethostbyname,gethostbynamel,gethostbyaddr,checkdnsrr,ftp_connect,ftp_ssl_connect,'
        . 'exec,shell_exec,system,passthru,proc_open,popen,pcntl_exec,dl';
    $command = [
        PHP_BINARY, '-d', 'open_basedir=' . $stage, '-d', 'sys_temp_dir=' . $stage,
        '-d', 'auto_prepend_file=' . $stage . '/offline.php', '-d', 'auto_append_file=',
        '-d', 'allow_url_fopen=0', '-d', 'allow_url_include=0', '-d', 'disable_functions=' . $disabled,
        '-d', 'mysqli.default_port=3306', '-d', 'mysqli.allow_local_infile=0',
        '-d', 'pdo_mysql.default_socket=', '-d', 'ffi.enable=0',
        $stage . '/installer/includes/migration_runner.php',
    ];
    $log = tmpfile();
    requireFixture(is_resource($log), 'Could not allocate runner output.');
    $runner = null;
    $started = hrtime(true);
    try {
        $runner = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes, $stage, $env);
        requireFixture(is_resource($runner), 'Could not start migration runner.');
        do {
            $status = proc_get_status($runner);
            if (!$status['running']) {
                break;
            }
            if (hrtime(true) - $started > 30_000_000_000) {
                proc_terminate($runner, 9);
                throw new RuntimeException('Migration runner exceeded 30 seconds.');
            }
            usleep(10_000);
        } while (true);
        rewind($log);
        $output = stream_get_contents($log, 262145);
        requireFixture(is_string($output) && strlen($output) <= 262144, 'Invalid runner output size.');
        requireFixture(preg_match_all('/^RX_INSTALL_RESULT:([A-Za-z0-9+\/=]+)$/m', $output, $matches) === 1,
            'Expected one structured migration result.');
        $payload = base64_decode($matches[1][0], true);
        $result = $payload === false ? null : json_decode($payload, true);
        requireFixture(is_array($result) && is_bool($result['ok'] ?? null) && is_string($result['message'] ?? null),
            'Invalid migration response payload.');
        return $result + ['exit' => $status['exitcode'], 'ms' => round((hrtime(true) - $started) / 1e6, 1)];
    } finally {
        if (is_resource($runner)) {
            proc_close($runner);
        }
        fclose($log);
    }
}

function fixtureController(string $root): PDO
{
    requireFixture(!is_link($root . '/config.php') && hash_file('sha256', $root . '/config.php') === REL040_CONFIG_SHA256,
        'Use the unconfigured tracked config.php reviewed for this rehearsal.');
    requireFixture(array_diff(glob($root . '/.env*') ?: [], [$root . '/.env.example']) === [],
        'Remove local .env configuration from the rehearsal checkout.');
    foreach (array_keys(getenv()) as $key) {
        requireFixture(!preg_match('/\A(?:DB_|DATABASE_URL\z|MYSQL_(?:HOST|TCP_PORT|DATABASE|USER|PASSWORD)\z|'
            . 'MARIADB_(?:HOST|DATABASE|USER|PASSWORD)\z|RX_INSTALL_|FAOXIMA_PDO_|TELEGRAM_BOT_TOKEN\z|BOT_TOKEN\z)/', $key),
            'Unset application database, token and installer overrides before running this rehearsal.');
    }
    $contract = 'mysql:host=127.0.0.1;dbname=' . REL040_ANCHOR . ';charset=utf8mb4';
    requireFixture(getenv('FAOXIMA_TEST_DSN') === $contract, 'Use the exact empty REL-040 fixture database on loopback port 3306.');
    $controller = getenv('FAOXIMA_TEST_DB_USER');
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    requireFixture(is_string($controller) && $controller !== '' && is_string($password) && $password !== '',
        'Supply credentials for a disposable database service controller.');
    $admin = connectFixture(['name' => REL040_ANCHOR, 'username' => $controller, 'password' => $password]);
    requireFixture(isEmpty($admin), 'The fixture anchor database must be empty.');
    return $admin;
}

function connectFixture(array $db, bool $import = false): PDO
{
    $pdo = new PDO('mysql:host=127.0.0.1;port=3306;dbname=' . $db['name'] . ';charset=utf8mb4', $db['username'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => $import,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => true,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => $import, PDO::MYSQL_ATTR_LOCAL_INFILE => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET SESSION time_zone = '+00:00', SESSION innodb_lock_wait_timeout = 5, SESSION lock_wait_timeout = 5",
    ]);
    requireFixture($pdo->query('SELECT DATABASE()')->fetchColumn() === $db['name'], 'Unexpected fixture connection.');
    return $pdo;
}

function isEmpty(PDO $pdo): bool
{
    // Reject stored schema objects as well as tables and views.
    return $pdo->query('SHOW FULL TABLES')->fetchColumn() === false
        && $pdo->query("SELECT 1 FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = DATABASE()
            UNION ALL SELECT 1 FROM information_schema.EVENTS WHERE EVENT_SCHEMA = DATABASE() LIMIT 1")->fetchColumn() === false;
}

function verifyReady(array $db, string $phase): void
{
    $diagnostics = [];
    $ready = rx_table_migrations_verify_ready($db, $diagnostics);
    $diagnostics['database_error'] = !empty($diagnostics['database_error']);
    requireFixture($ready, "$phase failed installer readiness: " . json_encode($diagnostics));
}

function seedInstalledSchema(PDO $pdo): void
{
    $pdo->exec("INSERT INTO `user` (id, username, Balance) VALUES ('40000001', 'rel040-کاربر', 170)");
    $pdo->exec("INSERT INTO invoice (id_invoice, id_user, name_product, price_product, notifctions)
        VALUES ('rel040-invoice', '40000001', 'نمونه 🧪', '000170', '{}')");
    $pdo->exec("INSERT INTO checkout_order (checkout_id, id_user, operation, op_key, final_price,
        wallet_choice, wallet_amount, external_amount, status, reservation_state, reservation_expires_at,
        payment_order_id, source, expires_at, created_at, updated_at) VALUES
        ('rel040-active', '40000001', 'purchase', 'rel040-active', 170, 'split', 70, 100,
            'awaiting_payment', 'reserved', 2100000000, 'rel040-payment', 'miniapp', 2100000000, 1700000000, 1700000001),
        ('rel040-expired', '40000001', 'renew', 'rel040-expired', 30, 'wallet', 30, 0,
            'awaiting_payment', 'reserved', 1700000002, NULL, 'bot', 1700000002, 1700000000, 1700000001)");
    $pdo->exec("INSERT INTO Payment_report (id_user, id_order, id_invoice, price, Payment_Method, payment_Status, source)
        VALUES ('40000001', 'rel040-payment', 'rel040-invoice', '000100', 'fixture', 'pending', 'miniapp')");
    $pdo->exec("INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, fulfillment_key, created_at)
        VALUES ('40000001', 'credit', 9007199254740993, NULL, 'fixture', 'rel040-exact', '2023-11-14 22:13:21')");
    $pdo->exec("INSERT INTO admin_manual_subscription
        (id, panel_code, panel_name, username, source_invoice, created_at) VALUES
        ('a000000000000001', 'fixture', 'نمونه', 'one', 'rel040-café', 1),
        ('A000000000000001', 'fixture', 'نمونه', 'two', 'rel040-CAFÉ', 2)");
    $pdo->exec("INSERT INTO admin_subscription_notes (invoice_id, owner_id, actor_id, request_id, body, created_at)
        VALUES (UNHEX('0001273B5C0A0D1A7F80FF'), UNHEX('414200FF'), 'fixture',
            'abcdef0123456789abcdef0123456789', 'یادداشت 🧾', 1700000000)");
    $pdo->exec("INSERT INTO card_number (id, cardnumber, namecard) VALUES (4000, 'rel040-fixture', 'نمونه')");
    $pdo->exec("INSERT INTO card_whitelist (card_id, user_id) VALUES (4000, '40000001')");
}

function selectedRows(PDO $pdo): array
{
    $rows = [];
    foreach ([
        'user' => "id = '40000001'",
        'invoice' => "id_invoice = 'rel040-invoice'",
        'checkout_order' => "checkout_id LIKE 'rel040-%' ORDER BY checkout_id",
        'Payment_report' => "id_order = 'rel040-payment'",
        'wallet_ledger' => "fulfillment_key = 'rel040-exact'",
        'admin_manual_subscription' => "source_invoice LIKE 'rel040-%' ORDER BY BINARY id",
        'admin_subscription_notes' => "request_id = 'abcdef0123456789abcdef0123456789'",
        'card_number' => 'id = 4000',
        'card_whitelist' => 'card_id = 4000',
        'fx_activity' => "user_id = '40000001' ORDER BY id",
    ] as $table => $predicate) {
        $rows[$table] = $pdo->query("SELECT * FROM `$table` WHERE $predicate")->fetchAll();
    }
    return $rows;
}

function inspectTables(PDO $pdo): array
{
    $ddl = $counts = [];
    $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_KEY_PAIR);
    ksort($tables, SORT_STRING);
    foreach ($tables as $table => $type) {
        requireFixture($type === 'BASE TABLE' && preg_match('/\A[A-Za-z0-9_]+\z/', $table) === 1,
            'Unexpected installed table inventory.');
        $ddl[$table] = $pdo->query("SHOW CREATE TABLE `$table`")->fetch()['Create Table'];
        $counts[$table] = (int) $pdo->query("SELECT COUNT(*) FROM `$table`")->fetchColumn();
    }
    $columns = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, COLUMN_TYPE, IS_NULLABLE,
            COLUMN_DEFAULT, CHARACTER_SET_NAME, COLLATION_NAME, EXTRA, GENERATION_EXPRESSION
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY BINARY TABLE_NAME, ORDINAL_POSITION')->fetchAll();
    return ['ddl' => $ddl, 'columns' => $columns, 'rows' => $counts];
}

function normalizedDdl(string $ddl): string
{
    // MySQL can print the redundant charset explicitly after replaying a column's utf8mb4 COLLATE.
    // Effective charset and collation are also compared separately for every column.
    $pattern = <<<'REGEX'
~^(\h+`[^`]+` (?:char\(\d+\)|varchar\(\d+\)|(?:tiny|medium|long)?text|enum\('[a-z_]+'(?:,'[a-z_]+')*\))) CHARACTER SET utf8mb4(?= COLLATE utf8mb4_(?:unicode_ci|bin)\b)~mi
REGEX;
    return preg_replace($pattern, '$1', $ddl);
}

function triggers(PDO $pdo): array
{
    return $pdo->query("SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORDER,
            DEFINER, SQL_MODE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION, ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE() ORDER BY BINARY TRIGGER_NAME")
        ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

function expectedInstalledTriggers(PDO $pdo): array
{
    $names = [ActivityContext::TRIGGER];
    foreach (ActivitySources::definitions($pdo) as $table => $phases) {
        foreach (array_keys($phases) as $phase) {
            $name = 'fx_activity_' . strtolower($table) . '_' . $phase;
            $names[] = $name === 'fx_activity_wallet_ledger_i' ? $name . '_v2' : $name;
        }
    }
    sort($names, SORT_STRING);
    return $names;
}

function verifiedSql(string $archive, string $json, string $signature, string $public): string
{
    $manifest = BackupArtifactManifest::fromJson($json);
    $manifest->verifyDetachedSignature($signature, $public);
    BackupRuntime::verifyArtifact($archive, $manifest);

    $entry = $manifest->entries['backup.sql'];
    requireFixture(array_keys($manifest->entries) === ['backup.sql'] && $entry['size'] <= REL040_SQL_LIMIT,
        'Unexpected fixture archive inventory or SQL size.');
    $zip = new ZipArchive();
    requireFixture($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Cannot reopen verified archive.');
    try {
        $sql = $zip->getFromName('backup.sql', $entry['size'] + 1);
    } finally {
        $zip->close();
    }
    requireFixture(is_string($sql) && strlen($sql) === $entry['size']
        && hash_equals($entry['sha256'], hash('sha256', $sql)), 'SQL bytes differ after reopening the verified archive.');
    return $sql;
}

function restoreFixture(PDO $pdo, string $archive, string $json, string $signature, string $public): int
{
    requireFixture(isEmpty($pdo), 'Restore target must start empty.');
    $sql = verifiedSql($archive, $json, $signature, $public);
    $sessionQuery = 'SELECT @@session.sql_mode, @@session.character_set_client, @@session.collation_connection';
    $initial = $pdo->query($sessionQuery)->fetch();
    $started = hrtime(true);
    $import = $pdo->query($sql);
    try {
        while ($import->nextRowset()) {
            // nextRowset also surfaces errors in later statements in the SQL dump.
        }
    } finally {
        $import->closeCursor();
    }
    requireFixture($pdo->query('SELECT @@session.foreign_key_checks')->fetchColumn() === '1', 'Import left foreign-key checks disabled.');
    requireFixture($pdo->query($sessionQuery)->fetch() === $initial, 'Import left a changed session SQL mode or character context.');
    return hrtime(true) - $started;
}

function expectRejection(PDO $target, string $message, callable $attempt): void
{
    try {
        $attempt();
    } catch (RuntimeException $error) {
        requireFixture($error->getMessage() === $message && isEmpty($target),
            'Damaged artifact did not fail at the expected gate with an empty target.');
        return;
    }
    throw new RuntimeException('Damaged artifact was accepted.');
}

function verifyCardBehavior(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        try {
            $pdo->exec("INSERT INTO card_whitelist (card_id, user_id) VALUES (4001, '40000001')");
            throw new RuntimeException('Restored foreign key accepted an orphan.');
        } catch (PDOException $error) {
            $code = (int) ($error->errorInfo[1] ?? 0);
            // MySQL can return the older, less detailed 1216 with schema-scoped privileges.
            requireFixture(($error->errorInfo[0] ?? null) === '23000' && in_array($code, [1216, 1452], true),
                "Unexpected orphan card insert error ($code).");
        }
        $pdo->exec('DELETE FROM card_number WHERE id = 4000');
        requireFixture($pdo->query('SELECT COUNT(*) FROM card_whitelist WHERE card_id = 4000')->fetchColumn() === '0',
            'Restored card foreign key did not cascade the delete.');
    } finally {
        $pdo->rollBack();
    }
}

function walletAuditEventsAfterInsert(PDO $pdo): int
{
    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, fulfillment_key)
            VALUES ('40000001', 'credit', 1, NULL, 'fixture', 'rel040-trigger-probe')");
        $id = $pdo->lastInsertId();
        $query = $pdo->prepare("SELECT COUNT(*) FROM fx_activity WHERE source_table = 'wallet_ledger' AND source_id = ? AND phase = 'i'");
        $query->execute([$id]);
        return (int) $query->fetchColumn();
    } finally {
        $pdo->rollBack();
    }
}

function elapsedMs(int $nanos): float
{
    return round($nanos / 1e6, 1);
}

function addOrderProbes(PDO $pdo): void
{
    [$mode, $collation] = $pdo->query('SELECT @@SESSION.sql_mode, @@SESSION.collation_connection')->fetch(PDO::FETCH_NUM);
    $pdo->exec("SET SESSION sql_mode = 'NO_BACKSLASH_ESCAPES', SESSION collation_connection = 'utf8mb4_bin'");
    try {
        $pdo->exec("CREATE TRIGGER a_rel041_second BEFORE INSERT ON card_number
            FOR EACH ROW BEGIN SET NEW.namecard = CONCAT(NEW.namecard, '|دوم'); END");
        // Make action order differ from alphabetical order and creation order.
        $pdo->exec("CREATE TRIGGER z_rel041_first BEFORE INSERT ON card_number
            FOR EACH ROW PRECEDES a_rel041_second BEGIN SET NEW.namecard = CONCAT(NEW.namecard, '|é'); END");
    } finally {
        $pdo->exec('SET SESSION sql_mode = ' . $pdo->quote($mode) . ', SESSION collation_connection = ' . $pdo->quote($collation));
    }
}

function verifyPostRestoreOrder(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO card_number (id, cardnumber, namecard) VALUES (5000, 'rel041-probe', 'fixture')");
        requireFixture($pdo->query('SELECT namecard FROM card_number WHERE id = 5000')->fetchColumn() === 'fixture|é|دوم',
            'Restored trigger order or non-ASCII SQL changed the action.');
    } finally {
        $pdo->rollBack();
    }
}

function expectDumpFailure(PDO $pdo, string $schema, string $file, string $reason, string $logFile): void
{
    $before = is_file($logFile) ? filesize($logFile) : 0;
    requireFixture(!BackupRuntime::createSqlDump($pdo, $schema, $file, microtime(true) + 15)
        && !file_exists($file) && !$pdo->inTransaction(), 'Unsafe trigger capture left a dump or transaction.');
    $log = file_get_contents($logFile, false, null, $before, 8192);
    requireFixture(is_string($log) && str_contains($log, $reason), 'Unsafe trigger capture did not report the expected reason.');
}

function expectImportGuard(PDO $pdo, string $archive, string $json, string $signature, string $public): void
{
    try {
        restoreFixture($pdo, $archive, $json, $signature, $public);
    } catch (PDOException $error) {
        $code = (int) ($error->errorInfo[1] ?? 0);
        $empty = isEmpty($pdo);
        $foreignKeys = $pdo->query('SELECT @@session.foreign_key_checks')->fetchColumn();
        requireFixture($code === 1242 && $empty && $foreignKeys === '1',
            "Wrong trigger context was not rejected before any import changes ($code).");
        return;
    }
    throw new RuntimeException('Import accepted an incompatible trigger context.');
}

function installedRestore(string $root, string $work, array $source, array $target, array $observer, PDO $admin): array
{
    global $logFilePath;
    $started = hrtime(true);
    $logFilePath = "$work/backup.log";
    $stage = "$work/installer";
    requireFixture(mkdir($stage, 0700), 'Could not create installer staging root.');
    stageInstaller($root, $stage);
    $result = migrate($stage, $source);
    requireFixture($result['exit'] === 0 && $result['ok'] && $result['message'] === '', 'Current installer runner did not report success.');
    verifyReady($source, 'Installed source');

    $pdo = connectFixture($source);
    $restore = connectFixture($target, true);
    $installed = triggers($pdo);
    $expectedTriggers = expectedInstalledTriggers($pdo);
    if ($installed === []) {
        // With binary logging and an untrusted trigger creator, even a schema-local TRIGGER grant is insufficient.
        $settings = $pdo->query('SELECT @@global.log_bin AS binary_log, @@global.log_bin_trust_function_creators AS trusted')->fetch();
        $installerLog = @file_get_contents($stage . '/error_log', false, null, 0, 262144);
        requireFixture($settings === ['binary_log' => '1', 'trusted' => '0'] && is_string($installerLog)
            && preg_match('/\[table\.php activity setup\].*\b1419\b/', $installerLog) === 1,
            'Installer did not create its expected activity triggers and the fixture did not establish the binary-log restriction.');
        requireFixture(isEmpty($restore), 'Binary-log restriction was reported after modifying the target.');
        return [
            'php' => PHP_VERSION, 'database' => $pdo->query('SELECT VERSION()')->fetchColumn(),
            'status' => 'blocked', 'gaps' => ['activity_triggers_not_installed_due_to_binary_log_privileges'],
            'expected_installed_triggers' => count($expectedTriggers), 'backup_attempted' => false, 'restore_attempted' => false,
        ];
    }
    requireFixture(array_keys($installed) === $expectedTriggers, 'Installed activity trigger set is incomplete.');
    addOrderProbes($pdo);
    seedInstalledSchema($pdo);
    $rows = selectedRows($pdo);
    $expectedCounts = ['user' => 1, 'invoice' => 1, 'checkout_order' => 2, 'Payment_report' => 1, 'wallet_ledger' => 1,
        'admin_manual_subscription' => 2, 'admin_subscription_notes' => 1, 'card_number' => 1, 'card_whitelist' => 1];
    requireFixture(array_intersect_key(array_map('count', $rows), $expectedCounts) === $expectedCounts
        && $rows['invoice'][0]['name_product'] === 'نمونه 🧪' && $rows['invoice'][0]['pricing_snapshot'] === null
        && $rows['Payment_report'][0]['price'] === '000100'
        && $rows['wallet_ledger'][0]['amount'] === '9007199254740993' && $rows['wallet_ledger'][0]['balance_after'] === null
        && bin2hex($rows['admin_subscription_notes'][0]['invoice_id']) === '0001273b5c0a0d1a7f80ff'
        && bin2hex($rows['admin_subscription_notes'][0]['owner_id']) === '414200ff',
        'Installed source disagrees with the literal synthetic values.');

    requireFixture(count($rows['fx_activity']) > 0 && $rows['card_number'][0]['namecard'] === 'نمونه|é|دوم',
        'Original fixture trigger actions did not update the source as expected.');
    $sourceTables = inspectTables($pdo);
    $sourceTriggers = triggers($pdo);
    $hidden = connectFixture($observer + ['name' => $source['name']]);
    requireFixture(triggers($hidden) === [], 'Visibility control unexpectedly has trigger access.');
    expectDumpFailure($hidden, $source['name'], "$work/hidden.sql", 'backup_trigger_visibility_unverified', $logFilePath);

    $backupStarted = hrtime(true);
    $sqlPath = "$work/backup.sql";
    $packing = "$work/staging.zip";
    $archive = "$work/backup.zip";
    requireFixture(BackupRuntime::createSqlDump($pdo, $source['name'], $sqlPath, microtime(true) + 15), 'PDO backup dump failed.');
    $zip = new ZipArchive();
    requireFixture($zip->open($packing, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Cannot open staging ZIP.');
    $entries = ['backup.sql' => BackupRuntime::addFileToZip($zip, $sqlPath, 'backup.sql')];
    requireFixture($zip->close(), 'Cannot close staging ZIP.');
    $manifest = BackupRuntime::persistArtifact($packing, $archive, $entries);
    $json = $manifest->toJson();
    requireFixture(file_put_contents("$work/backup.json", $json, LOCK_EX) === strlen($json), 'Cannot write detached manifest.');
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    try {
        $public = sodium_crypto_sign_publickey($pair);
        $signature = sodium_crypto_sign_detached($json, $secret);
    } finally {
        sodium_memzero($secret);
        sodium_memzero($pair);
    }
    $json = file_get_contents("$work/backup.json");
    requireFixture(is_string($json), 'Cannot re-read detached manifest.');
    $backupNs = hrtime(true) - $backupStarted;

    $damaged = "$work/damaged.zip";
    requireFixture($manifest->archive['size'] <= REL040_SQL_LIMIT, 'Unexpected fixture ZIP size.');
    $contents = file_get_contents($archive);
    requireFixture(is_string($contents) && strlen($contents) === $manifest->archive['size'], 'Cannot read fixture ZIP.');
    $middle = intdiv(strlen($contents), 2);
    $contents[$middle] = $contents[$middle] ^ "\x01";
    requireFixture(file_put_contents($damaged, $contents, LOCK_EX) === strlen($contents), 'Cannot write damaged fixture ZIP.');
    expectRejection($restore, 'Backup artifact does not match the manifest archive digest',
        static fn () => restoreFixture($restore, $damaged, $json, $signature, $public));
    $badSignature = $signature;
    $badSignature[0] = $badSignature[0] ^ "\x01";
    expectRejection($restore, 'Backup artifact signature is invalid',
        static fn () => restoreFixture($restore, $archive, $json, $badSignature, $public));

    $wrongDefiner = connectFixture($observer + ['name' => $target['name']], true);
    expectImportGuard($wrongDefiner, $archive, $json, $signature, $public);
    $targetName = $target['name'];
    $admin->exec("ALTER DATABASE `$targetName` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    try {
        expectImportGuard(connectFixture($target, true), $archive, $json, $signature, $public);
    } finally {
        $admin->exec("ALTER DATABASE `$targetName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    $restore = connectFixture($target, true);

    $restoreStarted = hrtime(true);
    $importNs = restoreFixture($restore, $archive, $json, $signature, $public);
    verifyReady($target, 'Restored target');
    $restoredTables = inspectTables($restore);
    requireFixture($restoredTables['columns'] === $sourceTables['columns'], 'Restored effective column definitions differ.');
    $sourceDdl = array_map('normalizedDdl', $sourceTables['ddl']);
    $restoredDdl = array_map('normalizedDdl', $restoredTables['ddl']);
    $differentTables = array_keys(array_diff_assoc($sourceDdl, $restoredDdl) + array_diff_assoc($restoredDdl, $sourceDdl));
    requireFixture($differentTables === [], 'Restored table definitions, indexes or key relationships differ: ' . implode(', ', $differentTables));
    requireFixture($restoredTables['rows'] === $sourceTables['rows'], 'Restored table row counts differ.');
    $restoredTriggers = triggers($restore);
    $targetRows = selectedRows($restore);
    foreach ($rows as $name => $selected) {
        requireFixture($selected === $targetRows[$name], "Restore changed selected rows in $name.");
    }
    requireFixture($restore->query("SELECT username FROM admin_manual_subscription WHERE id = 'a000000000000001'")->fetchAll(PDO::FETCH_COLUMN) === ['one']
        && $restore->query("SELECT username FROM admin_manual_subscription WHERE source_invoice = 'rel040-CAFÉ'")->fetchAll(PDO::FETCH_COLUMN) === ['two'],
        'Restore changed exact administrative identity comparisons.');
    verifyCardBehavior($restore);

    requireFixture($sourceTriggers === $restoredTriggers && count($sourceTriggers) === count($installed) + 2,
        'Restored trigger definitions, execution order or creation context differ.');
    $sourceWalletEvents = walletAuditEventsAfterInsert($pdo);
    $targetWalletEvents = walletAuditEventsAfterInsert($restore);
    requireFixture($sourceWalletEvents === 1 && $targetWalletEvents === 1, 'Expected one new wallet audit event on each schema.');
    verifyPostRestoreOrder($restore);

    $pdo->exec('SET SESSION character_set_client = latin1');
    try {
        $pdo->exec("CREATE TRIGGER rel041_unsupported BEFORE DELETE ON card_number FOR EACH ROW SET @rel041_probe = 1");
    } finally {
        $pdo->exec('SET SESSION character_set_client = utf8mb4');
    }
    expectDumpFailure($pdo, $source['name'], "$work/unsupported.sql", 'backup_trigger_metadata_unsupported', $logFilePath);

    return [
        'php' => PHP_VERSION, 'database' => $pdo->query('SELECT VERSION()')->fetchColumn(),
        'status' => 'complete', 'gaps' => [], 'installed_activity_triggers' => count($installed),
        'tables' => count($sourceTables['ddl']), 'total_rows_matched' => array_sum($sourceTables['rows']),
        'column_definitions' => count($sourceTables['columns']),
        'ddl_rendering_differences' => count(array_diff_assoc($sourceTables['ddl'], $restoredTables['ddl'])),
        'selected_rows' => array_map('count', $rows), 'installer_readiness_after_import' => true,
        'source_triggers' => array_keys($sourceTriggers), 'restored_triggers' => array_keys($restoredTriggers),
        'wallet_audit_events_after_probe' => ['source' => $sourceWalletEvents, 'target' => $targetWalletEvents],
        'damaged_archive_rejected_before_import' => true, 'bad_signature_rejected_before_import' => true,
        'hidden_catalog_and_unsupported_charset_rejected' => true, 'wrong_definer_and_collation_rejected_before_import' => true,
        'sql_bytes' => $manifest->entries['backup.sql']['size'], 'zip_bytes' => $manifest->archive['size'],
        'install_ms' => $result['ms'], 'backup_ms' => elapsedMs($backupNs), 'import_ms' => elapsedMs($importNs),
        'restore_and_checks_ms' => elapsedMs(hrtime(true) - $restoreStarted), 'total_ms' => elapsedMs(hrtime(true) - $started),
    ];
}

function runRehearsal(string $root): array
{
    $admin = fixtureController($root);
    $peer = $admin->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    requireFixture(is_string($peer) && ($peer === 'localhost' || filter_var($peer, FILTER_VALIDATE_IP) !== false),
        'Expected a literal fixture database peer address.');
    $temp = realpath(sys_get_temp_dir());
    requireFixture($temp !== false, 'Cannot resolve the private fixture parent directory.');
    $suffix = bin2hex(random_bytes(6));
    $work = "$temp/rel040-$suffix";
    $created = ['schemas' => [], 'accounts' => []];
    requireFixture(mkdir($work, 0700), 'Cannot create private fixture directory.');
    try {
        // Restoring as the exact original definer needs only grants on the two owned schemas.
        $identity = ['host' => '127.0.0.1', 'username' => 'rel041_' . $suffix, 'password' => bin2hex(random_bytes(24))];
        $observer = ['host' => '127.0.0.1', 'username' => 'rel041_view_' . $suffix, 'password' => bin2hex(random_bytes(24))];
        foreach ([$identity, $observer] as $user) {
            $principal = $admin->quote($user['username']) . '@' . $admin->quote($peer);
            $admin->exec("CREATE USER $principal IDENTIFIED BY " . $admin->quote($user['password']));
            $created['accounts'][] = $principal;
        }
        [$definer, $viewer] = $created['accounts'];
        $connections = [];
        foreach ([
            'src' => 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES, TRIGGER',
            'dst' => 'SELECT, INSERT, UPDATE, DELETE, CREATE, DROP, REFERENCES, TRIGGER',
        ] as $side => $privileges) {
            $name = REL040_ANCHOR . '_' . $suffix . '_' . $side;
            $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            $created['schemas'][] = $name;
            $grantName = str_replace('_', '\\_', $name);
            $admin->exec("GRANT $privileges ON `$grantName`.* TO $definer");
            $admin->exec("GRANT SELECT ON `$grantName`.* TO $viewer");
            $connections[$side] = $identity + ['name' => $name];
        }
        $report = installedRestore($root, $work, $connections['src'], $connections['dst'], $observer, $admin);
    } finally {
        $cleanupFailed = false;
        // Drop schema objects before their trigger definers. MySQL can reject orphaning a definer.
        foreach (['schemas' => 'DROP DATABASE `%s`', 'accounts' => 'DROP USER %s'] as $group => $query) {
            foreach (array_reverse($created[$group]) as $owned) {
                try {
                    $admin->exec(sprintf($query, $owned));
                } catch (Throwable) {
                    $cleanupFailed = true;
                }
            }
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
            $path = $entry->getPathname();
            $removed = $entry->isDir() && !$entry->isLink() ? @rmdir($path) : @unlink($path);
            $cleanupFailed = $cleanupFailed || !$removed;
        }
        $removed = @rmdir($work);
        requireFixture($removed && !$cleanupFailed && isEmpty($admin), 'Could not clean up owned fixture files, accounts or databases.');
    }
    return $report + ['cleanup' => 'complete'];
}

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$requireComplete = ($argv[1] ?? null) === '--require-complete';
if ($argc > 2 || ($argc === 2 && !$requireComplete)) {
    fwrite(STDERR, "Usage: php scripts/tests/rel-040-installed-schema-restore.php [--require-complete]\n");
    exit(2);
}
try {
    requireFixture(extension_loaded('sodium') && extension_loaded('zip'), 'Sodium and ZIP are required.');
    umask(0077);
    $root = dirname(__DIR__, 2);
    require_once $root . '/src/bootstrap.php';
    require_once $root . '/installer/includes/helpers.php';
    $report = runRehearsal($root);
    echo 'REL-041 ', json_encode($report, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), PHP_EOL;
    exit($report['status'] !== 'complete' ? 1 : 0);
} catch (PDOException $error) {
    // SQL errors may contain account or credential details.
    fwrite(STDERR, sprintf("REL-041 database error (SQLSTATE %s, driver %s).\n",
        $error->errorInfo[0] ?? $error->getCode(), $error->errorInfo[1] ?? 'unknown'));
    exit(1);
} catch (RuntimeException $error) {
    fwrite(STDERR, 'REL-041 ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
