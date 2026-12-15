<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Admin\Reporting\ManualSalesPeopleMigration as Migration;
use Faoxima\Cron\Backup\BackupArtifactManifest;
use Faoxima\Cron\Backup\BackupRuntime;

require_once __DIR__ . '/rel-038-install-upgrade-rehearsal.php';

const REL042_ANCHOR = 'faoxima_rel_042_person_ledger_migration';
const REL042_DSN = 'mysql:host=127.0.0.1;dbname=' . REL042_ANCHOR . ';charset=utf8mb4';
const REL042_SQL_LIMIT = 4 * 1024 * 1024;
const REL042_ACTIVE = [
    'orders' => 5, 'booked' => '18446744073709551770', 'paid' => '51', 'outstanding' => '18446744073709551719',
];
const REL042_PERSON = [
    'orders' => 2, 'booked' => '18446744073709551666', 'paid' => '51', 'outstanding' => '18446744073709551615',
];
const REL042_UNASSIGNED = ['orders' => 3, 'booked' => '104', 'paid' => '0', 'outstanding' => '104'];

function rel042Connection(array $db, bool $import = false): PDO
{
    $pdo = new PDO(str_replace(REL042_ANCHOR, $db['name'], REL042_DSN), $db['username'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 5,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_STRINGIFY_FETCHES => true,
        PDO::ATTR_EMULATE_PREPARES => $import,
        PDO::MYSQL_ATTR_LOCAL_INFILE => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => $import,
    ]);
    $pdo->exec("SET SESSION lock_wait_timeout = 5, innodb_lock_wait_timeout = 5, time_zone = '+00:00'");
    requireFixture($pdo->query('SELECT DATABASE()')->fetchColumn() === $db['name'], 'Connected outside the expected fixture schema.');
    return $pdo;
}

function rel042Config(string $stage, array $db): void
{
    $config = "<?php\n";
    foreach (['dbname' => 'name', 'usernamedb' => 'username', 'passworddb' => 'password', 'dbhost' => 'host'] as $name => $key) {
        $quote = $name === 'passworddb' ? '"' : "'";
        $config .= '$' . $name . ' = ' . rx_format_config_value($db[$key], $quote) . ";\n";
    }
    $config .= "throw new RuntimeException('the maintenance command must never execute installation config');\n";
    requireFixture(file_put_contents($stage . '/config.php', $config) === strlen($config), 'Could not stage synthetic configuration.');
}

function rel042Command(string $stage, int $exit, string $expected, string ...$arguments): array
{
    $env = [];
    foreach (['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $setting) {
        $value = getenv($setting);
        if ($value !== false) {
            $env[$setting] = $value;
        }
    }
    $command = [PHP_BINARY, '-d', 'open_basedir=' . $stage, '-d', 'allow_url_fopen=0', '-d', 'pdo_mysql.default_socket=',
        $stage . '/scripts/manual-sales-people-migrate.php', ...$arguments];
    $log = tmpfile();
    requireFixture(is_resource($log), 'Cannot allocate fixture CLI output.');
    $process = null;
    $started = hrtime(true);
    try {
        $process = proc_open($command, [0 => ['file', '/dev/null', 'r'], 1 => $log, 2 => $log], $pipes, $stage, $env);
        requireFixture(is_resource($process), 'Cannot run the maintenance command.');
        while (($state = proc_get_status($process))['running']) {
            if (hrtime(true) - $started > 20_000_000_000) {
                proc_terminate($process, 9);
                throw new RuntimeException('Maintenance command exceeded 20 seconds.');
            }
            usleep(10000);
        }
        rewind($log);
        $raw = stream_get_contents($log, 16385);
        $result = is_string($raw) ? json_decode($raw, true) : null;
        requireFixture($state['exitcode'] === $exit && is_array($result) && ($result['status'] ?? '') === $expected,
            "Expected CLI status $expected with exit $exit, received exit " . $state['exitcode'] . ' and '
                . (is_array($result) ? ($result['status'] ?? 'missing status') : 'invalid structured output') . '.');
        return $result;
    } finally {
        if (is_resource($process)) {
            proc_close($process);
        }
        fclose($log);
    }
}

function rel042SeedLegacy(PDO $pdo): void
{
    $sub = $pdo->prepare("INSERT INTO admin_manual_subscription
        (id, panel_code, panel_name, username, source_invoice, snapshot, created_at)
        VALUES (?, 'fixture','نمونه | café 🧪','legacy-name',?, ?,100)");
    $sub->execute(['ab00000000000001', 'rel042-one', '{"price":"000051"}']);
    $sub->execute(['ab00000000000002', 'rel042-two', null]);
    $order = $pdo->prepare("INSERT INTO admin_manual_sale
        (id, admin_id, panel_code, panel_name, username, gigabytes, days, amount, ip_limit, state, created_at, delivery_at,
            paid_at, subscription_id, evidence)
        VALUES (?, 'fixture','fixture','نمونه','legacy-name',1,30,?,1,?,100,100,?,?,?)");
    foreach ([
        ['01', '18446744073709551615', 'delivered', null, '01'],
        ['02', '51', 'delivered', 120, '01'],
        ['03', '17', 'delivered', null, '02'],
        ['04', '33', 'delivered', null, '09'],
        ['05', '54', 'delivered', null, '02'],
        ['06', '72', 'deleted', 160, '02'],
        ['07', '9', 'review', null, '02'],
        ['08', '4', 'failed', null, '01'],
    ] as [$id, $amount, $state, $paid, $subscription]) {
        $order->execute(['cd000000000000' . $id, $amount, $state, $paid, 'ab000000000000' . $subscription, '{"legacy":"گردش"}']);
    }
    $pdo->exec("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
        VALUES ('cd00000000000002',1,'fixture:receipt',120,'received',51,'پرداخت | café 🧪')");
    $pdo->exec("INSERT INTO admin_manual_sale_price VALUES
        ('cd00000000000002',2,'fixture:price',110,50,51,'قیمت | café'),
        ('cd00000000000001',1,'fixture:price',100,18446744073709551614,18446744073709551615,'exact maximum')");
}

function rel042Rows(PDO $pdo, bool $bindings = false): array
{
    $keys = $bindings ? [
        'admin_manual_person' => 'id',
        'admin_manual_subscription_person' => 'subscription_id',
        'admin_manual_order_debtor' => 'order_id',
    ] : [
        'admin_manual_sale' => 'id',
        'admin_manual_sale_payment' => 'id',
        'admin_manual_sale_price' => 'sale_id,revision',
        'admin_manual_subscription' => 'id',
    ];
    $result = [];
    foreach ($keys as $table => $order) {
        $result[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY $order")->fetchAll();
    }
    return $result;
}

function rel042InstallFailure(PDO $pdo, string $stage, array $db): void
{
    $before = schemaSnapshot($pdo);
    $failure = migrate($stage, $db);
    $diagnostics = [];
    requireFixture($failure['exit'] === 1 && !$failure['ok']
        && str_contains($failure['message'], 'Optional person ledger schema requires explicit remediation')
        && !rx_table_migrations_verify_ready($db, $diagnostics) && !empty($diagnostics['person_ledger_schema'])
        && empty($diagnostics['database_error']) && schemaSnapshot($pdo) === $before,
        'Installer must reject optional drift with diagnostics before modifying the schema.');
}

function rel042ForeignKey(PDO $pdo, string $person): void
{
    $pdo->beginTransaction();
    try {
        $delete = $pdo->prepare('DELETE FROM admin_manual_person WHERE id=?');
        $delete->execute([$person]);
        throw new RuntimeException('Deleting a linked person should fail.');
    } catch (PDOException $error) {
        requireFixture($error->getCode() === '23000' && in_array((int) $error->errorInfo[1], [1217, 1451], true),
            'Expected the native delete RESTRICT constraint, received ' . $error->getCode() . '/' . (int) $error->errorInfo[1] . '.');
    } finally {
        $pdo->rollBack();
    }
}

function rel042Restore(PDO $source, PDO $target, string $sourceName, string $path): array
{
    requireFixture($source->query("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE()")->fetchColumn() === '0',
        'The optional ledger restore requires the triggerless fixture profile.');
    requireFixture($target->query('SHOW FULL TABLES')->fetchColumn() === false
        && $target->query('SELECT @@collation_database')->fetchColumn() === $source->query('SELECT @@collation_database')->fetchColumn(),
        'Restore requires a separate empty target with the source database collation.');
    $start = hrtime(true);
    $sqlPath = "$path/backup.sql";
    $packing = "$path/packing.zip";
    $archive = "$path/backup.zip";
    requireFixture(BackupRuntime::createSqlDump($source, $sourceName, $sqlPath, microtime(true) + 15), 'Installed schema PDO backup failed.');
    $zip = new ZipArchive();
    requireFixture($zip->open($packing, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Could not stage ZIP.');
    $entries = ['backup.sql' => BackupRuntime::addFileToZip($zip, $sqlPath, 'backup.sql')];
    requireFixture($zip->close(), 'Could not close staged ZIP.');
    $manifest = BackupRuntime::persistArtifact($packing, $archive, $entries);
    $json = $manifest->toJson();
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    try {
        $public = sodium_crypto_sign_publickey($pair);
        $signature = sodium_crypto_sign_detached($json, $secret);
    } finally {
        sodium_memzero($secret);
        sodium_memzero($pair);
    }
    $backupMs = round((hrtime(true) - $start) / 1e6, 1);

    $manifest = BackupArtifactManifest::fromJson($json);
    $manifest->verifyDetachedSignature($signature, $public);
    requireFixture(array_keys($manifest->entries) === ['backup.sql'] && $manifest->entries['backup.sql']['size'] <= REL042_SQL_LIMIT,
        'Unexpected signed SQL inventory.');
    requireFixture($manifest->archive['size'] <= REL042_SQL_LIMIT, 'Unexpected closed archive size.');
    $data = file_get_contents($archive);
    requireFixture(is_string($data) && strlen($data) === $manifest->archive['size'], 'Could not read the closed archive.');
    $offset = intdiv(strlen($data), 2);
    $data[$offset] = $data[$offset] ^ "\x01";
    $damaged = "$path/damaged.zip";
    requireFixture(file_put_contents($damaged, $data) === strlen($data), 'Could not stage damaged archive.');
    try {
        BackupRuntime::verifyArtifact($damaged, $manifest);
        throw new RuntimeException('Damaged archive was accepted.');
    } catch (RuntimeException $error) {
        requireFixture($error->getMessage() === 'Backup artifact does not match the manifest archive digest'
            && $target->query('SHOW FULL TABLES')->fetchColumn() === false, 'Damaged bytes must be rejected before import.');
    }

    $start = hrtime(true);
    BackupRuntime::verifyArtifact($archive, $manifest);
    requireFixture($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Could not reopen verified ZIP.');
    try {
        $sql = $zip->getFromName('backup.sql', $manifest->entries['backup.sql']['size'] + 1);
    } finally {
        $zip->close();
    }
    requireFixture(is_string($sql) && strlen($sql) === $manifest->entries['backup.sql']['size']
        && hash_equals($manifest->entries['backup.sql']['sha256'], hash('sha256', $sql)), 'Reopened SQL bytes do not match the signature.');
    $sessionQuery = 'SELECT @@session.sql_mode, @@session.character_set_client, @@session.collation_connection, @@session.foreign_key_checks';
    $session = $target->query($sessionQuery)->fetch();
    $import = $target->query($sql);
    try {
        while ($import->nextRowset()) {
            // Propagate SQL errors in subsequent statements.
        }
    } finally {
        $import->closeCursor();
    }
    requireFixture($target->query($sessionQuery)->fetch() === $session, 'Restore changed session SQL mode, charset or FK policy.');
    return ['backup_ms' => $backupMs, 'verified_restore_ms' => round((hrtime(true) - $start) / 1e6, 1),
        'sql_bytes' => strlen($sql), 'zip_bytes' => $manifest->archive['size']];
}

function rel042Rehearse(PDO $admin, PDO $pdo, array $source, array $limited, array $targetDb, string $stage, string $grant): array
{
    $first = migrate($stage, $source);
    requireFixture($first['exit'] === 0 && $first['ok'], 'Could not stage the real legacy installation.');
    $legacy = verifySchema($pdo, $source, 'REL-042 legacy');
    requireFixture(count($legacy['tables']) === 89, 'Legacy staging must create exactly 89 tables.');
    $config = file_get_contents($stage . '/config.php');
    requireFixture(is_string($config) && hash('sha256', $config) === REL038_CONFIG_SHA256, 'Installer changed the staging config.');
    $schemaArg = '--expected-schema=' . $source['name'];
    mkdir($stage . '/scripts', 0700);
    copyFixture(dirname(__DIR__) . '/manual-sales-people-migrate.php', $stage . '/scripts/manual-sales-people-migrate.php');
    rel042Command($stage, 2, 'expected_schema_required', '--apply');
    rel042Command($stage, 2, 'installation_config_incomplete', $schemaArg, '--apply');

    rel042Config($stage, $targetDb);
    rel042Command($stage, 3, 'legacy_schema_invalid', '--expected-schema=' . $targetDb['name'], '--apply');
    $target = rel042Connection($targetDb, true);
    requireFixture($target->query('SHOW FULL TABLES')->fetchColumn() === false, 'Unrelated target was changed.');
    rel042Config($stage, $source);
    rel042Command($stage, 2, 'installation_schema_mismatch', '--expected-schema=' . $targetDb['name'], '--apply');
    file_put_contents($stage . '/config.php', "\n\$dbhost .= '.invalid';\n", FILE_APPEND);
    rel042Command($stage, 2, 'installation_config_requires_literal_assignments', $schemaArg, '--apply');
    rel042Config($stage, $source);
    rel042SeedLegacy($pdo);
    $sourceRows = rel042Rows($pdo);
    $plan = rel042Command($stage, 0, 'plan', $schemaArg);
    requireFixture($plan['schema']['state'] === 'absent' && $plan['missing'] === Migration::TABLES
        && $plan['before']['active'] === REL042_ACTIVE && schemaSnapshot($pdo) === $legacy
        && rel042Rows($pdo) === $sourceRows, 'Default read-only plan changed data or misread the ledger.');
    requireFixture(array_column($plan['before']['tables'], 'rows') === [8, 1, 2, 2]
        && preg_match('/\A[0-9a-f]{64}\z/', $plan['plan_sha256']) === 1,
        'The plan must fingerprint every installed legacy row.');
    rel042Command($stage, 2, 'invalid_plan_sha256', $schemaArg, '--expect-plan-sha256=' . $plan['plan_sha256']);
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE admin_manual_sale SET amount = 100 WHERE id = 'cd00000000000003'");
        try {
            Migration::run($pdo, true);
            throw new RuntimeException('Migration accepted a caller-owned transaction.');
        } catch (LogicException $error) {
            requireFixture($error->getMessage() === 'maintenance_requires_autocommit' && $pdo->inTransaction(),
                'Migration discarded a caller transaction.');
        }
    } finally {
        $pdo->rollBack();
    }
    requireFixture(rel042Rows($pdo) === $sourceRows && schemaSnapshot($pdo) === $legacy, 'Rollback did not restore caller rows.');

    $pdo->exec("CREATE TABLE admin_manual_person (id CHAR(15) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin PRIMARY KEY,
        display_name VARCHAR(120) NOT NULL, created_at BIGINT UNSIGNED NOT NULL)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $invalid = schemaSnapshot($pdo);
    $rejected = rel042Command($stage, 3, 'incompatible', $schemaArg, '--apply');
    requireFixture($rejected['schema']['problems'] === ['admin_manual_person.id: missing or incompatible column']
        && schemaSnapshot($pdo) === $invalid, 'Incompatible table triggered a write or unclear diagnostics.');
    file_put_contents($stage . '/config.php', $config);
    rel042InstallFailure($pdo, $stage, $source);
    $pdo->exec('DROP TABLE admin_manual_person');

    rel042Config($stage, $limited);
    $partial = rel042Command($stage, 4, 'ddl_incomplete', $schemaArg, '--apply');
    requireFixture($partial['schema_after']['state'] === 'partial' && $partial['schema_after']['present'] === [Migration::TABLES[0]]
        && $partial['ddl_may_have_committed'] && $partial['retry_after_fix'] && rel042Rows($pdo) === $sourceRows,
        'Expected committed first CREATE and a safe retry after permissions are corrected.');
    $person = People::createPerson($pdo, 'نمونه | café 🧪');
    $created = $pdo->query('SELECT * FROM admin_manual_person')->fetch();
    file_put_contents($stage . '/config.php', $config);
    rel042InstallFailure($pdo, $stage, $source);
    rel042Config($stage, $source);
    $retryPlan = rel042Command($stage, 0, 'plan', $schemaArg);
    requireFixture($retryPlan['schema']['state'] === 'partial' && $retryPlan['missing'] === array_slice(Migration::TABLES, 1),
        'Plan did not identify remaining compatible DDL.');
    $wrongPlan = rel042Command($stage, 3, 'plan_drift', $schemaArg, '--apply', '--expect-plan-sha256=' . $plan['plan_sha256']);
    requireFixture($wrongPlan['before'] === $retryPlan['before'] && Migration::inspect($pdo)['state'] === 'partial',
        'A plan for the absent profile must not authorize completion of the partial profile.');
    $applied = rel042Command($stage, 0, 'applied', $schemaArg, '--apply', '--expect-plan-sha256=' . $retryPlan['plan_sha256']);
    requireFixture($applied['before'] === $retryPlan['before'] && $applied['schema_after']['state'] === 'ready'
        && $applied['after']['active'] === REL042_ACTIVE && $applied['after']['legacy_samples'] === $plan['before']['legacy_samples']
        && $applied['after']['reconciliation']['assigned']['orders'] === 0
        && $applied['after']['reconciliation']['unassigned'] === REL042_ACTIVE
        && $pdo->query('SELECT * FROM admin_manual_person')->fetch() === $created,
        'Additive completion changed historical evidence or inferred attribution.');

    $actor = str_repeat('a', 32);
    requireFixture(People::linkSubscription($pdo, 'ab00000000000001', $person, $actor)
        && People::linkOrderDebtor($pdo, 'cd00000000000001', 'ab00000000000001', $person, 'fixture:debtor')
        && People::linkOrderDebtor($pdo, 'cd00000000000002', 'ab00000000000001', $person, 'fixture:paid'),
        'Could not write explicit synthetic links.');
    $insert = $pdo->prepare('INSERT INTO admin_manual_order_debtor VALUES (?,?,?,?,?)');
    foreach ([
        ['cd00000000000005', 'ab00000000000001', $person, 'fixture:conflict', 123],
        ['cd00000000000006', 'ab00000000000002', $person, 'fixture:retired', 124],
        ['cd00000000000009', 'ab00000000000002', $person, 'fixture:orphan', 125],
    ] as $values) {
        $insert->execute($values);
    }
    $pdo->prepare('INSERT INTO admin_manual_subscription_person VALUES (?,?,?,126)')
        ->execute(['ab00000000000009', $person, 'fixture:orphan']);
    $ledger = People::reconcile($pdo);
    $dossier = People::dossier($pdo, $person);
    $bindings = rel042Rows($pdo, true);
    requireFixture($ledger['active'] === REL042_ACTIVE && $ledger['assigned'] === REL042_PERSON
        && $ledger['unassigned'] === REL042_UNASSIGNED && $dossier['active'] === REL042_PERSON
        && $ledger['evidence'] === ['assigned' => 2, 'unassigned' => 1, 'orphan' => 1, 'conflict' => 1, 'retired' => 1, 'uncertain' => 1, 'failed' => 1]
        && $ledger['missing_order_bindings'] === 1 && $ledger['missing_subscription_bindings'] === 1,
        'Reconciliation collapsed history or changed exact delivered totals.');
    $beforeRepeat = schemaSnapshot($pdo);
    $noop = rel042Command($stage, 0, 'unchanged', $schemaArg, '--apply');
    requireFixture($noop['before']['reconciliation'] === $ledger && schemaSnapshot($pdo) === $beforeRepeat
        && rel042Rows($pdo, true) === $bindings && rel042Rows($pdo) === $sourceRows, 'Reapplying changed the installed ledger.');

    $pdo->exec('ALTER TABLE admin_manual_order_debtor DROP FOREIGN KEY fk_amod_person,
        DROP INDEX idx_amod_person_subscription, MODIFY actor_id VARCHAR(33) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
    $pdo->exec('ALTER TABLE admin_manual_order_debtor ADD CONSTRAINT fk_amod_person FOREIGN KEY (person_id)
        REFERENCES admin_manual_person(id) ON DELETE CASCADE');
    $malformed = schemaSnapshot($pdo);
    $rejected = rel042Command($stage, 3, 'incompatible', $schemaArg, '--apply');
    requireFixture($rejected['schema']['problems'] === [
        'admin_manual_order_debtor.actor_id: missing or incompatible column',
        'admin_manual_order_debtor: incompatible primary or secondary indexes',
        'admin_manual_order_debtor: incompatible foreign key',
    ] && schemaSnapshot($pdo) === $malformed && rel042Rows($pdo, true) === $bindings,
        'Actor width, ordered index and delete rule drift must be reported without repair.');
    file_put_contents($stage . '/config.php', $config);
    rel042InstallFailure($pdo, $stage, $source);
    $pdo->exec('ALTER TABLE admin_manual_order_debtor DROP FOREIGN KEY fk_amod_person,
        ADD INDEX idx_amod_person_subscription (person_id, subscription_id, order_id),
        MODIFY actor_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL');
    $pdo->exec('ALTER TABLE admin_manual_order_debtor ADD CONSTRAINT fk_amod_person FOREIGN KEY (person_id)
        REFERENCES admin_manual_person(id) ON DELETE RESTRICT');
    $repeat = migrate($stage, $source);
    requireFixture($repeat['exit'] === 0 && $repeat['ok'] && verifySchema($pdo, $source, 'REL-042 repeated') === $beforeRepeat
        && count($beforeRepeat['tables']) === 92 && rel042Rows($pdo, true) === $bindings && rel042Rows($pdo) === $sourceRows,
        'Repeat legacy installer changed optional or source bytes.');
    rel042ForeignKey($pdo, $person);
    $pdo->exec('SET SESSION foreign_key_checks=0');
    try {
        requireFixture(Migration::run($pdo, true)['status'] === 'foreign_key_checks_disabled',
            'Apply must refuse to run with checks disabled.');
    } finally {
        $pdo->exec('SET SESSION foreign_key_checks=1');
    }

    // Source installation had no TRIGGER grant. Add only schema-local visibility to prove the empty catalog.
    $admin->exec("GRANT TRIGGER ON `" . str_replace('_', '\\_', $source['name']) . "`.* TO $grant");
    $metrics = rel042Restore(rel042Connection($source), $target, $source['name'], $stage);
    requireFixture(verifySchema($target, $targetDb, 'REL-042 restored') === $beforeRepeat
        && Migration::inspect($target)['state'] === 'ready' && rel042Rows($target) === $sourceRows
        && rel042Rows($target, true) === $bindings && People::reconcile($target) === $ledger
        && People::dossier($target, $person) === $dossier, 'Restored schema, actor/time, selected bytes or balances differ.');
    rel042ForeignKey($target, $person);
    return ['tables' => ['legacy' => 89, 'restored' => 92], 'triggers' => 0, 'install_ms' => $first['ms'], 'repeat_install_ms' => $repeat['ms'],
        'source_rows' => array_map('count', $sourceRows), 'binding_rows' => array_map('count', $bindings),
        'ledger' => $ledger, 'person' => $dossier['active'], 'controls' => ['wrong_target', 'invalid_config', 'read_only_plan',
            'active_transaction_rollback', 'malformed_schema', 'permission_interruption', 'partial_installer_rejection',
            'no_op', 'delete_restrict', 'disabled_foreign_keys', 'damaged_archive']] + $metrics;
}

function rel042Fixture(string $root): array
{
    requireFixture(PHP_SAPI === 'cli' && getenv('FAOXIMA_TEST_DSN') === REL042_DSN
        && !is_link($root . '/config.php') && hash_file('sha256', $root . '/config.php') === REL038_CONFIG_SHA256
        && array_diff(glob($root . '/.env*') ?: [], [$root . '/.env.example']) === [],
        'Use the exact empty REL-042 loopback fixture and unconfigured tracked source.');
    foreach (array_keys(getenv()) as $key) {
        requireFixture(!preg_match('/\A(?:DB_|DATABASE_URL\z|MYSQL_(?:HOST|TCP_PORT|DATABASE|USER|PASSWORD)\z|'
            . 'MARIADB_(?:HOST|DATABASE|USER|PASSWORD)\z|RX_INSTALL_|FAOXIMA_PDO_|TELEGRAM_BOT_TOKEN\z|BOT_TOKEN\z)/', $key),
            'Unset application database, token and installer overrides before running this rehearsal.');
    }
    $user = getenv('FAOXIMA_TEST_DB_USER');
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    requireFixture(is_string($user) && $user !== '' && is_string($password) && $password !== '', 'Supply disposable service credentials.');
    $admin = rel042Connection(['name' => REL042_ANCHOR, 'username' => $user, 'password' => $password]);
    requireFixture($admin->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor must remain empty.');
    $peer = $admin->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    requireFixture(is_string($peer) && ($peer === 'localhost' || filter_var($peer, FILTER_VALIDATE_IP) !== false),
        'Expected a literal fixture database peer address.');
    $suffix = bin2hex(random_bytes(6));
    $stage = sys_get_temp_dir() . '/rel042-' . $suffix;
    $schemas = $accounts = $credentials = [];
    requireFixture(mkdir($stage, 0700), 'Could not create private scratch stage.');
    try {
        stageInstaller($root, $stage);
        foreach (['source', 'limited', 'target'] as $role) {
            $name = REL042_ANCHOR . ($role === 'target' ? '_t_' : '_s_') . $suffix;
            if ($role !== 'limited') {
                $admin->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
                $schemas[] = $name;
            }
            $account = 'rel042_' . $role . '_' . $suffix;
            $secret = bin2hex(random_bytes(24));
            $principal = "'$account'@" . $admin->quote($peer);
            $admin->exec("CREATE USER $principal IDENTIFIED BY " . $admin->quote($secret));
            $accounts[$role] = $principal;
            $credentials[$role] = ['host' => '127.0.0.1', 'name' => $name, 'username' => $account, 'password' => $secret];
            $schemaGrant = str_replace('_', '\\_', $name);
            $privileges = $role === 'limited' ? 'SELECT' : 'SELECT, INSERT, UPDATE, DELETE, CREATE, ALTER, INDEX, DROP, REFERENCES';
            $admin->exec("GRANT $privileges ON `$schemaGrant`.* TO $principal");
            if ($role === 'limited') {
                $admin->exec("GRANT CREATE ON `$name`.`admin_manual_person` TO $principal");
            }
        }
        $source = rel042Connection($credentials['source']);
        return ['php' => PHP_VERSION, 'database' => $source->query('SELECT VERSION()')->fetchColumn()]
            + rel042Rehearse($admin, $source, $credentials['source'], $credentials['limited'], $credentials['target'], $stage, $accounts['source']);
    } finally {
        try {
            foreach ($accounts as $principal) {
                $admin->exec("DROP USER $principal");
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

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

try {
    $root = dirname(__DIR__, 2);
    require_once $root . '/installer/includes/helpers.php';
    require_once $root . '/src/bootstrap.php';
    $result = rel042Fixture($root);
    echo 'REL-042 ', json_encode($result + ['cleanup' => 'complete'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
} catch (PDOException $error) {
    fwrite(STDERR, 'REL-042 fixture SQLSTATE ' . $error->getCode() . ' database code '
        . (int) ($error->errorInfo[1] ?? 0) . ' at fixture line ' . $error->getLine() . PHP_EOL);
    exit(1);
} catch (RuntimeException $error) {
    fwrite(STDERR, 'REL-042 ' . $error->getMessage() . PHP_EOL);
    exit(1);
}
