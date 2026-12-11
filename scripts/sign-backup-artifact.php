<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupArtifactSigner;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

function backupSigningOptions(array $arguments): array
{
    $required = ['--archive', '--manifest', '--expect-archive', '--secret-key', '--output'];
    $options = [];
    for ($index = 0; $index < count($arguments); $index += 2) {
        $name = $arguments[$index];
        $value = $arguments[$index + 1] ?? '';
        if (!in_array($name, $required, true) || isset($options[$name]) || $value === '' || str_starts_with($value, '--')) {
            throw new InvalidArgumentException('invalid_options');
        }
        $options[$name] = $value;
    }
    if (count($options) !== count($required)) {
        throw new InvalidArgumentException('invalid_options');
    }
    return $options;
}

$arguments = array_slice($argv, 1);
if ($arguments === ['--help']) {
    echo <<<'HELP'
Sign a local backup manifest offline after verifying the ZIP and its independent SHA-256.

Usage:
  php scripts/sign-backup-artifact.php --archive FILE --manifest FILE
      --expect-archive SHA256 --secret-key FILE --output FILE

  --archive         Stable local ZIP, up to 512 MiB.
  --manifest        Detached canonical v1 JSON, up to 1 MiB.
  --expect-archive  Independently obtained SHA-256, 64 lowercase hex characters.
  --secret-key      Raw 64-byte Sodium Ed25519 secret key from an operator-only file (0600 or 0400).
  --output          New detached signature file in an operator-controlled local directory.

Use regular local files and paths without symbolic links. The output directory must
support hard links. Allow room for one private temporary copy of the ZIP.
Verify with the independently trusted public key before using the backup.
The result is one JSON record. Exit codes: 0 signed, 1 failed, 2 invalid input,
3 required dependency missing. Use --help for this usage.

HELP;
    exit(0);
}

// Keep diagnostics within a fixed vocabulary. Local paths and secret bytes never enter the report.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$report = ['report_version' => 1, 'status' => 'rejected', 'code' => 'signing_failed'];
$exit = 1;
try {
    $options = backupSigningOptions($arguments);
    BackupArtifactSigner::sign($options['--archive'], $options['--manifest'], $options['--expect-archive'],
        $options['--secret-key'], $options['--output']);
    $report = ['report_version' => 1, 'status' => 'signed', 'code' => 'signature_published',
        'archive_sha256' => $options['--expect-archive']];
    $exit = 0;
} catch (InvalidArgumentException $error) {
    $report['status'] = 'input_error';
    $code = $error->getMessage();
    $report['code'] = in_array($code, ['invalid_expected_sha256', 'invalid_input_file', 'invalid_local_path', 'invalid_options',
        'invalid_output_directory', 'invalid_secret_key', 'invalid_secret_key_file', 'limits_exceeded'], true) ? $code : 'invalid_input';
    $exit = 2;
} catch (RuntimeException $error) {
    $code = $error->getMessage();
    if ($code === 'dependency_missing') {
        $report['status'] = 'dependency_missing';
        $report['code'] = $code;
        $exit = 3;
    } elseif (in_array($code, ['archive_mismatch', 'expected_archive_mismatch', 'input_changed', 'input_lock_unavailable',
        'invalid_manifest', 'output_directory_changed', 'output_exists', 'publication_failed', 'snapshot_failed', 'staging_failed'], true)) {
        $report['code'] = $code;
    }
} catch (Throwable) {
    // Unexpected internal errors share the generic failure code.
}
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
exit($exit);
