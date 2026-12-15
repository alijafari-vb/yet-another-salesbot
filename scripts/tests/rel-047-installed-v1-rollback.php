<?php

declare(strict_types=1);

use Faoxima\Admin\Activity\ActivityContext;
use Faoxima\Admin\Activity\ActivitySources;
use Faoxima\Cron\Backup\BackupArtifactManifest;
use Faoxima\Cron\Backup\BackupRuntime;

const REL047_SQL_LIMIT = 8 * 1024 * 1024;

function rel047Triggers(PDO $pdo): array
{
    return $pdo->query("SELECT TRIGGER_NAME, EVENT_OBJECT_TABLE, ACTION_TIMING, EVENT_MANIPULATION, ACTION_ORDER,
        DEFINER, SQL_MODE, CHARACTER_SET_CLIENT, COLLATION_CONNECTION, DATABASE_COLLATION, ACTION_STATEMENT
        FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() ORDER BY BINARY TRIGGER_NAME")
        ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
}

function rel047Snapshot(PDO $pdo): array
{
    $schema = schemaSnapshot($pdo);
    $schema['column_context'] = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, CHARACTER_SET_NAME, GENERATION_EXPRESSION
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY BINARY TABLE_NAME, ORDINAL_POSITION')->fetchAll();
    $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_KEY_PAIR);
    rehearsalRequire(count($tables) === 94 && !array_diff($tables, ['BASE TABLE']), 'rollback_table_profile');
    ksort($tables, SORT_STRING);
    $data = $ddl = [];
    // The relational column metadata is compared separately. Normalize only redundant MySQL rendering.
    $redundantCharset = <<<'REGEX'
~^(\h+`[^`]+` (?:char\(\d+\)|varchar\(\d+\)|(?:tiny|medium|long)?text|enum\('[a-z_]+'(?:,'[a-z_]+')*\))) CHARACTER SET (?:utf8mb4(?= COLLATE utf8mb4_(?:unicode_ci|bin)\b)|ascii(?= COLLATE ascii_bin\b))~mi
REGEX;
    foreach (array_keys($tables) as $table) {
        rehearsalRequire(preg_match('/\A[A-Za-z0-9_]+\z/', $table) === 1, 'rollback_table_name');
        $ddl[$table] = preg_replace($redundantCharset, '$1', $pdo->query("SHOW CREATE TABLE `$table`")->fetch()['Create Table']);
        $rows = array_map('serialize', $pdo->query("SELECT * FROM `$table`")->fetchAll());
        sort($rows, SORT_STRING);
        $data[$table] = ['count' => count($rows), 'digest' => hash('sha256', serialize($rows))];
    }
    return ['schema' => $schema, 'ddl' => $ddl, 'data' => $data, 'triggers' => rel047Triggers($pdo)];
}

function rel047ConnectImport(array $db): PDO
{
    $pdo = new PDO(rehearsalDsn($db['name']), $db['username'], $db['password'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => true,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => true,
        PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
    ]);
    rehearsalRequire($pdo->query('SELECT DATABASE()')->fetchColumn() === $db['name'], 'connected_schema_mismatch');
    $pdo->exec("SET SESSION lock_wait_timeout=5, innodb_lock_wait_timeout=5, time_zone='+00:00'");
    return $pdo;
}

function rel047Empty(PDO $target): bool
{
    return $target->query('SHOW FULL TABLES')->fetchColumn() === false
        && $target->query("SELECT 1 FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA=DATABASE()
            UNION ALL SELECT 1 FROM information_schema.EVENTS WHERE EVENT_SCHEMA=DATABASE() LIMIT 1")->fetchColumn() === false;
}

function rel047Import(PDO $target, string $archive, string $json, string $signature, string $public): void
{
    rehearsalRequire(rel047Empty($target), 'rollback_destination_not_empty');
    $manifest = BackupArtifactManifest::fromJson($json);
    $manifest->verifyDetachedSignature($signature, $public);
    BackupRuntime::verifyArtifact($archive, $manifest);

    $entry = $manifest->entries['backup.sql'] ?? null;
    rehearsalRequire(array_keys($manifest->entries) === ['backup.sql'] && $entry['size'] <= REL047_SQL_LIMIT,
        'rollback_artifact_inventory');
    $zip = new ZipArchive();
    rehearsalRequire($zip->open($archive, ZipArchive::RDONLY | ZipArchive::CHECKCONS) === true, 'rollback_archive_open');
    try {
        $sql = $zip->getFromName('backup.sql', $entry['size'] + 1);
    } finally {
        $zip->close();
    }
    rehearsalRequire(is_string($sql) && strlen($sql) === $entry['size'] && hash_equals($entry['sha256'], hash('sha256', $sql)),
        'rollback_verified_sql_changed');
    $settings = 'SELECT @@session.sql_mode, @@session.character_set_client, @@session.collation_connection, @@session.foreign_key_checks';
    $initial = $target->query($settings)->fetch();
    $cursor = $target->query($sql);
    try {
        while ($cursor->nextRowset()) {
            // Advance through every statement so a partial import cannot be mistaken for success.
        }
    } finally {
        $cursor->closeCursor();
    }
    rehearsalRequire($target->query($settings)->fetch() === $initial, 'rollback_import_session_changed');
}

function rel047ExpectEmptyRejection(PDO $destination, string|int $expected, callable $attempt): void
{
    try {
        $attempt();
    } catch (RuntimeException $error) {
        $observed = $error instanceof PDOException ? (int) ($error->errorInfo[1] ?? 0) : $error->getMessage();
        rehearsalRequire($observed === $expected && rel047Empty($destination), 'rollback_negative_control_failed');
        return;
    }
    throw new RehearsalStop('rollback_negative_control_accepted');
}

function rel047Artifact(string $source, string $work, array $env, PDO $pdo, string $schema): array
{
    $sql = "$work/rollback.sql";
    rehearsalRequire(BackupRuntime::createSqlDump($pdo, $schema, $sql, microtime(true) + 15), 'rollback_strict_dump_failed');
    $pack = "$work/rollback-packing.zip";
    $archive = "$work/rollback.zip";
    $zip = new ZipArchive();
    rehearsalRequire($zip->open($pack, ZipArchive::CREATE | ZipArchive::EXCL) === true, 'rollback_archive_create');
    $entries = ['backup.sql' => BackupRuntime::addFileToZip($zip, $sql, 'backup.sql')];
    rehearsalRequire($zip->close() && unlink($sql), 'rollback_archive_close');
    $manifest = BackupRuntime::persistArtifact($pack, $archive, $entries);
    $json = $manifest->toJson();
    $manifestPath = "$work/rollback.json";
    $secretPath = "$work/rollback.key";
    $signaturePath = "$work/rollback.sig";
    $pair = sodium_crypto_sign_keypair();
    $secret = sodium_crypto_sign_secretkey($pair);
    try {
        $public = sodium_crypto_sign_publickey($pair);
        rehearsalRequire(file_put_contents($manifestPath, $json, LOCK_EX) === strlen($json)
            && file_put_contents($secretPath, $secret, LOCK_EX) === SODIUM_CRYPTO_SIGN_SECRETKEYBYTES
            && chmod($secretPath, 0600), 'rollback_fixture_key');
        $result = rehearsalProcess([PHP_BINARY, "$source/scripts/sign-backup-artifact.php", '--archive', $archive,
            '--manifest', $manifestPath, '--expect-archive', $manifest->archive['sha256'],
            '--secret-key', $secretPath, '--output', $signaturePath], $work, $env, 15);
        rehearsalRequire($result['exit'] === 0 && (json_decode($result['stdout'], true)['status'] ?? null) === 'signed',
            'rollback_signing_failed');
    } finally {
        sodium_memzero($secret);
        sodium_memzero($pair);
        if (is_file($secretPath)) {
            rehearsalRequire(unlink($secretPath), 'rollback_secret_cleanup');
        }
    }
    $signature = file_get_contents($signaturePath);
    rehearsalRequire(is_string($signature) && strlen($signature) === SODIUM_CRYPTO_SIGN_BYTES, 'rollback_signature_size');
    $manifest->verifyDetachedSignature($signature, $public);
    $digest = $manifest->archive['sha256'];
    rehearsalRequire(hash_file('sha256', $archive) === $digest, 'rollback_signed_archive_changed');
    return [$archive, $json, $signature, $public, $manifest->archive['size'], $digest];
}

function rel047Worker(string $source, string $work, array $env, array $db, string $mode, string $expected): array
{
    $env += ['FAOXIMA_TEST_DSN' => rehearsalDsn($db['name']), 'FAOXIMA_TEST_DB_USER' => $db['username'],
        'FAOXIMA_TEST_DB_PASSWORD' => $db['password'], 'REL046_PRIVATE_WORK' => $work];
    $run = rehearsalProcess([PHP_BINARY, "$source/scripts/tests/rel-046-installed-v1-workflow.php", $mode], $source, $env, 25);
    $report = json_decode($run['stdout'], true, 12);
    if ($run['exit'] !== 0) {
        $code = $report['code'] ?? null;
        throw new RehearsalStop(is_string($code) && preg_match('/\Arollback_[a-z0-9_]{3,48}\z/', $code)
            ? $code : 'rollback_worker_failed');
    }
    rehearsalRequire(($report['state'] ?? null) === $expected, 'rollback_worker_evidence');
    unset($report['state']);
    return $report;
}

function rel047ProbeTrigger(PDO $pdo): void
{
    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO wallet_ledger (id_user,direction,amount,balance_after,category,fulfillment_key)
            VALUES ('46000101','credit',1,NULL,'fixture','rel047-trigger-probe')");
        $read = $pdo->prepare("SELECT COUNT(*) FROM fx_activity WHERE source_table='wallet_ledger' AND source_id=? AND phase='i'");
        $read->execute([$pdo->lastInsertId()]);
        rehearsalRequire($read->fetchColumn() === '1', 'rollback_trigger_behavior');
    } finally {
        $pdo->rollBack();
    }
}

function rel047Rehearse(string $root, string $work, array $env, array $installer, array $runtime, PDO $admin, string $peer,
    array &$databases, array &$accounts, array &$priorEvidence, array &$observation, ?array $journey, ?array $legacy = null,
    bool $acceptance = false): array
{
    $started = hrtime(true);
    $unavailable = static fn (string $code): array => ['state' => 'unavailable', 'exit' => null, 'ms' => null, 'code' => $code];
    if (!extension_loaded('zip') || !extension_loaded('sodium')) {
        return [$unavailable('rollback_requires_php_zip_and_sodium'), null, null];
    }
    $pdo = rehearsalDb($installer['name'], $installer['username'], $installer['password']);
    $triggers = rel047Triggers($pdo);
    $expected = [ActivityContext::TRIGGER];
    foreach (ActivitySources::definitions($pdo) as $table => $phases) {
        foreach (array_keys($phases) as $phase) {
            $name = 'fx_activity_' . strtolower($table) . '_' . $phase;
            $expected[] = $name === 'fx_activity_wallet_ledger_i' ? $name . '_v2' : $name;
        }
    }
    sort($expected, SORT_STRING);
    if (array_keys($triggers) !== $expected) {
        $settings = $pdo->query('SELECT @@global.log_bin AS binary_log, @@global.log_bin_trust_function_creators AS trusted')->fetch();
        $log = @file_get_contents("$work/install/error_log", false, null, 0, 262144);
        if ($triggers === [] && $settings === ['binary_log' => '1', 'trusted' => '0']
            && is_string($log) && preg_match('/\[table\.php activity setup\].*\b1419\b/', $log) === 1) {
            rehearsalRequire(!file_exists("$work/prior") && !file_exists("$work/rollback.sql")
                && !file_exists("$work/rollback.zip"), 'rollback_prerequisite_after_artifact');
            return [$unavailable('rollback_mysql_trigger_privilege_1419'), null, null];
        }
        throw new RehearsalStop('rollback_trigger_inventory_incomplete');
    }
    rehearsalRequire(array_unique(array_column($triggers, 'DEFINER')) === [$pdo->query('SELECT CURRENT_USER()')->fetchColumn()],
        'rollback_trigger_definer_mismatch');

    $source = "$work/source";
    require_once __DIR__ . '/rel-049-prior-revision-evidence.php';
    $prior = rel049StagePrior($root, $work, $env, $priorEvidence['requested']);
    $preparation = rel047Worker($source, $work, $env, $runtime, '--prepare-rollback', 'prepared');
    rehearsalRequire($preparation === ['authenticated_entrypoint' => '/api/miniapp.php'], 'rollback_authenticated_preparation');
    $before = rel047Snapshot($pdo);
    if ($journey !== null) {
        require_once __DIR__ . '/rel-052-installed-journey-rollback.php';
        rehearsalRequire(rel052Projection($pdo, true)['projection_sha256'] === $journey['projection_sha256'], 'rollback_journey_source_projection');
        $journal = rel052JournalIdentity(...rel046RollbackOperation($pdo));
    }
    if ($legacy !== null) {
        rehearsalRequire(rel053Projection($pdo, true) === $legacy, 'rollback_legacy_source_projection');
    }
    if ($prior['state'] === 'verified') {
        $providerBefore = hash_file('sha256', "$work/provider.json");
        $prior['compatibility_ms'] = rel049ProbePrior($source, $work, $env, $runtime);
        rehearsalRequire($providerBefore !== false && $providerBefore === hash_file('sha256', "$work/provider.json")
            && rel047Snapshot($pdo) === $before, 'rollback_prior_probe_changed_state');
    }
    $GLOBALS['logFilePath'] = "$work/rollback-backup.log";
    $observer = rehearsalDb($runtime['name'], $runtime['username'], $runtime['password']);
    $hiddenDump = "$work/hidden.sql";
    // A catalog can expose rows under DML grants. Its visibility does not prove complete TRIGGER coverage.
    rehearsalRequire(!BackupRuntime::createSqlDump($observer, $runtime['name'], $hiddenDump, microtime(true) + 10)
        && !file_exists($hiddenDump) && !$observer->inTransaction(), 'rollback_unprivileged_dump_not_rejected');
    rehearsalRequire(str_contains((string) file_get_contents($GLOBALS['logFilePath']), 'backup_trigger_visibility_unverified'),
        'rollback_trigger_visibility_diagnostic_missing');

    $backupStarted = hrtime(true);
    rehearsalMark($observation, 'backup_started');
    [$archive, $json, $signature, $public, $size, $digest] = rel047Artifact($source, $work, $env, $pdo, $installer['name']);
    $observation['artifact_sha256'] = $digest;
    rehearsalMark($observation, 'backup_captured');
    $backupMs = round((hrtime(true) - $backupStarted) / 1e6, 1);

    // Re-run the unmodified candidate installer, then fail an explicit synthetic post-update gate after a committed DML change.
    $update = migrate("$work/install", $installer);
    rehearsalRequire($update['ok'] && $update['exit'] === 0 && rel047Snapshot($pdo) === $before, 'rollback_update_install_parity');
    $preFault = rel046SnapshotDigest($pdo);
    rehearsalRequire(!$pdo->inTransaction()
        && $pdo->exec("UPDATE user SET Balance=17201 WHERE id='46000101' AND Balance=17200") === 1
        && $pdo->query("SELECT Balance FROM user WHERE id='46000101'")->fetchColumn() === '17201'
        && rel046SnapshotDigest($pdo) !== $preFault, 'rollback_injected_update_failure');
    rehearsalMark($observation, 'interruption_detected');

    rehearsalMark($observation, 'recovery_started');
    $targetName = ($journey === null ? V1_ROLLBACK_ANCHOR : V1_JOURNEY_ANCHOR) . '_' . bin2hex(random_bytes(5));
    rehearsalCreateSchema($admin, $targetName, $databases);
    if (!rehearsalGrantTriggerContext($admin, $installer, $targetName, $peer)) {
        return [$unavailable('rollback_destination_trigger_grant_unavailable'), null, null];
    }
    $target = array_replace($installer, ['name' => $targetName]);
    $targetRuntime = rehearsalAccount($admin, $targetName, $peer, $accounts, false);
    $destination = rel047ConnectImport($target);
    $invalid = $signature;
    $invalid[0] = $invalid[0] ^ "\x01";
    rel047ExpectEmptyRejection($destination, 'Backup artifact signature is invalid',
        static fn () => rel047Import($destination, $archive, $json, $invalid, $public));
    $differentDefiner = rel047ConnectImport($targetRuntime);
    rel047ExpectEmptyRejection($differentDefiner, 1242,
        static fn () => rel047Import($differentDefiner, $archive, $json, $signature, $public));
    $admin->exec("ALTER DATABASE `$targetName` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    try {
        $mismatch = rel047ConnectImport($target);
        rel047ExpectEmptyRejection($mismatch, 1242, static fn () => rel047Import($mismatch, $archive, $json, $signature, $public));
    } finally {
        $admin->exec("ALTER DATABASE `$targetName` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }
    unset($mismatch, $differentDefiner);

    $restoreStarted = hrtime(true);
    $destination = rel047ConnectImport($target);
    rel047Import($destination, $archive, $json, $signature, $public);
    $restored = rel047Snapshot($destination);
    rehearsalRequire($restored['schema'] === $before['schema'] && $restored['ddl'] === $before['ddl'], 'rollback_restored_schema_parity');
    rehearsalRequire($restored['data'] === $before['data'], 'rollback_restored_data_parity');
    rehearsalRequire($restored['triggers'] === $before['triggers'], 'rollback_restored_trigger_parity');
    $restoredLegacy = $legacy === null ? null : rel053Projection($destination, true);
    rehearsalRequire($restoredLegacy === $legacy, 'rollback_restored_legacy_projection');
    rel047ProbeTrigger($destination);
    rehearsalMark($observation, 'restore_verified');
    $restoreMs = round((hrtime(true) - $restoreStarted) / 1e6, 1);
    $journeyRestore = null;
    if ($journey !== null) {
        $restoredProjection = rel052Projection($destination, true);
        rehearsalRequire($restoredProjection['projection_sha256'] === $journey['projection_sha256']
            && rel052JournalIdentity(...rel046RollbackOperation($destination)) === $journal, 'rollback_journey_restored_projection');
        $auth = rel047Worker($source, $work, $env, $targetRuntime, '--verify-restored-journey', 'restored');
        rehearsalRequire($auth === ['bearer' => 'same_owner_and_expiry', 'admin' => 'fresh_login_only', 'role_boundary' => true],
            'rollback_journey_restored_auth_evidence');
        rehearsalMark($observation, 'restored_auth_verified');
    }
    $usesPrior = $prior['state'] === 'verified';
    $recovery = rel047Worker($source, $work, $env, $targetRuntime, $usesPrior ? '--resume-prior' : '--resume-candidate', 'resumed');
    if ($journey !== null) {
        $reconciledProjection = rel052Projection($destination, true);
        rehearsalRequire(($recovery['journal_sha256'] ?? null) === $journal
            && $reconciledProjection === $restoredProjection, 'rollback_journey_reconciled_projection');
        unset($recovery['journal_sha256']);
        $journeyRestore = ['artifact_sha256' => $digest, 'source_snapshot_sha256' => hash('sha256', serialize($before)),
            'restored_snapshot_sha256' => hash('sha256', serialize($restored)), 'journal_sha256' => $journal,
            'projection_sha256' => $reconciledProjection['projection_sha256'], 'auth' => $auth];
        if ($legacy !== null) {
            $reconciledLegacy = rel053Projection($destination, true);
            rehearsalRequire($reconciledLegacy === $restoredLegacy, 'rollback_reconciled_legacy_projection');
            $journeyRestore['legacy_projection'] = [
                'source_sha256' => $legacy['projection_sha256'],
                'restored_sha256' => $restoredLegacy['projection_sha256'],
                'reconciled_sha256' => $reconciledLegacy['projection_sha256'],
            ];
        }
        if ($acceptance) {
            rehearsalRequire($legacy !== null, 'rollback_acceptance_legacy_required');
            $afterResume = rel047Worker($source, $work, $env, $targetRuntime, '--verify-resumed-acceptance', 'restored');
            $definitionDigest = static fn (array $snapshot): string =>
                hash('sha256', serialize([$snapshot['schema'], $snapshot['ddl'], $snapshot['triggers']]));
            $journeyRestore['candidate_acceptance'] = [
                'source_definitions_sha256' => $definitionDigest($before),
                'restored_definitions_sha256' => $definitionDigest($restored),
                'post_resume' => $afterResume,
            ];
        }
    }
    rehearsalRequire($recovery === ['provider_id' => '9007199254740993', 'new_debits' => 0, 'new_provider_writes' => 0],
        'rollback_exact_reconciliation');
    rehearsalMark($observation, 'reconciled');
    $evidence = [
        'data_restore' => 'verified', 'code_rollback' => $usesPrior ? 'verified' : 'unavailable',
        'prior_revision' => $usesPrior ? V1_PRIOR_REVISION : null, 'tables' => 94, 'triggers' => count($triggers),
        'rows_compared' => array_sum(array_column($before['data'], 'count')),
        'signature_verified' => true, 'update_failure_detected' => true, 'schema_parity' => true,
        'data_parity' => true, 'trigger_parity' => true, 'trigger_events' => 1,
        'wallet_balance' => '17200', 'recovery' => $recovery, 'authenticated_entrypoint' => $preparation['authenticated_entrypoint'],
        'negative_controls' => ['signature', 'definer', 'collation', 'trigger_visibility', 'partial_update'],
        'artifact_bytes' => $size, 'backup_ms' => $backupMs, 'update_ms' => $update['ms'], 'restore_ms' => $restoreMs,
    ];
    $priorEvidence = $prior;
    return [$usesPrior ? ['state' => 'passed', 'exit' => 0, 'ms' => round((hrtime(true) - $started) / 1e6, 1), 'code' => 'verified']
        : $unavailable($prior['code']), $evidence, $journeyRestore];
}

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

try {
    require_once __DIR__ . '/../v1-staging-rehearsal.php';
    rehearsalRequire($argc === 1 && getenv('FAOXIMA_TEST_DSN') === rehearsalDsn(V1_ROLLBACK_ANCHOR), 'rollback_fixture_anchor');
    $root = dirname(__DIR__, 2);
    $env = rehearsalEnv(sys_get_temp_dir());
    $head = rehearsalProcess(['/usr/bin/git', 'rev-parse', 'HEAD'], $root, $env, 10);
    $env += ['FAOXIMA_TEST_DSN' => getenv('FAOXIMA_TEST_DSN'), 'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER'),
        'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD')];
    $run = rehearsalProcess([PHP_BINARY, "$root/scripts/v1-staging-rehearsal.php", '--execute', '--rollback-only',
        '--schema=' . V1_ROLLBACK_ANCHOR, '--candidate=' . trim($head['stdout']), '--prior-revision=' . V1_PRIOR_REVISION], $root, $env, 130);
    echo $run['stdout'];
    $report = json_decode($run['stdout'], true, 20);
    rehearsalRequire($run['exit'] === 1 && ($report['status'] ?? null) === 'incomplete'
        && ($report['cleanup']['status'] ?? null) === 'complete'
        && ($report['checks']['installed_workflow']['state'] ?? null) === 'passed', 'rollback_fixture_execution');
    rehearsalRequire(($report['format'] ?? null) === 'yasb-v1-staging-rehearsal-v5', 'rollback_fixture_format');
    require_once "$root/src/bootstrap.php";
    $observation = \Faoxima\Core\Release\ReleaseReadiness::inspect([], [], [])->withStagingRehearsal($run['stdout'])
        ->toArray(true)['operator_checklist']['supplied_staging_rehearsal']['rehearsal_observation'] ?? null;
    rehearsalRequire(($observation['chronology'] ?? null) === 'ordered' && $observation['auth_receipt_sha256'] === null,
        'rollback_observation_verified');
    $prior = $report['prior_revision_evidence'];
    rehearsalRequire($prior['requested'] === V1_PRIOR_REVISION, 'rollback_fixture_pin');
    $result = $report['checks']['installed_rollback'];
    if ($result['code'] === 'rollback_mysql_trigger_privilege_1419') {
        rehearsalRequire(($report['engine']['family'] ?? null) === 'mysql' && $result['state'] === 'unavailable'
            && $report['installed_rollback'] === null && $prior['state'] === 'not_run'
            && $report['cleanup'] === ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 2],
            'rollback_restricted_control');
        rehearsalRequire($observation['artifact_sha256'] === null
            && array_keys($observation['events']) === ['started', 'cleanup_started', 'cleanup_finished', 'finished'],
            'rollback_restricted_observation');
    } else {
        rehearsalRequire(is_string($observation['artifact_sha256']) && isset($observation['events']['reconciled']),
            'rollback_measured_reconciliation');
        require_once __DIR__ . '/rel-049-prior-revision-evidence.php';
        $selection = rel049PriorSelection($root, $root, $env, V1_PRIOR_REVISION);
        $evidence = $report['installed_rollback'];
        rehearsalRequire(($evidence['data_restore'] ?? null) === 'verified'
            && ($evidence['authenticated_entrypoint'] ?? null) === '/api/miniapp.php'
            && ($evidence['recovery'] ?? null) === ['provider_id' => '9007199254740993', 'new_debits' => 0, 'new_provider_writes' => 0]
            && $report['cleanup'] === ['status' => 'complete', 'databases_removed' => 2, 'accounts_removed' => 3]
            && ($selection === null
                ? $result['state'] === 'passed' && $evidence['code_rollback'] === 'verified'
                    && $evidence['prior_revision'] === V1_PRIOR_REVISION && $prior['state'] === 'verified'
                    && $prior['tree_sha'] === REL049_PRIOR_TREE && $prior['manifest_sha256'] === REL049_PRIOR_MANIFEST
                    && $prior['files_verified'] === REL049_PRIOR_FILES && isset($prior['compatibility_ms'])
                : $result['state'] === 'unavailable' && $result['code'] === $selection
                    && $prior['state'] === 'unavailable' && $prior['code'] === $selection
                    && $evidence['code_rollback'] === 'unavailable' && $evidence['prior_revision'] === null),
            'rollback_positive_control');
    }
    exit(0);
} catch (Throwable $failure) {
    $code = $failure instanceof RehearsalStop ? $failure->getMessage() : 'rollback_fixture_error';
    echo json_encode(['status' => 'failed', 'code' => $code], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
