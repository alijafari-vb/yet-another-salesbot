<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Core\Release\ConfigurationHygiene;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

if ($argv === [$argv[0], '--help']) {
    echo <<<'HELP'
Check the publication policy for one stable, authorized, disposable release tree.

Usage:
  php scripts/check-release-config-hygiene.php --root DIRECTORY

The offline check reports fixed rule IDs, counts and redacted relative paths.
It tests known private paths by name and verifies the exact approved public
templates and schema fixtures. A pass records this policy check only.

Use a local staged copy. Limits: 8,192 entries, 4,096 regular files, 16 levels,
256 bytes per relative path, 16 MiB per file and 256 MiB in total.
Use --help for this usage.

One versioned JSON result. Exit codes:
  0 passed
  1 violations_found
  2 input_error
  3 incomplete

HELP;
    exit(0);
}

// Suppress platform warnings, which may contain absolute paths or input bytes.
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$report = $argc === 3 && $argv[1] === '--root' && !str_starts_with($argv[2], '--')
    ? ConfigurationHygiene::inspect($argv[2])
    : ConfigurationHygiene::invalidArguments();
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
exit(match ($report['status']) {
    'passed' => 0,
    'violations_found' => 1,
    'input_error' => 2,
    default => 3,
});
