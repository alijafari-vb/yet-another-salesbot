<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;

const REL013_ANCHOR = 'faoxima_rel_013_cli_backup_restore';
const REL013_TIMEOUT = '/usr/bin/timeout';

function requireRel013(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function startRel013(array $command, array $env, string $stdin, string $stdout, string $stderr)
{
    $process = proc_open($command, [
        0 => ['file', $stdin, 'r'],
        1 => ['file', $stdout, 'w'],
        2 => ['file', $stderr, 'w'],
    ], $pipes, null, $env);
    requireRel013(is_resource($process), 'Cannot start the fixture subprocess');
    return $process;
}

function waitRel013($process, float $deadline): int
{
    do {
        $status = proc_get_status($process);
        if (!$status['running']) {
            $closeCode = proc_close($process);
            return $status['exitcode'] >= 0 ? $status['exitcode'] : $closeCode;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);

    proc_terminate($process, 9);
    proc_close($process);
    return 124;
}

function toolVersionRel013(string $binary, array $env, string $work): string
{
    $process = startRel013([REL013_TIMEOUT, '-k', '1s', '3s', $binary, '--no-defaults', '--version'],
        $env, '/dev/null', "$work/version.out", "$work/version.err");
    requireRel013(waitRel013($process, microtime(true) + 5) === 0, 'Cannot run the configured CLI version probe');
    $version = trim((string) file_get_contents("$work/version.out"));
    requireRel013($version !== '', 'Configured CLI version probe produced no output');
    return $version;
}

function dumpWaitingForWriterRel013(PDO $observer, string $source, float $deadline): ?string
{
    do {
        foreach ($observer->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $session) {
            $info = (string) $session['Info'];
            $state = $session['State'] ?? '';
            if ($session['db'] === $source && str_starts_with(strtoupper($info), 'LOCK TABLES ')
                && str_contains($info, 'a_fixture_parent') && str_contains($info, 'b_fixture_child')
                && in_array($state, ['Waiting for table metadata lock', 'Waiting for table level lock'], true)) {
                return $state;
            }
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    return null;
}

function restoredRowsRel013(PDO $pdo): array
{
    $rows = $pdo->query('SELECT p.id AS parent_id, p.generation AS parent_generation, CAST(p.total AS CHAR) AS total,
        c.id AS child_id, c.generation AS child_generation, HEX(c.payload) AS payload
        FROM a_fixture_parent p JOIN b_fixture_child c ON c.parent_id = p.id')->fetchAll(PDO::FETCH_ASSOC);
    requireRel013(count($rows) === 1, 'Expected one joined fixture row');
    return array_map('strval', $rows[0]);
}

if (PHP_SAPI !== 'cli') {
    exit(2);
}
if ($argc === 1) {
    echo "REL-013 SKIPPED native CLI. Opt in with --require-cli and explicit disposable fixture tools and DSN.\n";
    exit(0);
}
if ($argc !== 2 || $argv[1] !== '--require-cli') {
    fwrite(STDERR, "Usage: php scripts/tests/rel-013-cli-backup-restore.php --require-cli\n");
    exit(2);
}
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
$user = getenv('FAOXIMA_TEST_DB_USER');
$dumpBinary = realpath(getenv('FAOXIMA_REL013_DUMP_BIN') ?: '');
$restoreBinary = realpath(getenv('FAOXIMA_REL013_RESTORE_BIN') ?: '');
if (preg_match('/\Amysql:host=127\.0\.0\.1;port=([0-9]{1,5});dbname=' . REL013_ANCHOR . ';charset=utf8mb4\z/', $dsn, $match) !== 1
    || (int) $match[1] < 1 || (int) $match[1] > 65535 || $user === false || $user === ''
    || $dumpBinary === false || !is_file($dumpBinary) || !is_executable($dumpBinary)
    || $restoreBinary === false || !is_file($restoreBinary) || !is_executable($restoreBinary)
    || !is_executable(REL013_TIMEOUT) || !function_exists('proc_open') || !function_exists('exec')) {
    fwrite(STDERR, "REL-013 INCONCLUSIVE: explicit loopback port, disposable empty anchor, native tool paths and subprocess support are required.\n");
    exit(2);
}

$port = (int) $match[1];
$password = getenv('FAOXIMA_TEST_DB_PASSWORD');
$password = $password === false ? '' : $password;
$anchor = null;
$work = null;
$writer = null;
$process = null;
$created = [];
$failures = [];
$exit = 0;
$stage = 'anchor connection';
$started = microtime(true);
try {
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 4,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => 'SET SESSION innodb_lock_wait_timeout = 4, SESSION lock_wait_timeout = 4',
    ];
    $anchor = new PDO($dsn, $user, $password, $options);
    requireRel013($anchor->query('SELECT DATABASE()')->fetchColumn() === REL013_ANCHOR, 'Unexpected fixture anchor');
    requireRel013($anchor->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor must be empty');
    requireRel013((int) $anchor->query('SELECT @@port')->fetchColumn() === $port, 'Unexpected server port');
    printf("REL-013 PHP %s / SQL server %s\n", PHP_VERSION, $anchor->query('SELECT VERSION()')->fetchColumn());

    $stage = 'private CLI environment';
    $suffix = bin2hex(random_bytes(6));
    $tmp = realpath(sys_get_temp_dir());
    requireRel013($tmp !== false, 'Cannot resolve the temporary directory');
    $private = "$tmp/rel-013-$suffix";
    requireRel013(mkdir($private, 0700), 'Cannot allocate the fixture directory');
    $work = $private;
    $env = [
        'HOME' => $work,
        'TMPDIR' => $work,
        'PATH' => "$work:/usr/bin:/bin",
        'MYSQL_TEST_LOGIN_FILE' => "$work/no-login-file.cnf",
        'LC_ALL' => 'C',
        'FAOXIMA_TEST_DB_USER' => $user,
        'FAOXIMA_TEST_DB_PASSWORD' => $password,
    ];
    foreach (['LD_LIBRARY_PATH', 'PHPRC', 'PHP_INI_SCAN_DIR'] as $name) {
        $value = getenv($name);
        if ($value !== false) {
            $env[$name] = $value;
        }
    }
    printf("dump tool %s\nrestore tool %s\n", toolVersionRel013($dumpBinary, $env, $work),
        toolVersionRel013($restoreBinary, $env, $work));
    // The production helper resolves mysqldump on PATH. Add only fixture transport,
    // option-file isolation and a per-process time limit before forwarding its flags.
    $attemptLog = "$work/dump-attempts";
    $shim = "#!/bin/sh\n" . "printf '%s\\n' attempt >> " . escapeshellarg($attemptLog) . "\n"
        . 'exec ' . REL013_TIMEOUT . ' -k 1s 7s ' . escapeshellarg($dumpBinary)
        . " --no-defaults --protocol=TCP --port=$port \"\$@\"\n";
    requireRel013(file_put_contents("$work/mysqldump", $shim) === strlen($shim)
        && chmod("$work/mysqldump", 0700), 'Cannot install the fixture mysqldump launcher');

    $stage = 'fixture seed';
    $prefix = REL013_ANCHOR . '_' . $suffix;
    $source = $prefix . '_src';
    $anchor->exec("CREATE DATABASE `$source` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created[] = $source;
    $writer = new PDO($dsn, $user, $password, $options);
    $writer->exec("USE `$source`");
    $writer->exec('CREATE TABLE a_fixture_parent (id INT PRIMARY KEY, generation INT NOT NULL,
        total DECIMAL(30,8) NOT NULL) ENGINE=InnoDB');
    $writer->exec('CREATE TABLE b_fixture_child (id INT PRIMARY KEY, generation INT NOT NULL,
        parent_id INT NOT NULL, payload VARBINARY(14) NOT NULL,
        CONSTRAINT fk_rel013_parent FOREIGN KEY (parent_id) REFERENCES a_fixture_parent (id)) ENGINE=InnoDB');
    $writer->exec("INSERT INTO a_fixture_parent VALUES (1, 41, '1234567890123456789012.12000001')");
    $writer->exec("INSERT INTO b_fixture_child VALUES (1, 41, 1, UNHEX('0001273B5C0A0D1A7F80FF'))");
    $initial = ['parent_id' => '1', 'parent_generation' => '41', 'total' => '1234567890123456789012.12000001',
        'child_id' => '1', 'child_generation' => '41', 'payload' => '0001273B5C0A0D1A7F80FF'];
    requireRel013(restoredRowsRel013($writer) === $initial, 'Fixture rows differ from their literal values');

    $worker = <<<'PHP'
require $argv[1];
Faoxima\Core\Bootstrap\Autoloader::register();
$result = Faoxima\Cron\Backup\BackupRuntime::runMysqldumpWithFallback(
    '127.0.0.1', getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'),
    $argv[2], $argv[3], $argv[4], (float) $argv[5]
);
printf("%d\n", $result['return_var']);
exit($result['success'] ? 0 : 1);
PHP;
    $autoload = __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
    foreach (['quiescent', 'concurrent'] as $scenario) {
        $target = $prefix . '_' . $scenario;
        $stage = "$scenario target allocation";
        $anchor->exec("CREATE DATABASE `$target` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $created[] = $target;
        $anchor->exec("USE `$target`");
        requireRel013($anchor->query('SELECT DATABASE()')->fetchColumn() === $target, 'Unexpected restore target');
        requireRel013($anchor->query('SHOW FULL TABLES')->fetchColumn() === false, 'Restore target must start empty');

        $expected = $initial;
        if ($scenario === 'concurrent') {
            $writer->beginTransaction();
            requireRel013($writer->exec('UPDATE a_fixture_parent SET generation = 42 WHERE id = 1') === 1
                && $writer->exec('UPDATE b_fixture_child SET generation = 42 WHERE id = 1') === 1, 'Writer did not change both rows');
            $expected['parent_generation'] = '42';
            $expected['child_generation'] = '42';
        }
        $stage = "$scenario native dump";
        $sql = "$work/dump.sql";
        requireRel013(file_put_contents($attemptLog, '') === 0, 'Cannot initialize the native attempt count');
        $deadline = microtime(true) + 10;
        $process = startRel013([PHP_BINARY, '-r', $worker, $autoload, $source, $sql, "$work/dump.err", (string) $deadline],
            $env, '/dev/null', "$work/worker.out", "$work/worker.err");
        $waitState = null;
        if ($scenario === 'concurrent') {
            $waitState = dumpWaitingForWriterRel013($anchor, $source, microtime(true) + 3);
            $writer->commit();
            requireRel013(restoredRowsRel013($writer) === $expected, 'Writer did not commit the expected rows');
        }
        $workerExit = waitRel013($process, $deadline + 2);
        $process = null;
        $nativeExit = trim((string) file_get_contents("$work/worker.out"));
        requireRel013($workerExit === 0 && $nativeExit === '0' && is_file($sql) && filesize($sql) > 0,
            sprintf('Native dump failed (worker exit %d, native exit %s)', $workerExit, preg_match('/\A-?\d+\z/', $nativeExit) ? $nativeExit : 'unavailable'));
        $attempts = substr_count((string) file_get_contents($attemptLog), "\n");
        requireRel013($attempts > 0, 'The fixture launcher did not observe a native invocation');
        if ($scenario === 'concurrent') {
            requireRel013($waitState !== null, 'Did not observe the native LOCK TABLES wait before the writer committed');
            printf("concurrent native LOCK TABLES state=%s before writer commit\n", $waitState);
        }

        $stage = "$scenario native restore";
        $restoreEnv = $env;
        $restoreEnv['MYSQL_PWD'] = $password;
        $process = startRel013([REL013_TIMEOUT, '-k', '1s', '7s', $restoreBinary, '--no-defaults',
            '--protocol=TCP', '--host=127.0.0.1', "--port=$port", "--user=$user", '--default-character-set=utf8mb4', "--database=$target"],
            $restoreEnv, $sql, "$work/restore.out", "$work/restore.err");
        $restoreExit = waitRel013($process, microtime(true) + 9);
        $process = null;
        requireRel013($restoreExit === 0, "Native restore failed (exit $restoreExit)");
        $actual = restoredRowsRel013($anchor);
        printf("%s native_attempts=%d dump_exit=%s restore_exit=%d parent=%s child=%s\n",
            $scenario, $attempts, $nativeExit, $restoreExit, $actual['parent_generation'], $actual['child_generation']);
        if ($actual !== $expected) {
            $exit = 1;
            throw new RuntimeException('Restored generations or fixture values differ from the expected committed state');
        }
        requireRel013((int) $anchor->query('SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
            WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = \'b_fixture_child\'
              AND REFERENCED_TABLE_NAME = \'a_fixture_parent\'')->fetchColumn() === 1, 'Restore did not preserve the foreign key');
    }
} catch (PDOException $error) {
    $failures[] = sprintf('%s failed (SQLSTATE %s, driver %s)', $stage, $error->errorInfo[0] ?? $error->getCode(), $error->errorInfo[1] ?? 'unknown');
} catch (Throwable $error) {
    $failures[] = "$stage: " . $error->getMessage();
} finally {
    // Disconnecting the owned writer also releases its locks before waiting for the CLI.
    $writer = null;
    if (is_resource($process)) {
        waitRel013($process, microtime(true) + 12);
    }
    foreach (array_reverse($created) as $schema) {
        try {
            $anchor->exec("DROP DATABASE `$schema`");
        } catch (PDOException) {
            $failures[] = "Cleanup failed for $schema";
        }
    }
    if ($work !== null) {
        foreach (new FilesystemIterator($work) as $file) {
            if (!unlink($file->getPathname())) {
                $failures[] = 'Cannot remove a temporary fixture file';
            }
        }
        if (!rmdir($work)) {
            $failures[] = 'Cannot remove the private fixture directory';
        }
    }
}

if ($failures !== []) {
    $outcome = $exit === 1 ? 'RESTORE MISMATCH' : 'INCONCLUSIVE';
    fwrite(STDERR, "REL-013 $outcome: " . implode('. ', $failures) . "\n");
    exit($exit === 1 ? 1 : 2);
}
printf("REL-013 native CLI restore passed both schedules (%.3f s)\n", microtime(true) - $started);
