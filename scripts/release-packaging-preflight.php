<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Core\Release\PackagingPreflight;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

if (array_slice($argv, 1) === ['--help']) {
    echo <<<'HELP'
Review one stable, authorized, disposable release staging directory offline.

Usage:
  php scripts/release-packaging-preflight.php --root DIRECTORY

The versioned JSON report embeds the complete REL-036 hygiene report and
fixed operator guidance. Review the approved package scope separately.
The original hygiene limits apply. Keep reports outside the candidate tree.

Exit codes:
  0 passed
  1 violations_found
  2 input_error
  3 incomplete

HELP;
    exit(0);
}

ini_set('display_errors', '0');
ini_set('log_errors', '0');
$report = $argc === 3 && $argv[1] === '--root' && !str_starts_with($argv[2], '--')
    ? PackagingPreflight::inspect($argv[2])
    : PackagingPreflight::invalidArguments();
echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";

exit(match ($report['status']) {
    'passed' => 0,
    'violations_found' => 1,
    'input_error' => 2,
    'incomplete' => 3,
});
