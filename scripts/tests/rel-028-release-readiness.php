<?php

declare(strict_types=1);

use Faoxima\Cron\Backup\BackupRuntime;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function releaseEvidenceAssert(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function releaseEvidenceWrite(string $path, string $bytes): void
{
    releaseEvidenceAssert(file_put_contents($path, $bytes) === strlen($bytes), 'Write owned fixture');
}

function releaseEvidenceCli(string $work, string $script, array $args, array $ini = [], string $stdinFile = '/dev/null'): array
{
    $stdout = tmpfile();
    $stderr = tmpfile();
    releaseEvidenceAssert(is_resource($stdout) && is_resource($stderr), 'Open fixture process streams');
    $env = getenv();
    unset($env['FAOXIMA_TEST_DSN'], $env['FAOXIMA_TEST_DB_USER'], $env['FAOXIMA_TEST_DB_PASSWORD']);
    $start = hrtime(true);
    $process = proc_open([PHP_BINARY, ...$ini, dirname(__DIR__) . '/' . $script, ...$args],
        [0 => ['file', $stdinFile, 'r'], 1 => $stdout, 2 => $stderr], $pipes, $work, $env);
    releaseEvidenceAssert(is_resource($process), 'Run actual offline CLI');
    $running = true;
    try {
        do {
            $status = proc_get_status($process);
            $running = $status['running'];
            if (!$running) {
                rewind($stdout);
                rewind($stderr);
                return [$status['exitcode'], stream_get_contents($stdout, 2_097_153), stream_get_contents($stderr, 16_385),
                    (hrtime(true) - $start) / 1e6];
            }
            usleep(1000);
        } while (hrtime(true) - $start < 40_000_000_000);
        throw new RuntimeException('Fixture CLI exceeded its deadline');
    } finally {
        if ($running) {
            proc_terminate($process, 9);
        }
        proc_close($process);
        fclose($stderr);
        fclose($stdout);
    }
}

function releaseEvidenceArgs(array $options): array
{
    $args = [];
    foreach ($options as $name => $value) {
        array_push($args, '--' . $name, $value);
    }
    return $args;
}

function releaseEvidenceReport(string $work, array $options, int $exitExpected, string $code, array $ini = []): array
{
    [$exit, $json, $stderr] = releaseEvidenceCli($work, 'release-readiness.php', releaseEvidenceArgs($options), $ini);
    $report = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
    releaseEvidenceAssert($exit === $exitExpected && $stderr === '' && ($report['code'] ?? null) === $code
        && $report['report_version'] === 1 && $report['status'] === [0 => 'manual_review_required', 1 => 'needs_evidence', 2 => 'input_error'][$exitExpected],
        "Expected $exitExpected/$code, got $exit/" . ($report['code'] ?? 'unknown'));
    releaseEvidenceAssert(strlen($json) <= 4096 && !str_contains($json, $work) && !str_contains($json, 'OpaqueTenantLabel')
        && !str_contains($json, 'HiddenEntry') && !str_contains($json, 'SOURCE_FIXTURE_TEXT')
        && !str_contains($json, 'restore_fixture_only') && !str_contains($json, 'fixture-binary.dat'), 'Bounded report omits labels, paths, files and contents');
    foreach (['restore_execution' => 'not_attempted', 'schema_runtime' => 'unknown', 'rollback' => 'unknown',
        'owner_approval' => 'not_recorded', 'backup_release_linkage' => 'unknown'] as $gate => $status) {
        releaseEvidenceAssert($report['gates'][$gate]['status'] === $status && $report['gates'][$gate]['next'] !== '', "Manual gate $gate is independent of evidence");
    }
    return [$report, $json];
}

function releaseEvidenceFixture(string $work, int $extraBytes, string $stem): array
{
    $archive = "$stem.zip";
    $staging = "$work/$stem.tmp";
    $sql = 'SELECT * FROM restore_fixture_only;';
    $data = $extraBytes === 0 ? "\x00\xFF\n" : str_repeat('Q', $extraBytes);
    $zip = new ZipArchive();
    releaseEvidenceAssert($zip->open($staging, ZipArchive::CREATE | ZipArchive::EXCL) === true
        && $zip->addFromString('backup.sql', $sql) && $zip->addFromString('fixture-binary.dat', $data)
        && $zip->setCompressionName('fixture-binary.dat', ZipArchive::CM_STORE) && $zip->close(), 'Finalize synthetic ZIP');
    $manifest = BackupRuntime::persistArtifact($staging, "$work/$archive", [
        'backup.sql' => ['size' => strlen($sql), 'sha256' => hash('sha256', $sql)],
        'fixture-binary.dat' => ['size' => strlen($data), 'sha256' => hash('sha256', $data)],
    ]);
    $keys = sodium_crypto_sign_keypair();
    $manifestBytes = $manifest->toJson();
    releaseEvidenceWrite("$work/$stem.json", $manifestBytes);
    releaseEvidenceWrite("$work/$stem.sig", sodium_crypto_sign_detached($manifestBytes, sodium_crypto_sign_secretkey($keys)));
    releaseEvidenceWrite("$work/$stem.pub", sodium_crypto_sign_publickey($keys));
    return ['archive' => $archive, 'manifest' => "$stem.json", 'signature' => "$stem.sig", 'public-key' => "$stem.pub",
        'expect-archive' => hash_file('sha256', "$work/$archive")];
}

function releaseEvidenceInventory(string $work, string $name, string $prefix, int $count): string
{
    // Canonical synthetic manifests at the count limit without a directory full of empty files.
    $files = [];
    for ($index = 0; $index < $count; $index++) {
        $files[sprintf('src/%s%05d.php', $prefix, $index)] = ['size' => 3, 'sha256' => hash('sha256', 'abc')];
    }
    $bytes = json_encode(['format' => 'yasb-release-inventory', 'schema_version' => 1, 'release' => 'OpaqueTenantLabel', 'files' => $files],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
    releaseEvidenceWrite("$work/$name", $bytes);
    return hash('sha256', $bytes);
}

function releaseEvidenceBench(string $work): void
{
    $source = ['baseline' => 'bench-base.json', 'candidate' => 'bench-next.json',
        'expect-baseline' => releaseEvidenceInventory($work, 'bench-base.json', 'One', 512),
        'expect-candidate' => releaseEvidenceInventory($work, 'bench-next.json', 'Two', 512)];
    $backup = releaseEvidenceFixture($work, 16_777_216, 'benchmark');
    $samples = [[], []];
    for ($round = 0; $round < 8; $round++) {
        for ($offset = 0; $offset < 2; $offset++) {
            $mode = ($round + $offset) % 2;
            if ($mode === 0) {
                [$sourceExit, $sourceJson, $sourceError, $sourceMs] = releaseEvidenceCli($work, 'release-compare.php', [
                    'compare', '--baseline', $source['baseline'], '--candidate', $source['candidate'], '--json',
                ]);
                [$backupExit, $backupJson, $backupError, $backupMs] = releaseEvidenceCli($work, 'backup-restore-readiness.php', releaseEvidenceArgs($backup));
                $comparison = json_decode($sourceJson, true, 12, JSON_THROW_ON_ERROR);
                $restore = json_decode($backupJson, true, 12, JSON_THROW_ON_ERROR);
                releaseEvidenceAssert($sourceExit === 1 && $backupExit === 0 && $sourceError === '' && $backupError === ''
                    && $comparison['baseline']['inventory_sha256'] === $source['expect-baseline']
                    && $comparison['candidate']['inventory_sha256'] === $source['expect-candidate']
                    && $restore['archive_identity']['status'] === 'matched', 'Separate benchmark verifies the same evidence');
                $ms = $sourceMs + $backupMs;
            } else {
                [$exit, $json, $error, $ms] = releaseEvidenceCli($work, 'release-readiness.php', releaseEvidenceArgs($source + $backup));
                $report = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
                releaseEvidenceAssert($exit === 0 && $error === '' && $report['gates']['archive_identity']['status'] === 'matched'
                    && $report['source']['comparison']['counts'] === ['added' => 512, 'removed' => 512, 'changed' => 0, 'unchanged' => 0],
                    'Unified benchmark verifies the same evidence');
            }
            if ($round > 0) {
                $samples[$mode][] = $ms;
            }
        }
    }
    sort($samples[0]);
    sort($samples[1]);
    printf("512 files per inventory, ZIP %d bytes: separate %.3f ms vs unified %.3f ms (warm medians).\n",
        filesize("$work/{$backup['archive']}"), $samples[0][3], $samples[1][3]);
}

if (PHP_SAPI !== 'cli' || $argc > 2 || !in_array($argv[1] ?? '', ['', '--benchmark'], true)) {
    exit(2);
}
$started = hrtime(true);
$work = sys_get_temp_dir() . '/rel-028-' . bin2hex(random_bytes(6));
releaseEvidenceAssert(mkdir($work, 0700), 'Create private fixture directory');
try {
    releaseEvidenceAssert(mkdir("$work/tree/src", 0700, true), 'Create the synthetic release tree');
    releaseEvidenceWrite("$work/tree/src/HiddenEntry.php", '<?php /* SOURCE_FIXTURE_TEXT */');
    releaseEvidenceWrite("$work/tree/src/Retired.php", '<?php /* retired */');
    releaseEvidenceWrite("$work/tree/src/Stable.php", '<?php /* stable */');
    $inventoryArgs = ['inventory', '--root', 'tree', '--version', 'OpaqueTenantLabel'];
    [$exit, $baselineBytes, $error] = releaseEvidenceCli($work, 'release-compare.php', $inventoryArgs);
    releaseEvidenceAssert($exit === 0 && $error === '', 'Generate canonical baseline through existing entrypoint');
    releaseEvidenceWrite("$work/baseline.json", $baselineBytes);
    unlink("$work/tree/src/Retired.php");
    releaseEvidenceWrite("$work/tree/src/HiddenEntry.php", '<?php /* SOURCE_FIXTURE_TEXT updated */');
    releaseEvidenceWrite("$work/tree/src/Added.php", '<?php /* addition */');
    [$exit, $candidateBytes, $error] = releaseEvidenceCli($work, 'release-compare.php', $inventoryArgs);
    releaseEvidenceAssert($exit === 0 && $error === '', 'Generate canonical candidate through existing entrypoint');
    releaseEvidenceWrite("$work/candidate.json", $candidateBytes);
    $source = ['baseline' => 'baseline.json', 'candidate' => 'candidate.json',
        'expect-baseline' => hash('sha256', $baselineBytes), 'expect-candidate' => hash('sha256', $candidateBytes)];
    $backup = releaseEvidenceFixture($work, 0, 'backup; fixture');
    $all = $source + $backup;
    $inputs = array_intersect_key($all, array_flip(['baseline', 'candidate', 'archive', 'manifest', 'signature', 'public-key']));
    $inputDigests = [];
    foreach ($inputs as $input) {
        $inputDigests[$input] = hash_file('sha256', "$work/$input");
        releaseEvidenceAssert(chmod("$work/$input", 0400), 'CLI can verify read-only artifacts');
    }
    [$success, $json] = releaseEvidenceReport($work, $all, 0, 'offline_evidence_verified');
    [, $again] = releaseEvidenceReport($work, array_reverse($all, true), 0, 'offline_evidence_verified');
    releaseEvidenceAssert($json === $again, 'Fresh output is byte-identical across option order and execution');
    releaseEvidenceAssert($success['source']['comparison'] === ['status' => 'differences', 'release_label_changed' => false,
        'same_label_different_sources' => true, 'counts' => ['added' => 1, 'removed' => 1, 'changed' => 1, 'unchanged' => 1]], 'All four comparison groups match the fixture');
    foreach (['baseline', 'candidate'] as $side) {
        releaseEvidenceAssert($success['source'][$side]['inventory'] === 'canonical' && $success['source'][$side]['identity'] === 'matched'
            && $success['source'][$side]['expected_sha256'] === $source['expect-' . $side]
            && $success['source'][$side]['observed_sha256'] === $source['expect-' . $side], 'Bind each inventory digest independently');
    }
    [$exit, $restoreJson, $error] = releaseEvidenceCli($work, 'backup-restore-readiness.php', releaseEvidenceArgs($backup));
    $restore = json_decode($restoreJson, true, 12, JSON_THROW_ON_ERROR);
    releaseEvidenceAssert($exit === 0 && $error === '' && $success['backup'] === array_intersect_key($restore, $success['backup'])
        && $success['gates']['archive_identity']['status'] === 'matched' && $success['gates']['signature']['status'] === 'verified_against_supplied_key'
        && $success['backup']['sql_entry']['status'] === 'verified_entry', 'Fresh REL-027 evidence and successful gates match the existing CLI');
    [$exit, $operatorJson, $error] = releaseEvidenceCli($work, 'release-readiness.php', [
        '--operator-checklist', ...releaseEvidenceArgs($all),
    ]);
    $operatorReport = json_decode($operatorJson, true, 12, JSON_THROW_ON_ERROR);
    $checklist = $operatorReport['operator_checklist'];
    unset($operatorReport['operator_checklist']);
    releaseEvidenceAssert($exit === 0 && $error === '' && $operatorReport === $success
        && $checklist['scope'] === 'offline_manual_review'
        && $checklist['observed_offline']['candidate_inventory'] === $success['source']['candidate']
        && $checklist['observed_offline']['candidate_inventory']['expected_sha256'] === $source['expect-candidate']
        && $checklist['observed_offline']['signature'] === 'verified_against_supplied_key'
        && $checklist['target']['inspection'] === 'not_attempted', 'Checklist preserves old evidence and binds only the offline inventory');
    foreach (['person_schema' => 'unknown', 'rename_schema' => 'unknown', 'claim_schema' => 'unknown', 'pending_operations' => 'unknown',
        'runtime_and_schema' => 'unknown', 'restore_execution' => 'not_attempted', 'blocker_disposition' => 'unknown',
        'rollback_decision' => 'not_recorded', 'owner_approval' => 'not_recorded'] as $gate => $status) {
        releaseEvidenceAssert($checklist['target'][$gate]['status'] === $status, "Even signed synthetic evidence cannot satisfy $gate");
    }
    releaseEvidenceAssert($checklist['maintenance']['rename_plan'] === 'php scripts/manual-sales-rename-maintenance.php --expected-schema=SCHEMA'
        && $checklist['maintenance']['claims_plan'] === 'php scripts/rebecca-claims-maintenance.php --expected-schema=SCHEMA'
        && !str_contains($checklist['maintenance']['person_plan'], '--apply')
        && str_ends_with($checklist['maintenance']['rename_apply'], ' --apply'), 'Plan and apply are distinct operator commands');
    [$exit, $mismatchJson, $error] = releaseEvidenceCli($work, 'release-readiness.php', [
        ...releaseEvidenceArgs(array_replace($all, ['expect-candidate' => str_repeat('0', 64)])), '--operator-checklist',
    ]);
    $mismatchChecklist = json_decode($mismatchJson, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
    releaseEvidenceAssert($exit === 1 && $error === '' && $mismatchChecklist['observed_offline']['candidate_inventory']['identity'] === 'mismatch'
        && $mismatchChecklist['target'] === $checklist['target'], 'Candidate mismatch is reported independently of target evidence');
    releaseEvidenceWrite("$work/forged-target.json", '{"schema_runtime":"verified","restore_execution":"verified","owner_approval":"approved"}');
    foreach ([['--operator-checklist', '--operator-checklist'],
        ['--maintenance-plan-stdin'],
        ['--operator-checklist', '--maintenance-plan-stdin', '--maintenance-plan-stdin'],
        ['--operator-checklist', '--target-evidence', 'forged-target.json'],
        ['--operator-checklist', '--owner-approval', 'approved']] as $arguments) {
        [$exit, $rejected, $error] = releaseEvidenceCli($work, 'release-readiness.php', $arguments);
        $rejection = json_decode($rejected, true, 12, JSON_THROW_ON_ERROR);
        releaseEvidenceAssert($exit === 2 && $error === '' && $rejection['code'] === 'invalid_options'
            && (!isset($rejection['operator_checklist']) || $rejection['operator_checklist']['target'] === $checklist['target']),
            'Reject duplicate flag and evidence or approval overrides');
    }
    $plan = ['format' => 'yasb-rebecca-claim-maintenance-v1', 'mode' => 'plan', 'observation' => 'selected_installation_only',
        'status' => 'plan', 'claim_schema' => ['state' => 'ready', 'problems' => ['SECRET_FIXTURE_TEXT']],
        'lease_schema' => ['state' => 'ready'], 'rename_schema' => ['state' => 'ready'],
        'pending' => ['claims' => ['reserved' => 1, 'attempted' => 2, 'observed' => 0, 'review' => 1, 'retiring' => 0],
            'renames' => ['attempted' => 1, 'review' => 3]],
        'target' => ['schema_runtime' => 'verified', 'restore_execution' => 'verified', 'owner_approval' => 'approved']];
    $planFile = "$work/claims-plan.json";
    $args = [...releaseEvidenceArgs($all), '--operator-checklist', '--maintenance-plan-stdin'];
    releaseEvidenceWrite($planFile, json_encode($plan, JSON_THROW_ON_ERROR));
    [$exit, $withPlan, $error] = releaseEvidenceCli($work, 'release-readiness.php', $args, [], $planFile);
    $import = json_decode($withPlan, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
    releaseEvidenceAssert($exit === 0 && $error === '' && $import['target'] === $checklist['target']
        && $import['supplied_maintenance_plan']['provenance'] === 'unverified_operator_input'
        && $import['supplied_maintenance_plan']['pending'] === $plan['pending']
        && !str_contains($withPlan, 'SECRET_FIXTURE_TEXT'), 'Keep typed plan observations separate and redact supplied metadata.');
    foreach ([json_encode(array_replace($plan, ['mode' => 'apply']), JSON_THROW_ON_ERROR),
        json_encode(array_replace($plan, ['pending' => ['claims' => [], 'renames' => null]]), JSON_THROW_ON_ERROR),
        'not valid JSON', str_repeat('x', 8193)] as $invalidPlan) {
        releaseEvidenceWrite($planFile, $invalidPlan);
        [$exit, $output, $error] = releaseEvidenceCli($work, 'release-readiness.php', $args, [], $planFile);
        $rejection = json_decode($output, true, 12, JSON_THROW_ON_ERROR);
        releaseEvidenceAssert($exit === 2 && $error === '' && $rejection['code'] === 'invalid_maintenance_plan'
            && !isset($rejection['operator_checklist']['supplied_maintenance_plan'])
            && $rejection['operator_checklist']['target'] === $checklist['target'], 'Reject invalid, apply and oversized plans');
    }
    $stagingArgs = [...releaseEvidenceArgs($all), '--operator-checklist', '--staging-rehearsal-stdin'];
    $checks = array_fill_keys(['installation', 'purchase', 'renewal', 'manual_sales', 'historical_review', 'resumed_payment'],
        ['state' => 'passed', 'exit' => 0, 'ms' => 10.1, 'code' => 'SECRET_DIAGNOSTIC']);
    $staging = ['format' => 'yasb-v1-staging-rehearsal-v1', 'scope' => 'disposable_fixture', 'mode' => 'execute',
        'identity' => 'matched_commit', 'candidate' => str_repeat('a', 40), 'status' => 'passed', 'checks' => $checks,
        'installation' => ['profiles' => [89, 92, 93, 94], 'financial_parity' => true, 'pending_claims' => 5, 'pending_renames' => 2],
        'cleanup' => ['status' => 'complete'], 'elapsed_ms' => 65, 'owner_approval' => 'forged'];
    releaseEvidenceWrite($planFile, json_encode($staging, JSON_THROW_ON_ERROR));
    [$exit, $withStaging, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
    $display = json_decode($withStaging, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
    releaseEvidenceAssert($exit === 0 && $error === '' && $display['target'] === $checklist['target']
        && $display['supplied_staging_rehearsal']['candidate'] === $staging['candidate']
        && $display['supplied_staging_rehearsal']['provenance'] === 'unverified_operator_input'
        && !str_contains($withStaging, 'SECRET_DIAGNOSTIC') && !str_contains($withStaging, 'forged'),
        'Even a complete synthetic rehearsal may only add a redacted offline observation.');
    $staging['checks']['resumed_payment'] = ['state' => 'unavailable', 'exit' => null, 'ms' => null];
    releaseEvidenceWrite($planFile, json_encode($staging, JSON_THROW_ON_ERROR));
    [$exit, $rejected, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
    releaseEvidenceAssert($exit === 2 && $error === '' && json_decode($rejected, true, 12, JSON_THROW_ON_ERROR)['code'] === 'invalid_staging_rehearsal',
        'Reject claimed success without completed browser evidence.');
    $staging['status'] = 'incomplete';
    releaseEvidenceWrite($planFile, json_encode($staging, JSON_THROW_ON_ERROR));
    [$exit, $incomplete, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
    $checklistIncomplete = json_decode($incomplete, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
    releaseEvidenceAssert($exit === 0 && $error === '' && $checklistIncomplete['target'] === $checklist['target']
        && $checklistIncomplete['supplied_staging_rehearsal']['status'] === 'incomplete',
        'Expose incomplete rehearsal separately from the prior offline evidence exit code.');
    $installed = $staging;
    $installed['format'] = 'yasb-v1-staging-rehearsal-v2';
    $installed['profile'] = 'installed_only';
    $installed['checks'] = ['installation' => $staging['checks']['installation'],
        'installed_workflow' => ['state' => 'passed', 'exit' => 0, 'ms' => 206.1]] + array_fill_keys(
        ['purchase', 'renewal', 'manual_sales', 'historical_review', 'resumed_payment'],
        ['state' => 'not_run', 'exit' => null, 'ms' => null]);
    $installed['installed_workflow'] = [
        'paths' => ['wallet_purchase', 'wallet_renewal', 'manual_sale', 'person_assignment', 'manual_settlement'],
        'table_count' => 94, 'wallet_balances' => ['20000', '18800', '17900'], 'wallet_debits' => ['1200', '900'],
        'purchase_settlement' => '1200', 'manual_receipt' => '34000', 'manual_outstanding' => ['34000', '0'],
        'owner_debtor_distinct' => true,
        'provider_ids' => ['9007199254740993', '9007199254740994'],
        'provider_writes' => ['create' => 2, 'reset' => 1, 'update' => 1], 'upgrade_parity' => true,
        'repeat_upgrade_ms' => 112.6, 'untrusted_note' => 'SECRET_DIAGNOSTIC',
    ];
    releaseEvidenceWrite($planFile, json_encode($installed, JSON_THROW_ON_ERROR));
    [$exit, $withInstalled, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
    $view = json_decode($withInstalled, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
    $evidence = $view['supplied_staging_rehearsal'];
    releaseEvidenceAssert($exit === 0 && $error === '' && $evidence['profile'] === 'installed_only'
        && $evidence['installed_workflow']['manual_receipt'] === '34000'
        && $evidence['installed_workflow']['provider_ids'] === ['9007199254740993', '9007199254740994']
        && $evidence['provenance'] === 'unverified_operator_input' && $view['target'] === $checklist['target']
        && !str_contains($withInstalled, 'SECRET_DIAGNOSTIC'), 'Bound the installed evidence and preserve its provenance.');
    foreach ([
        ['status' => 'passed'],
        ['profile' => 'installation_only'],
        ['checks' => array_replace($installed['checks'], ['installed_workflow' => ['state' => 'not_run', 'exit' => null, 'ms' => null]])],
        ['installed_workflow' => array_replace($installed['installed_workflow'], ['provider_ids' => [9007199254740993, 9007199254740994]])],
        ['installed_workflow' => array_replace($installed['installed_workflow'], ['upgrade_parity' => false])],
    ] as $contradiction) {
        releaseEvidenceWrite($planFile, json_encode(array_replace($installed, $contradiction), JSON_THROW_ON_ERROR));
        [$exit, $invalid, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
        releaseEvidenceAssert($exit === 2 && $error === ''
            && json_decode($invalid, true, 12, JSON_THROW_ON_ERROR)['code'] === 'invalid_staging_rehearsal',
            'Reject contradictory installed evidence or inexact provider IDs.');
    }
    $rollback = $installed;
    $rollback['format'] = 'yasb-v1-staging-rehearsal-v3';
    $rollback['profile'] = 'rollback_only';
    $rollback['checks']['installed_rollback'] = ['state' => 'passed', 'exit' => 0, 'ms' => 1920.2];
    $rollback['installed_rollback'] = [
        'data_restore' => 'verified', 'code_rollback' => 'verified', 'prior_revision' => '11f3399cb6561b5e3c7787a46c18169b579d884d',
        'tables' => 94, 'triggers' => 41, 'rows_compared' => 1462, 'signature_verified' => true,
        'update_failure_detected' => true, 'schema_parity' => true, 'data_parity' => true, 'trigger_parity' => true,
        'trigger_events' => 1, 'wallet_balance' => '17200',
        'recovery' => ['provider_id' => '9007199254740993', 'new_debits' => 0, 'new_provider_writes' => 0],
        'negative_controls' => ['signature', 'definer', 'collation', 'trigger_visibility', 'partial_update'],
        'artifact_bytes' => 63000, 'backup_ms' => 150.1, 'update_ms' => 310.2, 'restore_ms' => 1200.3,
        'operator_note' => 'SECRET_DIAGNOSTIC',
    ];
    $partial = $rollback;
    $partial['checks']['installed_rollback'] = ['state' => 'unavailable', 'exit' => null, 'ms' => null];
    $partial['installed_rollback']['prior_revision'] = null;
    $partial['installed_rollback']['code_rollback'] = 'unavailable';
    foreach ([$rollback, $partial] as $supplied) {
        releaseEvidenceWrite($planFile, json_encode($supplied, JSON_THROW_ON_ERROR));
        [$exit, $withRollback, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
        $view = json_decode($withRollback, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
        $observation = $view['supplied_staging_rehearsal'];
        releaseEvidenceAssert($exit === 0 && $error === '' && $observation['provenance'] === 'unverified_operator_input'
            && $observation['installed_rollback']['code_rollback'] === $supplied['installed_rollback']['code_rollback']
            && $observation['installed_rollback']['data_restore'] === 'verified'
            && $view['target'] === $checklist['target'] && !str_contains($withRollback, 'SECRET_DIAGNOSTIC'),
            'Record data and code observations independently without approving deployment or restore.');
    }
    foreach ([
        ['installed_rollback' => $partial['installed_rollback']],
        ['installed_rollback' => null],
        ['installed_rollback' => array_replace($rollback['installed_rollback'], ['trigger_parity' => false])],
        ['installed_rollback' => array_replace($rollback['installed_rollback'], ['triggers' => 40])],
        ['installed_rollback' => array_replace($rollback['installed_rollback'], ['recovery' => [
            'provider_id' => '9007199254740993', 'new_debits' => 1, 'new_provider_writes' => 0,
        ]])],
    ] as $contradiction) {
        releaseEvidenceWrite($planFile, json_encode(array_replace($rollback, $contradiction), JSON_THROW_ON_ERROR));
        [$exit, $invalid, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
        releaseEvidenceAssert($exit === 2 && $error === ''
            && json_decode($invalid, true, 12, JSON_THROW_ON_ERROR)['code'] === 'invalid_staging_rehearsal',
            'Reject a successful rollback report with missing, partial or contradictory evidence.');
    }
    $priorProof = [
        'requested' => $rollback['installed_rollback']['prior_revision'], 'state' => 'verified', 'code' => 'verified',
        'tree_sha' => '3a2742841827e5000479d40f18598f3ed30bf02e',
        'manifest_sha256' => '852ba72f7e615ca73120c11304853dffb5d847ca082c9059a6bf8ea2cb0fc8c4',
        'archive_sha256' => str_repeat('b', 64), 'archive_bytes' => 3635147, 'files_verified' => 1967,
        'archive_ms' => 654.3, 'compatibility_ms' => 173.0,
    ];
    $v5 = $rollback;
    $v5['format'] = 'yasb-v1-staging-rehearsal-v5';
    $v5['installed_rollback']['authenticated_entrypoint'] = '/api/miniapp.php';
    $v5['prior_revision_evidence'] = $priorProof + ['private_path' => 'SECRET_DIAGNOSTIC'];
    $v5['checks']['installed_rollback']['code'] = 'verified';
    $v5['cleanup'] += ['databases_removed' => 2, 'accounts_removed' => 3];
    $v5Shallow = $v5;
    $v5Shallow['installed_rollback'] = $partial['installed_rollback'] + ['authenticated_entrypoint' => '/api/miniapp.php'];
    $v5Shallow['checks']['installed_rollback'] = $partial['checks']['installed_rollback'] + ['code' => 'rollback_prior_checkout_shallow'];
    $v5Shallow['prior_revision_evidence'] = ['requested' => $priorProof['requested'], 'state' => 'unavailable',
        'code' => 'rollback_prior_checkout_shallow'];
    $v5Unselected = $v5Shallow;
    $v5Unselected['prior_revision_evidence']['requested'] = null;
    $v5Unselected['prior_revision_evidence']['code'] = $v5Unselected['checks']['installed_rollback']['code'] = 'rollback_prior_revision_not_selected';
    $v5Missing = $v5Shallow;
    $v5Missing['prior_revision_evidence']['code'] = $v5Missing['checks']['installed_rollback']['code'] = 'rollback_prior_revision_missing';
    $v5Restricted = $v5Shallow;
    $v5Restricted['engine'] = ['family' => 'mysql'];
    $v5Restricted['installed_rollback'] = null;
    $v5Restricted['prior_revision_evidence'] = ['requested' => $priorProof['requested'], 'state' => 'not_run', 'code' => 'not_run'];
    $v5Restricted['checks']['installed_rollback']['code'] = 'rollback_mysql_trigger_privilege_1419';
    $v5Restricted['cleanup'] = ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 2];
    foreach ([$v5, $v5Shallow, $v5Unselected, $v5Missing, $v5Restricted] as $supplied) {
        releaseEvidenceWrite($planFile, json_encode($supplied, JSON_THROW_ON_ERROR));
        [$exit, $withPrior, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
        $view = json_decode($withPrior, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
        $observation = $view['supplied_staging_rehearsal'];
        $expectedPrior = $supplied['prior_revision_evidence'];
        unset($expectedPrior['private_path']);
        releaseEvidenceAssert($exit === 0 && $error === '' && $observation['prior_revision_evidence'] == $expectedPrior
            && ($observation['installed_rollback']['code_rollback'] ?? null) === ($supplied['installed_rollback']['code_rollback'] ?? null)
            && ($supplied['checks']['installed_rollback']['state'] === 'passed'
                || $observation['checks']['installed_rollback']['code'] === $supplied['checks']['installed_rollback']['code'])
            && $observation['provenance'] === 'unverified_operator_input' && $view['target'] === $checklist['target']
            && !str_contains($withPrior, 'SECRET_DIAGNOSTIC'), 'Accept bounded V5 evidence without changing target gates.');
    }
    $contradictions = [
        array_replace($v5, ['prior_revision_evidence' => null]),
        array_replace($v5, ['prior_revision_evidence' => $v5Shallow['prior_revision_evidence']]),
        array_replace($v5, ['installed_rollback' => $rollback['installed_rollback']]),
        array_replace($v5, ['cleanup' => $v5Restricted['cleanup']]),
        array_replace($v5Shallow, ['prior_revision_evidence' => $v5Unselected['prior_revision_evidence']]),
        array_replace($v5Restricted, ['engine' => ['family' => 'mariadb']]),
    ];
    foreach (['requested' => null, 'tree_sha' => str_repeat('1', 40), 'manifest_sha256' => str_repeat('1', 64),
        'archive_sha256' => 'invalid', 'archive_bytes' => 16777217, 'files_verified' => 1966, 'compatibility_ms' => -1] as $field => $value) {
        $contradictions[] = array_replace($v5, ['prior_revision_evidence' => array_replace($priorProof, [$field => $value])]);
    }
    foreach ($contradictions as $invalidPrior) {
        releaseEvidenceWrite($planFile, json_encode($invalidPrior, JSON_THROW_ON_ERROR));
        [$exit, $invalid, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
        releaseEvidenceAssert($exit === 2 && $error === ''
            && json_decode($invalid, true, 12, JSON_THROW_ON_ERROR)['code'] === 'invalid_staging_rehearsal',
            'Reject contradictory V5 rollback provenance or cleanup claims.');
    }
    $auth = $installed;
    $auth['format'] = 'yasb-v1-staging-rehearsal-v4';
    $auth['profile'] = 'authenticated_only';
    $auth['authentication'] = [
        'entrypoints' => ['/api/verify.php', '/api/miniapp.php', '/panel/login.php', '/panel/logout.php'],
        'init_data' => 'verified', 'bearer' => 'hashed_session_lookup', 'admin_session' => 'rotated_and_revoked',
        'denials' => ['tampered_init_data', 'expired_init_data', 'foreign_bot', 'missing_bearer', 'tampered_bearer',
            'expired_bearer', 'foreign_owner', 'anonymous_admin', 'bad_password', 'login_csrf', 'old_session',
                'wrong_role', 'invalid_csrf', 'cross_session_csrf', 'foreign_origin', 'logged_out'],
        'replays' => ['purchase', 'renewal', 'manual_receipt'], 'no_denied_effects' => true,
        'auth_ms' => 413.08, 'untrusted_note' => 'SECRET_DIAGNOSTIC',
    ];
    releaseEvidenceWrite($planFile, json_encode($auth, JSON_THROW_ON_ERROR));
    [$exit, $withAuth, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
    $view = json_decode($withAuth, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
    $observation = $view['supplied_staging_rehearsal'];
    releaseEvidenceAssert($exit === 0 && $error === '' && $observation['profile'] === 'authenticated_only'
        && $observation['authentication']['admin_session'] === 'rotated_and_revoked'
        && $observation['authentication']['no_denied_effects'] === true
        && $observation['provenance'] === 'unverified_operator_input' && $view['target'] === $checklist['target']
        && !str_contains($withAuth, 'SECRET_DIAGNOSTIC'), 'Accept bounded installed authentication evidence without changing target gates.');
    $now = time();
    $observationId = bin2hex(random_bytes(16));
    $since = gmdate('Y-m-d\TH:i:s\Z', $now - 30);
    $opPacket = ['format' => 'yasb-v1-operational-evidence-v1', 'scope' => 'disposable_fixture',
        'candidate' => $auth['candidate'], 'prior_revision' => $priorProof['requested'], 'observation_id' => $observationId,
        'started_at' => $since, 'finished_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
        'authentication_report' => $auth, 'rollback_report' => $v5];
    $opArgs = [...releaseEvidenceArgs($all), '--operator-checklist', '--operational-evidence-stdin',
        '--expect-candidate-commit', $auth['candidate'], '--expect-prior-commit', $priorProof['requested'],
        '--expect-observation-id', $observationId, '--evidence-since', $since];
    foreach ([
        [$opPacket, 0, 'offline_evidence_verified', 'fixture_observed'],
        [array_replace($opPacket, ['rollback_report' => $v5Shallow]), 1, 'operational_fixture_evidence_incomplete', 'partial'],
        [array_replace($opPacket, ['observation_id' => bin2hex(random_bytes(16))]), 1, 'operational_fixture_evidence_incomplete', 'blocked'],
    ] as [$packet, $expectedExit, $expectedCode, $expectedStage]) {
        releaseEvidenceWrite($planFile, json_encode($packet, JSON_THROW_ON_ERROR));
        [$exit, $output, $error] = releaseEvidenceCli($work, 'release-readiness.php', $opArgs, [], $planFile);
        $report = json_decode($output, true, 12, JSON_THROW_ON_ERROR);
        $view = $report['operator_checklist'];
        releaseEvidenceAssert($exit === $expectedExit && $error === '' && $report['code'] === $expectedCode
            && $view['target'] === $checklist['target'] && $report['gates'] === $success['gates']
            && $view['operational_evidence']['status'] === $expectedStage
            && !str_contains($output, 'SECRET_DIAGNOSTIC'), 'Independent signed evidence and manual target gates remain intact.');
    }
    require_once __DIR__ . '/rel-051-recovery-observation.php';
    [$boundAuth, $boundRollback] = rel051BoundReports($auth, $v5, $observationId, $now - 30);
    releaseEvidenceWrite($planFile, json_encode(array_replace($opPacket, [
        'authentication_report' => $boundAuth, 'rollback_report' => $boundRollback,
    ]), JSON_THROW_ON_ERROR));
    [$exit, $output, $error] = releaseEvidenceCli($work, 'release-readiness.php', [...$opArgs, '--require-bound-rehearsal'], [], $planFile);
    $report = json_decode($output, true, 12, JSON_THROW_ON_ERROR);
    $view = $report['operator_checklist'];
    releaseEvidenceAssert($exit === 0 && $error === '' && $report['gates'] === $success['gates']
        && $view['target'] === $checklist['target'] && $view['operational_evidence']['status'] === 'fixture_observed'
        && $view['operational_evidence']['rehearsal_observations']['rollback']['artifact_sha256'] === str_repeat('6', 64)
        && $view['operational_target']['artifact_and_revision_linkage']['status'] === 'unknown'
        && !str_contains($output, 'SECRET_DIAGNOSTIC'), 'Bound fixture ZIP identity cannot substitute for independent target evidence.');
    foreach ([
        ['authentication' => null],
        ['profile' => 'installed_only'],
        ['authentication' => array_replace($auth['authentication'], ['no_denied_effects' => false])],
        ['authentication' => array_replace($auth['authentication'], ['entrypoints' => ['/fixture-admin']])],
        ['authentication' => array_replace($auth['authentication'], ['replays' => []])],
    ] as $contradiction) {
        releaseEvidenceWrite($planFile, json_encode(array_replace($auth, $contradiction), JSON_THROW_ON_ERROR));
        [$exit, $invalid, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
        releaseEvidenceAssert($exit === 2 && $error === ''
            && json_decode($invalid, true, 12, JSON_THROW_ON_ERROR)['code'] === 'invalid_staging_rehearsal',
            'Reject contradictory authentication evidence.');
    }
    $auth['checks']['installed_workflow'] = ['state' => 'unavailable', 'exit' => null, 'ms' => null];
    $auth['installed_workflow'] = null;
    $auth['authentication'] = null;
    releaseEvidenceWrite($planFile, json_encode($auth, JSON_THROW_ON_ERROR));
    [$exit, $unavailableAuth, $error] = releaseEvidenceCli($work, 'release-readiness.php', $stagingArgs, [], $planFile);
    $view = json_decode($unavailableAuth, true, 12, JSON_THROW_ON_ERROR)['operator_checklist'];
    releaseEvidenceAssert($exit === 0 && $error === '' && $view['target'] === $checklist['target']
        && $view['supplied_staging_rehearsal']['checks']['installed_workflow']['state'] === 'unavailable'
        && array_key_exists('authentication', $view['supplied_staging_rehearsal'])
        && $view['supplied_staging_rehearsal']['authentication'] === null, 'Preserve an unavailable authentication check without claiming evidence.');
    [$exit, $invalidStdin, $error] = releaseEvidenceCli($work, 'release-readiness.php',
        [...$stagingArgs, '--maintenance-plan-stdin'], [], $planFile);
    releaseEvidenceAssert($exit === 2 && $error === ''
        && json_decode($invalidStdin, true, 12, JSON_THROW_ON_ERROR)['code'] === 'invalid_options', 'Stdin carries at most one report.');
    [$exit, $legacyJson, $error] = releaseEvidenceCli($work, 'release-review.php', [
        ...releaseEvidenceArgs($source + array_diff_key($backup, ['expect-archive' => true])), '--json',
    ]);
    $legacy = json_decode($legacyJson, true, 12, JSON_THROW_ON_ERROR);
    releaseEvidenceAssert($exit === 0 && $error === '' && array_intersect_key($legacy['source']['comparison'], $success['source']['comparison'])
        === $success['source']['comparison'], 'Comparison summary preserves REL-017 output');

    [$same] = releaseEvidenceReport($work, array_replace($all, ['candidate' => 'baseline.json', 'expect-candidate' => $source['expect-baseline']]), 0, 'offline_evidence_verified');
    releaseEvidenceAssert($same['source']['comparison']['status'] === 'identical' && $same['source']['comparison']['counts']['unchanged'] === 3, 'Identical source still reports manual gates');
    $labelOnly = str_replace('OpaqueTenantLabel', 'OpaqueTenantLabelNext', $baselineBytes);
    releaseEvidenceWrite("$work/label-only.json", $labelOnly);
    [$newLabel] = releaseEvidenceReport($work, array_replace($all, ['candidate' => 'label-only.json',
        'expect-candidate' => hash('sha256', $labelOnly)]), 0, 'offline_evidence_verified');
    releaseEvidenceAssert($newLabel['source']['comparison']['status'] === 'differences'
        && $newLabel['source']['comparison']['release_label_changed'] && $newLabel['source']['comparison']['counts']['unchanged'] === 3,
        'Label change is reported independently of source changes');
    [$empty] = releaseEvidenceReport($work, [], 1, 'source_evidence_incomplete');
    releaseEvidenceAssert($empty['source']['baseline']['inventory'] === 'missing' && $empty['source']['candidate']['identity'] === 'missing'
        && $empty['gates']['backup_integrity']['status'] === 'unknown' && $empty['gates']['archive_identity']['status'] === 'missing', 'Missing differs from unexamined evidence');
    [$sourceMissing] = releaseEvidenceReport($work, array_diff_key($all, ['expect-candidate' => true]), 1, 'source_evidence_incomplete');
    releaseEvidenceAssert($sourceMissing['source']['candidate']['identity'] === 'missing' && $sourceMissing['source']['comparison'] === null
        && $sourceMissing['gates']['archive_identity']['status'] === 'matched', 'Missing candidate digest does not mask valid backup evidence');
    foreach (['baseline', 'candidate'] as $side) {
        [$mismatch] = releaseEvidenceReport($work, array_replace($all, ['expect-' . $side => str_repeat('0', 64)]), 1, 'source_evidence_incomplete');
        releaseEvidenceAssert($mismatch['source'][$side]['identity'] === 'mismatch' && $mismatch['source']['comparison'] === null
            && $mismatch['backup'] === $success['backup'], 'Bad source identity withholds comparison and preserves the fresh backup result');
    }
    [$unsigned] = releaseEvidenceReport($work, array_diff_key($all, ['signature' => true, 'public-key' => true]), 1, 'backup_evidence_incomplete');
    releaseEvidenceAssert($unsigned['gates']['archive_identity']['status'] === 'matched' && $unsigned['gates']['signature']['status'] === 'unchecked'
        && $unsigned['backup']['code'] === 'signature_evidence_missing', 'Unsigned ZIP can match identity but cannot satisfy signature gate');
    [$missingKey] = releaseEvidenceReport($work, array_diff_key($all, ['public-key' => true]), 1, 'backup_evidence_incomplete');
    releaseEvidenceAssert($missingKey['backup']['artifacts']['public_key'] === 'missing' && $missingKey['gates']['signature']['status'] === 'unchecked', 'There is no implicit key');
    [$missingZip] = releaseEvidenceReport($work, array_replace($all, ['archive' => 'absent.zip']), 1, 'backup_evidence_incomplete');
    releaseEvidenceAssert($missingZip['backup']['artifacts']['archive'] === 'missing' && $missingZip['gates']['archive_identity']['status'] === 'unknown', 'Missing ZIP never binds expected identity');
    [$missingArchiveDigest] = releaseEvidenceReport($work, array_diff_key($all, ['expect-archive' => true]), 1, 'backup_evidence_incomplete');
    releaseEvidenceAssert($missingArchiveDigest['gates']['archive_identity']['status'] === 'missing'
        && $missingArchiveDigest['gates']['signature']['status'] === 'verified_against_supplied_key', 'Signature cannot substitute for explicit ZIP identity');
    [$zipMismatch] = releaseEvidenceReport($work, array_replace($all, ['expect-archive' => str_repeat('f', 64)]), 1, 'backup_evidence_incomplete');
    releaseEvidenceAssert($zipMismatch['backup']['code'] === 'expected_archive_mismatch' && $zipMismatch['gates']['archive_identity']['status'] === 'mismatch'
        && $zipMismatch['gates']['signature']['status'] === 'verified_against_supplied_key', 'Archive mismatch stays distinct from a valid signature');

    releaseEvidenceWrite("$work/fake.sig", str_repeat("\x00", 64));
    [$badSignature] = releaseEvidenceReport($work, array_replace($all, ['signature' => 'fake.sig']), 1, 'backup_evidence_incomplete');
    releaseEvidenceAssert($badSignature['backup']['code'] === 'invalid_signature' && $badSignature['gates']['signature']['status'] === 'unverified', 'Reject invalid signature');
    $archiveBytes = file_get_contents("$work/{$backup['archive']}");
    releaseEvidenceWrite("$work/rechecked.zip", $archiveBytes);
    releaseEvidenceReport($work, array_replace($all, ['archive' => 'rechecked.zip']), 0, 'offline_evidence_verified');
    $archiveBytes[50] = $archiveBytes[50] ^ "\x01";
    releaseEvidenceWrite("$work/rechecked.zip", $archiveBytes);
    [$corrupt] = releaseEvidenceReport($work, array_replace($all, ['archive' => 'rechecked.zip']), 1, 'backup_evidence_incomplete');
    releaseEvidenceAssert($corrupt['backup']['code'] === 'archive_mismatch' && $corrupt['gates']['backup_integrity']['status'] === 'unverified'
        && $corrupt['backup']['sql_entry']['status'] === 'unknown', 'Re-verify fresh bytes even for the same path and expected digest');
    [$noVerifier] = releaseEvidenceReport($work, $all, 1, 'backup_evidence_incomplete', ['-d', 'disable_functions=proc_open']);
    releaseEvidenceAssert($noVerifier['backup']['code'] === 'verifier_unavailable_or_incomplete' && $noVerifier['gates']['backup_integrity']['status'] === 'unknown'
        && $noVerifier['source']['status'] === 'compared', 'Unavailable verifier keeps computing independent source evidence');

    releaseEvidenceWrite("$work/previous.json", $restoreJson);
    releaseEvidenceReport($work, ['backup-evidence' => 'previous.json'], 2, 'invalid_options');
    releaseEvidenceReport($work, ['owner-approval' => 'approved'], 2, 'invalid_options');
    [$exit, $errorJson, $stderr] = releaseEvidenceCli($work, 'release-readiness.php', ['--baseline', 'baseline.json', '--baseline', 'candidate.json']);
    releaseEvidenceAssert($exit === 2 && $stderr === '' && json_decode($errorJson, true, 12, JSON_THROW_ON_ERROR)['code'] === 'invalid_options', 'Reject repeated option');
    foreach (['baseline', 'candidate', 'archive'] as $side) {
        [$badDigest] = releaseEvidenceReport($work, array_replace($all, ['expect-' . $side => 'bad-value-DO-NOT-ECHO']), 2, 'invalid_expected_sha256');
        releaseEvidenceAssert($badDigest['source']['baseline']['inventory'] === 'unexamined' && $badDigest['backup']['archive'] === null
            && !str_contains(json_encode($badDigest, JSON_THROW_ON_ERROR), 'DO-NOT-ECHO'), 'Reject malformed digest before doing file I/O or echoing it');
    }
    releaseEvidenceWrite("$work/noncanonical.json", rtrim($baselineBytes));
    [$badInventory] = releaseEvidenceReport($work, array_replace($all, ['baseline' => 'noncanonical.json']), 2, 'source_input_rejected');
    releaseEvidenceAssert($badInventory['source']['baseline']['inventory'] === 'rejected' && $badInventory['source']['comparison'] === null
        && $badInventory['backup'] === $success['backup'], 'Canonical source guard preserves separate backup evidence');
    releaseEvidenceAssert(symlink("$work/baseline.json", "$work/link.json"), 'Create disposable input symlink');
    releaseEvidenceReport($work, array_replace($all, ['baseline' => 'link.json']), 2, 'source_input_rejected');
    releaseEvidenceReport($work, array_replace($all, ['baseline' => 'file://' . $work . '/baseline.json']), 2, 'source_input_rejected');
    releaseEvidenceWrite("$work/too-big.json", str_repeat('x', 2_097_153));
    releaseEvidenceReport($work, array_replace($all, ['baseline' => 'too-big.json']), 2, 'source_input_rejected');

    $large = ['baseline' => 'max-base.json', 'candidate' => 'max-next.json',
        'expect-baseline' => releaseEvidenceInventory($work, 'max-base.json', 'One', 4096),
        'expect-candidate' => releaseEvidenceInventory($work, 'max-next.json', 'Two', 4096)];
    [$maximum, $maximumJson] = releaseEvidenceReport($work, $large + $backup, 0, 'offline_evidence_verified');
    releaseEvidenceAssert($maximum['source']['comparison']['counts'] === ['added' => 4096, 'removed' => 4096, 'changed' => 0, 'unchanged' => 0]
        && !str_contains($maximumJson, 'src/One00000.php'), '8,192 path delta stays fully counted without listing paths');
    releaseEvidenceReport($work, ['baseline' => 'over-count.json', 'expect-baseline' => releaseEvidenceInventory($work, 'over-count.json', 'One', 4097)]
        + $large + $backup, 2, 'source_input_rejected');
    foreach ($inputDigests as $file => $digest) {
        releaseEvidenceAssert(hash_file('sha256', "$work/$file") === $digest && (fileperms("$work/$file") & 0777) === 0400, 'Inputs and permissions remain unchanged');
    }
    [$help, $usage, $error] = releaseEvidenceCli($work, 'release-readiness.php', ['--help']);
    releaseEvidenceAssert($help === 0 && $error === '' && str_contains($usage, '--expect-archive'), 'Document supported options');
    printf("REL-028 PHP %s: offline evidence and manual gates passed, 8,192-path comparison JSON %d bytes (%.3f s).\n",
        PHP_VERSION, strlen($maximumJson), (hrtime(true) - $started) / 1e9);
    if (($argv[1] ?? '') === '--benchmark') {
        releaseEvidenceBench($work);
    }
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($work, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $removed = $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        releaseEvidenceAssert($removed, 'Clean owned fixture entry');
    }
    releaseEvidenceAssert(rmdir($work), 'Clean private fixture directory');
}
