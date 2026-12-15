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
  For an operational evidence packet, add to the offline evidence arguments:
      --operator-checklist --operational-evidence-stdin [--require-bound-rehearsal]
      --expect-candidate-commit SHA --expect-prior-commit SHA
      --expect-observation-id HEX32 --evidence-since YYYY-MM-DDTHH:MM:SSZ

Use canonical inventories from release-compare.php and stable local files.
Supply the three expected lowercase SHA-256 digests and raw Ed25519 public key
from trusted independent sources. Missing evidence is reported explicitly.
--operator-checklist adds offline observations and unverified target gates for manual review.
--maintenance-plan-stdin reads one bounded read-only claims plan from stdin.
Its observations remain unverified operator input and cannot change target gates.
--staging-rehearsal-stdin accepts rehearsal report formats V1 through V6 as unverified operator input.
--require-same-dataset requires the V6 journey for this input and reports partial
or blocked outcomes without crediting a complete fixture result. Supply the four
independently selected observation arguments above to also check run freshness and identity.
--operational-evidence-stdin correlates disposable v4/v5 reports with independent
commit, observation ID and time-window arguments. It adds a target checklist and
displays fixture measurements separately from target RPO/RTO and authorization.
--require-bound-rehearsal requires linked V4/V5 records with consistent recorded
chronology, a bound fixture artifact digest where observed, and receipt linkage.
--candidate-acceptance-stdin reads one release-candidate manifest. Use it with
--operator-checklist and all four independent observation arguments above.
--expect-fixture-artifact SHA256 independently pins the disposable ZIP when observed.
Hosted CI and target approval remain separate from this manifest.

Exit 0: offline evidence verified, manual review required.
Exit 1: evidence missing, unverified, blocked or mismatched.
Exit 2: invalid options, expected digest syntax or evidence input.
Restore, compatibility, rollback and owner approval remain separate gates.

HELP;
    exit(0);
}

$inputs = [
    '--baseline' => ['source', 'baseline'], '--candidate' => ['source', 'candidate'],
    '--archive' => ['backup', 'archive'], '--manifest' => ['backup', 'manifest'],
    '--signature' => ['backup', 'signature'], '--public-key' => ['backup', 'public_key'],
    '--expect-baseline' => ['expected', 'baseline'], '--expect-candidate' => ['expected', 'candidate'], '--expect-archive' => ['expected', 'archive'],
    '--expect-candidate-commit' => ['operational', 'candidate'], '--expect-prior-commit' => ['operational', 'prior'],
    '--expect-observation-id' => ['operational', 'id'], '--evidence-since' => ['operational', 'since'],
    '--expect-fixture-artifact' => ['fixture', 'artifact'],
];
$evidence = ['source' => [], 'backup' => [], 'expected' => [], 'operational' => [], 'fixture' => []];
$valid = true;
$checklist = false;
$requireBound = false;
$requireSameDataset = false;
$stdin = null;
for ($index = 0; $index < count($arguments);) {
    $option = $arguments[$index++];
    if ($option === '--operator-checklist' && !$checklist) {
        $checklist = true;
        continue;
    }
    if ($option === '--require-bound-rehearsal' && !$requireBound) {
        $requireBound = true;
        continue;
    }
    if ($option === '--require-same-dataset' && !$requireSameDataset) {
        $requireSameDataset = true;
        continue;
    }
    if ($stdin === null && in_array($option, ['--maintenance-plan-stdin', '--staging-rehearsal-stdin',
        '--operational-evidence-stdin', '--candidate-acceptance-stdin'], true)) {
        $stdin = $option;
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
$observationArguments = count($evidence['operational']);
$valid = $valid && ($stdin === null || $checklist)
    && (!$requireBound || $stdin === '--operational-evidence-stdin')
    && (!$requireSameDataset || $stdin === '--staging-rehearsal-stdin')
    && ($evidence['fixture'] === [] || $stdin === '--candidate-acceptance-stdin')
    && match (true) {
        in_array($stdin, ['--operational-evidence-stdin', '--candidate-acceptance-stdin'], true) => $observationArguments === 4,
        $requireSameDataset => in_array($observationArguments, [0, 4], true),
        default => $observationArguments === 0,
    };
$report = $valid
    ? ReleaseReadiness::inspect($evidence['source'], $evidence['backup'], $evidence['expected'])
    : ReleaseReadiness::invalidOptions();
if ($valid && $stdin !== null) {
    $limit = match ($stdin) {
        '--maintenance-plan-stdin' => ReleaseReadiness::MAINTENANCE_PLAN_LIMIT,
        '--staging-rehearsal-stdin' => ReleaseReadiness::STAGING_REHEARSAL_LIMIT,
        '--operational-evidence-stdin' => ReleaseReadiness::OPERATIONAL_EVIDENCE_LIMIT,
        '--candidate-acceptance-stdin' => ReleaseReadiness::CANDIDATE_ACCEPTANCE_LIMIT,
    };
    $bytes = stream_get_contents(STDIN, $limit + 1);
    $json = is_string($bytes) ? $bytes : '';
    $report = match ($stdin) {
        '--maintenance-plan-stdin' => $report->withMaintenancePlan($json),
        '--staging-rehearsal-stdin' => $report->withStagingRehearsal($json, $requireSameDataset, $evidence['operational']),
        '--operational-evidence-stdin' => $report->withOperationalEvidence($json, ...($evidence['operational'] + ['requireBound' => $requireBound])),
        '--candidate-acceptance-stdin' => $report->withCandidateAcceptance($json, $evidence['operational'], $evidence['fixture']['artifact'] ?? null),
    };
}
echo json_encode($report->toArray($checklist), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
exit($report->exitCode);
