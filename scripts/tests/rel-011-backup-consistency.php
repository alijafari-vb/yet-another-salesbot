<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupRuntime;

const REL011_ANCHOR = 'faoxima_rel_011_backup_consistency';
const REL011_PARENT = 'a_fixture_parent';
const REL011_CHILD = 'b_fixture_child';

final class Rel011DumpReader extends PDO
{
    public array $reads = [];
    public ?Closure $betweenReads = null;
    public ?Throwable $writerFailure = null;

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        foreach ([REL011_PARENT, REL011_CHILD] as $table) {
            if ($query !== "SELECT * FROM `$table`") {
                continue;
            }
            if (count($this->reads) === 1 && $this->betweenReads !== null) {
                // The dump finished iterating the first table. Commit on the other server session
                // before issuing the next real SELECT on the dump session.
                try {
                    ($this->betweenReads)();
                } catch (Throwable $error) {
                    $this->writerFailure = $error;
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

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$mode = $argv[1] ?? '';
if ($argc > 2 || !in_array($mode, ['', '--assert-consistent'], true)) {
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
$inconsistent = false;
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
    printf("REL-011 PHP %s / SQL server %s\n", PHP_VERSION, $anchor->query('SELECT VERSION()')->fetchColumn());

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
    foreach (['quiescent', 'snapshot', 'autocommit'] as $scenario) {
        $stage = "$scenario setup";
        $target = $prefix . '_' . $scenario;
        $anchor->exec("CREATE DATABASE `$target` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $created[] = $target;
        if ($scenario === 'autocommit') {
            writeGenerationsRel011($writer, 41);
        }
        requireRel011(generationsRel011($writer) === $before, 'Source differs from initial committed generations');
        $reader = new Rel011DumpReader($dsn, $user, $password, $options);
        $reader->exec("USE `$source`");
        $reader->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        requireRel011($reader->query('SELECT CONNECTION_ID()')->fetchColumn() !== $writerId, 'Writer and reader must use separate server sessions');
        requireRel011((int) $reader->query('SELECT @@session.autocommit')->fetchColumn() === 1 && !$reader->inTransaction(), 'Reader must start in autocommit');
        if ($scenario === 'snapshot') {
            $reader->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
            requireRel011($reader->inTransaction(), 'Snapshot control did not start a transaction');
        }
        $commits = 0;
        if ($scenario !== 'quiescent') {
            $reader->betweenReads = static function () use ($writer, &$commits): void {
                writeGenerationsRel011($writer, 42);
                $commits++;
            };
        }

        $stage = "$scenario dump";
        $sqlPath = "$work/$scenario.sql";
        $files[] = $sqlPath;
        try {
            $dumped = BackupRuntime::createSqlDump($reader, $source, $sqlPath, microtime(true) + 8);
            if ($reader->writerFailure !== null) {
                throw $reader->writerFailure;
            }
            requireRel011($dumped, 'BackupRuntime failed to write the SQL dump');
        } finally {
            if ($reader->inTransaction()) {
                $reader->rollBack();
            }
        }
        $reads = $reader->reads;
        $reader = null;
        requireRel011($reads === [REL011_PARENT, REL011_CHILD] || $reads === [REL011_CHILD, REL011_PARENT], 'Did not observe two distinct fixture reads');
        requireRel011($commits === ($scenario === 'quiescent' ? 0 : 1), 'Did not observe the required number of intervening commits');
        requireRel011(generationsRel011($writer) === ($commits === 0 ? $before : $after), 'Source does not match the final committed generations');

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

        if ($scenario !== 'autocommit') {
            requireRel011($restored === $before, 'Control did not restore the initial committed generations');
            continue;
        }
        $mixed = $before;
        $mixed[$reads[1]] = 42;
        $inconsistent = $restored === $mixed;
        requireRel011($inconsistent || $restored === $before || $restored === $after, 'Unexpected restored generations');
    }
} catch (PDOException $error) {
    $failure = sprintf('%s failed (SQLSTATE %s, driver %s)', $stage, $error->errorInfo[0] ?? $error->getCode(), $error->errorInfo[1] ?? 'unknown');
} catch (Throwable $error) {
    $failure = $stage . ': ' . $error->getMessage();
} finally {
    unset($reader, $writer, $restore, $import);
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
    fwrite(STDERR, "REL-011 INCONCLUSIVE: $failure\n");
    exit(2);
}
$outcome = $inconsistent ? 'INCONSISTENT' : 'COHERENT FOR THIS SCHEDULE';
printf("REL-011 %s (%.3f s)\n", $outcome, (hrtime(true) - $started) / 1e9);
// The evidence run succeeds if the experiment and both controls are conclusive.
// The strict assertion separately fails when the restored invariant is violated.
exit($inconsistent && $mode === '--assert-consistent' ? 1 : 0);
