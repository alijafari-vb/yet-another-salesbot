<?php

declare(strict_types=1);

use Faoxima\Core\Release\ReleaseReadiness;

require_once __DIR__ . '/rel-050-operational-evidence.php';
require_once __DIR__ . '/../v1-staging-rehearsal.php';

function rel051Seal(array $receipt): array
{
    $receipt['rehearsal_observation']['receipt_sha256'] = ReleaseReadiness::rehearsalReceiptDigest($receipt);
    return $receipt;
}

function rel051Receipt(array $receipt, string $id, int $originUs, array $events, ?string $auth = null, ?string $artifact = null): array
{
    $observation = ['format' => 'yasb-v1-rehearsal-observation-v1', 'id' => $id,
        'auth_receipt_sha256' => $auth, 'artifact_sha256' => $artifact,
        'chronology' => 'ordered', 'events' => [], '_origin_ns' => 1000];
    foreach ($events as $name => $offset) {
        rehearsalMark($observation, $name, $originUs + $offset, 1000 + $offset * 1000);
    }
    unset($observation['_origin_ns']);
    $receipt['rehearsal_observation'] = $observation;
    return rel051Seal($receipt);
}

function rel051BoundReports(array $auth, array $rollback, string $id, int $start): array
{
    $auth = rel051Receipt($auth, $id, $start * 1_000_000, [
        'started' => 0, 'authenticated_verified' => 400000, 'cleanup_started' => 500000,
        'cleanup_finished' => 600000, 'finished' => 650000,
    ]);
    $rollback = rel051Receipt($rollback, $id, ($start + 1) * 1_000_000 + 210000, [
        'started' => 0, 'backup_started' => 100000, 'backup_captured' => 230000, 'interruption_detected' => 600000,
        'recovery_started' => 700000, 'restore_verified' => 1100000, 'reconciled' => 1530000,
        'cleanup_started' => 1600000, 'cleanup_finished' => 1750000, 'finished' => 1770000,
    ], $auth['rehearsal_observation']['receipt_sha256'], str_repeat('6', 64));
    return [$auth, $rollback];
}

function rel051Validate(): void
{
    $start = time() - 15;
    $id = bin2hex(random_bytes(16));
    [$auth, $rollback] = rel050Reports();
    [$auth, $rollback] = rel051BoundReports($auth, $rollback, $id, $start);
    $packet = rel050Packet($auth, $rollback, $id, $start, $start + 5);
    $args = [...rel050Args($packet, rel050Utc($start)), '--require-bound-rehearsal'];
    $run = static function (array $candidate, ?array $options = null) use ($args): array {
        return rel050Cli(json_encode($candidate, JSON_THROW_ON_ERROR), $options ?? $args);
    };
    [$exit, $r] = $run($packet);
    $view = $r['operator_checklist'];
    $o = $view['operational_evidence'];
    $t = $o['fixture_measurements'];
    rel050Assert($exit === 1 && $r['code'] === 'source_evidence_incomplete' && $o['status'] === 'fixture_observed'
        && $o['data_restore'] === 'fixture_verified' && $o['prior_code_restore'] === 'fixture_verified'
        && $o['rehearsal_observations']['rollback']['artifact_sha256'] === str_repeat('6', 64)
        && $t['backup_age_seconds'] === 0.37 && $t['backup_capture_start_to_interruption_seconds'] === 0.5
        && $t['observed_recovery_duration_seconds'] === 0.83 && $t['observed_recovery_duration_ms'] == 830
        && $t['cleanup_duration_ms'] == 150 && $view['operational_target']['target_authorization']['status'] === 'not_recorded',
        'bound evidence reports real observation fields, separate units, and no target promotion');

    $reordered = array_reverse($rollback, true);
    $reordered['rehearsal_observation']['events'] = array_reverse($rollback['rehearsal_observation']['events'], true);
    [, $r] = $run(array_replace($packet, ['rollback_report' => $reordered]));
    rel050Assert($r['operator_checklist']['operational_evidence']['status'] === 'fixture_observed', 'object key order is irrelevant');
    [, $r] = $run($rollback, ['--operator-checklist', '--staging-rehearsal-stdin']);
    rel050Assert($r['operator_checklist']['supplied_staging_rehearsal']['rehearsal_observation']['artifact_sha256'] === str_repeat('6', 64),
        'existing V5 reader displays the additive observation');
    [$exit, $r] = $run($rollback, ['--operator-checklist', '--staging-rehearsal-stdin', '--require-same-dataset']);
    rel050Assert($exit === 2 && $r['code'] === 'same_dataset_rehearsal_required',
        'paired V4/V5 receipts cannot stand in for same-dataset V6 evidence');
    [$exit, $r] = $run($rollback, ['--operator-checklist', '--staging-rehearsal-stdin', '--require-bound-rehearsal']);
    rel050Assert($exit === 2 && $r['code'] === 'invalid_options', 'strict binding applies to operational packets only');
    $selection = [
        '--expect-candidate-commit', $packet['candidate'], '--expect-prior-commit', $packet['prior_revision'],
        '--expect-observation-id', $id, '--evidence-since', rel050Utc($start),
    ];
    [$exit, $r] = $run($rollback, ['--operator-checklist', '--candidate-acceptance-stdin', ...$selection]);
    rel050Assert($exit === 2 && $r['code'] === 'invalid_candidate_acceptance', 'legacy observations cannot claim candidate acceptance');
    [$exit, $r] = $run($rollback, ['--operator-checklist', '--staging-rehearsal-stdin', '--expect-fixture-artifact', str_repeat('6', 64)]);
    rel050Assert($exit === 2 && $r['code'] === 'invalid_options', 'the disposable artifact pin cannot affect the legacy reader');

    $regressed = $rollback;
    $regressed['rehearsal_observation']['events']['recovery_started']['utc'] =
        $rollback['rehearsal_observation']['events']['started']['utc'];
    $regressed['rehearsal_observation']['chronology'] = 'clock_regression';
    $otherId = $rollback;
    $otherId['rehearsal_observation']['id'] = str_repeat('b', 32);
    $otherAuth = $rollback;
    $otherAuth['rehearsal_observation']['auth_receipt_sha256'] = str_repeat('c', 64);
    foreach ([
        [['rollback_report' => rel051Seal($regressed)], 'rehearsal_clock_regression'],
        [['rollback_report' => rel051Seal($otherId)], 'observation_id_mismatch'],
        [['rollback_report' => rel051Seal($otherAuth)], 'authentication_receipt_mismatch'],
        [['finished_at' => rel050Utc($start + 1)], 'rehearsal_outside_observation_window'],
        [['backup_captured_at' => rel050Utc($start + 1)], 'external_timings_with_bound_receipt'],
        [['authentication_report' => null], 'rehearsal_binding_missing'],
    ] as [$changes, $code]) {
        [$exit, $r] = $run(array_replace($packet, $changes));
        $o = $r['operator_checklist']['operational_evidence'];
        rel050Assert($exit === 1 && $o['status'] === 'blocked' && $o['code'] === $code && !isset($o['fixture_measurements']), $code);
    }
    $sample = ['events' => [], 'chronology' => 'ordered', '_origin_ns' => 1000];
    rehearsalMark($sample, 'first', $start * 1_000_000 + 2, 1000);
    rehearsalMark($sample, 'second', $start * 1_000_000 + 1, 2000);
    rel050Assert($sample['chronology'] === 'clock_regression' && $sample['events']['second']['elapsed_us'] === 1,
        'producer detects subsecond wall clock regression while monotonic time increases');

    $swapped = $rollback;
    $swapped['rehearsal_observation']['artifact_sha256'] = str_repeat('d', 64);
    $missing = $rollback;
    unset($missing['rehearsal_observation']['events']['backup_captured']);
    $monotonic = $rollback;
    $monotonic['rehearsal_observation']['events']['reconciled']['elapsed_us'] = 1;
    $inconsistent = $rollback;
    $inconsistent['rehearsal_observation']['chronology'] = 'clock_regression';
    $malformed = $rollback;
    $malformed['rehearsal_observation']['events']['backup_started']['utc'] = '2024-02-30T00:00:00.000000Z';
    foreach ([$swapped, rel051Seal($missing), rel051Seal($monotonic), rel051Seal($inconsistent), rel051Seal($malformed)] as $receipt) {
        [$exit, $r] = $run(array_replace($packet, ['rollback_report' => $receipt]));
        rel050Assert($exit === 2 && $r['code'] === 'invalid_operational_evidence', 'reject mutated or malformed receipt');
    }

    $failed = $rollback;
    $failed['status'] = 'failed';
    $failed['cleanup']['status'] = 'failed';
    [, $r] = $run(array_replace($packet, ['rollback_report' => rel051Seal($failed)]));
    $o = $r['operator_checklist']['operational_evidence'];
    rel050Assert($o['status'] === 'blocked' && $o['data_restore'] === 'unknown' && $o['prior_code_restore'] === 'unknown'
        && $o['fixture_measurements']['observed_recovery_duration_ms'] === null, 'cleanup failure suppresses successful stage claims');

    $shallow = $rollback;
    $shallow['checks']['installed_rollback'] = ['state' => 'unavailable', 'exit' => null, 'ms' => null, 'code' => 'rollback_prior_checkout_shallow'];
    $shallow['installed_rollback']['prior_revision'] = null;
    $shallow['installed_rollback']['code_rollback'] = 'unavailable';
    $shallow['prior_revision_evidence'] = ['requested' => V1_PRIOR_REVISION, 'state' => 'unavailable', 'code' => 'rollback_prior_checkout_shallow'];
    [, $r] = $run(array_replace($packet, ['rollback_report' => rel051Seal($shallow)]));
    $o = $r['operator_checklist']['operational_evidence'];
    rel050Assert($o['status'] === 'partial' && $o['data_restore'] === 'fixture_verified' && $o['prior_code_restore'] === 'unavailable'
        && $o['fixture_measurements']['observed_recovery_duration_ms'] == 830, 'timestamp never promotes shallow prior-code restore');

    $restricted = $shallow;
    $restricted['checks']['installed_rollback']['code'] = 'rollback_mysql_trigger_privilege_1419';
    $restricted['engine'] = ['family' => 'mysql'];
    $restricted['cleanup'] = ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 2];
    $restricted['installed_rollback'] = null;
    $restricted['prior_revision_evidence'] = ['requested' => V1_PRIOR_REVISION, 'state' => 'not_run', 'code' => 'not_run'];
    $restricted = rel051Receipt($restricted, $id, ($start + 1) * 1_000_000, [
        'started' => 0, 'cleanup_started' => 600000, 'cleanup_finished' => 700000, 'finished' => 710000,
    ], $auth['rehearsal_observation']['receipt_sha256']);
    [, $r] = $run(array_replace($packet, ['rollback_report' => $restricted]));
    $o = $r['operator_checklist']['operational_evidence'];
    rel050Assert($o['status'] === 'blocked' && $o['code'] === 'rollback_mysql_trigger_privilege_1419'
        && $o['prior_code_restore'] === 'not_run' && $o['data_restore'] === 'unavailable'
        && $o['rehearsal_observations']['rollback']['artifact_sha256'] === null
        && $o['fixture_measurements']['observed_recovery_duration_seconds'] === null, 'restricted path exposes only events it reached');
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $started = hrtime(true);
    rel051Validate();
    printf("REL-051 PHP %s: linked recovery observations, clock and partial controls passed (%.3f s).\n",
        PHP_VERSION, (hrtime(true) - $started) / 1e9);
}
