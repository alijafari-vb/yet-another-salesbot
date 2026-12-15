<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Core\Release\ReleaseReadiness;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const V1_ANCHOR = 'faoxima_rel_045_v1_staging_rehearsal';
const V1_WORKFLOW_ANCHOR = 'faoxima_rel_046_installed_v1_workflow';
const V1_ROLLBACK_ANCHOR = 'faoxima_rel_047_installed_v1_rollback';
const V1_AUTH_ANCHOR = 'faoxima_rel_048_installed_auth_workflow';
const V1_JOURNEY_ANCHOR = 'faoxima_rel_052_installed_journey_rollback';
const V1_LEGACY_ANCHOR = 'faoxima_rel_053_v1_journey';
const V1_ACCEPTANCE_ANCHOR = 'faoxima_rel_054_v1_acceptance';
// BATCH-042 admitted the real installed workflow and same-ID renewal recovery.
const V1_PRIOR_REVISION = '11f3399cb6561b5e3c7787a46c18169b579d884d';
const V1_CONFIG_SHA = '6793240cc90a38636aeaaab84007640d2a3cea80a40ae6d89dc9d26e6d787994';
const V1_FIXTURES = [
    'purchase' => ['core-044-rebecca-writer-integration', 'faoxima_core_044_rebecca_writer_integration',
        'CORE-044 wallet writers, paid recovery and manual same-ID projection preserved exact financial effects.'],
    'renewal' => ['core-045-rebecca-lifecycle', 'faoxima_core_045_rebecca_lifecycle', 'CORE-045 lifecycle passed'],
    'manual_sales' => ['manual-sales', 'faoxima_manual_sales',
        'CORE-044 staged manual sale preserves unresolved identity without a second write.'],
    'historical_review' => ['plat-032-rebecca-claim-review', 'faoxima_plat_032_rebecca_claim_review',
        'PLAT-032 native admitted claim schema, exact historical reconciliation, read-only isolation and failure states passed.'],
];

const V1_LEGACY_CLAIMS_FIXTURE = 'faoxima_rebecca_legacy_claims';

final class RehearsalStop extends RuntimeException
{
}

function rehearsalRequire(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RehearsalStop($reason);
    }
}

function rehearsalEnv(string $work): array
{
    $env = ['HOME' => $work, 'XDG_CACHE_HOME' => $work . '/cache', 'XDG_CONFIG_HOME' => $work . '/config',
        'TMPDIR' => $work, 'PATH' => '/usr/bin:/bin', 'LANG' => 'C.UTF-8'];
    // Keep the installed PHP loader only. App settings, tokens, proxy and routing overrides stay out.
    foreach (['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $name) {
        $value = getenv($name);
        if ($value !== false) {
            $env[$name] = $value;
        }
    }
    return $env;
}

/** All commands are argv arrays. Capture bounded private output and kill the group on interruption. */
function rehearsalProcess(array $command, string $cwd, array $env, int $seconds, int $stdoutLimit = 131072): array
{
    $output = tmpfile();
    $errors = tmpfile();
    rehearsalRequire(is_resource($output) && is_resource($errors), 'fixture_stream_unavailable');
    $process = null;
    $started = hrtime(true);
    $active = false;
    try {
        $process = proc_open(['/usr/bin/setsid', ...$command], [0 => ['file', '/dev/null', 'r'], 1 => $output, 2 => $errors],
            $pipes, $cwd, $env);
        rehearsalRequire(is_resource($process), 'fixture_process_unavailable');
        $active = true;
        do {
            $status = proc_get_status($process);
            $stopped = $GLOBALS['v1RehearsalInterrupted'] ?? false;
            $overflow = fstat($output)['size'] > $stdoutLimit || fstat($errors)['size'] > 131072;
            $expired = hrtime(true) - $started > $seconds * 1_000_000_000;
            if ($stopped || $overflow || $expired) {
                return ['exit' => null, 'stdout' => '', 'error' => $stopped ? 'interrupted' : ($overflow ? 'output_limit' : 'timeout'),
                    'ms' => round((hrtime(true) - $started) / 1e6, 1)];
            }
            if (!$status['running']) {
                $active = false;
                rewind($output);
                return ['exit' => $status['exitcode'], 'stdout' => stream_get_contents($output, $stdoutLimit),
                    'error' => null, 'ms' => round((hrtime(true) - $started) / 1e6, 1)];
            }
            usleep(10000);
        } while (true);
    } finally {
        if (is_resource($process)) {
            if ($active) {
                $pid = proc_get_status($process)['pid'];
                $killer = proc_open(['/usr/bin/kill', '-KILL', '--', '-' . $pid], [
                    0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w'],
                ], $unused, $cwd, $env);
                if (is_resource($killer)) {
                    proc_close($killer);
                }
                proc_terminate($process, 9);
            }
            proc_close($process);
        }
        fclose($output);
        fclose($errors);
    }
}

function rehearsalArgs(array $arguments): array
{
    $profiles = ['installation-only', 'installed-only', 'rollback-only', 'authenticated-only', 'journey-rollback', 'release-candidate'];
    $options = array_fill_keys(['execute', 'legacy-upgrade', 'legacy-claims-fixture', ...$profiles], false);
    foreach ($arguments as $argument) {
        if (str_starts_with($argument, '--') && array_key_exists(substr($argument, 2), $options)
            && is_bool($options[substr($argument, 2)])) {
            $flag = substr($argument, 2);
            rehearsalRequire(!$options[$flag], 'invalid_options');
            $options[$flag] = true;
            continue;
        }
        [$name, $value] = array_pad(explode('=', $argument, 2), 2, null);
        rehearsalRequire(in_array($name, ['--candidate', '--schema', '--node', '--chromium', '--playwright', '--prior-revision',
            '--observation-id', '--auth-receipt-sha256'], true)
            && is_string($value) && $value !== '' && !isset($options[substr($name, 2)]), 'invalid_options');
        $options[substr($name, 2)] = $value;
    }
    rehearsalRequire(count(array_filter(array_intersect_key($options, array_flip($profiles)))) <= 1, 'invalid_options');
    rehearsalRequire(!$options['legacy-upgrade'] || $options['journey-rollback'], 'invalid_options');
    rehearsalRequire(!$options['legacy-claims-fixture'] || $options['release-candidate'], 'invalid_options');
    if ($options['release-candidate']) {
        $options['legacy-upgrade'] = $options['journey-rollback'] = true;
        rehearsalRequire(!$options['execute'] || isset($options['prior-revision'], $options['observation-id']),
            'acceptance_requires_prior_and_observation');
    }
    $allowed = match (true) {
        $options['release-candidate'] => [V1_ACCEPTANCE_ANCHOR],
        $options['legacy-upgrade'] => [V1_LEGACY_ANCHOR],
        $options['journey-rollback'] => [V1_JOURNEY_ANCHOR],
        $options['rollback-only'] => [V1_ROLLBACK_ANCHOR],
        $options['authenticated-only'] => [V1_AUTH_ANCHOR],
        default => [V1_ANCHOR, V1_WORKFLOW_ANCHOR],
    };
    rehearsalRequire(!isset($options['schema']) || in_array($options['schema'], $allowed, true),
        'disposable_schema_required');
    rehearsalRequire(!isset($options['candidate']) || preg_match('/\A[0-9a-f]{40}\z/', $options['candidate']) === 1,
        'candidate_sha_required');
    if (isset($options['prior-revision'])) {
        rehearsalRequire($options['rollback-only'] || $options['journey-rollback'], 'invalid_options');
        rehearsalRequire($options['prior-revision'] === V1_PRIOR_REVISION, 'rollback_prior_revision_not_admitted');
    }
    if ($options['execute']) {
        rehearsalRequire(isset($options['candidate']) && isset($options['schema']), 'explicit_candidate_and_schema_required');
    }
    if (isset($options['observation-id'])) {
        rehearsalRequire($options['execute'] && ($options['rollback-only'] || $options['authenticated-only'] || $options['journey-rollback'])
            && preg_match('/\A[0-9a-f]{32}\z/', $options['observation-id']) === 1, 'invalid_observation_id');
    }
    if (isset($options['auth-receipt-sha256'])) {
        rehearsalRequire($options['rollback-only'] && isset($options['observation-id'])
            && preg_match('/\A[0-9a-f]{64}\z/', $options['auth-receipt-sha256']) === 1, 'invalid_auth_receipt_binding');
    }
    return $options;
}

function rehearsalBoundary(string $root): void
{
    rehearsalRequire(!is_link($root . '/config.php') && @hash_file('sha256', $root . '/config.php') === V1_CONFIG_SHA
        && array_diff(glob($root . '/.env*') ?: [], [$root . '/.env.example']) === [], 'unconfigured_checkout_required');
    foreach (array_keys(getenv()) as $key) {
        rehearsalRequire(!preg_match('/\A(?:DB_|DATABASE_URL\z|MYSQL_(?:HOST|TCP_PORT|DATABASE|USER|PASSWORD)\z|'
            . 'MARIADB_(?:HOST|DATABASE|USER|PASSWORD)\z|RX_INSTALL_|FAOXIMA_PDO_|TELEGRAM_BOT_TOKEN\z|BOT_TOKEN\z|'
            . 'FAOXIMA_TEST_(?:PANEL|PROVIDER)_|FAOXIMA_REBECCA_|NODE_OPTIONS\z|CHROMIUM_BIN\z|MINIAPP_TEST_APP_ROOT\z)/', $key),
            'application_environment_override');
    }
    $dsn = getenv('FAOXIMA_TEST_DSN');
    rehearsalRequire($dsn === false || in_array($dsn,
        array_map('rehearsalDsn', [V1_ANCHOR, V1_WORKFLOW_ANCHOR, V1_ROLLBACK_ANCHOR, V1_AUTH_ANCHOR, V1_JOURNEY_ANCHOR,
            V1_LEGACY_ANCHOR, V1_ACCEPTANCE_ANCHOR]), true),
        'disposable_loopback_dsn_required');
}

function rehearsalDsn(string $schema): string
{
    return "mysql:host=127.0.0.1;dbname=$schema;charset=utf8mb4";
}

function rehearsalDb(string $schema, string $user, string $password): PDO
{
    $pdo = new PDO(rehearsalDsn($schema), $user, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => true,
        PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    rehearsalRequire($pdo->query('SELECT DATABASE()')->fetchColumn() === $schema, 'connected_schema_mismatch');
    $pdo->exec("SET SESSION lock_wait_timeout=5, innodb_lock_wait_timeout=5, time_zone='+00:00'");
    return $pdo;
}

function rehearsalSchemaExists(PDO $admin, string $schema): bool
{
    $check = $admin->prepare('SELECT 1 FROM information_schema.SCHEMATA WHERE BINARY SCHEMA_NAME = BINARY ?');
    $check->execute([$schema]);
    return $check->fetchColumn() !== false;
}

function rehearsalSchemaInventory(PDO $admin, string $source, string $anchor, bool $boundedProfile): void
{
    $allow = ['information_schema', 'mysql', 'performance_schema', 'sys', 'test', $anchor];
    if ($boundedProfile) {
        // The existing CI job retains the exact anchors of earlier fixture files.
        foreach (glob("$source/scripts/tests/*.php") ?: [] as $test) {
            $allow[] = 'faoxima_' . str_replace('-', '_', basename($test, '.php'));
        }
    }
    $visible = $admin->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
    rehearsalRequire(array_diff($visible, $allow) === [], 'unexpected_visible_database');
}

function rehearsalCreate(PDO $admin, string $schema, string $peer, array &$databases, array &$accounts): array
{
    rehearsalCreateSchema($admin, $schema, $databases);
    $db = rehearsalAccount($admin, $schema, $peer, $accounts, true);
    $pdo = rehearsalDb($schema, $db['username'], $db['password']);
    rehearsalRequire($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'fixture_database_not_empty');
    return $db;
}

function rehearsalCreateSchema(PDO $admin, string $schema, array &$databases): void
{
    // CREATE DATABASE without IF NOT EXISTS is the ownership boundary. Only track successful creates.
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $databases[] = $schema;
}

function rehearsalAccount(PDO $admin, string $schema, string $peer, array &$accounts, bool $installer): array
{
    $user = 'rel045_' . bin2hex(random_bytes(6));
    $password = bin2hex(random_bytes(24));
    $principal = "'$user'@" . $admin->quote($peer);
    $admin->exec("CREATE USER $principal IDENTIFIED BY " . $admin->quote($password));
    $accounts[] = $principal;
    rehearsalGrant($admin, $schema, $principal, $installer, false);
    return ['host' => '127.0.0.1', 'name' => $schema, 'username' => $user, 'password' => $password];
}

function rehearsalGrant(PDO $admin, string $schema, string $principal, bool $installer, bool $triggers): void
{
    $grant = str_replace('_', '\\_', $schema);
    $privileges = 'SELECT, INSERT, UPDATE, DELETE' . ($installer ? ', CREATE, ALTER, INDEX, DROP, REFERENCES' : '')
        . ($triggers ? ', TRIGGER' : '');
    $admin->exec("GRANT $privileges ON `$grant`.* TO $principal");
}

function rehearsalGrantTriggerContext(PDO $admin, array $installer, string $schema, string $peer): bool
{
    $principal = $admin->quote($installer['username']) . '@' . $admin->quote($peer);
    try {
        rehearsalGrant($admin, $schema, $principal, true, true);
        return true;
    } catch (PDOException $denied) {
        if (!in_array((int) ($denied->errorInfo[1] ?? 0), [1044, 1045, 1142, 1227], true)) {
            throw $denied;
        }
        return false;
    }
}

function rehearsalStage(string $root, string $work, string $candidate, array $env): string
{
    $head = rehearsalProcess(['/usr/bin/git', '-C', $root, 'rev-parse', '--verify', 'HEAD^{commit}'], $work, $env, 10);
    rehearsalRequire($head['exit'] === 0 && trim($head['stdout']) === $candidate, 'candidate_sha_mismatch');
    return rehearsalArchive($root, "$work/source", $candidate, $env,
        ['api', 'app', 'infocard_fonts', 'installer', 'lib', 'panel', 'scripts', 'src', 'vendor', 'config.php', 'table.php',
            'function.php', 'panels.php', 'botapi.php', 'jdf.php', 'keyboard.php', 'text.json', 'version']);
}

function rehearsalArchive(string $root, string $source, string $revision, array $env, array $paths): string
{
    $work = dirname($source);
    rehearsalRequire(mkdir($source, 0700), 'fixture_stage_unavailable');
    $archive = "$source.tar.gz";
    // Archive committed source. Untracked loader files and working-tree modifications cannot reach fixtures.
    $result = rehearsalProcess(['/usr/bin/git', '-C', $root, 'archive', '--format=tar.gz', '--output=' . $archive,
        $revision, '--', ...$paths], $work, $env, 20);
    rehearsalRequire($result['exit'] === 0 && is_file($archive) && filesize($archive) <= 16_777_216, 'candidate_archive_failed');
    $result = rehearsalProcess(['/usr/bin/tar', '-xzf', $archive, '-C', $source, '--no-same-owner', '--no-same-permissions'], $work, $env, 20);
    rehearsalRequire($result['exit'] === 0 && unlink($archive), 'candidate_stage_failed');
    rehearsalBoundary($source);
    return $source;
}

function rehearsalConfig(string $stage, array $db): void
{
    $source = "<?php\n";
    foreach (['dbname' => 'name', 'usernamedb' => 'username', 'passworddb' => 'password', 'dbhost' => 'host'] as $variable => $field) {
        $source .= '$' . $variable . ' = ' . var_export($db[$field], true) . ";\n";
    }
    // Prove that the actual maintenance commands parse rather than execute the staged config.
    $source .= "throw new RuntimeException('fixture config is literal data');\n";
    rehearsalRequire(file_put_contents($stage . '/config.php', $source) === strlen($source)
        && chmod($stage . '/config.php', 0600), 'fixture_config_write_failed');
}

function rehearsalMaintenance(
    string $stage, array $env, string $script, string $schema, string $expected, bool $apply, ?string $plan = null, int $exit = 0
): array
{
    $command = [PHP_BINARY, '-d', 'open_basedir=' . $stage, '-d', 'allow_url_fopen=0', '-d', 'auto_prepend_file=',
        '-d', 'disable_functions=curl_exec,curl_multi_exec,stream_socket_client,socket_connect,fsockopen,pfsockopen',
        "$stage/scripts/$script.php", '--expected-schema=' . $schema];
    if ($apply) {
        $command[] = '--apply';
    }
    if ($plan !== null) {
        $command[] = '--expect-plan-sha256=' . $plan;
    }
    $result = rehearsalProcess($command, $stage, $env, 20);
    $report = json_decode($result['stdout'], true, 12);
    rehearsalRequire($result['exit'] === $exit && is_array($report) && ($report['status'] ?? null) === $expected,
        'maintenance_fixture_failed');
    return $report;
}

function rehearsalInstall(string $source, string $work, array $env, array $db, bool $legacy): array
{
    require_once "$source/scripts/tests/rel-038-install-upgrade-rehearsal.php";
    require_once "$source/installer/includes/helpers.php";
    require_once "$source/src/bootstrap.php";
    $stage = "$work/install";
    rehearsalRequire(mkdir($stage, 0700), 'fixture_stage_unavailable');
    stageInstaller($source, $stage);
    $pristine = file_get_contents("$stage/config.php");
    rehearsalRequire(is_string($pristine) && hash('sha256', $pristine) === V1_CONFIG_SHA && mkdir("$stage/scripts", 0700),
        'unconfigured_checkout_required');
    $scripts = ['manual-sales-people-migrate', 'manual-sales-rename-maintenance', 'rebecca-claims-maintenance'];
    foreach ($scripts as $script) {
        copyFixture("$source/scripts/$script.php", "$stage/scripts/$script.php");
    }
    $pdo = rehearsalDb($db['name'], $db['username'], $db['password']);
    $runInstaller = static function (int $tables) use ($stage, $db, $pdo): array {
        rehearsalRequire(!($GLOBALS['v1RehearsalInterrupted'] ?? false), 'interrupted');
        $result = migrate($stage, $db);
        rehearsalRequire($result['exit'] === 0 && $result['ok'] && count(verifySchema($pdo, $db, 'rehearsal')['tables']) === $tables,
            'installer_fixture_failed');
        return schemaSnapshot($pdo);
    };
    $runInstaller(89);
    rehearsalConfig($stage, $db);
    $profiles = [89];
    $legacyProof = null;
    if ($legacy) {
        require_once "$source/scripts/tests/rel-053-v1-journey.php";
        $legacyProof = rel053Apply($pdo, $stage, $db, $env);
        $profiles[] = 92;
    }
    foreach ($scripts as $offset => $script) {
        if ($legacy && $offset === 0) {
            continue;
        }
        rehearsalMaintenance($stage, $env, $script, $db['name'], 'applied', true);
        $tables = [92, 93, 94][$offset];
        rehearsalRequire(count(schemaSnapshot($pdo)['tables']) === $tables, 'unexpected_installed_profile');
        $profiles[] = $tables;
    }

    seedFixtures($pdo);
    seedIdentityFixtures($pdo);
    if (!$legacy) {
        rehearsalSeedInstallationLedger($pdo);
    }
    seedRenameJournal($pdo);
    seedClaimLeaseRows($pdo);
    $pending = installedPendingOperationRows($pdo);
    $totals = ManualSalesPeople::reconcile($pdo);
    $before = schemaSnapshot($pdo);
    $rows = readFixtureRows($pdo);
    require_once "$source/scripts/tests/rel-042-person-ledger-migration.php";
    $links = [rel042Rows($pdo), rel042Rows($pdo, true)];
    $plan = rehearsalMaintenance($stage, $env, 'rebecca-claims-maintenance', $db['name'], 'plan', false);
    rehearsalRequire(file_put_contents("$stage/config.php", $pristine) === strlen($pristine), 'fixture_config_write_failed');
    $after = $runInstaller(94);
    rehearsalRequire($before === $after && $rows === readFixtureRows($pdo) && $links === [rel042Rows($pdo), rel042Rows($pdo, true)]
        && installedPendingOperationRows($pdo) === $pending && ManualSalesPeople::reconcile($pdo) === $totals
        && ($legacy ? $totals['active'] === REL042_ACTIVE : $totals['active']['booked'] === '18446744073709551615'
            && $totals['assigned'] === $totals['active']), 'installed_parity_failed');
    rehearsalConfig($stage, $db);
    $afterPlan = rehearsalMaintenance($stage, $env, 'rebecca-claims-maintenance', $db['name'], 'plan', false);
    rehearsalRequire($plan === $afterPlan && array_sum($plan['pending']['claims']) === 5 && array_sum($plan['pending']['renames']) === 2,
        'pending_parity_failed');
    $evidence = ['profiles' => $profiles, 'financial_parity' => true, 'pending_claims' => 5, 'pending_renames' => 2];
    if ($legacy) {
        $evidence['legacy_upgrade'] = $legacyProof + ['opening' => rel053ReceiptProjection(rel053Projection($pdo, false), true)];
    }
    return $evidence;
}

function rehearsalSeedInstallationLedger(PDO $pdo): void
{
    $person = ManualSalesPeople::createPerson($pdo, 'مالک آزمایشی');
    $pdo->exec("INSERT INTO admin_manual_sale
        (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at,paid_at,subscription_id)
        VALUES ('b000000000000001','fixture','fixture','نمونه','legacy-name',1,30,18446744073709551615,1,
            'delivered',100,110,NULL,'a000000000000001')");
    $pdo->exec("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
        VALUES ('b000000000000001',1,'fixture',115,'reversed',-51,'سابقه | café')");
    $pdo->exec("INSERT INTO admin_manual_sale_price VALUES
        ('b000000000000001',2,'fixture',120,18446744073709551614,18446744073709551615,'exact amount')");
    rehearsalRequire(ManualSalesPeople::linkSubscription($pdo, 'a000000000000001', $person, 'fixture:operator')
        && ManualSalesPeople::linkOrderDebtor($pdo, 'b000000000000001', 'a000000000000001', $person, 'fixture:operator'),
        'person_fixture_failed');
}

function rehearsalBrowserOptions(array $options): ?array
{
    $paths = [];
    foreach (['node', 'chromium', 'playwright'] as $name) {
        if (!isset($options[$name])) {
            continue;
        }
        $input = $options[$name];
        $path = str_starts_with($input, '/') ? realpath($input) : false;
        rehearsalRequire(is_string($path) && !preg_match('/[\x00-\x1f\x7f]/', $path)
            && ($name === 'playwright' ? is_file($path . '/playwright/package.json') : is_file($path) && is_executable($path)),
            'invalid_browser_dependency');
        $paths[$name] = $path;
    }
    return count($paths) === 3 ? $paths : null;
}

function rehearsalBrowser(string $source, string $work, array $env, array $paths): array
{
    $preload = "$work/loopback-browser.cjs";
    // The test HTTP server is loopback-only. A private rejecting proxy blocks other Chromium requests.
    $guard = <<<'JS'
const { createServer } = require('node:net');
const { chromium } = require('playwright');
const launch = chromium.launch.bind(chromium);
chromium.launch = async options => {
    const reject = createServer(socket => socket.destroy());
    await new Promise((resolve, fail) => {
        reject.once('error', fail);
        reject.listen(0, '127.0.0.1', resolve);
    });
    reject.unref();
    try {
        return await launch({
            ...options,
            proxy: { server: 'http://127.0.0.1:' + reject.address().port, bypass: '127.0.0.1,localhost' },
            args: [...(options?.args || []), '--disable-background-networking', '--disable-quic'],
        });
    } catch (error) {
        reject.close();
        throw error;
    }
};
JS;
    rehearsalRequire(file_put_contents($preload, $guard) === strlen($guard), 'browser_guard_write_failed');
    $env += ['NODE_PATH' => $paths['playwright'], 'CHROMIUM_BIN' => $paths['chromium'], 'EXP044_RESUME_ONLY' => '1'];
    return rehearsalProcess([$paths['node'], '--require', $preload, "$source/scripts/tests/miniapp-subscriptions.cjs"],
        $source, $env, 90);
}

function rehearsalNative(string $source, array $env, array $db, string $script): array
{
    $env += ['FAOXIMA_TEST_DSN' => rehearsalDsn($db['name']), 'FAOXIMA_TEST_DB_USER' => $db['username'],
        'FAOXIMA_TEST_DB_PASSWORD' => $db['password']];
    return rehearsalProcess([PHP_BINARY, '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d', 'display_errors=stderr',
        "$source/scripts/tests/$script.php"], $source, $env, 90);
}

function rehearsalInstalledWorkflow(string $source, string $work, array $env, array $installer, array $runtime, bool $journey): array
{
    $phase = ['state' => 'failed', 'exit' => null, 'ms' => null, 'code' => 'installed_workflow_failed'];
    $env += ['FAOXIMA_TEST_DSN' => rehearsalDsn($runtime['name']), 'FAOXIMA_TEST_DB_USER' => $runtime['username'],
        'FAOXIMA_TEST_DB_PASSWORD' => $runtime['password'], 'REL046_PRIVATE_WORK' => $work];
    $script = "$source/scripts/tests/rel-046-installed-v1-workflow.php";
    if (!is_file($script) || !extension_loaded('curl')) {
        return [['state' => 'unavailable', 'exit' => null, 'ms' => null,
            'code' => is_file($script) ? 'installed_workflow_requires_php_curl' : 'installed_worker_missing_from_candidate'], null, null, null];
    }
    foreach (['api/verify.php', 'api/miniapp.php', 'panel/login.php', 'panel/logout.php', 'scripts/tests/rel-048-installed-auth-workflow.php'] as $required) {
        if (!is_file("$source/$required")) {
            return [['state' => 'unavailable', 'exit' => null, 'ms' => null, 'code' => 'installed_auth_entrypoint_missing'], null, null, null];
        }
    }
    $run = rehearsalProcess([PHP_BINARY, $script, $journey ? '--journey-workflow' : '--workflow'], $source, $env, 90);
    $phase['exit'] = $run['exit'];
    $phase['ms'] = $run['ms'];
    $observed = json_decode($run['stdout'], true, 12);
    if ($run['exit'] !== 0) {
        $code = $observed['code'] ?? null;
        $phase['code'] = $run['error'] ?? (($observed['status'] ?? null) === 'failed'
            && is_string($code) && preg_match('/\A[a-z][a-z0-9_]{2,63}\z/', $code)
            ? $code : 'installed_worker_failed');
        return [$phase, null, null, null];
    }
    rehearsalRequire(is_array($observed) && ($observed['status'] ?? null) === 'observed'
        && ($observed['paths'] ?? null) === ['wallet_purchase', 'wallet_renewal', 'manual_sale', 'person_assignment', 'manual_settlement'],
        'installed_workflow_evidence_missing');
    $authentication = $observed['authentication'] ?? null;
    $journeyProof = $observed['journey'] ?? null;
    rehearsalRequire(is_array($authentication) && ($authentication['no_denied_effects'] ?? null) === true
        && ($authentication['admin_session'] ?? null) === 'rotated_and_revoked', 'installed_auth_evidence_missing');
    rehearsalRequire($journey === is_array($journeyProof), 'installed_journey_evidence_missing');
    require_once $script;
    $pdo = rehearsalDb($installer['name'], $installer['username'], $installer['password']);
    $before = rel046SnapshotDigest($pdo);
    $schema = schemaSnapshot($pdo);
    $pristine = file_get_contents("$source/config.php");
    rehearsalRequire(is_string($pristine) && hash('sha256', $pristine) === V1_CONFIG_SHA
        && file_put_contents("$work/install/config.php", $pristine) === strlen($pristine), 'unconfigured_checkout_required');
    $upgrade = migrate("$work/install", $installer);
    rehearsalRequire($upgrade['exit'] === 0 && $upgrade['ok'] && verifySchema($pdo, $installer, 'REL-046 repeat') === $schema
        && rel046SnapshotDigest($pdo) === $before && ($observed['row_digest'] ?? null) === $before,
        'installed_workflow_upgrade_parity_failed');
    unset($observed['row_digest'], $observed['status'], $observed['authentication'], $observed['journey']);
    $observed['upgrade_parity'] = true;
    $observed['repeat_upgrade_ms'] = $upgrade['ms'];
    return [['state' => 'passed', 'exit' => 0, 'ms' => round($run['ms'] + $upgrade['ms'], 1), 'code' => 'verified'],
        $observed, $authentication, $journeyProof];
}

function rehearsalFixture(array $result, string $marker): array
{
    $passed = $result['exit'] === 0 && in_array($marker, preg_split('/\R/', $result['stdout']), true);
    return ['state' => $passed ? 'passed' : 'failed', 'exit' => $result['exit'], 'ms' => $result['ms'],
        'code' => $passed ? 'verified' : ($result['error'] ?? ($result['exit'] === 0 ? 'missing_success_evidence' : 'fixture_failed'))];
}

function rehearsalCleanup(?PDO $admin, array $accounts, array $databases, ?string $work): array
{
    $failures = 0;
    $dropped = 0;
    $removed = 0;
    // MySQL prevents deleting a principal while it still defines a trigger.
    foreach (array_reverse($databases) as $schema) {
        try {
            $admin->exec("DROP DATABASE `$schema`");
            if (rehearsalSchemaExists($admin, $schema)) {
                $failures++;
            } else {
                $dropped++;
            }
        } catch (PDOException) {
            $failures++;
        }
    }
    foreach (array_reverse($accounts) as $account) {
        try {
            $admin->exec("DROP USER $account");
            $removed++;
        } catch (PDOException) {
            $failures++;
        }
    }
    if ($work !== null) {
        try {
            foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST) as $entry) {
                if (!($entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname()))) {
                    $failures++;
                }
            }
            if (!@rmdir($work)) {
                $failures++;
            }
        } catch (RuntimeException) {
            $failures++;
        }
    }
    return ['status' => $failures === 0 ? 'complete' : 'failed', 'databases_removed' => $dropped, 'accounts_removed' => $removed];
}

function rehearsalMark(array &$observation, string $event, ?int $wallUs = null, ?int $tickNs = null): void
{
    $wallUs ??= (int) (microtime(true) * 1_000_000);
    $tickNs ??= hrtime(true);
    $utc = gmdate('Y-m-d\TH:i:s', intdiv($wallUs, 1_000_000)) . sprintf('.%06dZ', $wallUs % 1_000_000);
    $previous = end($observation['events']);
    if ($previous !== false && $utc < $previous['utc']) {
        $observation['chronology'] = 'clock_regression';
    }
    $observation['events'][$event] = ['utc' => $utc, 'elapsed_us' => intdiv($tickNs - $observation['_origin_ns'], 1000)];
}

function rehearsalExecute(string $root, array $options, array &$report): int
{
    $admin = null;
    $accounts = $databases = [];
    $work = null;
    $started = hrtime(true);
    $failure = null;
    $journey = $options['journey-rollback'];
    $legacy = $options['legacy-upgrade'];
    $legacyCapture = null;
    $rollback = $options['rollback-only'] || $journey;
    $timed = $rollback || $options['authenticated-only'];
    if ($timed) {
        $observation = ['format' => 'yasb-v1-rehearsal-observation-v1',
            'id' => $options['observation-id'] ?? bin2hex(random_bytes(16)),
            'auth_receipt_sha256' => $options['auth-receipt-sha256'] ?? null, 'artifact_sha256' => null,
            'chronology' => 'ordered', 'events' => [], '_origin_ns' => $started];
        rehearsalMark($observation, 'started');
    }
    try {
        rehearsalRequire(function_exists('pcntl_signal') && is_executable('/usr/bin/setsid') && is_executable('/usr/bin/kill'),
            'process_isolation_unavailable');
        pcntl_async_signals(true);
        foreach ([SIGINT, SIGTERM] as $signal) {
            pcntl_signal($signal, static function (): void {
                $GLOBALS['v1RehearsalInterrupted'] = true;
            });
        }
        $boundedProfile = $options['installation-only'] || $options['installed-only'] || $rollback || $options['authenticated-only'];
        $browser = $boundedProfile ? null : rehearsalBrowserOptions($options);
        $anchor = $options['schema'];
        rehearsalRequire(getenv('FAOXIMA_TEST_DSN') === rehearsalDsn($anchor), 'disposable_loopback_dsn_required');
        $user = getenv('FAOXIMA_TEST_DB_USER');
        $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
        rehearsalRequire(is_string($user) && $user !== '' && is_string($password) && $password !== '', 'fixture_credentials_required');

        $stage = sys_get_temp_dir() . '/rel045-' . bin2hex(random_bytes(6));
        rehearsalRequire(mkdir($stage, 0700), 'fixture_stage_unavailable');
        $work = $stage;
        $env = rehearsalEnv($work);
        $source = rehearsalStage($root, $work, $options['candidate'], $env);
        $report['identity'] = 'matched_commit';
        $admin = rehearsalDb($anchor, $user, $password);
        unset($user, $password);
        rehearsalRequire($admin->query('SHOW FULL TABLES')->fetchColumn() === false, 'fixture_anchor_not_empty');
        $peer = $admin->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
        rehearsalRequire(is_string($peer) && ($peer === 'localhost' || filter_var($peer, FILTER_VALIDATE_IP) !== false), 'invalid_fixture_peer');
        $version = $admin->query('SELECT VERSION()')->fetchColumn();
        rehearsalRequire(is_string($version) && preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+/', $version, $match) === 1,
            'unsupported_database');
        $report['engine'] = ['family' => str_contains(strtolower($version), 'mariadb') ? 'mariadb' : 'mysql', 'version' => $match[0]];
        if (!$boundedProfile) {
            foreach (V1_FIXTURES as [, $schema]) {
                rehearsalRequire(!rehearsalSchemaExists($admin, $schema), 'fixture_schema_in_use');
            }
        }
        rehearsalSchemaInventory($admin, $source, $anchor, $boundedProfile);

        if ($options['legacy-claims-fixture']) {
            $claimDb = rehearsalCreate($admin, V1_LEGACY_CLAIMS_FIXTURE, $peer, $databases, $accounts);
            rehearsalRequire(rehearsalGrantTriggerContext($admin, $claimDb, $claimDb['name'], $peer),
                'legacy_claims_fixture_trigger_grant_unavailable');
            $claimRun = rehearsalNative($source, $env, $claimDb, 'rebecca-legacy-claims');
            $report['legacy_claims_fixture'] = rehearsalFixture($claimRun, 'Legacy Rebecca migration passed.');
            rehearsalRequire($report['legacy_claims_fixture']['state'] === 'passed', 'legacy_claims_fixture_failed');
        }

        $startedInstall = hrtime(true);
        $active = 'installation';
        // The authenticated worker retains its admitted V6 database-name boundary.
        $db = rehearsalCreate($admin, ($legacy ? V1_JOURNEY_ANCHOR : $anchor) . '_' . bin2hex(random_bytes(5)), $peer, $databases, $accounts);
        $triggerContext = !$rollback || rehearsalGrantTriggerContext($admin, $db, $db['name'], $peer);
        $report['installation'] = rehearsalInstall($source, $work, $env, $db, $legacy);
        if ($legacy) {
            $report['legacy_upgrade'] = $report['installation']['legacy_upgrade'];
            unset($report['installation']['legacy_upgrade']);
        }
        $report['checks'][$active] = ['state' => 'passed', 'exit' => 0, 'ms' => round((hrtime(true) - $startedInstall) / 1e6, 1), 'code' => 'verified'];
        unset($active);

        if (!$options['installation-only']) {
            $active = 'installed_workflow';
            $runtime = rehearsalAccount($admin, $db['name'], $peer, $accounts, false);
            [$report['checks'][$active], $report['installed_workflow'], $authentication, $journeyProof] =
                rehearsalInstalledWorkflow($source, $work, $env, $db, $runtime, $journey);
            if ($journey) {
                $report['installed_journey'] = $journeyProof;
            }
            if ($legacy && $journeyProof !== null) {
                $legacyCapture = rel053Projection(rehearsalDb($db['name'], $db['username'], $db['password']), true);
                rehearsalRequire($legacyCapture['legacy_sha256'] === $report['legacy_upgrade']['opening']['legacy_sha256'],
                    'legacy_workflow_changed_opening_evidence');
                $report['legacy_upgrade']['capture'] = rel053ReceiptProjection($legacyCapture, false, $options['release-candidate']);
            }
            if ($options['authenticated-only'] || $journey) {
                $report['authentication'] = $authentication;
                if ($authentication !== null) {
                    rehearsalMark($observation, 'authenticated_verified');
                }
            }
            unset($active);
        }
        if ($rollback && $report['checks']['installed_workflow']['state'] === 'passed') {
            $active = 'installed_rollback';
            $test = "$source/scripts/tests/rel-047-installed-v1-rollback.php";
            rehearsalRequire(is_file($test), 'rollback_worker_missing_from_candidate');
            require_once $test;
            if (!$triggerContext) {
                $report['checks'][$active] = ['state' => 'unavailable', 'exit' => null, 'ms' => null,
                    'code' => 'rollback_controller_trigger_grant_unavailable'];
            } else {
                [$report['checks'][$active], $report['installed_rollback'], $journeyRestore] =
                    rel047Rehearse($root, $work, $env, $db, $runtime, $admin, $peer, $databases, $accounts,
                        $report['prior_revision_evidence'], $observation, $journeyProof, $legacyCapture, $options['release-candidate']);
                if ($options['release-candidate'] && $journeyRestore !== null) {
                    $report['candidate_acceptance']['restored'] = $journeyRestore['candidate_acceptance'];
                    unset($journeyRestore['candidate_acceptance']);
                }
                if ($journey) {
                    $report['journey_restore'] = $journeyRestore;
                }
            }
            unset($active);
        }
        unset($db, $runtime);
        if (!$boundedProfile) {
            foreach (V1_FIXTURES as $name => [$script, $schema, $marker]) {
                $active = $name;
                rehearsalRequire(!($GLOBALS['v1RehearsalInterrupted'] ?? false), 'interrupted');
                $db = rehearsalCreate($admin, $schema, $peer, $databases, $accounts);
                $report['checks'][$name] = rehearsalFixture(rehearsalNative($source, $env, $db, $script), $marker);
                unset($active, $db);
                if (($GLOBALS['v1RehearsalInterrupted'] ?? false)) {
                    throw new RehearsalStop('interrupted');
                }
            }
            if ($browser === null) {
                $report['checks']['resumed_payment'] = ['state' => 'unavailable', 'exit' => null, 'ms' => null, 'code' => 'browser_dependencies_required'];
            } else {
                $active = 'resumed_payment';
                $result = rehearsalBrowser($source, $work, $env, $browser);
                $report['checks'][$active] = rehearsalFixture($result,
                    'EXP-044 passed four payment layouts, exact purchase/renewal/recharge, crypto, re-entry and request guards');
                unset($active);
            }
        }
    } catch (Throwable $error) {
        $failure = $error instanceof RehearsalStop ? $error->getMessage() : 'fixture_execution_failed';
        if (isset($active)) {
            $report['checks'][$active] = ['state' => 'failed', 'exit' => null, 'ms' => null, 'code' => $failure];
        }
    } finally {
        if ($timed) {
            rehearsalMark($observation, 'cleanup_started');
        }
        $report['cleanup'] = rehearsalCleanup($admin, $accounts, $databases, $work);
        if ($timed) {
            rehearsalMark($observation, 'cleanup_finished');
        }
    }
    $states = array_column($report['checks'], 'state');
    $report['elapsed_ms'] = round((hrtime(true) - $started) / 1e6, 1);
    $report['status'] = match (true) {
        $failure !== null && $report['identity'] === 'not_checked' => 'rejected',
        $failure !== null || in_array('failed', $states, true) || $report['cleanup']['status'] !== 'complete' => 'failed',
        in_array('not_run', $states, true) || in_array('unavailable', $states, true) => 'incomplete',
        default => 'passed',
    };
    if ($failure !== null) {
        $report['code'] = $failure;
    }
    if ($timed && $report['identity'] === 'matched_commit') {
        rehearsalMark($observation, 'finished');
        unset($observation['_origin_ns']);
        $report['rehearsal_observation'] = $observation;
        require_once $root . '/src/Core/Release/ReleaseReadiness.php';
        $report['rehearsal_observation']['receipt_sha256'] = ReleaseReadiness::rehearsalReceiptDigest($report);
    }
    return $report['status'] === 'passed' ? 0 : ($report['status'] === 'rejected' ? 2 : 1);
}

if (realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

if (array_slice($argv, 1) === ['--help']) {
    echo <<<'HELP'
Disposable V1 rehearsal. Default: read-only plan without DB access.
  php scripts/v1-staging-rehearsal.php [--candidate=SHA]
  php scripts/v1-staging-rehearsal.php --execute --candidate=SHA --schema=faoxima_rel_046_installed_v1_workflow
      --node=/absolute/node --chromium=/absolute/chromium --playwright=/absolute/node_modules
  Add --installed-only to execute the shared installed workflow without the separate suites.
  The empty faoxima_rel_045_v1_staging_rehearsal anchor is also supported.
  Add --installation-only to check just installation and explicit optional setup.
  Add --rollback-only with --schema=faoxima_rel_047_installed_v1_rollback to exercise signed rollback.
  Add --prior-revision=11f3399cb6561b5e3c7787a46c18169b579d884d to verify prior code in a full checkout.
  Add --authenticated-only with --schema=faoxima_rel_048_installed_auth_workflow for the signed login and protected paths.
  Add --journey-rollback with --schema=faoxima_rel_052_installed_journey_rollback for the same-dataset V6 journey.
  Add --journey-rollback --legacy-upgrade with --schema=faoxima_rel_053_v1_journey for the legacy upgrade and V6 recovery.
  Use --release-candidate with --schema=faoxima_rel_054_v1_acceptance to produce the offline acceptance manifest.
  Add --legacy-claims-fixture to also require the empty-ledger regression and atomic claim migration.
  This profile requires the explicit prior revision and observation ID when executing.
  Bind separate authenticated and rollback runs with the same --observation-id=HEX32.
  Pass the authenticated observation receipt_sha256 to rollback as --auth-receipt-sha256=SHA256.
  Execution needs the exact empty loopback anchor and synthetic FAOXIMA_TEST_* credentials.
  Exit 0: plan or every check completed. Exit 1: failure or incomplete. Exit 2: rejected input.

HELP;
    exit(0);
}

$report = ['format' => 'yasb-v1-staging-rehearsal-v2', 'scope' => 'disposable_fixture', 'mode' => 'plan',
    'status' => 'plan', 'candidate' => null, 'identity' => 'not_checked', 'php' => PHP_VERSION,
    'profile' => 'full', 'engine' => null, 'checks' => array_fill_keys(['installation', 'installed_workflow', ...array_keys(V1_FIXTURES), 'resumed_payment'],
        ['state' => 'not_run', 'exit' => null, 'ms' => null, 'code' => 'not_run']),
    'installation' => null, 'installed_workflow' => null,
    'cleanup' => ['status' => 'not_needed', 'databases_removed' => 0, 'accounts_removed' => 0],
    'elapsed_ms' => null];
try {
    $options = rehearsalArgs(array_slice($argv, 1));
    $report['candidate'] = $options['candidate'] ?? null;
    $report['mode'] = $options['execute'] ? 'execute' : 'plan';
    $report['profile'] = $options['installed-only'] ? 'installed_only' : ($options['installation-only'] ? 'installation_only' : 'full');
    if ($options['rollback-only'] || $options['journey-rollback']) {
        $report['format'] = $options['journey-rollback'] ? 'yasb-v1-staging-rehearsal-v6' : 'yasb-v1-staging-rehearsal-v5';
        $report['profile'] = $options['journey-rollback'] ? 'journey_rollback' : 'rollback_only';
        $report['checks']['installed_rollback'] = $report['checks']['installation'];
        $report['installed_rollback'] = null;
        $report['prior_revision_evidence'] = ['requested' => $options['prior-revision'] ?? null, 'state' => 'not_run', 'code' => 'not_run'];
    }
    if ($options['journey-rollback']) {
        $report['authentication'] = $report['installed_journey'] = $report['journey_restore'] = null;
    }
    if ($options['legacy-upgrade']) {
        $report['legacy_upgrade'] = null;
    }
    if ($options['release-candidate']) {
        require_once dirname(__DIR__) . '/src/Core/Release/ReleaseReadiness.php';
        $report['candidate_acceptance'] = ['format' => ReleaseReadiness::CANDIDATE_ACCEPTANCE_FORMAT, 'restored' => null];
    }
    if ($options['legacy-claims-fixture']) {
        $report['legacy_claims_fixture'] = $report['checks']['installation'];
    }
    if ($options['authenticated-only']) {
        $report['format'] = 'yasb-v1-staging-rehearsal-v4';
        $report['profile'] = 'authenticated_only';
        $report['authentication'] = null;
    }
    $root = dirname(__DIR__);
    rehearsalBoundary($root);
    $exit = $options['execute'] ? rehearsalExecute($root, $options, $report) : 0;
} catch (RehearsalStop $error) {
    $report['status'] = 'rejected';
    $report['code'] = $error->getMessage();
    $exit = 2;
}

echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
exit($exit);
