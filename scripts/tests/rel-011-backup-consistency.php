<?php

declare(strict_types=1);

namespace Faoxima\Cron\Backup;

use Closure;
use Faoxima\Core\Bootstrap\Autoloader;
use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Throwable;

const REL011_ANCHOR = 'faoxima_rel_011_backup_consistency';
const REL011_PARENT = 'a_fixture_parent';
const REL011_CHILD = 'b_fixture_child';

// Override only BackupRuntime's clock so deadline tests need no sleeps or timing races.
function microtime(bool $asFloat = false): string|float
{
    return $asFloat ? ($GLOBALS['rel012Now'] ?? \microtime(true)) : \microtime();
}

final class Rel011DumpReader extends PDO
{
    public array $reads = [];
    public ?Closure $beforeTableRead = null;
    public ?Throwable $hookFailure = null;
    public ?float $timeAfterRollback = null;

    public function rollBack(): bool
    {
        $rolledBack = parent::rollBack();
        if ($rolledBack && $this->timeAfterRollback !== null) {
            $GLOBALS['rel012Now'] = $this->timeAfterRollback;
        }
        return $rolledBack;
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        foreach ([REL011_PARENT, REL011_CHILD] as $table) {
            if ($query !== "SELECT * FROM `$table`") {
                continue;
            }
            if ($this->beforeTableRead !== null) {
                try {
                    ($this->beforeTableRead)(count($this->reads));
                } catch (Throwable $error) {
                    $this->hookFailure = $error;
                    throw $error;
                }
            }
            $this->reads[] = $table;
            break;
        }

        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

function requireRel011(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function generationsRel011(PDO $pdo): array
{
    $generations = [];
    foreach ([REL011_PARENT, REL011_CHILD] as $table) {
        $rows = $pdo->query("SELECT generation FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
        requireRel011(count($rows) === 1, "Expected exactly one row in $table");
        $generations[$table] = (int) $rows[0];
    }
    return $generations;
}

function writeGenerationsRel011(PDO $writer, int $generation): void
{
    $writer->beginTransaction();
    try {
        foreach ([REL011_PARENT, REL011_CHILD] as $table) {
            requireRel011($writer->exec("UPDATE `$table` SET generation = $generation WHERE id = 1") === 1, "Writer did not change $table");
        }
        $writer->commit();
    } finally {
        if ($writer->inTransaction()) {
            $writer->rollBack();
        }
    }
}

function sessionRel012(PDO $pdo): array
{
    return $pdo->query("SHOW SESSION VARIABLES WHERE Variable_name IN
        ('autocommit', 'transaction_isolation', 'tx_isolation', 'transaction_read_only', 'tx_read_only')")
        ->fetchAll(PDO::FETCH_KEY_PAIR);
}

function assertIdleRel012(PDO $pdo, array $session): void
{
    requireRel011(!$pdo->inTransaction(), 'Fallback left an active transaction');
    requireRel011(sessionRel012($pdo) === $session, 'Fallback changed session transaction settings');
}

if (PHP_SAPI !== 'cli') {
    exit(2);
}
if ($argc > 2 || ($argc === 2 && $argv[1] !== '--assert-consistent')) {
    fwrite(STDERR, "Usage: php scripts/tests/rel-011-backup-consistency.php [--assert-consistent]\n");
    exit(2);
}
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
$user = getenv('FAOXIMA_TEST_DB_USER');
if (preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . REL011_ANCHOR . ';charset=utf8mb4\z/D', $dsn, $match) !== 1
    || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
    || $user === false || $user === '') {
    fwrite(STDERR, "REL-011 INCONCLUSIVE: configure a disposable loopback test server and empty " . REL011_ANCHOR . " schema.\n");
    exit(2);
}

require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

$started = hrtime(true);
$anchor = null;
$work = null;
$created = [];
$files = [];
$failure = null;
$cleanupFailures = [];
$stage = 'anchor connection';
$invariantFailed = false;
try {
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    $password = $password === false ? '' : $password;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 4,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => true,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => 'SET SESSION innodb_lock_wait_timeout = 3, SESSION lock_wait_timeout = 3',
    ];
    $anchor = new PDO($dsn, $user, $password, $options);
    requireRel011($anchor->query('SELECT DATABASE()')->fetchColumn() === REL011_ANCHOR, 'Unexpected fixture anchor');
    requireRel011($anchor->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor must be empty');
    printf("REL-012 PHP %s / SQL server %s\n", PHP_VERSION, $anchor->query('SELECT VERSION()')->fetchColumn());

    $stage = 'fixture allocation';
    $suffix = bin2hex(random_bytes(6));
    $prefix = REL011_ANCHOR . '_' . $suffix;
    $source = $prefix . '_src';
    $temp = realpath(sys_get_temp_dir());
    requireRel011($temp !== false, 'Cannot resolve the temporary directory');
    $private = $temp . '/rel-011-' . $suffix;
    requireRel011(mkdir($private, 0700), 'Cannot allocate a private fixture directory');
    $work = $private;
    $logFilePath = $work . '/backup.log';
    $files[] = $logFilePath;
    $anchor->exec("CREATE DATABASE `$source` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    $created[] = $source;

    $stage = 'fixture seed';
    $writer = new PDO($dsn, $user, $password, $options);
    $writer->exec("USE `$source`");
    $writerId = $writer->query('SELECT CONNECTION_ID()')->fetchColumn();
    $writer->exec('CREATE TABLE a_fixture_parent (id INT PRIMARY KEY, generation INT NOT NULL) ENGINE=InnoDB');
    $writer->exec('CREATE TABLE b_fixture_child (
        id INT PRIMARY KEY,
        parent_id INT NOT NULL,
        generation INT NOT NULL,
        CONSTRAINT fk_fixture_parent FOREIGN KEY (parent_id) REFERENCES a_fixture_parent (id)
    ) ENGINE=InnoDB');
    $writer->exec('INSERT INTO a_fixture_parent VALUES (1, 41)');
    $writer->exec('INSERT INTO b_fixture_child VALUES (1, 1, 41)');
    $before = [REL011_PARENT => 41, REL011_CHILD => 41];
    $after = [REL011_PARENT => 42, REL011_CHILD => 42];

    $restoreOptions = $options;
    $restoreOptions[PDO::ATTR_EMULATE_PREPARES] = true;
    $restoreOptions[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = true;
    foreach (['quiescent', 'concurrent'] as $scenario) {
        $stage = "$scenario setup";
        $target = $prefix . '_' . $scenario;
        $anchor->exec("CREATE DATABASE `$target` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $created[] = $target;
        requireRel011(generationsRel011($writer) === $before, 'Source differs from initial committed generations');
        $reader = new Rel011DumpReader($dsn, $user, $password, $options);
        $reader->exec("USE `$source`");
        $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $session = sessionRel012($reader);
        requireRel011($reader->query('SELECT CONNECTION_ID()')->fetchColumn() !== $writerId, 'Writer and reader must use separate server sessions');
        requireRel011((int) $reader->query('SELECT @@session.autocommit')->fetchColumn() === 1 && !$reader->inTransaction(), 'Reader must start in autocommit');

        $expected = $before;
        $commits = 0;
        if ($scenario === 'concurrent') {
            $control = new PDO($dsn, $user, $password, $options);
            $control->exec("USE `$source`");
            $control->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $control->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            requireRel011($control->inTransaction() && generationsRel011($control) === $before, 'Explicit snapshot control did not read initial generations');
            $reader->beforeTableRead = static function (int $reads) use ($reader, $writer, &$commits): void {
                requireRel011($reader->inTransaction(), 'Fallback did not own a snapshot during a table read');
                if ($reads === 0) {
                    // This is a no-op even if erroneously writable. The engine must reject it.
                    try {
                        $reader->exec('UPDATE a_fixture_parent SET generation = generation WHERE id = 1');
                    } catch (PDOException $error) {
                        requireRel011((int) ($error->errorInfo[1] ?? 0) === 1792, 'Expected a server read-only error');
                        return;
                    }
                    throw new RuntimeException('Fallback transaction permits writes');
                }
                if ($reads === 1) {
                    // The first table has been read. Commit on the independent writer session
                    // before sending the second real SELECT from the fallback.
                    writeGenerationsRel011($writer, 42);
                    $commits++;
                }
            };
        }

        $stage = "$scenario dump";
        $sqlPath = "$work/$scenario.sql";
        $files[] = $sqlPath;
        $dumped = BackupRuntime::createSqlDump($reader, $source, $sqlPath, microtime(true) + 8);
        if ($reader->hookFailure !== null) {
            throw $reader->hookFailure;
        }
        requireRel011($dumped, 'BackupRuntime failed to write the SQL dump');
        assertIdleRel012($reader, $session);
        $reads = $reader->reads;
        $reader->beforeTableRead = null;
        requireRel011($reads === [REL011_PARENT, REL011_CHILD] || $reads === [REL011_CHILD, REL011_PARENT], 'Did not observe two distinct fixture reads');
        requireRel011($commits === ($scenario === 'quiescent' ? 0 : 1), 'Did not observe the required number of intervening commits');
        requireRel011(generationsRel011($writer) === ($commits === 0 ? $before : $after), 'Source does not match the final committed generations');

        if ($scenario === 'concurrent') {
            $expected = generationsRel011($control);
            $control->rollBack();
            $control = null;
            requireRel011($expected === $before, 'Explicit snapshot control drifted after the writer committed');
            printf("explicit snapshot control parent=%d child=%d\n", $expected[REL011_PARENT], $expected[REL011_CHILD]);
        }

        $stage = "$scenario restore";
        $restore = new PDO($dsn, $user, $password, $restoreOptions);
        $restore->exec("USE `$target`");
        requireRel011($restore->query('SELECT DATABASE()')->fetchColumn() === $target, 'Unexpected restore target');
        requireRel011($restore->query('SHOW FULL TABLES')->fetchColumn() === false, 'Restore target must start empty');
        $sql = file_get_contents($sqlPath);
        requireRel011(is_string($sql) && $sql !== '', 'Cannot read the dump for restore');
        $import = $restore->query($sql);
        while ($import->nextRowset()) {
        }
        $import->closeCursor();
        requireRel011((int) $restore->query('SELECT @@session.foreign_key_checks')->fetchColumn() === 1, 'Import left foreign-key checks disabled');
        $restored = generationsRel011($restore);
        $restore = null;
        printf("%s reads=%s commits_between=%d restored_parent=%d restored_child=%d\n",
            $scenario, implode(',', $reads), $commits, $restored[REL011_PARENT], $restored[REL011_CHILD]);

        if ($restored !== $expected) {
            $invariantFailed = true;
            throw new RuntimeException('Restore does not match the initial committed generations');
        }
    }

    $stage = 'caller-owned transaction';
    $files[] = $callerPath = "$work/caller.sql";
    $reader->beginTransaction();
    requireRel011(generationsRel011($reader) === $after, 'Next caller transaction did not see the current generation');
    writeGenerationsRel011($writer, 43);
    $committed = [REL011_PARENT => 43, REL011_CHILD => 43];
    requireRel011(generationsRel011($reader) === $committed, 'Snapshot isolation leaked into the next READ COMMITTED transaction');
    $reader->exec('UPDATE a_fixture_parent SET generation = 99 WHERE id = 1');
    requireRel011(!BackupRuntime::createSqlDump($reader, $source, $callerPath, microtime(true) + 8), 'Fallback must refuse a caller-owned transaction');
    requireRel011(!file_exists($callerPath) && $reader->inTransaction(), 'Fallback left a file or ended the caller transaction');
    requireRel011(generationsRel011($reader)[REL011_PARENT] === 99 && generationsRel011($writer) === $committed, 'Fallback committed or rolled back caller-owned data');
    $reader->rollBack();
    assertIdleRel012($reader, $session);
    echo "caller session kept READ COMMITTED and caller-owned transaction stayed active\n";

    $stage = 'SQL error after snapshot start';
    $files[] = $errorPath = "$work/error.sql";
    $reader->reads = [];
    $reader->beforeTableRead = static function () use ($reader): void {
        requireRel011($reader->inTransaction(), 'SQL fault must be injected into an active snapshot');
        $reader->query('SELECT * FROM rel012_missing_fixture_table');
    };
    requireRel011(!BackupRuntime::createSqlDump($reader, $source, $errorPath, microtime(true) + 8), 'An SQL error did not fail the dump');
    requireRel011($reader->hookFailure instanceof PDOException && (int) ($reader->hookFailure->errorInfo[1] ?? 0) === 1146, 'Did not inject a missing-table SQL error');
    requireRel011(!file_exists($errorPath), 'SQL error left a partial dump');
    assertIdleRel012($reader, $session);
    echo "SQL error rolled back snapshot and removed partial dump\n";

    $stage = 'deadline cleanup';
    $files[] = $deadlinePath = "$work/deadline.sql";
    $reader->reads = [];
    $reader->hookFailure = null;
    $deadline = \microtime(true) + 8;
    $reader->beforeTableRead = static function () use ($reader, $deadline): void {
        requireRel011($reader->inTransaction(), 'Deadline must expire while the snapshot is active');
        $GLOBALS['rel012Now'] = $deadline;
    };
    try {
        requireRel011(!BackupRuntime::createSqlDump($reader, $source, $deadlinePath, $deadline), 'An expired deadline did not fail the dump');
    } finally {
        unset($GLOBALS['rel012Now']);
    }
    requireRel011($reader->reads !== [] && $reader->hookFailure === null, 'Did not expire the deadline inside the dump');
    requireRel011(!file_exists($deadlinePath), 'Expired deadline left a partial dump');
    assertIdleRel012($reader, $session);
    $reader->beforeTableRead = null;
    requireRel011(!BackupRuntime::createSqlDump($reader, $source, $deadlinePath, microtime(true) - 1), 'An already expired deadline started a dump');
    requireRel011(!file_exists($deadlinePath), 'Already expired deadline left a dump file');
    assertIdleRel012($reader, $session);
    echo "deadline before and during dump left no snapshot or partial file\n";

    $stage = 'deadline during successful snapshot rollback';
    $files[] = $lateRollbackPath = "$work/late-rollback.sql";
    $GLOBALS['rel012Now'] = 99.0;
    $reader->timeAfterRollback = 101.0;
    try {
        $dumped = BackupRuntime::createSqlDump($reader, $source, $lateRollbackPath, 100.0);
        requireRel011(microtime(true) === 101.0, 'Fixture did not cross the deadline during a successful server rollback');
    } finally {
        $reader->timeAfterRollback = null;
        unset($GLOBALS['rel012Now']);
    }
    assertIdleRel012($reader, $session);
    $fileRemained = file_exists($lateRollbackPath);
    requireRel011(!$dumped && !$fileRemained, sprintf('Late rollback: dump returned %s, file %s',
        $dumped ? 'true' : 'false', $fileRemained ? 'present' : 'absent'));
    echo "deadline during successful rollback rejected the SQL dump\n";
} catch (PDOException $error) {
    $failure = sprintf('%s failed (SQLSTATE %s, driver %s)', $stage, $error->errorInfo[0] ?? $error->getCode(), $error->errorInfo[1] ?? 'unknown');
} catch (Throwable $error) {
    $failure = $stage . ': ' . $error->getMessage();
} finally {
    if (isset($reader)) {
        $reader->beforeTableRead = null;
    }
    unset($reader, $writer, $control, $restore, $import);
    foreach (array_reverse($created) as $schema) {
        try {
            $anchor->exec("DROP DATABASE `$schema`");
        } catch (PDOException) {
            $cleanupFailures[] = $schema;
        }
    }
    foreach ($files as $file) {
        if (is_file($file) && !unlink($file)) {
            $cleanupFailures[] = basename($file);
        }
    }
    if ($work !== null && !rmdir($work)) {
        $cleanupFailures[] = 'private fixture directory';
    }
}

if ($cleanupFailures !== []) {
    $failure = trim(($failure ?? '') . ' Cleanup failed: ' . implode(', ', $cleanupFailures));
}
if ($failure !== null) {
    $outcome = $invariantFailed ? 'INCONSISTENT' : 'FAILED';
    fwrite(STDERR, "REL-012 $outcome: $failure\n");
    exit($invariantFailed ? 1 : 2);
}
printf("REL-012 coherent restore and cleanup passed (%.3f s)\n", (hrtime(true) - $started) / 1e9);
