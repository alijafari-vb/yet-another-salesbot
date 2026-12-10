<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupRuntime;

const REL009_ANCHOR = 'faoxima_rel_009_backup_restore';

function requireRestore(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function snapshotRestore(PDO $pdo): array
{
    $queries = [
        'accounts' => 'SELECT CAST(account_id AS CHAR) AS account_id, label, note
            FROM z_fixture_accounts ORDER BY z_fixture_accounts.account_id',
        'invoices' => 'SELECT CAST(invoice_id AS CHAR) AS invoice_id, CAST(account_id AS CHAR) AS account_id,
            CAST(total AS CHAR) AS total, HEX(document) AS document
            FROM a_fixture_invoices ORDER BY a_fixture_invoices.invoice_id',
        'events' => 'SELECT CAST(event_id AS CHAR) AS event_id, CAST(invoice_id AS CHAR) AS invoice_id,
            HEX(payload) AS payload FROM b_fixture_events ORDER BY b_fixture_events.event_id',
    ];
    $snapshot = [];
    foreach ($queries as $name => $query) {
        $snapshot[$name] = $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }
    return $snapshot;
}

function schemaRestore(PDO $pdo): array
{
    $queries = [
        'tables' => 'SELECT table_name, engine, table_collation
            FROM information_schema.tables WHERE table_schema = DATABASE() ORDER BY table_name',
        'columns' => 'SELECT table_name, column_name, column_type, is_nullable, character_set_name, collation_name
            FROM information_schema.columns WHERE table_schema = DATABASE() ORDER BY table_name, ordinal_position',
        'indexes' => 'SELECT table_name, index_name, seq_in_index, column_name, non_unique
            FROM information_schema.statistics WHERE table_schema = DATABASE() ORDER BY table_name, index_name, seq_in_index',
        'foreign keys' => 'SELECT table_name, constraint_name, column_name, referenced_table_name, referenced_column_name
            FROM information_schema.key_column_usage
            WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL
            ORDER BY table_name, constraint_name, ordinal_position',
        'referential actions' => 'SELECT table_name, constraint_name, update_rule, delete_rule
            FROM information_schema.referential_constraints WHERE constraint_schema = DATABASE()
            ORDER BY table_name, constraint_name',
    ];
    $schema = [];
    foreach ($queries as $name => $query) {
        $schema[$name] = $pdo->query($query)->fetchAll(PDO::FETCH_ASSOC);
    }
    return $schema;
}

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
$user = getenv('FAOXIMA_TEST_DB_USER');
if (preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . REL009_ANCHOR . ';charset=utf8mb4\z/D', $dsn, $match) !== 1
    || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
    || $user === false || $user === '') {
    fwrite(STDERR, "REL-009 requires an explicitly configured disposable loopback test server and empty " . REL009_ANCHOR . " schema.\n");
    exit(2);
}

require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

$created = [];
$pdo = null;
$restorePdo = null;
$work = null;
$failure = null;
$cleanupFailures = [];
$stage = 'fixture connection';
try {
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    $password = $password === false ? '' : $password;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 4,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+03:30'",
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ];
    $pdo = new PDO($dsn, $user, $password, $options);
    requireRestore($pdo->query('SELECT DATABASE()')->fetchColumn() === REL009_ANCHOR, 'Unexpected fixture anchor');
    requireRestore($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor must be empty');
    requireRestore(class_exists(ZipArchive::class), 'ZIP extension is required');
    printf("REL-009 PHP %s / SQL server %s\n", PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());

    $stage = 'fixture allocation';
    $suffix = bin2hex(random_bytes(6));
    $source = REL009_ANCHOR . '_' . $suffix . '_src';
    $target = REL009_ANCHOR . '_' . $suffix . '_dst';
    foreach ([$source, $target] as $schema) {
        // CREATE must succeed before the name is recorded for cleanup.
        $pdo->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $created[] = $schema;
    }
    $temp = realpath(sys_get_temp_dir());
    requireRestore($temp !== false, 'Cannot resolve the temporary directory');
    $private = $temp . '/rel-009-' . $suffix;
    requireRestore(mkdir($private, 0700), 'Cannot allocate a private fixture directory');
    $work = $private;
    $logFilePath = $work . '/backup.log';

    $stage = 'fixture seed';
    $pdo->exec("USE `$source`");
    $pdo->exec('CREATE TABLE z_fixture_accounts (
        account_id BIGINT UNSIGNED PRIMARY KEY,
        label VARCHAR(120) NOT NULL,
        note VARCHAR(120) NULL
    ) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE a_fixture_invoices (
        invoice_id BIGINT UNSIGNED PRIMARY KEY,
        account_id BIGINT UNSIGNED NOT NULL,
        total DECIMAL(30,8) NOT NULL,
        document VARBINARY(32) NULL,
        INDEX ix_fixture_invoice_account (account_id, invoice_id),
        CONSTRAINT fk_fixture_invoice_account FOREIGN KEY (account_id) REFERENCES z_fixture_accounts (account_id)
    ) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE b_fixture_events (
        event_id INT UNSIGNED PRIMARY KEY,
        invoice_id BIGINT UNSIGNED NOT NULL,
        payload BLOB NULL,
        INDEX ix_fixture_event_invoice (invoice_id),
        CONSTRAINT fk_fixture_event_invoice FOREIGN KEY (invoice_id) REFERENCES a_fixture_invoices (invoice_id) ON DELETE CASCADE
    ) ENGINE=InnoDB');

    $accountA = '9007199254740993';
    $accountB = '18446744073709551615';
    $invoiceA = '9007199254741011';
    $invoiceB = '9007199254741012';
    $invoiceC = '18446744073709551614';
    $label = "تهران 🧾 'نقل‌قول' ; \\ backslash\nخط دوم";
    $document = '0001273B5C0A0D1A7F80FF';
    $payload = str_repeat('FE000A275C80FF', 1024);
    $expected = [
        'accounts' => [
            ['account_id' => $accountA, 'label' => $label, 'note' => null],
            ['account_id' => $accountB, 'label' => 'پارسی و 日本語', 'note' => ''],
        ],
        'invoices' => [
            ['invoice_id' => $invoiceA, 'account_id' => $accountA, 'total' => '1234567890123456789012.12000001', 'document' => $document],
            ['invoice_id' => $invoiceB, 'account_id' => $accountA, 'total' => '-1.00000010', 'document' => ''],
            ['invoice_id' => $invoiceC, 'account_id' => $accountB, 'total' => '0.00000000', 'document' => null],
        ],
        'events' => [
            ['event_id' => '1', 'invoice_id' => $invoiceA, 'payload' => $payload],
            ['event_id' => '2', 'invoice_id' => $invoiceB, 'payload' => null],
            ['event_id' => '3', 'invoice_id' => $invoiceC, 'payload' => ''],
        ],
    ];
    $insert = $pdo->prepare('INSERT INTO z_fixture_accounts VALUES (?, ?, ?)');
    foreach ($expected['accounts'] as $row) {
        $insert->execute(array_values($row));
    }
    $insert = $pdo->prepare('INSERT INTO a_fixture_invoices VALUES (?, ?, ?, UNHEX(?))');
    foreach ($expected['invoices'] as $row) {
        $insert->execute(array_values($row));
    }
    $insert = $pdo->prepare('INSERT INTO b_fixture_events VALUES (?, ?, UNHEX(?))');
    foreach ($expected['events'] as $row) {
        $insert->execute(array_values($row));
    }
    requireRestore(snapshotRestore($pdo) === $expected, 'Source rows disagree with literal fixtures');
    $expectedSchema = schemaRestore($pdo);
    requireRestore(count($expectedSchema['tables']) === 3 && count($expectedSchema['foreign keys']) === 2, 'Source schema fixture is incomplete');

    $stage = 'PDO dump and ZIP publication';
    $sqlFile = $work . '/backup.sql';
    $workZip = $work . '/work.zip';
    $archive = $work . '/stored.zip';
    requireRestore(BackupRuntime::createSqlDump($pdo, $source, $sqlFile), 'PDO dump failed');
    $zip = new ZipArchive();
    requireRestore($zip->open($workZip, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Cannot open work ZIP');
    $entries = ['backup.sql' => BackupRuntime::addFileToZip($zip, $sqlFile, 'backup.sql')];
    requireRestore($zip->close(), 'Cannot close work ZIP');
    BackupRuntime::persistArchive($workZip, $archive, $entries);
    BackupRuntime::verifyArchive($archive);
    requireRestore($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Cannot reopen archive');
    $sql = $zip->getFromName('backup.sql');
    requireRestore($zip->close(), 'Cannot close verified ZIP');
    requireRestore(is_string($sql) && hash('sha256', $sql) === hash_file('sha256', $sqlFile), 'ZIP SQL bytes differ from the original dump');

    $stage = 'SQL import';
    // The dump is a SQL script. Use text protocol to submit and verify all statements.
    $options[PDO::ATTR_EMULATE_PREPARES] = true;
    $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = true;
    $restorePdo = new PDO($dsn, $user, $password, $options);
    $restorePdo->exec("USE `$target`");
    requireRestore($restorePdo->query('SELECT DATABASE()')->fetchColumn() === $target, 'Restore target mismatch');
    requireRestore($restorePdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Restore target must start empty');
    // Consume every statement result so later SQL errors cannot be hidden behind the first successful result.
    $restore = $restorePdo->query($sql);
    while ($restore->nextRowset()) {
    }
    $restore->closeCursor();

    $stage = 'restored rows and schema';
    $restored = snapshotRestore($restorePdo);
    foreach ($expected as $table => $rows) {
        requireRestore($restored[$table] === $rows, "Restored $table rows differ");
    }
    foreach (schemaRestore($restorePdo) as $kind => $rows) {
        requireRestore($expectedSchema[$kind] === $rows, "Restored $kind metadata differs");
    }
    requireRestore((int) $restorePdo->query('SELECT @@SESSION.foreign_key_checks')->fetchColumn() === 1, 'Import left foreign-key checks disabled');

    $stage = 'restored foreign-key enforcement';
    $rejected = false;
    try {
        $restorePdo->exec('INSERT INTO b_fixture_events VALUES (4, 1, NULL)');
    } catch (PDOException $error) {
        $rejected = ($error->errorInfo[0] ?? null) === '23000' && (int) ($error->errorInfo[1] ?? 0) === 1452;
    }
    requireRestore($rejected && snapshotRestore($restorePdo) === $expected, 'Restored foreign key did not reject an orphan');
} catch (PDOException $error) {
    $failure = sprintf('%s failed (SQLSTATE %s, driver %s)', $stage, $error->errorInfo[0] ?? $error->getCode(), $error->errorInfo[1] ?? 'unknown');
} catch (RuntimeException $error) {
    $failure = "$stage: " . $error->getMessage();
} finally {
    unset($restore);
    $restorePdo = null;
    if ($pdo instanceof PDO && $created !== []) {
        // Clean up only names successfully created by this invocation, in reverse order.
        foreach (array_reverse($created) as $schema) {
            try {
                $pdo->exec("DROP DATABASE `$schema`");
            } catch (PDOException) {
                $cleanupFailures[] = $schema;
            }
        }
    }
    if ($work !== null) {
        foreach (['backup.sql', 'work.zip', 'stored.zip', 'stored.zip.part', 'backup.log'] as $file) {
            $path = $work . '/' . $file;
            if ((is_file($path) || is_link($path)) && !unlink($path)) {
                $cleanupFailures[] = $file;
            }
        }
        if (!rmdir($work)) {
            $cleanupFailures[] = 'private fixture directory';
        }
    }
}
if ($failure !== null) {
    fwrite(STDERR, "REL-009 $failure.\n");
}
if ($cleanupFailures !== []) {
    fwrite(STDERR, 'REL-009 cleanup failed for ' . implode(', ', $cleanupFailures) . ".\n");
}
if ($failure !== null || $cleanupFailures !== []) {
    exit(1);
}
echo "REL-009 restored eight rows in three related tables, including exact text, numeric and binary values, indexes and foreign keys.\n";
