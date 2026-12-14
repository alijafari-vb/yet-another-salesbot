<?php

declare(strict_types=1);

const REL045_ANCHOR = 'faoxima_rel_045_v1_staging_rehearsal';
const REL045_DSN = 'mysql:host=127.0.0.1;dbname=' . REL045_ANCHOR . ';charset=utf8mb4';

function rel045Assert(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function rel045Child(array $command, string $work, array $env, string $input = ''): array
{
    $stdin = tmpfile();
    $stdout = tmpfile();
    $stderr = tmpfile();
    rel045Assert(is_resource($stdin) && is_resource($stdout) && is_resource($stderr), 'Allocate private fixture streams.');
    fwrite($stdin, $input);
    rewind($stdin);
    $process = proc_open($command, [0 => $stdin, 1 => $stdout, 2 => $stderr], $pipes, $work, $env);
    rel045Assert(is_resource($process), 'Start actual CLI.');
    $started = hrtime(true);
    try {
        while (($status = proc_get_status($process))['running']) {
            if (hrtime(true) - $started > 45_000_000_000) {
                proc_terminate($process, 15);
                throw new RuntimeException('Fixture CLI exceeded 45 seconds.');
            }
            usleep(10000);
        }
        rewind($stdout);
        rewind($stderr);
        $bytes = stream_get_contents($stdout, 16385);
        rel045Assert(is_string($bytes) && strlen($bytes) <= 16384 && stream_get_contents($stderr, 1) === '',
            'Expected bounded CLI output and an empty stderr.');
        return [$status['exitcode'], $bytes];
    } finally {
        proc_close($process);
        fclose($stdin);
        fclose($stdout);
        fclose($stderr);
    }
}

function rel045Cli(string $entry, array $arguments, string $work, array $env, int $exit, string $status, ?string $code = null): array
{
    [$observed, $bytes] = rel045Child([PHP_BINARY, $entry, ...$arguments], $work, $env);
    $report = json_decode($bytes, true, 12, JSON_THROW_ON_ERROR);
    rel045Assert($observed === $exit && $report['status'] === $status && ($code === null || ($report['code'] ?? null) === $code)
        && !str_contains($bytes, 'DO_NOT_ECHO') && !str_contains($bytes, $work),
        "Expected $exit/$status/$code, received $observed/" . ($report['status'] ?? '?') . '/' . ($report['code'] ?? '?'));
    return [$report, $bytes];
}

if (PHP_SAPI !== 'cli' || getenv('FAOXIMA_TEST_DSN') !== REL045_DSN) {
    fwrite(STDERR, "Use only the exact empty REL-045 loopback fixture.\n");
    exit(1);
}
$root = dirname(__DIR__, 2);
$entry = "$root/scripts/v1-staging-rehearsal.php";
$work = sys_get_temp_dir() . '/rel045-check-' . bin2hex(random_bytes(6));
rel045Assert(mkdir($work, 0700), 'Create a private fixture directory.');
$env = ['PATH' => '/usr/bin:/bin', 'HOME' => $work];
foreach (['PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $name) {
    $value = getenv($name);
    if ($value !== false) {
        $env[$name] = $value;
    }
}
$admin = null;
$account = null;
$intruder = null;
$testExit = 0;
try {
    [$gitExit, $head] = rel045Child(['/usr/bin/git', '-C', $root, 'rev-parse', '--verify', 'HEAD^{commit}'], $work, $env);
    $head = trim($head);
    rel045Assert($gitExit === 0 && preg_match('/\A[0-9a-f]{40}\z/', $head) === 1, 'Resolve the exact candidate.');
    [$plan] = rel045Cli($entry, [], $work, $env, 0, 'plan');
    rel045Assert($plan['candidate'] === null && $plan['identity'] === 'not_checked'
        && $plan['cleanup']['status'] === 'not_needed' && array_unique(array_column($plan['checks'], 'state')) === ['not_run'],
        'Default plan requires neither credentials nor subprocess checks.');
    rel045Cli($entry, ['--execute'], $work, $env, 2, 'rejected', 'explicit_candidate_and_schema_required');
    rel045Cli($entry, ['--installed-only', '--installation-only'], $work, $env, 2, 'rejected', 'invalid_options');
    rel045Cli($entry, ['--rollback-only', '--installed-only'], $work, $env, 2, 'rejected', 'invalid_options');
    rel045Cli($entry, ['--authenticated-only', '--rollback-only'], $work, $env, 2, 'rejected', 'invalid_options');
    rel045Cli($entry, ['--authenticated-only', '--schema=' . REL045_ANCHOR], $work, $env, 2, 'rejected', 'disposable_schema_required');
    rel045Cli($entry, ['--rollback-only', '--schema=' . REL045_ANCHOR], $work, $env, 2, 'rejected', 'disposable_schema_required');
    rel045Cli($entry, ['--schema=orders'], $work, $env, 2, 'rejected', 'disposable_schema_required');
    rel045Cli($entry, ['--candidate=DO_NOT_ECHO;touch'], $work, $env, 2, 'rejected', 'candidate_sha_required');
    rel045Cli($entry, [], $work, $env + ['FAOXIMA_TEST_DSN' => 'mysql:host=192.0.2.1;dbname=' . REL045_ANCHOR . ';charset=utf8mb4'],
        2, 'rejected', 'disposable_loopback_dsn_required');
    rel045Cli($entry, [], $work, $env + ['FAOXIMA_TEST_PROVIDER_URL' => 'https://example.invalid/DO_NOT_ECHO'],
        2, 'rejected', 'application_environment_override');
    rel045Cli($entry, [], $work, $env + ['DB_HOST' => 'https://example.invalid/DO_NOT_ECHO'],
        2, 'rejected', 'application_environment_override');
    rel045Assert(mkdir("$work/scripts", 0700) && copy($entry, "$work/scripts/v1-staging-rehearsal.php")
        && file_put_contents("$work/config.php", "<?php throw new RuntimeException('DO_NOT_ECHO');\n") !== false,
        'Stage a modified installation config.');
    rel045Cli("$work/scripts/v1-staging-rehearsal.php", [], $work, $env, 2, 'rejected', 'unconfigured_checkout_required');

    $user = getenv('FAOXIMA_TEST_DB_USER');
    $secret = getenv('FAOXIMA_TEST_DB_PASSWORD');
    rel045Assert(is_string($user) && $user !== '' && is_string($secret) && $secret !== '', 'Supply disposable controller credentials.');
    $admin = new PDO(REL045_DSN, $user, $secret, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    rel045Assert($admin->query('SELECT DATABASE()')->fetchColumn() === REL045_ANCHOR
        && $admin->query('SHOW FULL TABLES')->fetchColumn() === false, 'The fixture anchor starts empty.');
    $before = $admin->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN);
    $dbEnv = $env + ['FAOXIMA_TEST_DSN' => REL045_DSN, 'FAOXIMA_TEST_DB_USER' => $user, 'FAOXIMA_TEST_DB_PASSWORD' => $secret];
    $arguments = ['--execute', '--schema=' . REL045_ANCHOR];
    rel045Cli($entry, ['--execute', '--installed-only', '--candidate=' . $head, '--schema=faoxima_rel_046_installed_v1_workflow'],
        $work, $dbEnv, 2, 'rejected', 'disposable_loopback_dsn_required');
    rel045Cli($entry, [...$arguments, '--candidate=' . str_repeat('0', 40), '--installation-only'], $work, $dbEnv,
        2, 'rejected', 'candidate_sha_mismatch');
    rel045Cli($entry, [...$arguments, '--candidate=' . $head, '--node=https://example.invalid/DO_NOT_ECHO'], $work, $dbEnv,
        2, 'rejected', 'invalid_browser_dependency');

    // Give this account CREATE/DROP only in the synthetic prefix. CREATE USER must fail after the database is owned.
    $peer = $admin->query("SELECT SUBSTRING_INDEX(USER(), '@', -1)")->fetchColumn();
    rel045Assert(is_string($peer) && ($peer === 'localhost' || filter_var($peer, FILTER_VALIDATE_IP) !== false), 'Use a literal disposable peer.');
    $name = 'rel045_control_' . bin2hex(random_bytes(4));
    $password = bin2hex(random_bytes(24));
    $principal = "'$name'@" . $admin->quote($peer);
    $admin->exec("CREATE USER $principal IDENTIFIED BY " . $admin->quote($password));
    $account = $principal;
    $grant = str_replace('_', '\\_', REL045_ANCHOR);
    $admin->exec("GRANT SELECT, CREATE, DROP ON `$grant%`.* TO $account");
    $limited = $env + ['FAOXIMA_TEST_DSN' => REL045_DSN, 'FAOXIMA_TEST_DB_USER' => $name, 'FAOXIMA_TEST_DB_PASSWORD' => $password];
    $installOnly = [...$arguments, '--candidate=' . $head, '--installation-only'];
    $guardSchema = REL045_ANCHOR . '_guard_' . bin2hex(random_bytes(3));
    $admin->exec("CREATE DATABASE `$guardSchema` CHARACTER SET utf8mb4");
    $intruder = $guardSchema;
    [$isolated] = rel045Cli($entry, $installOnly, $work, $dbEnv, 1, 'failed', 'unexpected_visible_database');
    rel045Assert($isolated['cleanup']['databases_removed'] === 0 && $isolated['checks']['installation']['state'] === 'not_run',
        'An unexpected visible schema blocks execution before database creation.');
    $admin->exec("DROP DATABASE `$intruder`");
    $intruder = null;
    [$failed] = rel045Cli($entry, $installOnly, $work, $limited, 1, 'failed', 'fixture_execution_failed');
    rel045Assert($failed['checks']['installation']['state'] === 'failed'
        && $failed['cleanup'] === ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 0]
        && $admin->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN) === $before,
        'Successful CREATE followed by permissions failure cleans up only the owned database.');
    $admin->exec("DROP USER $account");
    $account = null;

    [$native, $bytes] = rel045Cli($entry, $installOnly, $work, $dbEnv, 1, 'incomplete');
    rel045Assert($native['identity'] === 'matched_commit' && $native['candidate'] === $head
        && $native['format'] === 'yasb-v1-staging-rehearsal-v2' && $native['profile'] === 'installation_only'
        && $native['checks']['installed_workflow']['state'] === 'not_run' && $native['installed_workflow'] === null
        && $native['checks']['installation']['state'] === 'passed' && $native['checks']['resumed_payment']['state'] === 'not_run'
        && $native['installation'] === ['profiles' => [89, 92, 93, 94], 'financial_parity' => true, 'pending_claims' => 5, 'pending_renames' => 2]
        && $native['cleanup'] === ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 1]
        && $admin->query('SHOW DATABASES')->fetchAll(PDO::FETCH_COLUMN) === $before,
        'Installation-only has real native evidence, verified cleanup and an explicit incomplete overall result.');
    [$exit, $offlineBytes] = rel045Child([PHP_BINARY, "$root/scripts/release-readiness.php", '--operator-checklist', '--staging-rehearsal-stdin'],
        $work, $env, $bytes);
    $offline = json_decode($offlineBytes, true, 12, JSON_THROW_ON_ERROR);
    $checklist = $offline['operator_checklist'];
    rel045Assert($exit === 1 && $checklist['target']['inspection'] === 'not_attempted'
        && $checklist['target']['owner_approval']['status'] === 'not_recorded'
        && $checklist['supplied_staging_rehearsal']['candidate'] === $head
        && $checklist['supplied_staging_rehearsal']['status'] === 'incomplete'
        && $checklist['supplied_staging_rehearsal']['profile'] === 'installation_only'
        && $checklist['supplied_staging_rehearsal']['installed_workflow'] === null
        && $checklist['supplied_staging_rehearsal']['provenance'] === 'unverified_operator_input',
        'Actual disposable evidence appears in offline readiness without attesting target or owner.');
    echo 'REL-045 ', json_encode(['candidate' => $head, 'php' => PHP_VERSION, 'engine' => $native['engine'],
        'installation' => $native['installation'], 'rehearsal_ms' => $native['elapsed_ms'], 'full_rehearsal' => 'not_run',
        'cleanup' => $native['cleanup']['status'], 'controls' => ['default_plan', 'wrong_schema', 'wrong_candidate', 'non_loopback',
            'modified_config', 'unsafe_options', 'unexpected_schema', 'partial_provision_cleanup', 'offline_unverified_evidence']], JSON_THROW_ON_ERROR), PHP_EOL;
} catch (PDOException $error) {
    fwrite(STDERR, 'REL-045 fixture database code ' . (int) ($error->errorInfo[1] ?? 0) . ' at fixture line ' . $error->getLine() . PHP_EOL);
    $testExit = 1;
} catch (RuntimeException $error) {
    fwrite(STDERR, 'REL-045 ' . $error->getMessage() . PHP_EOL);
    $testExit = 1;
} finally {
    if ($account !== null) {
        $admin->exec("DROP USER $account");
    }
    if ($intruder !== null) {
        $admin->exec("DROP DATABASE `$intruder`");
    }
    foreach (["$work/scripts/v1-staging-rehearsal.php", "$work/config.php"] as $path) {
        if (is_file($path)) {
            unlink($path);
        }
    }
    if (is_dir("$work/scripts")) {
        rmdir("$work/scripts");
    }
    rmdir($work);
}
exit($testExit);
