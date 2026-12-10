<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupArtifactManifest;
use Faoxima\Cron\Backup\BackupRuntime;

function checkArtifact(bool $condition, string $test): void
{
    if (!$condition) {
        throw new LogicException($test);
    }
}

function rejectArtifact(callable $run, string $reason): void
{
    try {
        $run();
    } catch (RuntimeException $error) {
        checkArtifact(str_contains($error->getMessage(), $reason), 'Unexpected rejection: ' . $error->getMessage());
        return;
    }
    throw new LogicException('Expected an artifact rejection: ' . $reason);
}

function fixtureArtifact(string $work, string $name, string $sql, string $payload): BackupArtifactManifest
{
    $staging = "$work/$name.work.zip";
    $zip = new ZipArchive();
    checkArtifact($zip->open($staging, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'Open work ZIP');
    $entries = [
        'vpnbot/data.bin' => BackupRuntime::addFileToZip($zip, $payload, 'vpnbot/data.bin'),
        'vpnbot/empty/' => null,
        'backup.sql' => BackupRuntime::addFileToZip($zip, $sql, 'backup.sql'),
    ];
    checkArtifact($zip->addEmptyDir('vpnbot/empty') && $zip->setArchiveComment('original fixture container')
        && $zip->close(), 'Finalize work ZIP');
    return BackupRuntime::persistArtifact($staging, "$work/$name.zip", $entries);
}

function fixtureArchiveDigest(string $path): array
{
    clearstatcache(true, $path);
    return ['size' => filesize($path), 'sha256' => hash_file('sha256', $path)];
}

function writeArtifactFixturePayload(string $payload, int $chunks): void
{
    $out = fopen($payload, 'xb');
    checkArtifact(is_resource($out), 'Open synthetic fixture payload');
    try {
        for ($i = 0; $i < $chunks; $i++) {
            checkArtifact(fwrite($out, random_bytes(65536)) === 65536, 'Write synthetic fixture payload');
        }
    } finally {
        fclose($out);
    }
}

function benchmarkArtifact(string $work, string $sql): void
{
    $payload = "$work/benchmark.bin";
    writeArtifactFixturePayload($payload, 128);
    $manifest = fixtureArtifact($work, 'benchmark', $sql, $payload);
    $path = "$work/benchmark.zip";
    $compare = [
        'legacy_entry_sha256' => static fn () => BackupRuntime::verifyArchive($path, $manifest->entries),
        'manifest_archive_and_entries' => static fn () => BackupRuntime::verifyArtifact($path, $manifest),
    ];
    foreach ($compare as $run) {
        $run();
    }
    $times = $peak = [];
    for ($i = 0; $i < 7; $i++) {
        foreach ($i % 2 === 0 ? $compare : array_reverse($compare) as $name => $run) {
            memory_reset_peak_usage();
            $memory = memory_get_usage();
            $started = hrtime(true);
            $run();
            $times[$name][] = (hrtime(true) - $started) / 1e6;
            $peak[$name][] = memory_get_peak_usage() - $memory;
        }
    }
    foreach ($times as $name => $measurements) {
        sort($measurements, SORT_NUMERIC);
        printf("REL-014 PHP %s %s archive_bytes=%d median_ms=%.2f max_php_peak_delta_bytes=%d\n",
            PHP_VERSION, $name, $manifest->archive['size'], $measurements[3], max($peak[$name]));
    }
}

if (PHP_SAPI !== 'cli') {
    exit(2);
}
// REL-015 uses the same artifact producer without running this script's assertions.
if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}
$mode = $argv[1] ?? '';
if ($argc > 2 || !in_array($mode, ['', '--signed', '--benchmark'], true)) {
    fwrite(STDERR, "Usage: php scripts/tests/rel-014-backup-artifact.php [--signed|--benchmark]\n");
    exit(2);
}
if ($mode === '--signed' && !function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "REL-014 signed fixture requires Sodium.\n");
    exit(2);
}
require __DIR__ . '/../../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

$temp = realpath(sys_get_temp_dir());
checkArtifact($temp !== false, 'Resolve the temporary directory');
$work = $temp . '/rel-014-artifact-' . bin2hex(random_bytes(6));
checkArtifact(mkdir($work, 0700), 'Create a private artifact fixture directory');
$logFilePath = "$work/backup.log";
try {
    $sql = "$work/backup.sql";
    $payload = "$work/data.bin";
    checkArtifact(file_put_contents($sql, 'SELECT 41;') === 10, 'Write synthetic SQL');
    checkArtifact(file_put_contents($payload, "\x00\xff\x0a") === 3, 'Write synthetic binary data');
    $manifest = fixtureArtifact($work, 'original', $sql, $payload);
    $original = "$work/original.zip";
    $json = $manifest->toJson();
    $decoded = BackupArtifactManifest::fromJson($json);
    checkArtifact($decoded->toJson() === $json && $decoded->archive === fixtureArchiveDigest($original), 'Canonical round-trip binds the ZIP bytes');
    checkArtifact((new BackupArtifactManifest($decoded->archive, array_reverse($decoded->entries)))->toJson() === $json, 'Order of source entries does not affect the encoding');
    checkArtifact($decoded->entries['vpnbot/empty/'] === null && $decoded->entries['vpnbot/data.bin']['size'] === 3, 'Directory and file entries round-trip');
    BackupRuntime::verifyArtifact($original, $decoded);
    BackupRuntime::verifyArchive($original);

    foreach ([
        [$json . "\n", 'not canonical'],
        [str_replace('"version":1', '"version":2', $json), 'format or version'],
        [str_replace('"version":1', '"version":1,"version":1', $json), 'not canonical'],
        [str_replace('"version":1', '"version":1,"extra":0', $json), 'not canonical'],
        [str_replace('"vpnbot/data.bin"', '"../data.bin"', $json), 'entry name'],
        [str_replace('"vpnbot/empty/":null', '"vpnbot/empty":null', $json), 'entry type'],
        [str_replace($manifest->archive['sha256'], str_repeat('g', 64), $json), 'digest is invalid'],
        [substr($json, 0, -1), 'invalid JSON'],
    ] as [$badJson, $reason]) {
        rejectArtifact(static fn () => BackupArtifactManifest::fromJson($badJson), $reason);
    }

    $wrong = "$work/wrong.zip";
    checkArtifact(copy($original, $wrong), 'Copy archive for wrong-artifact case');
    $zip = new ZipArchive();
    checkArtifact($zip->open($wrong) === true && $zip->setArchiveComment('modified fixture container') && $zip->close(), 'Change the ZIP container while keeping its contents');
    checkArtifact(fixtureArchiveDigest($wrong)['size'] === $manifest->archive['size'], 'Wrong archive must have the same size');
    BackupRuntime::verifyArchive($wrong, $manifest->entries);
    rejectArtifact(static fn () => BackupRuntime::verifyArtifact($wrong, $manifest), 'archive digest');

    $changed = "$work/changed.zip";
    checkArtifact(copy($original, $changed), 'Copy archive for changed SQL case');
    checkArtifact($zip->open($changed) === true && $zip->addFromString('backup.sql', 'SELECT 42;') && $zip->close(), 'Overwrite SQL with same-length content and valid ZIP CRC');
    BackupRuntime::verifyArchive($changed);
    rejectArtifact(static fn () => BackupRuntime::verifyArtifact($changed, $manifest), 'archive digest');
    $wrongEntries = new BackupArtifactManifest(fixtureArchiveDigest($changed), $manifest->entries);
    rejectArtifact(static fn () => BackupRuntime::verifyArtifact($changed, $wrongEntries), 'entry failed its integrity check');

    $missing = "$work/missing.zip";
    checkArtifact(copy($original, $missing), 'Copy archive for missing-entry case');
    checkArtifact($zip->open($missing) === true && $zip->deleteName('vpnbot/data.bin') && $zip->close(), 'Delete the required payload from a valid ZIP');
    $missingEntries = new BackupArtifactManifest(fixtureArchiveDigest($missing), $manifest->entries);
    rejectArtifact(static fn () => BackupRuntime::verifyArtifact($missing, $missingEntries), 'entry count');

    $truncated = "$work/truncated.zip";
    checkArtifact(file_put_contents($truncated, substr((string) file_get_contents($original), 0, 20)) === 20, 'Simulate an interrupted ZIP write');
    rejectArtifact(static fn () => BackupRuntime::persistArtifact($truncated, "$work/late.zip", $manifest->entries), 'could not be reopened');
    checkArtifact(!file_exists("$work/late.zip") && !file_exists("$work/late.zip.part"), 'Interrupted write must leave no publication or staging fragment');

    if ($mode === '--signed') {
        $pair = sodium_crypto_sign_keypair();
        $public = sodium_crypto_sign_publickey($pair);
        $signature = sodium_crypto_sign_detached($json, sodium_crypto_sign_secretkey($pair));
        sodium_memzero($pair);
        $decoded->verifyDetachedSignature($signature, $public);
        BackupRuntime::verifyArtifact($original, $decoded);
        $badSignature = $signature;
        $badSignature[0] = $badSignature[0] ^ "\x01";
        rejectArtifact(static fn () => $decoded->verifyDetachedSignature($badSignature, $public), 'signature is invalid');
        rejectArtifact(static fn () => $decoded->verifyDetachedSignature('', $public), 'signature is invalid');
        $otherPair = sodium_crypto_sign_keypair();
        $otherPublic = sodium_crypto_sign_publickey($otherPair);
        sodium_memzero($otherPair);
        rejectArtifact(static fn () => $decoded->verifyDetachedSignature($signature, $otherPublic), 'signature is invalid');
        rejectArtifact(static fn () => $wrongEntries->verifyDetachedSignature($signature, $public), 'signature is invalid');
        rejectArtifact(static fn () => BackupRuntime::verifyArtifact($wrong, $decoded), 'archive digest');
        echo "REL-014 ephemeral Ed25519 verification, invalid signature and wrong artifact passed.\n";
    }
    if ($mode === '--benchmark') {
        benchmarkArtifact($work, $sql);
    }
    echo "REL-014 artifact round-trip, manifest, integrity and interrupted write passed.\n";
} finally {
    foreach (new FilesystemIterator($work) as $file) {
        checkArtifact(unlink($file->getPathname()), 'Remove the owned fixture file');
    }
    checkArtifact(rmdir($work), 'Remove the private fixture directory');
}
