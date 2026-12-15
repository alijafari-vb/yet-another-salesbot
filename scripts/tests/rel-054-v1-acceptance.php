<?php

declare(strict_types=1);

use Faoxima\Core\Release\ReleaseReadiness;

require_once __DIR__ . '/rel-051-recovery-observation.php';
require_once __DIR__ . '/rel-052-installed-journey-rollback.php';
require_once __DIR__ . '/rel-049-prior-revision-evidence.php';

try {
    rehearsalRequire($argc === 1 && getenv('FAOXIMA_TEST_DSN') === rehearsalDsn(V1_ACCEPTANCE_ANCHOR), 'acceptance_fixture_anchor');
    $root = dirname(__DIR__, 2);
    $env = rehearsalEnv(sys_get_temp_dir());
    $head = rehearsalProcess(['/usr/bin/git', 'rev-parse', 'HEAD'], $root, $env, 10);
    rehearsalRequire($head['exit'] === 0, 'acceptance_candidate_lookup');
    $candidate = trim($head['stdout']);
    $id = bin2hex(random_bytes(16));
    $since = gmdate('Y-m-d\TH:i:s\Z');
    $run = rel052RunJourney($root, V1_ACCEPTANCE_ANCHOR, ['--release-candidate', '--observation-id=' . $id]);
    echo $run['stdout'];
    $report = json_decode($run['stdout'], true, 12, JSON_THROW_ON_ERROR);
    rehearsalRequire($run['exit'] === 1 && ($report['candidate'] ?? null) === $candidate
        && ($report['status'] ?? null) === 'incomplete', 'acceptance_fixture_execution');
    $artifact = $report['rehearsal_observation']['artifact_sha256'];
    $args = ['--operator-checklist', '--candidate-acceptance-stdin', '--expect-candidate-commit', $candidate,
        '--expect-prior-commit', V1_PRIOR_REVISION, '--expect-observation-id', $id, '--evidence-since', $since];
    $withPin = $artifact === null ? $args : [...$args, '--expect-fixture-artifact', $artifact];
    [$exit, $output] = rel050Cli($run['stdout'], $withPin);
    $view = $output['operator_checklist'] ?? [];
    $proof = $view['candidate_acceptance'] ?? [];
    $baseline = ReleaseReadiness::inspect([], [], [])->toArray(true);
    rehearsalRequire($exit === 1 && $output['code'] === 'source_evidence_incomplete'
        && $view['target'] === $baseline['operator_checklist']['target'] && $output['gates'] === $baseline['gates']
        && $view['candidate_owner_decisions']['release_decision']['status'] === 'not_recorded'
        && $proof['gates']['hosted_ci'] === 'not_attested' && $proof['gates']['target'] === 'not_attempted'
        && $proof['gates']['legacy_upgrade_reconciliation'] === 'fixture_verified' && $proof['gates']['cleanup'] === 'complete'
        && $proof['receipt_sha256'] === $report['rehearsal_observation']['receipt_sha256']
        && $proof['ledger']['opening']['totals']['active'][1] === '18446744073709551770'
        && $proof['ledger']['opening']['totals']['archived'] === [3, '137', '72', '65']
        && $proof['ledger']['capture']['totals']['ledger_assigned'] === [7, '18446744073709628503', '34123', '18446744073709594380']
        && $proof['ledger']['capture']['totals']['ledger_unassigned'] === [4, '129', '0', '129'],
        'acceptance_manifest_and_target_separation');

    $claimsReport = $report;
    $claimsReport['legacy_claims_fixture'] = ['state' => 'passed', 'exit' => 0, 'ms' => 1.0, 'code' => 'verified'];
    $claimsReport['cleanup']['databases_removed']++;
    $claimsReport['cleanup']['accounts_removed']++;
    [$claimsExit, $claimsOutput] = rel050Cli(json_encode(rel051Seal($claimsReport), JSON_THROW_ON_ERROR), $withPin);
    rehearsalRequire($claimsExit === 1 && $claimsOutput['code'] === 'source_evidence_incomplete'
        && ($claimsOutput['operator_checklist']['candidate_acceptance']['gates']['legacy_rebecca_claims'] ?? null) === 'fixture_verified'
        && $claimsOutput['operator_checklist']['target'] === $baseline['operator_checklist']['target'],
        'acceptance_legacy_claim_fixture_evidence');
    $claimsReport['cleanup']['databases_removed']--;
    [$claimsExit, $claimsOutput] = rel050Cli(json_encode(rel051Seal($claimsReport), JSON_THROW_ON_ERROR), $withPin);
    rehearsalRequire($claimsExit === 2 && $claimsOutput['code'] === 'invalid_candidate_acceptance',
        'acceptance_legacy_claim_fixture_cleanup');

    $restricted = $report['checks']['installed_rollback']['code'] === 'rollback_mysql_trigger_privilege_1419';
    if ($restricted) {
        rehearsalRequire($proof['status'] === 'blocked' && $proof['artifact']['pin'] === 'unavailable'
            && $proof['rollback_check']['code'] === 'rollback_mysql_trigger_privilege_1419' && $proof['restored'] === null
            && $report['cleanup'] === ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 2]
            && $proof['fixture_measurements']['recovery_through_checks_ms'] === null, 'acceptance_restricted_gate');
    } else {
        $selection = rel049PriorSelection($root, $root, $env, V1_PRIOR_REVISION);
        $restored = $proof['restored'];
        $events = $report['rehearsal_observation']['events'];
        rehearsalRequire($proof['status'] === ($selection === null ? 'fixture_observed' : 'partial')
            && $proof['artifact'] === ['sha256' => $artifact, 'pin' => 'matched', 'fixture_signature' => 'verified_in_fixture']
            && $restored['tables'] === 94 && $restored['triggers'] === 41 && $restored['rows_compared'] >= 1568
            && $restored['post_resume_archive'] === ['debtor_id' => 'a530000000000002', 'order_id' => 'cd00000000000010', 'outstanding' => '40']
            && $restored['recovery'] === ['provider_id' => '9007199254740993', 'new_debits' => 0, 'new_provider_writes' => 0]
            && $report['cleanup'] === ['status' => 'complete', 'databases_removed' => 2, 'accounts_removed' => 3]
            && $proof['fixture_measurements']['recovery_through_checks_ms'] ===
                ($events['reconciled']['elapsed_us'] - $events['recovery_started']['elapsed_us']) / 1000,
            'acceptance_restored_manifest');
        [, $withoutPin] = rel050Cli($run['stdout'], $args);
        rehearsalRequire($withoutPin['operator_checklist']['candidate_acceptance']['status'] === 'partial'
            && $withoutPin['operator_checklist']['candidate_acceptance']['artifact']['pin'] === 'not_supplied',
            'acceptance_requires_an_independent_artifact_pin');
        [$badExit, $bad] = rel050Cli($run['stdout'], [...$args, '--expect-fixture-artifact', str_repeat('0', 64)]);
        rehearsalRequire($badExit === 1 && $bad['code'] === 'candidate_fixture_artifact_mismatch'
            && !isset($bad['operator_checklist']['candidate_acceptance']), 'acceptance_artifact_mismatch');
        $changed = $report;
        $changed['candidate_acceptance']['restored']['restored_definitions_sha256'] = str_repeat('0', 64);
        [$badExit, $bad] = rel050Cli(json_encode(rel051Seal($changed), JSON_THROW_ON_ERROR), $withPin);
        rehearsalRequire($badExit === 2 && $bad['code'] === 'invalid_candidate_acceptance', 'acceptance_definition_mismatch');
    }

    $changed = $report;
    $changed['legacy_upgrade']['capture']['retained']['ledger_unassigned'][1] = '128';
    [$badExit, $bad] = rel050Cli(json_encode(rel051Seal($changed), JSON_THROW_ON_ERROR), $withPin);
    rehearsalRequire($badExit === 2 && $bad['code'] === 'invalid_candidate_acceptance', 'acceptance_inconsistent_partition');
    $wrongSelection = $withPin;
    $wrongSelection[array_search('--expect-observation-id', $wrongSelection, true) + 1] = str_repeat('0', 32);
    [$badExit, $bad] = rel050Cli($run['stdout'], $wrongSelection);
    rehearsalRequire($badExit === 1 && $bad['code'] === 'candidate_acceptance_selection_mismatch', 'acceptance_wrong_observation');
    echo "REL-054: candidate acceptance and independent target gates verified.\n";
} catch (Throwable $failure) {
    $code = $failure instanceof RehearsalStop ? $failure->getMessage() : 'acceptance_fixture_runtime_error';
    echo json_encode(['status' => 'failed', 'code' => $code], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
