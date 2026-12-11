<?php

declare(strict_types=1);

use Faoxima\Cron\Backup\BackupArtifactManifest;
use Faoxima\Cron\Backup\BackupRuntime;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

const SIGNING_FIXTURE = 'faoxima_rel_034_signed_backup_flow';

function signingCheck(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function signingCommand(string $script, array $args, array $ini = []): array
{
    $stderr = tmpfile();
    signingCheck(is_resource($stderr), 'Allocate CLI error capture');
    $env = getenv();
    unset($env['FAOXIMA_TEST_DSN'], $env['FAOXIMA_TEST_DB_USER'], $env['FAOXIMA_TEST_DB_PASSWORD']);
    $proc = proc_open([PHP_BINARY, ...$ini, dirname(__DIR__) . '/' . $script, ...$args],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $stderr], $pipes, null, $env);
    signingCheck(is_resource($proc), 'Launch actual CLI');
    try {
        $output = stream_get_contents($pipes[1], 2049);
    } finally {
        fclose($pipes[1]);
        $exit = proc_close($proc);
        rewind($stderr);
        $error = stream_get_contents($stderr, 2049);
        fclose($stderr);
    }
    signingCheck(is_string($output) && strlen($output) <= 2048 && $error === '', 'Bounded CLI output and empty stderr');
    return [$exit, $output];
}

function signingReport(string $script, array $args, int $exitExpected, string $code, array $ini = []): array
{
    [$exit, $output] = signingCommand($script, $args, $ini);
    $report = json_decode($output, true, 10, JSON_THROW_ON_ERROR);
    signingCheck($exit === $exitExpected && ($report['report_version'] ?? null) === 1 && ($report['code'] ?? null) === $code,
        'Expected ' . $script . ' exit/code ' . $exitExpected . '/' . $code . '; received ' . $exit . '/' . ($report['code'] ?? '?'));
    return $report;
}

function signingRun(array $args, int $exit = 0, string $code = 'signature_published', array $ini = []): array
{
    $report = signingReport('sign-backup-artifact.php', $args, $exit, $code, $ini);
    $status = [0 => 'signed', 1 => 'rejected', 2 => 'input_error', 3 => 'dependency_missing'][$exit];
    signingCheck($report['status'] === $status
        && array_keys($report) === ($exit === 0 ? ['report_version', 'status', 'code', 'archive_sha256']
            : ['report_version', 'status', 'code']), 'The report contains only the fixed fields and no file names or key data');
    return $report;
}

function signingFixture(string $stem, string $dump, ?string $supplement = null): array
{
    $zip = new ZipArchive();
    signingCheck($zip->open($stem . '.part', ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Open fixture ZIP staging');
    $entries = ['backup.sql' => BackupRuntime::addFileToZip($zip, $dump, 'backup.sql')];
    if ($supplement !== null) {
        signingCheck($zip->addEmptyDir('files'), 'Add fixture directory');
        $entries['files/'] = null;
        $entries['files/sample.bin'] = BackupRuntime::addFileToZip($zip, $supplement, 'files/sample.bin');
        signingCheck($zip->setCompressionName('files/sample.bin', ZipArchive::CM_STORE), 'Use stored payload for measurable fixture size');
    }
    signingCheck($zip->close(), 'Finalize synthetic ZIP');
    $archive = $stem . '.zip';
    $manifestPath = $stem . '.json';
    $manifest = BackupRuntime::persistArtifact($stem . '.part', $archive, $entries);
    $bytes = $manifest->toJson();
    signingCheck(file_put_contents($manifestPath, $bytes) === strlen($bytes), 'Store canonical detached manifest');
    return [$archive, $manifestPath, $stem . '.sig'];
}

function signingSchema(PDO $pdo): array
{
    // Use engine metadata rather than SHOW CREATE strings, which may expand inherited character sets after import.
    $queries = [
        'SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
            WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME',
        'SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, EXTRA, CHARACTER_SET_NAME, COLLATION_NAME
            FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION',
        'SELECT TABLE_NAME, INDEX_NAME, NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, INDEX_TYPE
            FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX',
        'SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME,
            k.REFERENCED_TABLE_SCHEMA = DATABASE(), r.UPDATE_RULE, r.DELETE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.TABLE_NAME = k.TABLE_NAME AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
            WHERE k.TABLE_SCHEMA = DATABASE() ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION',
    ];
    return array_map(static fn (string $sql): array => $pdo->query($sql)->fetchAll(PDO::FETCH_NUM), $queries);
}

function signingRows(PDO $pdo): array
{
    return [
        $pdo->query('SELECT CAST(id AS CHAR), CAST(amount AS CHAR), label FROM z_parent ORDER BY id')->fetchAll(PDO::FETCH_NUM),
        $pdo->query('SELECT CAST(id AS CHAR), CAST(parent_id AS CHAR), note, HEX(payload) FROM a_child ORDER BY id')->fetchAll(PDO::FETCH_NUM),
    ];
}

function signingRestore(PDO $pdo, string $archive, string $knownSql, array $readiness, string $digest): void
{
    $zip = new ZipArchive();
    signingCheck($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'Open the known verified fixture ZIP');
    $sql = $zip->getFromName('backup.sql', 65_537);
    signingCheck($zip->close() && is_string($sql) && strlen($sql) <= 65_536 && $sql === $knownSql
        && $readiness['sql_entry']['bytes'] === strlen($sql)
        && $readiness['sql_entry']['sha256'] === hash('sha256', $sql)
        && $digest === hash_file('sha256', $archive), 'Import exclusively the locally produced, freshly checked SQL bytes');
    $result = $pdo->query($sql);
    while ($result->nextRowset()) {
    }
    $result->closeCursor();
}

function signingFaults(string $directory, array $args, string $public): void
{
    [$archive, $manifest, $digest, $key] = [$args[1], $args[3], $args[5], $args[7]];
    $rejected = "$directory/rejected.sig";
    $args[9] = $rejected;
    signingRun([], 2, 'invalid_options');
    signingRun([...$args, '--secret-key', $key], 2, 'invalid_options');
    signingRun(array_replace($args, [5 => strtoupper($digest)]), 2, 'invalid_expected_sha256');
    signingRun(array_replace($args, [5 => str_repeat('0', 64)]), 1, 'expected_archive_mismatch');
    signingRun($args, 3, 'dependency_missing', ['-d', 'disable_functions=sodium_crypto_sign_detached']);
    signingRun($args, 3, 'dependency_missing', ['-d', 'disable_functions=link']);

    $badZip = "$directory/bad.zip";
    $corrupt = file_get_contents($archive);
    $corrupt[50] = $corrupt[50] ^ "\x01";
    file_put_contents($badZip, $corrupt);
    signingRun(array_replace($args, [1 => $badZip]), 1, 'archive_mismatch');
    $badManifest = "$directory/bad.json";
    $canonical = file_get_contents($manifest);
    file_put_contents($badManifest, $canonical . "\n");
    signingRun(array_replace($args, [3 => $badManifest]), 1, 'invalid_manifest');
    $inventory = BackupArtifactManifest::fromJson($canonical);
    $entries = $inventory->entries;
    $entries['backup.sql']['sha256'] = str_repeat('f', 64);
    file_put_contents($badManifest, (new BackupArtifactManifest($inventory->archive, $entries))->toJson());
    signingRun(array_replace($args, [3 => $badManifest]), 1, 'archive_mismatch');
    $entries['backup.sql']['size'] = 1_073_741_825;
    file_put_contents($badManifest, (new BackupArtifactManifest($inventory->archive, $entries))->toJson());
    signingRun(array_replace($args, [3 => $badManifest]), 2, 'limits_exceeded');
    file_put_contents($badManifest, str_repeat('a', 1_048_577));
    signingRun(array_replace($args, [3 => $badManifest]), 2, 'invalid_input_file');
    $oversize = fopen($badZip, 'cb');
    signingCheck(ftruncate($oversize, 536_870_913) && fclose($oversize), 'Create sparse over-limit ZIP');
    signingRun(array_replace($args, [1 => $badZip]), 2, 'invalid_input_file');

    $badKey = "$directory/bad.key";
    file_put_contents($badKey, str_repeat("\0", 63));
    chmod($badKey, 0600);
    signingRun(array_replace($args, [7 => $badKey]), 2, 'invalid_secret_key_file');
    file_put_contents($badKey, str_repeat("\0", 64));
    signingRun(array_replace($args, [7 => $badKey]), 2, 'invalid_secret_key');
    chmod($badKey, 0640);
    signingRun(array_replace($args, [7 => $badKey]), 2, 'invalid_secret_key_file');
    chmod($badKey, 0700);
    signingRun(array_replace($args, [7 => $badKey]), 2, 'invalid_secret_key_file');
    chmod($badKey, 0600);
    $wrongPair = sodium_crypto_sign_keypair();
    $wrongSecret = sodium_crypto_sign_secretkey($wrongPair);
    file_put_contents($badKey, $wrongSecret);
    sodium_memzero($wrongSecret);
    sodium_memzero($wrongPair);
    $wrongSig = "$directory/wrong.sig";
    signingRun(array_replace($args, [7 => $badKey, 9 => $wrongSig]));
    signingReport('verify-backup-artifact.php', ['--archive', $archive, '--manifest', $manifest,
        '--signature', $wrongSig, '--public-key', $public, '--json'], 1, 'invalid_signature');
    signingReport('backup-restore-readiness.php', ['--archive', $archive, '--manifest', $manifest,
        '--signature', $wrongSig, '--public-key', $public, '--expect-archive', $digest], 1, 'invalid_signature');

    signingCheck(symlink($archive, "$directory/archive-link") && symlink($key, "$directory/key-link")
        && symlink($directory, "$directory/parent-link") && symlink("$directory/absent", "$directory/output-link"), 'Create local symlink fixtures');
    signingRun(array_replace($args, [1 => "$directory/archive-link"]), 2, 'invalid_input_file');
    signingRun(array_replace($args, [7 => "$directory/key-link"]), 2, 'invalid_input_file');
    signingRun(array_replace($args, [3 => "$directory/parent-link/" . basename($manifest)]), 2, 'invalid_input_file');
    signingRun(array_replace($args, [3 => $directory]), 2, 'invalid_input_file');
    signingRun(array_replace($args, [1 => 'file://' . $archive]), 2, 'invalid_local_path');
    signingRun(array_replace($args, [9 => "$directory/parent-link/x"]), 2, 'invalid_output_directory');
    signingRun(array_replace($args, [9 => "$directory/output-link"]), 1, 'output_exists');
    signingRun(array_replace($args, [9 => $key]), 1, 'output_exists');
    $shared = "$directory/shared";
    signingCheck(mkdir($shared, 0700) && chmod($shared, 0770), 'Create group-writable output fixture');
    try {
        signingRun(array_replace($args, [9 => "$shared/new.sig"]), 2, 'invalid_output_directory');
        signingCheck(!file_exists("$shared/new.sig"), 'Refusing a shared output directory leaves it empty');
    } finally {
        rmdir($shared);
    }
    $locked = fopen($archive, 'rb');
    signingCheck(flock($locked, LOCK_EX | LOCK_NB), 'Hold exclusive writer lock');
    try {
        signingRun($args, 1, 'input_lock_unavailable');
    } finally {
        fclose($locked);
    }

    $prepend = "$directory/races.php";
    file_put_contents($prepend, <<<'HOOK'
<?php
namespace Faoxima\Cron\Backup;
function stream_copy_to_stream($source, $target, $limit) {
    $copied = \stream_copy_to_stream($source, $target, $limit);
    $name = stream_get_meta_data($source)['uri'];
    if (str_ends_with($name, '/replaced.zip')) {
        rename($name . '.next', $name);
    }
    return $copied;
}
function hash_update_stream($hash, $source, $limit = -1) {
    $name = stream_get_meta_data($source)['uri'];
    if (str_contains($name, '/.backup-sign-') && str_ends_with($name, '/archive.zip')) {
        $args = $GLOBALS['argv'];
        $original = $args[array_search('--archive', $args, true) + 1];
        if (str_ends_with($original, '/edited.zip')) {
            $mtime = filemtime($original);
            $writable = fopen($original, 'r+b');
            fseek($writable, 50);
            $byte = fread($writable, 1);
            fseek($writable, 50);
            fwrite($writable, $byte ^ "\x01");
            fclose($writable);
            touch($original, $mtime);
        }
    }
    return \hash_update_stream($hash, $source, $limit);
}
function link($staged, $output) {
    if (str_ends_with($output, '/competing.sig')) {
        file_put_contents($output, 'other writer');
    }
    return \link($staged, $output);
}
HOOK);
    $inject = ['-d', "auto_prepend_file=$prepend"];
    $replaced = "$directory/replaced.zip";
    signingCheck(copy($archive, $replaced) && copy($archive, $replaced . '.next'), 'Prepare like-for-like replacement inode');
    signingRun(array_replace($args, [1 => $replaced]), 1, 'input_changed', $inject);
    $edited = "$directory/edited.zip";
    signingCheck(copy($archive, $edited), 'Prepare in-place mutation fixture');
    signingRun(array_replace($args, [1 => $edited]), 1, 'input_changed', $inject);
    signingCheck(hash_file('sha256', $edited) !== $digest && filesize($edited) === filesize($archive), 'Injected a same-length edit');
    $competing = "$directory/competing.sig";
    signingRun(array_replace($args, [9 => $competing]), 1, 'output_exists', $inject);
    signingCheck(file_get_contents($competing) === 'other writer', 'Actual atomic link preserved a competing output');
    signingCheck(!file_exists($rejected) && !file_exists("$directory/absent") && glob("$directory/.backup-sign-*") === [],
        'Rejections leave no signature, symlink referent, or private snapshot');
    signingRun($args);
    signingCheck(strlen(file_get_contents($rejected)) === 64, 'Retry succeeds after lock and fault injections');
    signingRun($args, 1, 'output_exists');
}

function signingBenchmark(string $directory, string $dump, string $key, string $public): void
{
    $payload = "$directory/payload";
    file_put_contents($payload, str_repeat("0123456789abcdef", 1_048_576));
    [$archive, $manifest, $signature] = signingFixture("$directory/benchmark", $dump, $payload);
    $artifact = ['--archive', $archive, '--manifest', $manifest];
    $sign = [...$artifact, '--expect-archive', hash_file('sha256', $archive), '--secret-key', $key, '--output', $signature];
    $verify = [...$artifact, '--signature', $signature, '--public-key', $public, '--json'];
    signingRun($sign);
    $alt = "$directory/benchmark-next.sig";
    $commands = [
        ['verify-backup-artifact.php', $verify],
        ['sign-backup-artifact.php', array_replace($sign, [9 => $alt])],
    ];
    $samples = [[], []];
    for ($run = 0; $run < 12; $run++) {
        for ($offset = 0; $offset < 2; $offset++) {
            $index = ($run + $offset) % 2;
            $started = hrtime(true);
            [$exit] = signingCommand(...$commands[$index]);
            $elapsed = (hrtime(true) - $started) / 1e6;
            signingCheck($exit === 0, 'Benchmark CLI success');
            if ($index === 1) {
                signingCheck(file_get_contents($alt) === file_get_contents($signature) && unlink($alt), 'Identical signed output each round');
            }
            if ($run > 0) {
                $samples[$index][] = $elapsed;
            }
        }
    }
    sort($samples[0]);
    sort($samples[1]);
    printf("ZIP %d bytes; median/p95 verifier %.2f/%.2f ms, signer %.2f/%.2f ms.\n",
        filesize($archive), $samples[0][5], $samples[0][10], $samples[1][5], $samples[1][10]);
}

$mode = $argv[1] ?? '';
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
$user = getenv('FAOXIMA_TEST_DB_USER');
if (PHP_SAPI !== 'cli' || $argc > 2 || !in_array($mode, ['', '--benchmark'], true)
    || preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . SIGNING_FIXTURE . ';charset=utf8mb4\z/', $dsn, $match) !== 1
    || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535)) || $user === false || $user === '') {
    fwrite(STDERR, 'REL-034 requires the empty ' . SIGNING_FIXTURE . " fixture on loopback.\n");
    exit(2);
}

$started = hrtime(true);
$suffix = bin2hex(random_bytes(6));
$directory = realpath(sys_get_temp_dir()) . '/rel-034-' . $suffix;
signingCheck(mkdir($directory, 0700), 'Create private fixture directory');
$owned = [];
$pdo = $restore = null;
try {
    $password = (string) getenv('FAOXIMA_TEST_DB_PASSWORD');
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 4,
        PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false];
    $pdo = new PDO($dsn, $user, $password, $options);
    signingCheck($pdo->query('SELECT DATABASE()')->fetchColumn() === SIGNING_FIXTURE
        && $pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture anchor matches and is empty');
    $engine = $pdo->query('SELECT VERSION()')->fetchColumn();
    $source = SIGNING_FIXTURE . '_' . $suffix . '_src';
    $target = SIGNING_FIXTURE . '_' . $suffix . '_dst';
    foreach ([$source, $target] as $schema) {
        $pdo->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $owned[] = $schema;
    }
    $pdo->exec("USE $source");
    $pdo->exec('CREATE TABLE z_parent (id BIGINT UNSIGNED PRIMARY KEY, amount DECIMAL(30,8) NOT NULL,
        label VARCHAR(100) NOT NULL) ENGINE=InnoDB');
    $pdo->exec('CREATE TABLE a_child (id BIGINT UNSIGNED PRIMARY KEY, parent_id BIGINT UNSIGNED NOT NULL,
        note VARCHAR(100), payload VARBINARY(24) NOT NULL,
        CONSTRAINT fixture_parent FOREIGN KEY (parent_id) REFERENCES z_parent (id)) ENGINE=InnoDB');
    $parent = '9007199254740993';
    $child = '18446744073709551615';
    $amount = '1234567890123456789012.12000001';
    $label = "تهران 🧾 'نسخه' ; خط دوم\n";
    $binary = '0001273B5C0A0D1A7F80FF';
    $pdo->prepare('INSERT INTO z_parent VALUES (?, ?, ?)')->execute([$parent, $amount, $label]);
    $insert = $pdo->prepare('INSERT INTO a_child VALUES (?, ?, ?, UNHEX(?))');
    $insert->execute(['1', $parent, null, $binary]);
    $insert->execute([$child, $parent, '', '']);
    $literalRows = [[[$parent, $amount, $label]], [['1', $parent, null, $binary], [$child, $parent, '', '']]];
    signingCheck(signingRows($pdo) === $literalRows, 'Exact source fixture literals');
    $schema = signingSchema($pdo);
    signingCheck(array_map('count', $schema) === [2, 7, 3, 1], 'Two tables, seven columns, three indexes and one FK');

    $dump = "$directory/known.sql";
    signingCheck(BackupRuntime::createSqlDump($pdo, $source, $dump, microtime(true) + 10), 'Produce the disposable dump via the admitted dumper');
    $knownSql = file_get_contents($dump, false, null, 0, 65_537);
    signingCheck(is_string($knownSql) && strlen($knownSql) > 0 && strlen($knownSql) <= 65_536, 'Bound known SQL before rehearsal');
    $payload = "$directory/sample.bin";
    file_put_contents($payload, "\0\xFF\n");
    [$archive, $manifest, $signature] = signingFixture("$directory/known; fixture", $dump, $payload);
    $digest = hash_file('sha256', $archive);
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    $secretFile = "$directory/signing.key";
    $publicFile = "$directory/trusted.pub";
    signingCheck(file_put_contents($secretFile, $secret) === 64 && chmod($secretFile, 0400)
        && file_put_contents($publicFile, sodium_crypto_sign_publickey($pair)) === 32, 'Save synthetic raw inputs in private fixture');
    $reference = sodium_crypto_sign_detached(file_get_contents($manifest), $secret);
    sodium_memzero($secret);
    sodium_memzero($pair);
    signingCheck(chmod($archive, 0400) && chmod($manifest, 0400), 'Make backup inputs read-only');
    $before = array_map(static fn (string $path): array => [hash_file('sha256', $path), fileperms($path) & 0777],
        [$archive, $manifest, $secretFile]);
    $artifact = ['--archive', $archive, '--manifest', $manifest];
    $args = [...$artifact, '--expect-archive', $digest, '--secret-key', $secretFile, '--output', $signature];
    $signed = [...$artifact, '--signature', $signature, '--public-key', $publicFile];
    [$help, $output] = signingCommand('sign-backup-artifact.php', ['--help']);
    signingCheck($help === 0 && str_contains($output, '--expect-archive'), 'Document expected digest in CLI help');

    $report = signingRun($args);
    signingCheck($report['archive_sha256'] === $digest && file_get_contents($signature) === $reference
        && (fileperms($signature) & 0777) === 0600, 'Exact canonical Ed25519 signature, fixed report and private file mode');
    signingRun($args, 1, 'output_exists');
    signingCheck(file_get_contents($signature) === $reference && glob("$directory/.backup-sign-*") === [], 'Existing output bytes and cleanup');
    $verify = signingReport('verify-backup-artifact.php', [...$signed, '--json'], 0, 'verified');
    signingCheck($verify['authenticity'] === 'verified_against_supplied_key', 'Independent public key verifies exact published bytes');
    $readiness = signingReport('backup-restore-readiness.php', [...$signed, '--expect-archive', $digest], 0, 'signed_identity_verified');
    signingCheck($readiness['status'] === 'manual_review_required' && $readiness['restore']['status'] === 'not_attempted'
        && $readiness['archive_identity']['status'] === 'matched', 'Verification and restore approval remain independent');

    $options[PDO::ATTR_EMULATE_PREPARES] = $options[PDO::MYSQL_ATTR_MULTI_STATEMENTS] = true;
    $restore = new PDO($dsn, $user, $password, $options);
    $restore->exec("USE $target");
    signingCheck($restore->query('SELECT DATABASE()')->fetchColumn() === $target
        && $restore->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fresh isolated restore target');
    signingRestore($restore, $archive, $knownSql, $readiness, $digest);
    signingCheck(signingSchema($restore) === $schema && signingRows($restore) === $literalRows
        && (int) $restore->query('SELECT @@session.foreign_key_checks')->fetchColumn() === 1, 'Exact restored data and schema metadata');
    try {
        $restore->exec("INSERT INTO a_child VALUES (19, 1, NULL, '')");
        throw new RuntimeException('An orphan was accepted by the restored schema');
    } catch (PDOException $error) {
        signingCheck(($error->errorInfo[0] ?? null) === '23000' && (int) ($error->errorInfo[1] ?? 0) === 1452,
            'Restored schema rejects orphan data');
    }
    signingCheck(signingRows($restore) === $literalRows, 'Orphan attempt leaves restored rows unchanged');

    signingFaults($directory, $args, $publicFile);
    signingCheck($before === array_map(static fn (string $path): array => [hash_file('sha256', $path), fileperms($path) & 0777],
        [$archive, $manifest, $secretFile]), 'All original inputs remain byte-identical with original modes');
    if ($mode === '--benchmark') {
        signingBenchmark($directory, $dump, $secretFile, $publicFile);
    }
    printf("REL-034 PHP %s / SQL %s: signed CLI chain, exact schema/data restore and fail-closed cases passed (%.3f s).\n",
        PHP_VERSION, $engine, (hrtime(true) - $started) / 1e9);
} finally {
    $restore = null;
    foreach (array_reverse($owned) as $schema) {
        $pdo->exec("DROP DATABASE $schema");
    }
    foreach (new FilesystemIterator($directory) as $file) {
        unlink($file->getPathname());
    }
    rmdir($directory);
}
