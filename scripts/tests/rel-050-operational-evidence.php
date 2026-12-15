<?php

declare(strict_types=1);

use Faoxima\Core\Release\ReleaseReadiness;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function rel050Assert(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function rel050Utc(int $seconds): string
{
    return gmdate('Y-m-d\TH:i:s\Z', $seconds);
}

function rel050Packet(array $auth, array $rollback, string $id, int $started, int $finished): array
{
    return [
        'format' => 'yasb-v1-operational-evidence-v1', 'scope' => 'disposable_fixture',
        'candidate' => $auth['candidate'], 'prior_revision' => '11f3399cb6561b5e3c7787a46c18169b579d884d',
        'observation_id' => $id, 'started_at' => rel050Utc($started), 'finished_at' => rel050Utc($finished),
        'authentication_report' => $auth, 'rollback_report' => $rollback,
    ];
}

function rel050Cli(string $input, array $arguments): array
{
    $stream = tmpfile();
    $errors = tmpfile();
    rel050Assert(is_resource($stream) && is_resource($errors), 'fixture streams');
    fwrite($stream, $input);
    rewind($stream);
    $script = dirname(__DIR__) . '/release-readiness.php';
    $proc = proc_open([PHP_BINARY, $script, ...$arguments], [0 => $stream, 1 => ['pipe', 'w'], 2 => $errors], $pipes);
    rel050Assert(is_resource($proc), 'offline CLI');
    try {
        $json = stream_get_contents($pipes[1], 16385);
        rewind($errors);
        $stderr = stream_get_contents($errors, 4096);
    } finally {
        fclose($pipes[1]);
        $exit = proc_close($proc);
        fclose($stream);
        fclose($errors);
    }
    rel050Assert(is_string($json) && strlen($json) <= 16384 && $stderr === ''
        && !str_contains($json, 'REL050_SECRET_PLACEHOLDER'), 'bounded JSON without raw diagnostics or sensitive input');
    return [$exit, json_decode($json, true, 12, JSON_THROW_ON_ERROR)];
}

function rel050Args(array $packet, string $since): array
{
    return ['--operator-checklist', '--operational-evidence-stdin', '--expect-candidate-commit', $packet['candidate'],
        '--expect-prior-commit', $packet['prior_revision'], '--expect-observation-id', $packet['observation_id'],
        '--evidence-since', $since];
}

function rel050Reports(): array
{
    $checks = array_fill_keys(['installation', 'installed_workflow', 'purchase', 'renewal', 'manual_sales', 'historical_review', 'resumed_payment'],
        ['state' => 'not_run', 'exit' => null, 'ms' => null]);
    $checks['installation'] = $checks['installed_workflow'] = ['state' => 'passed', 'exit' => 0, 'ms' => 124.5];
    $base = [
        'scope' => 'disposable_fixture', 'mode' => 'execute', 'status' => 'incomplete', 'identity' => 'matched_commit',
        'candidate' => str_repeat('a', 40), 'checks' => $checks, 'elapsed_ms' => 10400,
        'installation' => ['profiles' => [89, 92, 93, 94], 'financial_parity' => true, 'pending_claims' => 5, 'pending_renames' => 2],
        'installed_workflow' => ['paths' => ['wallet_purchase', 'wallet_renewal', 'manual_sale', 'person_assignment', 'manual_settlement'],
            'table_count' => 94, 'wallet_balances' => ['20000', '18800', '17900'], 'wallet_debits' => ['1200', '900'],
            'purchase_settlement' => '1200', 'manual_receipt' => '34000', 'manual_outstanding' => ['34000', '0'],
            'owner_debtor_distinct' => true, 'provider_ids' => ['9007199254740993', '9007199254740994'],
            'provider_writes' => ['create' => 2, 'reset' => 1, 'update' => 1], 'upgrade_parity' => true, 'repeat_upgrade_ms' => 14],
        'cleanup' => ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 2],
    ];
    $auth = $base + ['format' => 'yasb-v1-staging-rehearsal-v4', 'profile' => 'authenticated_only', 'authentication' => [
        'entrypoints' => ['/api/verify.php', '/api/miniapp.php', '/panel/login.php', '/panel/logout.php'],
        'init_data' => 'verified', 'bearer' => 'hashed_session_lookup', 'admin_session' => 'rotated_and_revoked',
        'denials' => ['tampered_init_data', 'expired_init_data', 'foreign_bot', 'missing_bearer', 'tampered_bearer',
            'expired_bearer', 'foreign_owner', 'anonymous_admin', 'bad_password', 'login_csrf', 'old_session',
            'wrong_role', 'invalid_csrf', 'cross_session_csrf', 'foreign_origin', 'logged_out'],
        'replays' => ['purchase', 'renewal', 'manual_receipt'], 'no_denied_effects' => true, 'auth_ms' => 90,
    ]];
    $prior = '11f3399cb6561b5e3c7787a46c18169b579d884d';
    $rollback = $base + ['format' => 'yasb-v1-staging-rehearsal-v5', 'profile' => 'rollback_only', 'installed_rollback' => [
        'data_restore' => 'verified', 'code_rollback' => 'verified', 'prior_revision' => $prior,
        'tables' => 94, 'triggers' => 41, 'rows_compared' => 1521, 'signature_verified' => true, 'update_failure_detected' => true,
        'schema_parity' => true, 'data_parity' => true, 'trigger_parity' => true, 'trigger_events' => 1, 'wallet_balance' => '17200',
        'authenticated_entrypoint' => '/api/miniapp.php',
        'recovery' => ['provider_id' => '9007199254740993', 'new_debits' => 0, 'new_provider_writes' => 0],
        'negative_controls' => ['signature', 'definer', 'collation', 'trigger_visibility', 'partial_update'],
        'artifact_bytes' => 68000, 'backup_ms' => 89.2, 'update_ms' => 415, 'restore_ms' => 1214.8,
    ], 'prior_revision_evidence' => [
        'requested' => $prior, 'state' => 'verified', 'code' => 'verified',
        'tree_sha' => '3a2742841827e5000479d40f18598f3ed30bf02e',
        'manifest_sha256' => '852ba72f7e615ca73120c11304853dffb5d847ca082c9059a6bf8ea2cb0fc8c4',
        'archive_sha256' => str_repeat('b', 64), 'archive_bytes' => 3635147, 'files_verified' => 1967,
        'archive_ms' => 610.0, 'compatibility_ms' => 120.0,
    ]];
    $rollback['checks']['installed_rollback'] = ['state' => 'passed', 'exit' => 0, 'ms' => 3000, 'code' => 'verified'];
    $rollback['cleanup'] = ['status' => 'complete', 'databases_removed' => 2, 'accounts_removed' => 3];
    return [$auth, $rollback];
}

function rel050Validate(): void
{
    [$auth, $rollback] = rel050Reports();
    $now = time();
    $packet = rel050Packet($auth, $rollback, bin2hex(random_bytes(16)), $now - 100, $now - 1) + [
        'backup_captured_at' => rel050Utc($now - 97), 'interruption_at' => rel050Utc($now - 90),
        'recovery_started_at' => rel050Utc($now - 85), 'reconciled_at' => rel050Utc($now - 74),
        'target' => 'REL050_SECRET_PLACEHOLDER', 'authorization' => 'approved',
    ];
    $packet['authentication_report']['unknown'] = 'REL050_SECRET_PLACEHOLDER';
    $packet['rollback_report']['prior_revision_evidence']['hidden'] = 'REL050_SECRET_PLACEHOLDER';
    $since = rel050Utc($now - 100);
    $args = rel050Args($packet, $since);
    $run = static function (array $input, array $options = []) use ($args): array {
        return rel050Cli(json_encode($input, JSON_THROW_ON_ERROR), $options ?: $args);
    };
    [, $baseline] = rel050Cli('', ['--operator-checklist']);
    [$exit, $positive] = $run($packet);
    $view = $positive['operator_checklist'];
    $observed = $view['operational_evidence'];
    rel050Assert($exit === 1 && $positive['code'] === 'source_evidence_incomplete'
        && $view['target'] === $baseline['operator_checklist']['target']
        && $positive['gates'] === $baseline['gates'], 'fixture evidence cannot replace legacy or target gates');
    rel050Assert($observed['status'] === 'fixture_observed' && $observed['provenance'] === 'unverified_operator_input'
        && $observed['data_restore'] === 'fixture_verified' && $observed['prior_code_restore'] === 'fixture_verified'
        && $observed['installed_authentication'] === 'fixture_verified'
        && $observed['pending_journal_recovery'] === 'fixture_same_id_recovered'
        && $observed['schema_and_trigger_parity']['triggers'] === 41
        && $observed['observed_prior_revision'] === $packet['prior_revision']
        && $observed['timestamps_utc']['interruption_at'] === $packet['interruption_at']
        && $observed['fixture_measurements'] === ['backup_age_seconds' => 7, 'observed_recovery_duration_seconds' => 11,
            'rollback_elapsed_ms' => 10400, 'backup_step_ms' => 89.2, 'restore_step_ms' => 1214.8],
        'exact positive fixture measurements and units');
    [$exit, $strict] = $run($packet, [...$args, '--require-bound-rehearsal']);
    $strict = $strict['operator_checklist']['operational_evidence'];
    rel050Assert($exit === 1 && $strict['status'] === 'blocked' && $strict['code'] === 'rehearsal_binding_missing'
        && !isset($strict['fixture_measurements']), 'legacy measurements remain readable with their original contract only');
    foreach ($view['operational_target'] as $gate) {
        rel050Assert(in_array($gate['status'], ['unknown', 'not_recorded', 'not_attempted'], true), 'target input never promotes a gate');
    }

    $missing = array_diff_key($packet, array_flip(['authentication_report', 'rollback_report', 'backup_captured_at',
        'interruption_at', 'recovery_started_at', 'reconciled_at']));
    [, $out] = $run($missing);
    $out = $out['operator_checklist']['operational_evidence'];
    rel050Assert($out['status'] === 'partial' && $out['data_restore'] === 'unknown' && $out['prior_code_restore'] === 'unknown'
        && $out['fixture_measurements']['observed_recovery_duration_seconds'] === null, 'missing observations remain unknown');

    $shallow = $rollback;
    $shallow['checks']['installed_rollback'] = ['state' => 'unavailable', 'exit' => null, 'ms' => null, 'code' => 'rollback_prior_checkout_shallow'];
    $shallow['installed_rollback']['prior_revision'] = null;
    $shallow['installed_rollback']['code_rollback'] = 'unavailable';
    $shallow['prior_revision_evidence'] = ['requested' => $packet['prior_revision'], 'state' => 'unavailable', 'code' => 'rollback_prior_checkout_shallow'];
    $restricted = $shallow;
    $restricted['checks']['installed_rollback']['code'] = 'rollback_mysql_trigger_privilege_1419';
    $restricted['engine'] = ['family' => 'mysql'];
    $restricted['installed_rollback'] = null;
    $restricted['cleanup'] = ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 2];
    $restricted['prior_revision_evidence'] = ['requested' => $packet['prior_revision'], 'state' => 'not_run', 'code' => 'not_run'];
    $failed = $rollback;
    $failed['status'] = 'failed';
    $failed['cleanup']['status'] = 'failed';
    foreach ([
        [$shallow, 'partial', 'rollback_prior_checkout_shallow', 'fixture_verified', 'unavailable', 11],
        [$restricted, 'blocked', 'rollback_mysql_trigger_privilege_1419', 'unavailable', 'not_run', null],
        [$failed, 'blocked', 'rehearsal_failed_or_cleanup_incomplete', 'unknown', 'unknown', null],
    ] as [$receipt, $status, $code, $data, $prior, $duration]) {
        [, $out] = $run(array_replace($packet, ['rollback_report' => $receipt]));
        $out = $out['operator_checklist']['operational_evidence'];
        rel050Assert($out['status'] === $status && $out['code'] === $code && $out['data_restore'] === $data
            && $out['prior_code_restore'] === $prior && $out['fixture_measurements']['observed_recovery_duration_seconds'] === $duration
            && isset($out['timestamps_utc']['reconciled_at']) === ($duration !== null),
            'partial and blocked evidence retain separate restore states');
    }

    foreach ([
        [['observation_id' => str_repeat('3', 32)], 'observation_id_mismatch'],
        [['candidate' => str_repeat('1', 40)], 'revision_mismatch'],
        [['prior_revision' => str_repeat('1', 40)], 'revision_mismatch'],
        [['authentication_report' => array_replace($auth, ['candidate' => str_repeat('1', 40)])], 'revision_mismatch'],
        [['rollback_report' => array_replace($rollback, ['candidate' => str_repeat('1', 40)])], 'revision_mismatch'],
        [['started_at' => rel050Utc($now - 101)], 'observation_outside_review_window'],
        [['finished_at' => rel050Utc($now + 3600)], 'observation_in_future'],
    ] as [$delta, $code]) {
        [$exit, $out] = $run(array_replace($packet, $delta));
        $out = $out['operator_checklist']['operational_evidence'];
        rel050Assert($exit === 1 && $out['status'] === 'blocked' && $out['code'] === $code
            && !isset($out['fixture_measurements'], $out['candidate']), 'mismatched and replayed packets cannot carry fixture claims');
    }

    foreach ([
        ['candidate' => 'REL050_SECRET_PLACEHOLDER'], ['prior_revision' => str_repeat('A', 40)], ['observation_id' => 123],
        ['started_at' => '2025-02-29T00:00:00Z'], ['started_at' => '2024-01-01T24:00:00Z'],
        ['started_at' => '2024-01-01T00:00:60Z'], ['started_at' => '2024-01-01T00:00:00+00:00'],
        ['started_at' => $now], ['started_at' => '1969-12-31T23:59:59Z'],
        ['backup_captured_at' => $packet['finished_at']], ['interruption_at' => null], ['recovery_started_at' => null],
        ['finished_at' => $packet['started_at']], ['authentication_report' => $rollback], ['rollback_report' => 'invalid'],
        ['rollback_report' => array_replace($rollback, ['elapsed_ms' => -1])],
        ['rollback_report' => array_replace($rollback, ['elapsed_ms' => '1'])],
        ['rollback_report' => array_replace($rollback, ['elapsed_ms' => 900001])],
        ['rollback_report' => array_replace($rollback, ['installed_rollback' => array_replace($rollback['installed_rollback'], ['trigger_parity' => false])])],
    ] as $delta) {
        [$exit, $out] = $run(array_replace($packet, $delta));
        rel050Assert($exit === 2 && $out['code'] === 'invalid_operational_evidence', 'reject malformed typed evidence');
    }
    $bytes = json_encode($packet, JSON_THROW_ON_ERROR);
    $bytes .= str_repeat(' ', ReleaseReadiness::OPERATIONAL_EVIDENCE_LIMIT - strlen($bytes));
    [$exit, $out] = rel050Cli($bytes, $args);
    rel050Assert($exit === 1 && $out['operator_checklist']['operational_evidence']['status'] === 'fixture_observed', 'inclusive input ceiling');
    foreach ([$bytes . ' ', '{invalid', str_repeat('[', 13) . str_repeat(']', 13)] as $invalid) {
        [$exit, $out] = rel050Cli($invalid, $args);
        rel050Assert($exit === 2 && $out['code'] === 'invalid_operational_evidence', 'reject oversize and malformed JSON');
    }
    foreach ([array_slice($args, 1), array_slice($args, 0, -2), [...$args, '--staging-rehearsal-stdin'],
        [...$args, '--operational-evidence-stdin'], array_replace($args, [7 => 'REL050_SECRET_PLACEHOLDER']),
        rel050Args($packet, rel050Utc($now + 3600)), array_slice($args, 2)] as $invalid) {
        [$exit, $out] = $run($packet, $invalid);
        rel050Assert($exit === 2 && $out['code'] === 'invalid_options', 'strict independent selection and stdin options');
    }
}

if (realpath($argv[0] ?? '') === __FILE__) {
    $started = hrtime(true);
    rel050Assert($argc === 1, 'unexpected operational fixture arguments');
    rel050Validate();
    printf("REL-050 PHP %s: bounded offline operational evidence and unchanged target gates passed (%.3f s).\n",
        PHP_VERSION, (hrtime(true) - $started) / 1e9);
}
