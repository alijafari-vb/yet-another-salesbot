<?php

declare(strict_types=1);

use Faoxima\Release\LegacyV1 as Preflight;

require_once dirname(__DIR__) . '/v1-legacy-upgrade-preflight.php';
require_once dirname(__DIR__) . '/v1-staging-rehearsal.php';
require_once __DIR__ . '/rel-047-installed-v1-rollback.php';
require_once __DIR__ . '/rel-053-v1-journey.php';
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

const REL056_ANCHOR = 'faoxima_rel_056_v1_legacy_upgrade';
const REL056_EXPORT = [':!users.json', ':!scripts/tests/fixtures/plat-027-bot-registry-schema.sql'];
const REL056_MAINTENANCE = ['manual-sales-people-migrate', 'manual-sales-rename-maintenance', 'rebecca-claims-maintenance'];

function rel056Git(string $root, string $work, array $env, array $args): array
{
    return rehearsalProcess(['/usr/bin/git', '-C', $root, ...$args], $work, $env, 15);
}

function rel056VersionAvailable(string $root, string $work, array $env): bool
{
    $missing = [];
    foreach ([Preflight\OLD_REVISION, Preflight\V1_REVISION] as $revision) {
        if (rel056Git($root, $work, $env, ['cat-file', '-e', "$revision^{commit}"])['exit'] !== 0) {
            $missing[] = $revision;
        }
    }
    if ($missing !== []) {
        $depth = rel056Git($root, $work, $env, ['rev-parse', '--is-shallow-repository']);
        rehearsalRequire($depth['exit'] === 0 && trim($depth['stdout']) === 'true', 'exact_fixture_revisions_missing');
        return false;
    }
    rehearsalRequire(rel056Git($root, $work, $env, ['merge-base', '--is-ancestor', Preflight\OLD_REVISION,
        Preflight\V1_REVISION])['exit'] === 0, 'old_revision_ancestry');
    return true;
}

function rel056Export(string $root, string $directory, string $revision, array $env): void
{
    $work = dirname($directory);
    $file = "$directory.tar.gz";
    rehearsalRequire(mkdir($directory, 0700), 'export_directory_failed');
    $archive = rel056Git($root, $work, $env, ['archive', '--format=tar.gz', '--output=' . $file, $revision, '--', '.', ...REL056_EXPORT]);
    rehearsalRequire($archive['exit'] === 0 && is_file($file) && filesize($file) < 16_777_216, 'pinned_archive_failed');
    $extract = rehearsalProcess(['/usr/bin/tar', '-xzf', $file, '-C', $directory, '--no-same-owner', '--no-same-permissions'],
        $work, $env, 20);
    rehearsalRequire($extract['exit'] === 0 && unlink($file), 'pinned_archive_extraction_failed');
}

function rel056PathControls(string $work): void
{
    $scan = "$work/scan-controls";
    rehearsalRequire(mkdir($scan, 0700), 'scan_controls_setup');
    file_put_contents("$scan/table.php", 'public fixture');
    rehearsalRequire(symlink('/nonexistent/protected-rel056', "$scan/config.php"), 'protected_canary_setup');
    file_put_contents("$scan/unclassified.txt", 'unclassified fixture');
    $result = Preflight\scan($scan, ['table.php' => true]);
    rehearsalRequire(array_keys($result['files']) === ['table.php'] && $result['unclassified'] === 1
        && $result['bytes'] === strlen('public fixture'), 'protected_or_unclassified_file_read');
    rehearsalRequire(symlink("$scan/table.php", "$scan/linked.php"), 'managed_link_setup');
    try {
        Preflight\scan($scan, ['table.php' => true, 'linked.php' => true]);
        throw new RehearsalStop('managed_symlink_accepted');
    } catch (Preflight\ScanFailure $error) {
        rehearsalRequire($error->getMessage() === 'unsupported_file_type', 'managed_symlink_wrong_result');
    }
}

function rel056Preflight(string $root, string $work, array $env): array
{
    $old = "$work/old";
    $candidate = "$work/v1";
    $copy = "$work/installed-copy";
    rel056Export($root, $old, Preflight\OLD_REVISION, $env);
    rel056Export($root, $candidate, Preflight\V1_REVISION, $env);
    rel056Export($root, $copy, Preflight\OLD_REVISION, $env);
    $command = [PHP_BINARY, "$root/scripts/v1-legacy-upgrade-preflight.php", '--old-reference', $old,
        '--candidate', $candidate, '--installed-copy', $copy];
    $run = rehearsalProcess($command, $work, $env, 20);
    $clean = json_decode($run['stdout'], true, 12, JSON_THROW_ON_ERROR);
    rehearsalRequire($run['exit'] === 0 && $clean['status'] === 'matched_offline_copy'
        && $clean['candidate']['packaging_hygiene'] === 'passed' && $clean['release_decision'] === 'hold', 'pristine_copy_preflight');
    $localTable = file_get_contents("$copy/table.php") . "\n// Local synthetic adjustment.\n";
    file_put_contents("$copy/table.php", $localTable);
    file_put_contents("$copy/config.php", '<?php throw new RuntimeException("synthetic config must not execute");');
    $run = rehearsalProcess($command, $work, $env, 20);
    $review = json_decode($run['stdout'], true, 12, JSON_THROW_ON_ERROR);
    rehearsalRequire($run['exit'] === 1 && $review['status'] === 'review_required'
        && $review['local_copy']['changed_managed_paths'] === ['table.php']
        && $review['protected']['contents'] === 'not_read' && $review['release_decision'] === 'hold'
        && file_get_contents("$copy/table.php") === $localTable, 'local_table_mismatch_not_preserved');
    file_put_contents("$copy/src/bootstrap.php", "\n// Unexpected local source.\n", FILE_APPEND);
    file_put_contents("$copy/unknown-local.php", '<?php throw new RuntimeException("never run");');
    $run = rehearsalProcess($command, $work, $env, 20);
    $review = json_decode($run['stdout'], true, 12, JSON_THROW_ON_ERROR);
    rehearsalRequire($run['exit'] === 1 && $review['local_copy']['unclassified_files'] === 1
        && $review['local_copy']['changed_managed_paths'] === ['src/bootstrap.php', 'table.php'], 'local_drift_not_reported');
    $swapped = $command;
    [$swapped[3], $swapped[5]] = [$swapped[5], $swapped[3]];
    $run = rehearsalProcess($swapped, $work, $env, 20);
    $bad = json_decode($run['stdout'], true, 12, JSON_THROW_ON_ERROR);
    rehearsalRequire($run['exit'] === 2 && $bad['code'] === 'reference_runtime_mismatch', 'swapped_references_accepted');
    return ['baseline' => $clean['baseline'], 'candidate' => $clean['candidate'], 'changes' => $clean['candidate_changes'],
        'local_table' => 'requires_review', 'wrong_revision' => 'rejected'];
}

function rel056Install(string $source, string $stage, array $db): array
{
    rehearsalRequire(mkdir($stage, 0700), 'install_stage_unavailable');
    stageInstaller($source, $stage);
    return migrate($stage, $db);
}

function rel056Snapshot(PDO $pdo): array
{
    $schema = schemaSnapshot($pdo);
    $tables = $pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_KEY_PAIR);
    ksort($tables, SORT_STRING);
    $rows = $definitions = [];
    // MySQL may render redundant charset explicitly after restoring a column with a collation.
    $redundant = '~^(\h+`[^`]+` (?:char\(\d+\)|varchar\(\d+\)|(?:tiny|medium|long)?text|enum\(\'[a-z_]+\'(?:,\'[a-z_]+\')*\))) CHARACTER SET (?:utf8mb4(?= COLLATE utf8mb4_(?:unicode_ci|bin)\b)|ascii(?= COLLATE ascii_bin\b))~mi';
    foreach ($tables as $table => $type) {
        rehearsalRequire($type === 'BASE TABLE' && preg_match('/\A[A-Za-z0-9_]+\z/', $table) === 1, 'old_table_profile');
        $definitions[$table] = preg_replace($redundant, '$1', $pdo->query("SHOW CREATE TABLE `$table`")->fetch()['Create Table']);
        $data = array_map('serialize', $pdo->query("SELECT * FROM `$table`")->fetchAll());
        sort($data, SORT_STRING);
        $rows[$table] = ['count' => count($data), 'digest' => hash('sha256', serialize($data))];
    }
    $columns = $pdo->query('SELECT TABLE_NAME, COLUMN_NAME, ORDINAL_POSITION, CHARACTER_SET_NAME, GENERATION_EXPRESSION
        FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() ORDER BY BINARY TABLE_NAME, ORDINAL_POSITION')->fetchAll();
    return ['schema' => $schema, 'columns' => $columns, 'definitions' => $definitions, 'rows' => $rows, 'triggers' => rel047Triggers($pdo)];
}

function rel056SeedRows(PDO $pdo): void
{
    rel042SeedLegacy($pdo);
    $pdo->exec("INSERT INTO user (id,username,Balance,agent,User_Status,affiliates,maxbuyagent)
        VALUES ('56000101','legacy-buyer',20000,'f','Active','0','0')");
    $pdo->exec("INSERT INTO invoice (id_invoice,id_user,username,Service_location,Status,notifctions,price_product)
        VALUES ('rel056-invoice','56000101','legacy-service','legacy-panel','end_of_time','','01250')");
    $pdo->exec("INSERT INTO Payment_report (id_user,id_order,id_invoice,price,Payment_Method,payment_Status,source)
        VALUES ('56000101','legacy-payment','rel056-invoice','000100','fixture','paid','miniapp')");
    $pdo->exec("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,target,final_price,wallet_choice,wallet_amount,
        external_amount,status,reservation_state,reservation_expires_at,payment_order_id,source,expires_at,created_at,updated_at)
        VALUES ('legacy-checkout','56000101','renew','legacy-order','rel056-invoice',1250,'wallet',1150,100,
        'awaiting_payment','reserved',2100000000,'legacy-payment','miniapp',2100000000,1700000000,1700000001)");
}

function rel056Continuity(PDO $pdo): array
{
    return ['manual' => rel042Rows($pdo),
        'wallet' => $pdo->query("SELECT id,id_user,direction,amount,balance_after,id_order,ref_id,fulfillment_key
            FROM wallet_ledger WHERE id_user='56000101' ORDER BY id")->fetchAll(),
        'balance' => $pdo->query("SELECT Balance FROM user WHERE id='56000101'")->fetchColumn(),
        'invoice' => $pdo->query("SELECT id_invoice,id_user,username,Service_location,Status,price_product
            FROM invoice WHERE id_invoice='rel056-invoice'")->fetch(),
        'checkout' => $pdo->query("SELECT id,checkout_id,id_user,operation,op_key,target,final_price,wallet_amount,external_amount,
            status,reservation_state,reservation_expires_at,payment_order_id FROM checkout_order WHERE checkout_id='legacy-checkout'")->fetch(),
        'payment' => $pdo->query("SELECT id,id_order,price,id_user,id_invoice,payment_Status FROM Payment_report WHERE id_order='legacy-payment'")->fetch(),
        'journal' => $pdo->query("SELECT id,op_id,source,ref,service_key,username,id_invoice,state,before_state,target_state
            FROM renewal_operation WHERE ref='legacy-renewal'")->fetch(),
        'intent' => $pdo->query("SELECT id,id_user,username,price,value,status,output FROM service_other
            WHERE id_user='56000101' AND type='wallet_renewal'")->fetch()];
}

function rel056WalletWorker(string $source, string $work, array $env, array $db, string $mode): int
{
    $worker = "$work/wallet-worker.php";
    if (!is_file($worker)) {
        $script = <<<'WORKER'
<?php
use Faoxima\Services\Fulfillment\WalletRecovery;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Renewal\WalletRenewal;

require 'src/bootstrap.php';
$schema = getenv('REL056_SCHEMA');
if (!preg_match('/\Afaoxima_rel_056_v1_legacy_upgrade_[a-f0-9]{10}\z/', $schema)) {
    exit(4);
}
$pdo = new PDO("mysql:host=127.0.0.1;dbname=$schema;charset=utf8mb4", getenv('REL056_USER'), getenv('REL056_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::MYSQL_ATTR_LOCAL_INFILE => false,
     PDO::ATTR_TIMEOUT => 5]);
$pdo->exec("SET SESSION lock_wait_timeout=5, innodb_lock_wait_timeout=5, time_zone='+00:00'");
if ($argv[1] === 'seed') {
    $user = $pdo->query("SELECT * FROM user WHERE id='56000101'")->fetch(PDO::FETCH_ASSOC);
    $invoice = $pdo->query("SELECT * FROM invoice WHERE id_invoice='rel056-invoice'")->fetch(PDO::FETCH_ASSOC);
    $funding = WalletRenewal::reserve($pdo, $user, $invoice, 'legacy-renewal', 1250, '', 'synthetic renewal', ['oldvolume' => 1000]);
    if (!$funding['ok'] || !WalletRenewal::claim($pdo, $funding) || !WalletRenewal::result($pdo, $funding, 'pending')) {
        exit(5);
    }
    if (!ReservationStore::opStart($pdo, ['op_id' => 'legacy-op', 'source' => 'wallet', 'ref' => 'legacy-renewal',
        'service_key' => 'legacy-panel|legacy-service', 'username' => 'legacy-service', 'name_panel' => 'legacy-panel',
        'id_invoice' => 'rel056-invoice', 'before' => ['data_limit' => 1000], 'target' => ['data_limit' => 2000]])) {
        exit(6);
    }
    // Synthetic evidence for the already completed external effect. No external operation or fresh provider write is needed.
    ReservationStore::opUpdate($pdo, 'legacy-op', ['state' => 'verified', 'stage' => 'reconciled', 'result_state' => ['data_limit' => 2000]]);
    $pdo->exec("UPDATE service_other SET time='2020/01/01 00:00:00' WHERE type='wallet_renewal' AND id_user='56000101'");
    echo $funding['id'];
    exit(0);
}
$never = static fn () => throw new RuntimeException('external callback must not execute');
$provider = new class {
    public function __call(string $name, array $args): never { throw new RuntimeException('unexpected provider call'); }
};
$cursor = WalletRecovery::scan($pdo, $provider, 0, static fn () => false, $never, $never);
echo $cursor;
WORKER;
        rehearsalRequire(file_put_contents($worker, $script) === strlen($script), 'wallet_worker_file');
    }
    $result = rehearsalProcess([PHP_BINARY, '-d', 'allow_url_fopen=0', '-d',
        'disable_functions=curl_exec,curl_multi_exec,stream_socket_client,socket_connect,fsockopen,pfsockopen', $worker, $mode],
        $source, $env + ['REL056_SCHEMA' => $db['name'], 'REL056_USER' => $db['username'], 'REL056_PASSWORD' => $db['password']], 20);
    rehearsalRequire($result['exit'] === 0 && ctype_digit(trim($result['stdout'])), 'wallet_worker_' . $mode);
    return (int) $result['stdout'];
}

function rel056Resume(string $source, string $work, array $env, array $db, PDO $pdo, array $before, int $intentId): array
{
    rehearsalRequire(rel056WalletWorker($source, $work, $env, $db, 'resume') === $intentId, 'pending_intent_not_selected');
    $after = rel056Continuity($pdo);
    $value = json_decode($after['intent']['value'], true, 12, JSON_THROW_ON_ERROR);
    $history = $pdo->query("SELECT id,value FROM service_other WHERE id_user='56000101' AND type='extend_user'")->fetchAll();
    $event = json_decode($history[0]['value'] ?? 'null', true, 12, JSON_THROW_ON_ERROR);
    rehearsalRequire($after['intent']['id'] === (string) $intentId && $after['intent']['status'] === 'done'
        && $value['wallet_state'] === 'applied' && $value['operation_id'] === 'legacy-renewal'
        && $after['invoice']['Status'] === 'active' && count($history) === 1
        && $event['id_order'] === 'legacy-renewal' && $event['invoice_id'] === 'rel056-invoice', 'same_operation_continuation');
    rehearsalRequire($after['wallet'] === $before['wallet'] && $after['balance'] === $before['balance']
        && $after['journal'] === $before['journal'] && $after['payment'] === $before['payment']
        && $after['checkout'] === $before['checkout'] && $after['manual'] === $before['manual'], 'continuation_changed_original_money');
    $complete = rel056Snapshot($pdo);
    rehearsalRequire(rel056WalletWorker($source, $work, $env, $db, 'resume') === 0 && rel056Snapshot($pdo) === $complete,
        'continuation_replay_changed_rows');
    return ['intent_id' => $intentId, 'journal_id' => $after['journal']['op_id'], 'new_debits' => 0,
        'new_provider_calls' => 0, 'history_rows' => count($history), 'replay' => 'unchanged'];
}

function rel056Upgrade(string $source, string $work, array $env, array $db, PDO $pdo, array $opening): array
{
    $stage = "$work/upgrade-install";
    $upgrade = rel056Install($source, $stage, $db);
    rehearsalRequire($upgrade['ok'] && $upgrade['exit'] === 0, 'exact_old_to_v1_installer');
    rehearsalRequire(rel056Continuity($pdo) === $opening, 'initial_upgrade_changed_original_rows');
    rehearsalRequire(mkdir("$stage/scripts", 0700), 'maintenance_stage_unavailable');
    rehearsalConfig($stage, $db);
    $plan = [];
    foreach (REL056_MAINTENANCE as $name) {
        copyFixture("$source/scripts/$name.php", "$stage/scripts/$name.php");
        $previous = rel056Snapshot($pdo);
        $current = rehearsalMaintenance($stage, $env, $name, $db['name'], 'plan', false);
        rehearsalRequire(rel056Snapshot($pdo) === $previous, 'maintenance_plan_changed_data');
        $digest = $current['plan_sha256'] ?? null;
        rehearsalMaintenance($stage, $env, $name, $db['name'], 'applied', true, $digest);
        rehearsalRequire(rel056Continuity($pdo) === $opening, 'maintenance_changed_original_rows');
        $after = rel056Snapshot($pdo);
        $next = rehearsalMaintenance($stage, $env, $name, $db['name'], 'plan', false);
        rehearsalMaintenance($stage, $env, $name, $db['name'], 'unchanged', true, $next['plan_sha256'] ?? null);
        rehearsalRequire(rel056Snapshot($pdo) === $after, 'maintenance_repeat_changed_rows');
        $plan[$name] = ['apply' => 'applied', 'repeat' => 'unchanged', 'plan_sha256' => $digest];
    }
    $after = rel056Snapshot($pdo);
    // Restore the committed installer template after the maintenance CLIs consumed literal fixture credentials.
    copyFixture("$source/config.php", "$stage/config.php");
    $repeat = migrate($stage, $db);
    rehearsalRequire($repeat['ok'] && $repeat['exit'] === 0 && rel056Snapshot($pdo) === $after,
        'candidate_repeat_changed_state');
    $read = \Faoxima\Admin\Reporting\ManualSalesPeople::reconcile($pdo);
    rehearsalRequire($read['active'] === REL042_ACTIVE
        && $read['archived'] === ['orders' => 1, 'booked' => '72', 'paid' => '72', 'outstanding' => '0']
        && $read['ledger_unassigned'] === $read['ledger'] && rel056Continuity($pdo) === $opening
        && $pdo->query('SELECT COUNT(*) FROM admin_manual_order_debtor')->fetchColumn() === '0'
        && $pdo->query('SELECT COUNT(*) FROM admin_manual_subscription_person')->fetchColumn() === '0', 'legacy_attribution_or_money_changed');
    return ['tables' => count($after['rows']), 'triggers' => count($after['triggers']), 'install_ms' => $upgrade['ms'],
        'repeat_ms' => $repeat['ms'], 'maintenance' => $plan, 'active_manual' => $read['active'], 'retained_manual' => $read['ledger']];
}

function rel056Native(string $root, string $work, array $env, array &$report, ?PDO &$admin, array &$dbs, array &$accounts): void
{
    rehearsalRequire(getenv('FAOXIMA_TEST_DSN') === rehearsalDsn(REL056_ANCHOR), 'disposable_loopback_anchor_required');
    $user = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD');
    $password = $password === false ? (getenv('MYSQL_PWD') ?: '') : $password;
    $admin = rehearsalDb(REL056_ANCHOR, $user, $password);
    rehearsalRequire(rel047Empty($admin), 'disposable_anchor_not_empty');
    rehearsalSchemaInventory($admin, $root, REL056_ANCHOR, true);
    $report['runtime'] = ['php' => PHP_VERSION, 'sapi' => PHP_SAPI, 'database' => $admin->query('SELECT VERSION()')->fetchColumn()];
    $peer = (string) $admin->query('SELECT SUBSTRING_INDEX(USER(), "@", -1)')->fetchColumn();
    rehearsalRequire(in_array($peer, ['localhost', '127.0.0.1'], true), 'loopback_db_peer_required');
    $srcName = REL056_ANCHOR . '_' . bin2hex(random_bytes(5));
    $sourceAccount = rehearsalCreate($admin, $srcName, $peer, $dbs, $accounts);
    rehearsalRequire(rehearsalGrantTriggerContext($admin, $sourceAccount, $srcName, $peer), 'old_trigger_grant_unavailable');
    $pdo = rehearsalDb($srcName, $sourceAccount['username'], $sourceAccount['password']);
    $old = "$work/old";
    $v1 = "$work/v1";
    $installed = rel056Install($old, "$work/old-install", $sourceAccount);
    rehearsalRequire($installed['ok'] && $installed['exit'] === 0, 'exact_old_installer_failed');
    $triggers = rel047Triggers($pdo);
    $settings = $admin->query('SELECT @@global.log_bin AS binary_log, @@global.log_bin_trust_function_creators AS trusted')->fetch();
    if ($triggers === [] && $settings === ['binary_log' => '1', 'trusted' => '0']) {
        $log = @file_get_contents("$work/old-install/error_log", false, null, 0, 262144);
        rehearsalRequire(is_string($log) && preg_match('/\[table\.php activity setup\].*\b1419\b/', $log) === 1,
            'missing_old_trigger_diagnostic');
        $report['native'] = 'blocked_mysql_1419_before_backup';
        return;
    }
    rehearsalRequire(count($triggers) === 41 && array_unique(array_column($triggers, 'DEFINER')) === [$pdo->query('SELECT CURRENT_USER()')->fetchColumn()],
        'old_trigger_coverage');
    rel056SeedRows($pdo);
    $sourceRuntime = rehearsalAccount($admin, $srcName, $peer, $accounts, false);
    $intentId = rel056WalletWorker($old, $work, $env, $sourceAccount, 'seed');
    $opening = rel056Continuity($pdo);
    rehearsalRequire($intentId > 0 && count($opening['wallet']) === 1 && $opening['wallet'][0]['amount'] === '1250'
        && $opening['balance'] === '18750' && $opening['journal']['state'] === 'verified'
        && $opening['intent']['status'] === 'pending', 'old_capture_not_pending');
    $snapshot = rel056Snapshot($pdo);
    $report['old_install'] = ['tables' => count($snapshot['rows']), 'triggers' => count($triggers), 'ms' => $installed['ms']];
    $GLOBALS['logFilePath'] = "$work/backup.log";
    $started = hrtime(true);
    [$archive, $manifest, $signature, $key, $bytes, $digest] = rel047Artifact($v1, $work, $env, $pdo, $srcName);
    $report['backup'] = ['sha256' => $digest, 'bytes' => $bytes, 'ms' => round((hrtime(true) - $started) / 1e6, 1)];
    $report['upgrade'] = rel056Upgrade($v1, $work, $env, $sourceAccount, $pdo, $opening);
    $report['candidate_continuation'] = rel056Resume($v1, $work, $env, $sourceRuntime, $pdo, $opening, $intentId);

    $started = hrtime(true);
    $dstName = REL056_ANCHOR . '_' . bin2hex(random_bytes(5));
    rehearsalCreateSchema($admin, $dstName, $dbs);
    rehearsalRequire(rehearsalGrantTriggerContext($admin, $sourceAccount, $dstName, $peer), 'restore_trigger_grant_unavailable');
    $destination = rel047ConnectImport(array_replace($sourceAccount, ['name' => $dstName]));
    rehearsalRequire(hash_file('sha256', $archive) === $digest, 'old_backup_digest_changed');
    rel047Import($destination, $archive, $manifest, $signature, $key);
    $restored = rel056Snapshot($destination);
    rehearsalRequire($restored === $snapshot && rel056Continuity($destination) === $opening, 'exact_old_restore_mismatch');
    rel047ProbeTrigger($destination);
    $report['restore'] = ['rows' => array_sum(array_column($restored['rows'], 'count')), 'tables' => count($restored['rows']),
        'triggers' => count($restored['triggers']), 'trigger_events_observed' => 1,
        'snapshot_sha256' => hash('sha256', serialize($restored)), 'ms' => round((hrtime(true) - $started) / 1e6, 1)];
    $destinationRuntime = rehearsalAccount($admin, $dstName, $peer, $accounts, false);
    $report['old_continuation'] = rel056Resume($old, $work, $env, $destinationRuntime, $destination, $opening, $intentId);
    $report['restore']['through_old_continuation_ms'] = round((hrtime(true) - $started) / 1e6, 1);
    $report['native'] = 'verified';
}

$root = dirname(__DIR__, 2);
$work = sys_get_temp_dir() . '/rel056-' . bin2hex(random_bytes(8));
$report = ['old' => Preflight\OLD_REVISION, 'candidate' => Preflight\V1_REVISION, 'native' => 'not_run'];
$admin = null;
$accounts = $dbs = [];
$status = 0;
try {
    rehearsalRequire(PHP_SAPI === 'cli' && $argc === 1 && mkdir($work, 0700), 'fixture_invocation');
    rel056PathControls($work);
    $env = rehearsalEnv($work);
    if (rel056VersionAvailable($root, $work, $env)) {
        $report['preflight'] = rel056Preflight($root, $work, $env);
        rel056Native($root, $work, $env, $report, $admin, $dbs, $accounts);
    } else {
        $report['native'] = 'not_run_shallow_exact_revisions_missing';
        $report['preflight'] = ['path_controls' => 'passed', 'pinned_copies' => 'not_run_shallow_exact_revisions_missing'];
    }
} catch (RehearsalStop $error) {
    $report['failure'] = $error->getMessage();
    $status = 1;
} catch (Throwable $error) {
    $report['failure'] = $error instanceof PDOException ? 'fixture_sql_' . $error->getCode() : 'fixture_runtime_error';
    $status = 1;
} finally {
    $report['cleanup'] = rehearsalCleanup($admin, $accounts, $dbs, is_dir($work) ? $work : null);
    if ($report['cleanup']['status'] !== 'complete') {
        $status = 1;
    }
}
echo 'REL-056 ', json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), "\n";
exit($status);
