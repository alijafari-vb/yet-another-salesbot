<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Cron\Backup\BackupRestoreReadiness;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

function restoreReadinessOptions(array $arguments): ?array
{
    $options = [];
    for ($index = 0; $index < count($arguments); $index += 2) {
        $option = $arguments[$index];
        $value = $arguments[$index + 1] ?? '';
        if (!in_array($option, ['--archive', '--manifest', '--signature', '--public-key', '--expect-archive'], true)
            || isset($options[$option]) || $value === '' || str_starts_with($value, '--')) {
            return null;
        }
        $options[$option] = $value;
    }
    return $options;
}

$arguments = array_slice($argv, 1);
if ($arguments === ['--help']) {
    echo <<<'HELP'
Check signed backup restore evidence offline and print one versioned JSON report.

Usage:
  php scripts/backup-restore-readiness.php --archive FILE.zip --manifest FILE.json
      --signature FILE.sig --public-key FILE.pub --expect-archive SHA256

Use stable, readable regular files under your control. Supply the trusted raw
32-byte Ed25519 public key and the expected lowercase ZIP SHA-256 independently.
The detached Ed25519 signature is 64 raw bytes. Missing evidence is reported.

Exit 0: signed archive identity and SQL entry verified, manual review required.
Exit 1: missing or unverified evidence. Exit 2: invalid options or digest syntax.
The report describes a point-in-time check and does not execute a restore.

HELP;
    exit(0);
}
$options = restoreReadinessOptions($arguments);
if ($options === null) {
    $report = BackupRestoreReadiness::invalidOptions();
} else {
    $paths = [];
    foreach (['archive', 'manifest', 'signature', 'public-key'] as $name) {
        if (isset($options['--' . $name])) {
            $paths[str_replace('-', '_', $name)] = $options['--' . $name];
        }
    }
    $report = BackupRestoreReadiness::inspect($paths, $options['--expect-archive'] ?? null);
}
echo json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
exit($report->exitCode);
