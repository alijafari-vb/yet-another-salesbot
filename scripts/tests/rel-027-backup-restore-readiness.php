<?php

declare(strict_types=1);

use Faoxima\Cron\Backup\BackupRuntime;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

const READINESS_ANCHOR = 'faoxima_rel_027_backup_restore_readiness';

function readinessAssert(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function readinessCommand(string $script, array $arguments, array $ini = []): array
{
    $stderr = tmpfile();
    readinessAssert(is_resource($stderr), 'Allocate CLI error stream');
    // The operator CLI and verifier must work without the rehearsal's connection variables.
    $environment = getenv();
    unset($environment['FAOXIMA_TEST_DSN'], $environment['FAOXIMA_TEST_DB_USER'], $environment['FAOXIMA_TEST_DB_PASSWORD']);
    $process = proc_open([PHP_BINARY, ...$ini, dirname(__DIR__) . '/' . $script, ...$arguments],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $stderr], $pipes, null, $environment);
    readinessAssert(is_resource($process), 'Start fixture CLI');
    try {
        $output = stream_get_contents($pipes[1], 16_385);
    } finally {
        fclose($pipes[1]);
        $exit = proc_close($process);
        rewind($stderr);
        $error = stream_get_contents($stderr, 16_385);
        fclose($stderr);
    }
    readinessAssert(is_string($output) && strlen($output) < 16_385 && $error === '', 'Bounded CLI output and empty stderr');
    return [$exit, $output];
}

function readinessReport(array $arguments, int $exitExpected, string $code, array $ini = []): array
{
    [$exit, $output] = readinessCommand('backup-restore-readiness.php', $arguments, $ini);
    $report = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
    readinessAssert($exit === $exitExpected && $report['report_version'] === 1 && $report['code'] === $code,
        "Expected readiness result $exitExpected/$code, got $exit/" . ($report['code'] ?? 'unknown'));
    readinessAssert($report['restore'] === [
        'status' => 'not_attempted', 'backup_freshness' => 'unknown', 'schema_compatibility' => 'unknown',
        'data_parity' => 'unknown', 'extraction_safety' => 'unknown', 'recovery_objectives' => 'unknown',
    ] && $report['next_actions'] !== [], 'Every report leaves the restore outcomes unknown');
    return $report;
}

function readinessPublishFixture(string $directory, string $stem, string $sql, string $secret, ?string $supplement = null): array
{
    $archive = "$directory/$stem.zip";
    $manifestPath = "$directory/$stem.json";
    $signaturePath = "$directory/$stem.sig";
    $staging = "$directory/$stem.staging";
    $zip = new ZipArchive();
    readinessAssert($zip->open($staging, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Open synthetic staging ZIP');
    readinessAssert($zip->addFromString('backup.sql', $sql), 'Add known fixture SQL');
    $entries = ['backup.sql' => ['size' => strlen($sql), 'sha256' => hash('sha256', $sql)]];
    if ($supplement !== null) {
        readinessAssert($zip->addEmptyDir('files') && $zip->addFromString('files/fixture.bin', $supplement)
            && $zip->setCompressionName('files/fixture.bin', ZipArchive::CM_STORE), 'Add synthetic supplementary file');
        $entries['files/'] = null;
        $entries['files/fixture.bin'] = ['size' => strlen($supplement), 'sha256' => hash('sha256', $supplement)];
    }
    readinessAssert($zip->close(), 'Finalize synthetic ZIP');
    $manifest = BackupRuntime::persistArtifact($staging, $archive, $entries);
    $bytes = $manifest->toJson();
    readinessAssert(file_put_contents($manifestPath, $bytes) === strlen($bytes), 'Store canonical fixture manifest');
    readinessAssert(file_put_contents($signaturePath, sodium_crypto_sign_detached($bytes, $secret)) === 64, 'Sign fixture manifest');
    return [$archive, $manifestPath, $signaturePath];
}

function readinessSchema(PDO $pdo): array
{
    // Compare engine metadata. MySQL may render equivalent inherited charset syntax differently after import.
    $queries = [
        'tables' => 'SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME',
        'columns' => 'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA,
            CHARACTER_SET_NAME, COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
            ORDER BY TABLE_NAME, ORDINAL_POSITION',
        'indexes' => 'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART, INDEX_TYPE
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
        'foreign_keys' => 'SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME,
            k.REFERENCED_COLUMN_NAME, k.REFERENCED_TABLE_SCHEMA = DATABASE(), r.UPDATE_RULE, r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
              ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            WHERE k.TABLE_SCHEMA = DATABASE() ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
    ];
    return array_map(static fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_NUM), $queries);
}

function readinessRows(PDO $pdo): array
{
    return $pdo->query('SELECT CAST(p.id AS CHAR) AS parent_id, CAST(c.id AS CHAR) AS child_id,
        CAST(p.balance AS CHAR) AS balance, p.label, c.note, HEX(c.payload) AS payload
        FROM z_fixture_parent p JOIN a_fixture_child c ON c.parent_id = p.id ORDER BY c.id')->fetchAll(PDO::FETCH_ASSOC);
}

function readinessBenchmark(string $directory, string $sql, string $secret, string $keyPath): void
{
    [$archive, $manifest, $signature] = readinessPublishFixture($directory, 'bench', $sql, $secret, str_repeat('synthetic bytes.', 1_048_576));
    $options = ['--archive', $archive, '--manifest', $manifest, '--signature', $signature, '--public-key', $keyPath];
    $commands = [
        ['verify-backup-artifact.php', [...$options, '--json']],
        ['backup-restore-readiness.php', [...$options, '--expect-archive', hash_file('sha256', $archive)]],
    ];
    $times = [[], []];
    for ($run = 0; $run < 8; $run++) {
        for ($offset = 0; $offset < 2; $offset++) {
            $index = ($run + $offset) % 2;
            $start = hrtime(true);
            [$status] = readinessCommand(...$commands[$index]);
            readinessAssert($status === 0, 'Benchmark CLI success');
            if ($run > 0) {
                $times[$index][] = (hrtime(true) - $start) / 1e6;
            }
        }
    }
    sort($times[0]);
    sort($times[1]);
    printf("ZIP %d bytes, median verifier %.3f ms, readiness %.3f ms\n", filesize($archive), $times[0][3], $times[1][3]);
}

$mode = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || $argc > 2 || !in_array($mode, ['', '--benchmark'], true)) {
    exit(2);
}
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
$user = getenv('FAOXIMA_TEST_DB_USER');
if (preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . READINESS_ANCHOR . ';charset=utf8mb4\z/', $dsn, $match) !== 1
    || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
    || $user === false || $user === '') {
    fwrite(STDERR, 'REL-027 requires the empty ' . READINESS_ANCHOR . " fixture database on loopback.\n");
    exit(2);
}

$started = hrtime(true);
$suffix = bin2hex(random_bytes(6));
$directory = sys_get_temp_dir() . '/rel-027-' . $suffix;
readinessAssert(mkdir($directory, 0700), 'Create private fixture directory');
$owned = [];
$connection = $restore = null;
$failures = [];
try {
    $password = (string) getenv('FAOXIMA_TEST_DB_PASSWORD');
    $pdoOptions = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4,
        PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false];
    $connection = new PDO($dsn, $user, $password, $pdoOptions);
    readinessAssert($connection->query('SELECT DATABASE()')->fetchColumn() === READINESS_ANCHOR
        && $connection->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor must match and be empty');
    $engine = $connection->query('SELECT VERSION()')->fetchColumn();
    $source = READINESS_ANCHOR . '_' . $suffix . '_src';
    $target = READINESS_ANCHOR . '_' . $suffix . '_dst';
    foreach ([$source, $target] as $schema) {
        $connection->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $owned[] = $schema;
    }
    $connection->exec("USE `$source`");
    $connection->exec('CREATE TABLE z_fixture_parent (
        id BIGINT UNSIGNED PRIMARY KEY, label VARCHAR(100) NOT NULL, balance DECIMAL(30,8) NOT NULL
    ) ENGINE=InnoDB');
    $connection->exec('CREATE TABLE a_fixture_child (
        id BIGINT UNSIGNED PRIMARY KEY, parent_id BIGINT UNSIGNED NOT NULL, note VARCHAR(100) NULL, payload VARBINARY(24) NOT NULL,
        CONSTRAINT fk_fixture_parent FOREIGN KEY (parent_id) REFERENCES z_fixture_parent (id)
    ) ENGINE=InnoDB');
    $parentId = '9007199254740993';
    $childId = '18446744073709551615';
    $balance = '1234567890123456789012.12000001';
    $label = "تهران 🧾 'نسخه' ; خط دوم\n";
    $binary = '0001273B5C0A0D1A7F80FF';
    $connection->prepare('INSERT INTO z_fixture_parent VALUES (?, ?, ?)')->execute([$parentId, $label, $balance]);
    $insert = $connection->prepare('INSERT INTO a_fixture_child VALUES (?, ?, ?, UNHEX(?))');
    $insert->execute(['1', $parentId, null, $binary]);
    $insert->execute([$childId, $parentId, '', '']);
    $rows = [
        ['parent_id' => $parentId, 'child_id' => '1', 'balance' => $balance, 'label' => $label, 'note' => null, 'payload' => $binary],
        ['parent_id' => $parentId, 'child_id' => $childId, 'balance' => $balance, 'label' => $label, 'note' => '', 'payload' => ''],
    ];
    readinessAssert(readinessRows($connection) === $rows, 'Source parity with exact fixture literals');
    $sourceSchema = readinessSchema($connection);
    readinessAssert(array_map('count', $sourceSchema) === ['tables' => 2, 'columns' => 7, 'indexes' => 3, 'foreign_keys' => 1],
        'Source metadata includes both tables, all columns and indexes and the declared foreign key');
    $dump = "$directory/known-fixture.sql";
    readinessAssert(BackupRuntime::createSqlDump($connection, $source, $dump, microtime(true) + 10), 'Produce the known synthetic SQL via the PDO dumper');
    $knownSql = file_get_contents($dump, false, null, 0, 65_537);
    readinessAssert(is_string($knownSql) && strlen($knownSql) > 0 && strlen($knownSql) <= 65_536, 'Bound known fixture SQL');
    $keys = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($keys);
    $keyPath = "$directory/trusted.pub";
    readinessAssert(file_put_contents($keyPath, sodium_crypto_sign_publickey($keys)) === 32, 'Save only public verification key');
    [$archive, $manifest, $signature] = readinessPublishFixture($directory, 'known; fixture', $knownSql, $secret, "\0\xFF\n");
    $digest = hash_file('sha256', $archive);
    $unsigned = ['--archive', $archive, '--manifest', $manifest];
    $signed = [...$unsigned, '--signature', $signature, '--public-key', $keyPath];
    $complete = [...$signed, '--expect-archive', $digest];
    $inputDigests = array_map(static fn (string $file): string => hash_file('sha256', $file), [$archive, $manifest, $signature, $keyPath]);
    foreach ([$archive, $manifest, $signature, $keyPath] as $file) {
        readinessAssert(chmod($file, 0400), 'Inputs can be read-only');
    }
    $read = readinessReport($complete, 0, 'signed_identity_verified');
    readinessAssert($read['status'] === 'manual_review_required' && $read['integrity'] === 'verified'
        && $read['authenticity'] === 'verified_against_supplied_key'
        && $read['artifacts'] === array_fill_keys(['archive', 'manifest', 'signature', 'public_key'], 'verified')
        && $read['archive_identity'] === ['status' => 'matched', 'expected_sha256' => $digest, 'observed_sha256' => $digest]
        && $read['archive'] === ['bytes' => filesize($archive), 'sha256' => $digest, 'entries' => 3, 'directories' => 1, 'supplementary_files' => 1]
        && $read['sql_entry'] === ['name' => 'backup.sql', 'status' => 'verified_entry', 'bytes' => strlen($knownSql), 'sha256' => hash('sha256', $knownSql)],
        'Signed readiness reports exactly the bound identity and SQL inventory');
    readinessAssert(readinessReport($complete, 0, 'signed_identity_verified') === $read, 'Stable report across fresh executions');
    $encoded = json_encode($read, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    readinessAssert(!str_contains($encoded, $directory) && !str_contains($encoded, 'fixture.bin') && !str_contains($encoded, 'CREATE TABLE'), 'Do not disclose input paths, arbitrary entry names or SQL');
    readinessAssert($inputDigests === array_map(static fn (string $file): string => hash_file('sha256', $file), [$archive, $manifest, $signature, $keyPath]), 'Inputs unchanged after verification');
    foreach ([$archive, $manifest, $signature, $keyPath] as $file) {
        readinessAssert((fileperms($file) & 0777) === 0400, 'Input modes unchanged');
    }

    $empty = readinessReport([], 1, 'archive_or_manifest_missing');
    readinessAssert($empty['integrity'] === 'unknown' && $empty['sql_entry']['status'] === 'unknown'
        && $empty['archive_identity']['status'] === 'missing', 'Missing inputs stay unknown');
    $missing = readinessReport(['--archive', "$directory/missing.zip", '--manifest', $manifest], 1, 'archive_or_manifest_missing');
    readinessAssert($missing['artifacts']['archive'] === 'missing', 'Missing file is distinct from supplied evidence');
    $onlyIntegrity = readinessReport([...$unsigned, '--expect-archive', $digest], 1, 'signature_evidence_missing');
    readinessAssert($onlyIntegrity['integrity'] === 'verified' && $onlyIntegrity['authenticity'] === 'unchecked'
        && $onlyIntegrity['archive_identity']['status'] === 'matched', 'A digest match and an unsigned manifest give integrity only');
    $withoutKey = readinessReport([...$unsigned, '--signature', $signature, '--expect-archive', $digest], 1, 'signature_evidence_missing');
    readinessAssert($withoutKey['artifacts']['public_key'] === 'missing' && $withoutKey['artifacts']['signature'] === 'provided', 'Incomplete signing evidence is explicit');
    readinessAssert(readinessReport($signed, 1, 'expected_archive_missing')['archive_identity']['status'] === 'missing', 'Signature cannot replace independent archive identity');
    $mismatch = readinessReport([...$signed, '--expect-archive', str_repeat('0', 64)], 1, 'expected_archive_mismatch');
    readinessAssert($mismatch['integrity'] === 'verified' && $mismatch['authenticity'] === 'verified_against_supplied_key'
        && $mismatch['archive_identity']['status'] === 'mismatch', 'A valid signature does not excuse a mismatched archive');
    readinessReport([...$signed, '--expect-archive', strtoupper($digest)], 2, 'invalid_expected_sha256');
    readinessReport(['--manifest', $manifest, '--manifest', $manifest], 2, 'invalid_options');
    readinessReport(['--read-saved-report', "$directory/fake.json"], 2, 'invalid_options');
    [$helpStatus, $help] = readinessCommand('backup-restore-readiness.php', ['--help']);
    readinessAssert($helpStatus === 0 && str_contains($help, '--expect-archive'), 'Operator help');

    $badSignature = "$directory/bad.sig";
    file_put_contents($badSignature, str_repeat("\0", 64));
    $bad = readinessReport([...$unsigned, '--signature', $badSignature, '--public-key', $keyPath, '--expect-archive', $digest], 1, 'invalid_signature');
    readinessAssert($bad['archive'] === null && $bad['sql_entry']['status'] === 'unknown', 'Invalid signature cannot supply inventory');
    $wrongKey = "$directory/wrong.pub";
    file_put_contents($wrongKey, sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
    readinessReport([...$unsigned, '--signature', $signature, '--public-key', $wrongKey, '--expect-archive', $digest], 1, 'invalid_signature');
    $corrupt = "$directory/corrupt.zip";
    $zipBytes = file_get_contents($archive);
    $zipBytes[50] = $zipBytes[50] ^ "\x01";
    file_put_contents($corrupt, $zipBytes);
    readinessReport(array_replace($complete, [1 => $corrupt]), 1, 'archive_mismatch');
    $unsafe = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
    $unsafe['entries']['nested/../invalid'] = ['size' => 1, 'sha256' => hash('sha256', 'x')];
    ksort($unsafe['entries'], SORT_STRING);
    $unsafeJson = json_encode($unsafe, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    $unsafeManifest = "$directory/unsafe.json";
    $unsafeSignature = "$directory/unsafe.sig";
    file_put_contents($unsafeManifest, $unsafeJson);
    file_put_contents($unsafeSignature, sodium_crypto_sign_detached($unsafeJson, $secret));
    readinessReport(array_replace($complete, [3 => $unsafeManifest, 5 => $unsafeSignature]), 1, 'invalid_manifest');
    $link = "$directory/link.zip";
    readinessAssert(symlink($archive, $link), 'Create disposable archive symlink');
    readinessReport(array_replace($complete, [1 => $link]), 1, 'artifact_path_rejected');
    readinessReport(array_replace($complete, [1 => 'file://' . $archive]), 1, 'artifact_path_rejected');
    readinessReport(array_replace($complete, [3 => $directory]), 1, 'artifact_path_rejected');
    $oversize = "$directory/oversize.json";
    file_put_contents($oversize, str_repeat('x', 1_048_577));
    readinessReport(array_replace($complete, [3 => $oversize]), 1, 'manifest_input_rejected');
    readinessReport($complete, 1, 'verifier_unavailable_or_incomplete', ['-d', 'disable_functions=proc_open']);

    [$opaqueZip, $opaqueManifest, $opaqueSignature] = readinessPublishFixture($directory, 'opaque-sql', 'fixture marker, no SQL', $secret);
    readinessReport(array_replace($complete, [1 => $opaqueZip, 3 => $opaqueManifest, 5 => $opaqueSignature,
        9 => hash_file('sha256', $opaqueZip)]), 0, 'signed_identity_verified');
    // An authenticated entry is not evidence that the dump runs. Only the exact known fixture below is used.
    $zip = new ZipArchive();
    readinessAssert($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Open the known verified fixture ZIP');
    $sql = $zip->getFromName('backup.sql', 65_537);
    readinessAssert($zip->close() && is_string($sql) && $sql === $knownSql && strlen($sql) === $read['sql_entry']['bytes']
        && hash_equals($read['sql_entry']['sha256'], hash('sha256', $sql)) && hash_equals($digest, hash_file('sha256', $archive)),
        'Import only bytes from the known generated fixture with freshly confirmed digests');
    $pdoOptions[PDO::ATTR_EMULATE_PREPARES] = $pdoOptions[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = true;
    $restore = new PDO($dsn, $user, $password, $pdoOptions);
    $restore->exec("USE `$target`");
    readinessAssert($restore->query('SELECT DATABASE()')->fetchColumn() === $target
        && $restore->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fresh owned target before import');
    $import = $restore->query($sql);
    while ($import->nextRowset()) {
    }
    $import->closeCursor();
    readinessAssert((int) $restore->query('SELECT @@session.foreign_key_checks')->fetchColumn() === 1, 'Restore re-enables foreign key enforcement');
    readinessAssert((int) $restore->query('SELECT COUNT(*) FROM z_fixture_parent')->fetchColumn() === 1
        && (int) $restore->query('SELECT COUNT(*) FROM a_fixture_child')->fetchColumn() === 2, 'Exact restored counts');
    readinessAssert(readinessRows($restore) === $rows, 'Exact restored values');
    readinessAssert(readinessSchema($restore) === $sourceSchema, 'Restored schema metadata matches source');
    try {
        $restore->exec("INSERT INTO a_fixture_child VALUES (2, 1, NULL, '')");
        throw new RuntimeException('An orphan was accepted by the restored schema');
    } catch (PDOException $error) {
        if (($error->errorInfo[0] ?? null) !== '23000' || (int) ($error->errorInfo[1] ?? 0) !== 1452) {
            throw $error;
        }
    }
    readinessAssert(readinessRows($restore) === $rows, 'Rejected orphan leaves restored data intact');
    printf("REL-027 signed readiness and isolated restore: 2 matching InnoDB tables, 3 exact rows and enforced foreign key on PHP %s / SQL %s (%.3f s).\n",
        PHP_VERSION, $engine, (hrtime(true) - $started) / 1e9);
    if ($mode === '--benchmark') {
        readinessBenchmark($directory, $knownSql, $secret, $keyPath);
    }
} catch (PDOException $error) {
    $failures[] = sprintf('SQLSTATE %s, driver %s', $error->errorInfo[0] ?? $error->getCode(), $error->errorInfo[1] ?? 'unknown');
} catch (Throwable $error) {
    $failures[] = $error->getMessage();
} finally {
    unset($import, $restore);
    foreach (array_reverse($owned) as $schema) {
        try {
            $connection->exec("DROP DATABASE `$schema`");
        } catch (PDOException) {
            $failures[] = 'Cannot drop an owned fixture schema';
        }
    }
    foreach (new FilesystemIterator($directory) as $entry) {
        if (!unlink($entry->getPathname())) {
            $failures[] = 'Cannot remove an owned fixture file';
        }
    }
    if (!rmdir($directory)) {
        $failures[] = 'Cannot remove the private fixture directory';
    }
}
if ($failures !== []) {
    fwrite(STDERR, 'REL-027 failed: ' . implode('. ', $failures) . "\n");
    exit(1);
}
