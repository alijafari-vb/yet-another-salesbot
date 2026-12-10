<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupArtifactManifest;
use Faoxima\Cron\Backup\BackupArtifactReport;
use Faoxima\Cron\Backup\BackupRuntime;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

const VERIFY_BACKUP_MANIFEST_BYTES = 1_048_576;
const VERIFY_BACKUP_ARCHIVE_BYTES = 536_870_912;
const VERIFY_BACKUP_MAX_ENTRIES = 4096;
const VERIFY_BACKUP_TOTAL_ENTRY_BYTES = 1_073_741_824;

function verifierHelp(): string
{
    return <<<'HELP'
Verify one local backup artifact without extracting or restoring it.

Usage:
  php scripts/verify-backup-artifact.php --archive FILE --manifest FILE
      [--signature FILE --public-key FILE] [--json]
  php scripts/verify-backup-artifact.php --help

  --archive      Existing backup ZIP (up to 512 MiB).
  --manifest     Detached canonical JSON manifest (up to 1 MiB).
  --signature    Raw 64-byte Ed25519 signature. Requires --public-key.
  --public-key   Raw 32-byte Ed25519 verification key supplied independently.
  --json         One versioned JSON result on stdout, including failures.

Use stable, readable regular files under your control.
Limits: 4,096 manifest entries and 1 GiB total uncompressed entry bytes.
Without signature options, authenticity remains unchecked. Signed mode
checks the signature against the supplied key. Choose a key you trust.

Exit codes: 0 verified, 1 verification failed, 2 invalid input or options,
3 required dependency missing.

HELP;
}

function verifierArguments(array $arguments): array
{
    $options = [];
    for ($index = 0; $index < count($arguments); $index++) {
        $argument = $arguments[$index];
        if (!in_array($argument, ['--archive', '--manifest', '--signature', '--public-key', '--json'], true)
            || array_key_exists($argument, $options)) {
            throw new InvalidArgumentException('Unknown or repeated option. Run with --help for usage.');
        }
        if ($argument === '--json') {
            $options[$argument] = true;
            continue;
        }
        $value = $arguments[++$index] ?? '';
        if ($value === '' || str_starts_with($value, '--')) {
            throw new InvalidArgumentException('A file option needs a path. Run with --help for usage.');
        }
        $options[$argument] = $value;
    }
    if (!isset($options['--archive'], $options['--manifest'])) {
        throw new InvalidArgumentException('Supply both --archive and --manifest. Run with --help for usage.');
    }
    if (isset($options['--signature']) !== isset($options['--public-key'])) {
        throw new InvalidArgumentException('Supply --signature and --public-key together.');
    }
    return $options;
}

function verifierFileState(array $stat): array
{
    // atime can change during a successful read.
    return array_intersect_key($stat, array_flip(['dev', 'ino', 'mode', 'size', 'mtime', 'ctime']));
}

function verifierLocalFile(string $input, string $label, int $maxBytes): array
{
    if (str_contains($input, '://')) {
        throw new InvalidArgumentException("The $label must be a local file.");
    }
    clearstatcache(true, $input);
    $initial = @lstat($input);
    if ($initial === false || ($initial['mode'] & 0170000) !== 0100000 || !is_readable($input)) {
        throw new InvalidArgumentException("The $label must be a readable regular file. Symbolic links are refused.");
    }
    $path = realpath($input);
    $resolved = $path === false ? false : @lstat($path);
    if ($resolved === false || verifierFileState($initial) !== verifierFileState($resolved)) {
        throw new InvalidArgumentException("The $label changed while resolving its path.");
    }
    if ($resolved['size'] < 1 || $resolved['size'] > $maxBytes) {
        throw new InvalidArgumentException("The $label is empty or exceeds its size limit.");
    }
    return [$path, verifierFileState($resolved)];
}

function verifierReadFile(string $input, string $label, int $maxBytes): string
{
    [$path, $expected] = verifierLocalFile($input, $label, $maxBytes);
    $stream = @fopen($path, 'rb');
    if ($stream === false) {
        throw new InvalidArgumentException("The $label could not be opened.");
    }
    try {
        $opened = fstat($stream);
        if ($opened === false || verifierFileState($opened) !== $expected) {
            throw new InvalidArgumentException("The $label changed while opening it.");
        }
        $data = @stream_get_contents($stream, $maxBytes + 1);
        $final = fstat($stream);
        if (!is_string($data) || strlen($data) !== $expected['size']
            || !feof($stream) || $final === false || verifierFileState($final) !== $expected) {
            throw new InvalidArgumentException("The $label changed or could not be read completely.");
        }
        return $data;
    } finally {
        fclose($stream);
    }
}

function verifierManifestFits(BackupArtifactManifest $manifest): bool
{
    if ($manifest->archive['size'] > VERIFY_BACKUP_ARCHIVE_BYTES || count($manifest->entries) > VERIFY_BACKUP_MAX_ENTRIES) {
        return false;
    }
    $remaining = VERIFY_BACKUP_TOTAL_ENTRY_BYTES;
    foreach ($manifest->entries as $entry) {
        $size = $entry['size'] ?? 0;
        if ($size > $remaining) {
            return false;
        }
        $remaining -= $size;
    }
    return true;
}

function verifyBackupArtifact(array $arguments): BackupArtifactReport
{
    $signed = in_array('--signature', $arguments, true) || in_array('--public-key', $arguments, true);
    try {
        $options = verifierArguments($arguments);
    } catch (InvalidArgumentException $error) {
        return BackupArtifactReport::rejected(BackupArtifactReport::INPUT_ERROR, $signed, 'invalid_options', $error->getMessage());
    }
    if (!class_exists(ZipArchive::class) || !method_exists(ZipArchive::class, 'getStreamIndex')
        || !function_exists('hash_init') || !function_exists('hash_update_stream')
        || !function_exists('hash_final') || !function_exists('hash_equals')) {
        return BackupArtifactReport::rejected(BackupArtifactReport::DEPENDENCY_MISSING, $signed, 'archive_dependency_missing',
            'Enable PHP ZipArchive with entry streaming and SHA-256 support.');
    }
    if ($signed && !function_exists('sodium_crypto_sign_verify_detached')) {
        return BackupArtifactReport::rejected(BackupArtifactReport::DEPENDENCY_MISSING, true, 'signature_dependency_missing',
            'Enable PHP Sodium for signed verification.');
    }
    try {
        [$archivePath, $archiveState] = verifierLocalFile($options['--archive'], 'archive', VERIFY_BACKUP_ARCHIVE_BYTES);
        $json = verifierReadFile($options['--manifest'], 'manifest', VERIFY_BACKUP_MANIFEST_BYTES);
        if ($signed) {
            $signature = verifierReadFile($options['--signature'], 'signature', SODIUM_CRYPTO_SIGN_BYTES);
            $publicKey = verifierReadFile($options['--public-key'], 'public key', SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES);
        }
    } catch (InvalidArgumentException $error) {
        return BackupArtifactReport::rejected(BackupArtifactReport::INPUT_ERROR, $signed, 'invalid_file', $error->getMessage());
    }
    try {
        $manifest = BackupArtifactManifest::fromJson($json);
    } catch (RuntimeException) {
        return BackupArtifactReport::rejected(BackupArtifactReport::VERIFICATION_FAILED, $signed, 'invalid_manifest',
            'Use the canonical version 1 manifest that belongs to this ZIP.');
    }
    if (!verifierManifestFits($manifest)) {
        return BackupArtifactReport::rejected(BackupArtifactReport::INPUT_ERROR, $signed, 'limits_exceeded',
            'Archive or manifest inventory exceeds the verification limits. See --help.');
    }
    if ($signed) {
        try {
            $manifest->verifyDetachedSignature($signature, $publicKey);
        } catch (RuntimeException | SodiumException) {
            return BackupArtifactReport::rejected(BackupArtifactReport::VERIFICATION_FAILED, true, 'invalid_signature',
                'Signature verification failed. Check the manifest, signature and trusted public key.');
        }
    }
    try {
        if ($archiveState['size'] !== $manifest->archive['size']) {
            throw new RuntimeException('Unexpected archive size.');
        }
        BackupRuntime::verifyArtifact($archivePath, $manifest);
    } catch (RuntimeException) {
        return BackupArtifactReport::rejected(BackupArtifactReport::VERIFICATION_FAILED, $signed, 'archive_mismatch',
            'Archive integrity verification failed. Check that the ZIP matches the manifest and was copied completely.');
    }
    clearstatcache(true, $archivePath);
    $final = @lstat($archivePath);
    if ($final === false || verifierFileState($final) !== $archiveState) {
        return BackupArtifactReport::rejected(BackupArtifactReport::INPUT_ERROR, $signed, 'archive_changed',
            'The archive changed during verification. Use a stable local copy.');
    }
    return BackupArtifactReport::verified($manifest, $signed);
}

$arguments = array_slice($argv, 1);
if ($arguments === ['--help']) {
    echo verifierHelp();
    exit(0);
}
$report = verifyBackupArtifact($arguments);
$result = $report->toArray();
if (in_array('--json', $arguments, true)) {
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
} else {
    $stream = $report->exitCode === BackupArtifactReport::VERIFIED ? STDOUT : STDERR;
    fprintf($stream, "%s [%s]\n%s\nIntegrity: %s\nAuthenticity: %s\n",
        strtoupper(str_replace('_', ' ', $result['status'])), $result['code'], $report->message,
        $result['integrity'], str_replace('_', ' ', $result['authenticity']));
    if ($report->archive !== null) {
        fprintf($stream, "Archive: %d bytes, %d entries\nSHA-256: %s\n",
            $report->archive['bytes'], $report->archive['entries'], $report->archive['sha256']);
    }
}
exit($report->exitCode);
