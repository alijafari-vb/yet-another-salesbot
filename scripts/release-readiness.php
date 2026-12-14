<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Core\Release\ReleaseReadiness;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require __DIR__ . '/../src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

$arguments = array_slice($argv, 1);
if ($arguments === ['--help']) {
    echo <<<'HELP'
Combine local release and signed backup evidence for manual review. Outputs JSON.

Usage:
  php scripts/release-readiness.php --baseline FILE.json --candidate FILE.json
      --expect-baseline SHA256 --expect-candidate SHA256 --archive FILE.zip
      --manifest FILE.json --signature FILE.sig --public-key FILE.pub --expect-archive SHA256
      [--operator-checklist [--maintenance-plan-stdin | --staging-rehearsal-stdin]]

Use canonical inventories from release-compare.php and stable local files.
Supply the three expected lowercase SHA-256 digests and raw Ed25519 public key
from trusted independent sources. Missing evidence is reported explicitly.
--operator-checklist adds offline observations and unverified target gates for manual review.
--maintenance-plan-stdin reads one bounded read-only claims plan from stdin.
Its observations remain unverified operator input and cannot change target gates.
--staging-rehearsal-stdin accepts rehearsal report formats v1 through v3 as unverified operator input.
V3 displays bounded signed data restore and prior-code evidence for the disposable rollback profile.

Exit 0: offline evidence verified, manual review required.
Exit 1: evidence missing, unverified or mismatched.
Exit 2: invalid options, expected digest syntax or source inventory input.
Restore, compatibility, rollback and owner approval remain separate gates.

HELP;
    exit(0);
}

$inputs = [
    '--baseline' => ['source', 'baseline'], '--candidate' => ['source', 'candidate'],
    '--archive' => ['backup', 'archive'], '--manifest' => ['backup', 'manifest'],
    '--signature' => ['backup', 'signature'], '--public-key' => ['backup', 'public_key'],
    '--expect-baseline' => ['expected', 'baseline'], '--expect-candidate' => ['expected', 'candidate'], '--expect-archive' => ['expected', 'archive'],
];
$evidence = ['source' => [], 'backup' => [], 'expected' => []];
$valid = true;
$checklist = false;
$maintenancePlan = false;
$stagingRehearsal = false;
for ($index = 0; $index < count($arguments);) {
    $option = $arguments[$index++];
    if ($option === '--operator-checklist' && !$checklist) {
        $checklist = true;
        continue;
    }
    if ($option === '--maintenance-plan-stdin' && !$maintenancePlan) {
        $maintenancePlan = true;
        continue;
    }
    if ($option === '--staging-rehearsal-stdin' && !$stagingRehearsal) {
        $stagingRehearsal = true;
        continue;
    }
    $value = $arguments[$index++] ?? '';
    if (!isset($inputs[$option]) || $value === '' || str_starts_with($value, '--')) {
        $valid = false;
        break;
    }
    [$group, $field] = $inputs[$option];
    if (isset($evidence[$group][$field])) {
        $valid = false;
        break;
    }
    $evidence[$group][$field] = $value;
}
$valid = $valid && ((!$maintenancePlan && !$stagingRehearsal) || $checklist) && !($maintenancePlan && $stagingRehearsal);
$report = $valid
    ? ReleaseReadiness::inspect($evidence['source'], $evidence['backup'], $evidence['expected'])
    : ReleaseReadiness::invalidOptions();
if ($valid && $maintenancePlan) {
    $bytes = stream_get_contents(STDIN, ReleaseReadiness::MAINTENANCE_PLAN_LIMIT + 1);
    $report = $report->withMaintenancePlan(is_string($bytes) ? $bytes : '');
}
if ($valid && $stagingRehearsal) {
    $bytes = stream_get_contents(STDIN, ReleaseReadiness::STAGING_REHEARSAL_LIMIT + 1);
    $report = $report->withStagingRehearsal(is_string($bytes) ? $bytes : '');
}
echo json_encode($report->toArray($checklist), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
exit($report->exitCode);
