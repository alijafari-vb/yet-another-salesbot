<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupArtifactManifest;
use Faoxima\Cron\Backup\BackupRuntime;

const REL014_RESTORE_ANCHOR = 'faoxima_rel_014_restore_rehearsal';

function checkRehearsal(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function rehearsalRows(PDO $pdo): array
{
    return $pdo->query('SELECT CAST(p.id AS CHAR) AS parent_id, CAST(c.id AS CHAR) AS child_id,
        CAST(p.balance AS CHAR) AS balance, p.label, c.note, HEX(c.payload) AS payload
        FROM z_fixture_parent p JOIN a_fixture_child c ON c.parent_id = p.id ORDER BY c.id')
        ->fetchAll(PDO::FETCH_ASSOC);
}

if (PHP_SAPI !== 'cli') {
    exit(2);
}
$signed = ($argv[1] ?? '') === '--signed';
if ($argc > 2 || ($argc === 2 && !$signed)) {
    fwrite(STDERR, "Usage: php scripts/tests/rel-014-restore-rehearsal.php [--signed]\n");
    exit(2);
}
if ($signed && !function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "REL-014 signed rehearsal requires Sodium.\n");
    exit(2);
}
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
$user = getenv('FAOXIMA_TEST_DB_USER');
if (preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . REL014_RESTORE_ANCHOR . ';charset=utf8mb4\z/', $dsn, $match) !== 1
    || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
    || $user === false || $user === '') {
    fwrite(STDERR, "REL-014 requires a disposable loopback test server and empty " . REL014_RESTORE_ANCHOR . " schema.\n");
    exit(2);
}

require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

$started = hrtime(true);
$anchor = null;
$restore = null;
$work = null;
$created = [];
$failures = [];
$stage = 'fixture connection';
try {
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    $password = $password === false ? '' : $password;
    $options = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 4,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
        PDO::MYSQL_ATTR_INIT_COMMAND => 'SET SESSION innodb_lock_wait_timeout = 4, SESSION lock_wait_timeout = 4',
    ];
    $anchor = new PDO($dsn, $user, $password, $options);
    checkRehearsal($anchor->query('SELECT DATABASE()')->fetchColumn() === REL014_RESTORE_ANCHOR, 'Unexpected fixture anchor');
    checkRehearsal($anchor->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor must be empty');
    printf("REL-014 PHP %s / SQL server %s\n", PHP_VERSION, $anchor->query('SELECT VERSION()')->fetchColumn());

    $stage = 'fixture allocation';
    $suffix = bin2hex(random_bytes(6));
    $source = REL014_RESTORE_ANCHOR . '_' . $suffix . '_src';
    $target = REL014_RESTORE_ANCHOR . '_' . $suffix . '_dst';
    foreach ([$source, $target] as $schema) {
        $anchor->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $created[] = $schema;
    }
    $temp = realpath(sys_get_temp_dir());
    checkRehearsal($temp !== false, 'Cannot resolve the temporary directory');
    $private = "$temp/rel-014-rehearsal-$suffix";
    checkRehearsal(mkdir($private, 0700), 'Cannot create private fixture directory');
    $work = $private;
    $logFilePath = "$work/backup.log";

    $stage = 'fixture seed';
    $anchor->exec("USE `$source`");
    $anchor->exec('CREATE TABLE z_fixture_parent (
        id BIGINT UNSIGNED PRIMARY KEY, label VARCHAR(100) NOT NULL, balance DECIMAL(30,8) NOT NULL
    ) ENGINE=InnoDB');
    $anchor->exec('CREATE TABLE a_fixture_child (
        id BIGINT UNSIGNED PRIMARY KEY, parent_id BIGINT UNSIGNED NOT NULL, note VARCHAR(100) NULL, payload VARBINARY(24) NOT NULL,
        CONSTRAINT fk_fixture_parent FOREIGN KEY (parent_id) REFERENCES z_fixture_parent (id)
    ) ENGINE=InnoDB');
    $parentId = '9007199254740993';
    $childId = '18446744073709551615';
    $balance = '1234567890123456789012.12000001';
    $label = "تهران 🧾 'نسخه' ; خط دوم\n";
    $binary = '0001273B5C0A0D1A7F80FF';
    $anchor->prepare('INSERT INTO z_fixture_parent VALUES (?, ?, ?)')->execute([$parentId, $label, $balance]);
    $insert = $anchor->prepare('INSERT INTO a_fixture_child VALUES (?, ?, ?, UNHEX(?))');
    $insert->execute(['1', $parentId, null, $binary]);
    $insert->execute([$childId, $parentId, '', '']);
    $expected = [
        ['parent_id' => $parentId, 'child_id' => '1', 'balance' => $balance, 'label' => $label, 'note' => null, 'payload' => $binary],
        ['parent_id' => $parentId, 'child_id' => $childId, 'balance' => $balance, 'label' => $label, 'note' => '', 'payload' => ''],
    ];
    checkRehearsal(rehearsalRows($anchor) === $expected, 'Source values disagree with the literal fixture');

    $stage = 'produce backup and detached manifest';
    $sqlPath = "$work/backup.sql";
    $staging = "$work/work.zip";
    $archive = "$work/artifact.zip";
    checkRehearsal(BackupRuntime::createSqlDump($anchor, $source, $sqlPath, microtime(true) + 10), 'PDO backup dump failed');
    $zip = new ZipArchive();
    checkRehearsal($zip->open($staging, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Open work ZIP');
    $entries = ['backup.sql' => BackupRuntime::addFileToZip($zip, $sqlPath, 'backup.sql')];
    checkRehearsal($zip->close(), 'Finalize work ZIP');
    $manifest = BackupRuntime::persistArtifact($staging, $archive, $entries);
    $json = $manifest->toJson();
    $manifestFile = "$work/artifact.json";
    checkRehearsal(file_put_contents($manifestFile, $json, LOCK_EX) === strlen($json), 'Write detached manifest');
    $raw = file_get_contents($manifestFile);
    checkRehearsal(is_string($raw), 'Read detached manifest');
    $verifiedManifest = BackupArtifactManifest::fromJson($raw);

    $stage = 'restore preflight';
    if ($signed) {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $signature = sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);
        $verifiedManifest->verifyDetachedSignature($signature, $public);
    }
    // Both files live in this invocation's private directory, and only its generated SQL is read.
    BackupRuntime::verifyArtifact($archive, $verifiedManifest);
    checkRehearsal($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Reopen the verified archive');
    $sql = $zip->getFromName('backup.sql');
    checkRehearsal($zip->close(), 'Close the verified archive');
    checkRehearsal(is_string($sql) && strlen($sql) === $verifiedManifest->entries['backup.sql']['size']
        && hash_equals($verifiedManifest->entries['backup.sql']['sha256'], hash('sha256', $sql)), 'SQL bytes differ after reopening');

    $stage = 'import into the fresh restore schema';
    $options[PDO::ATTR_EMULATE_PREPARES] = true;
    $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = true;
    $restore = new PDO($dsn, $user, $password, $options);
    $restore->exec("USE `$target`");
    checkRehearsal($restore->query('SELECT DATABASE()')->fetchColumn() === $target, 'Unexpected restore target');
    checkRehearsal($restore->query('SHOW FULL TABLES')->fetchColumn() === false, 'Restore target must start empty');
    $import = $restore->query($sql);
    while ($import->nextRowset()) {
    }
    $import->closeCursor();
    checkRehearsal((int) $restore->query('SELECT @@session.foreign_key_checks')->fetchColumn() === 1, 'Import left foreign-key checks disabled');
    checkRehearsal(rehearsalRows($restore) === $expected, 'Restored exact values or identities differ');
    checkRehearsal((int) $restore->query('SELECT COUNT(*) FROM z_fixture_parent')->fetchColumn() === 1
        && (int) $restore->query('SELECT COUNT(*) FROM a_fixture_child')->fetchColumn() === 2, 'Restored row counts differ');
    $orphanRejected = false;
    try {
        $restore->exec("INSERT INTO a_fixture_child VALUES (2, 1, NULL, '')");
    } catch (PDOException $error) {
        $orphanRejected = ($error->errorInfo[0] ?? null) === '23000' && (int) ($error->errorInfo[1] ?? 0) === 1452;
    }
    checkRehearsal($orphanRejected && rehearsalRows($restore) === $expected, 'Restored foreign key did not reject an orphan');
} catch (PDOException $error) {
    $failures[] = sprintf('%s failed (SQLSTATE %s, driver %s)', $stage, $error->errorInfo[0] ?? $error->getCode(), $error->errorInfo[1] ?? 'unknown');
} catch (Throwable $error) {
    $failures[] = $stage . ': ' . $error->getMessage();
} finally {
    unset($import, $restore);
    foreach (array_reverse($created) as $schema) {
        try {
            $anchor->exec("DROP DATABASE `$schema`");
        } catch (PDOException) {
            $failures[] = 'Cannot drop an owned fixture schema';
        }
    }
    if ($work !== null) {
        foreach (new FilesystemIterator($work) as $file) {
            if (!unlink($file->getPathname())) {
                $failures[] = 'Cannot remove an owned fixture file';
            }
        }
        if (!rmdir($work)) {
            $failures[] = 'Cannot remove the private fixture directory';
        }
    }
}
if ($failures !== []) {
    fwrite(STDERR, 'REL-014 rehearsal failed: ' . implode('. ', $failures) . "\n");
    exit(1);
}
printf("REL-014 %s rehearsal restored 3 InnoDB rows, exact values and enforced foreign key (%.3f s).\n",
    $signed ? 'ephemeral Ed25519' : 'integrity-only', (hrtime(true) - $started) / 1e9);
