<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Core\Release\ReleaseComparison;
use Faoxima\Core\Release\ReleaseInventory;

if (PHP_SAPI !== 'cli') {
    exit(2);
}

require __DIR__ . '/../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

function releaseCompareHelp(): string
{
    return <<<'HELP'
Compare source inventories from two local release copies you control.

Usage:
  php scripts/release-compare.php inventory --root DIRECTORY --version LABEL
  php scripts/release-compare.php compare --baseline FILE.json --candidate FILE.json [--json]
  php scripts/release-compare.php --help

The inventory command writes canonical JSON to stdout. It reads PHP source
under src/ and JavaScript/CSS under app/assets/, skipping configuration,
generated paths, symbolic links, hard-linked source files and special files.
Use stable offline copies.
Limits: 4,096 files, 16 MiB per file, 256 MiB total, and 2 MiB per inventory.

The comparison reports all four file groups and review steps. With --json,
stdout contains one structured report, including input errors.
Exit codes: 0 inventory written or identical comparison, 1 differences,
2 input rejected. Comparison is a planning check. Restore and rollback
remain separate verification gates.

HELP;
}

function releaseCompareOptions(array $arguments, array $required, bool $allowJson): array
{
    $options = [];
    for ($i = 0; $i < count($arguments); $i++) {
        $option = $arguments[$i];
        if (array_key_exists($option, $options) || (!in_array($option, $required, true) && !($allowJson && $option === '--json'))) {
            throw new RuntimeException('Unknown or repeated option. Run with --help for usage.');
        }
        if ($option === '--json') {
            $options[$option] = true;
            continue;
        }
        $value = $arguments[++$i] ?? '';
        if ($value === '' || str_starts_with($value, '--')) {
            throw new RuntimeException('A required option is missing its value. Run with --help for usage.');
        }
        $options[$option] = $value;
    }
    if (array_diff($required, array_keys($options)) !== []) {
        throw new RuntimeException('Required options are missing. Run with --help for usage.');
    }
    return $options;
}

function printReleaseComparison(array $report): void
{
    printf("Release comparison: %s\n", $report['status']);
    foreach (['baseline', 'candidate'] as $side) {
        $identity = $report[$side];
        printf("%s: %s, %d files, %d bytes\n  Inventory SHA-256: %s\n",
            ucfirst($side), $identity['release'], $identity['files'], $identity['bytes'], $identity['inventory_sha256']);
    }
    if ($report['same_label_different_sources']) {
        echo "Review: the release labels match but the source files differ.\n";
    }
    foreach ($report['files'] as $group => $files) {
        printf("\n%s (%d)\n", ucfirst($group), $report['counts'][$group]);
        foreach ($files as $entry) {
            printf("  %s\n", $entry['path']);
            foreach (['before', 'after', 'file'] as $kind) {
                if (isset($entry[$kind])) {
                    $file = $entry[$kind];
                    printf("    %s: %d bytes, SHA-256 %s\n", $kind, $file['size'], $file['sha256']);
                }
            }
        }
    }
    echo "\nReview checklist\n";
    foreach ($report['review_checklist'] as $index => $step) {
        printf("  %d. %s\n", $index + 1, $step);
    }
    echo "\n" . $report['scope'] . "\n";
}

$arguments = array_slice($argv, 1);
if ($arguments === ['--help']) {
    echo releaseCompareHelp();
    exit(0);
}
$command = array_shift($arguments);
$json = $command === 'compare' && in_array('--json', $arguments, true);
try {
    if ($command === 'inventory') {
        $options = releaseCompareOptions($arguments, ['--root', '--version'], false);
        echo ReleaseInventory::build($options['--root'], $options['--version'])->toJson();
        exit(0);
    }
    if ($command !== 'compare') {
        throw new RuntimeException('Choose inventory or compare. Run with --help for usage.');
    }
    $options = releaseCompareOptions($arguments, ['--baseline', '--candidate'], true);
    $comparison = new ReleaseComparison(
        ReleaseInventory::fromFile($options['--baseline']),
        ReleaseInventory::fromFile($options['--candidate']),
    );
    $report = $comparison->toArray();
    if ($json) {
        echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    } else {
        printReleaseComparison($report);
    }
    exit($comparison->differs() ? 1 : 0);
} catch (RuntimeException $error) {
    if ($json) {
        echo json_encode(['report_version' => 1, 'status' => 'input_error', 'message' => $error->getMessage()], JSON_THROW_ON_ERROR) . "\n";
    } else {
        fwrite(STDERR, 'INPUT ERROR: ' . $error->getMessage() . "\n");
    }
    exit(2);
}
