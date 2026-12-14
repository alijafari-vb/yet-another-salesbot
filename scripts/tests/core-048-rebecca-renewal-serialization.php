<?php

declare(strict_types=1);

use Faoxima\Cron\Services\ServiceMonitor;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\AdministrativeSettlement;
use Faoxima\Services\Renewal\Plans;
use Faoxima\Services\Renewal\ProviderRenewal;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Renewal\WalletRenewal;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;

require_once __DIR__ . '/core-046-rebecca-extension-status.php';

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core043Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_048_rebecca_renewal_serialization;charset=utf8mb4\z/', $dsn) === 1,
    'Use the exact isolated CORE-048 loopback database.');
$pdo = new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    RebeccaAccountClaims::install($pdo);
    $when = time() + 400;
    $pdo->prepare('UPDATE marzban_panel SET reservation_settings=? WHERE id=1')->execute([
        json_encode(['policy' => 'reset_all', 'conditions' => ['date'], 'date_at' => $when], JSON_THROW_ON_ERROR),
    ]);
    $pdo->denyDdl = true;
    $provider = new ManagePanel();
    $id = 9007199254740993;
    $invoice = core045Seed($pdo, $panel, $fixture, 'typed-renewal', 'typed-fixture', $id);
    $path = '/api/users/by-id/' . $id;
    $live = core046Live($invoice, $id, ['used_traffic' => 0]);
    $before = core044Json(200, $live);
    $fixture->set([$path => $before]);
    $ref = str_repeat('a', 32);
    $plan = Plans::renewalCompute(time(), 'reset_all', false, ProviderState::snapshotFromDatauser($live, 'rebecca'), 1, 15,
        ['panel_type' => 'rebecca', 'pending_supported' => true]);
    $applied = array_replace($live, ['data_limit' => $plan['data_limit'], 'expire' => $plan['expire']]);
    $after = core044Json(200, $applied);
    $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
    $balance = static fn (): int => (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn();
    $funding = WalletRenewal::reserve($pdo, core046Actor(), $invoice, $ref, 900, '', 'Typed fixture');
    core043Check($funding['ok'] && WalletRenewal::claim($pdo, $funding), 'Actual wallet funding created and claimed.');
    $fixture->clearCalls();
    $admin = static fn (int $attempt) => $provider->applyRenewalPlan($panel, $live, $invoice, [], $plan,
        ['source' => 'admin', 'op_id' => 'admin-test-' . $attempt, 'ref' => $ref]);

    if (($argv[1] ?? '') === '--benchmark') {
        $durations = [];
        $accepted = $writes = 0;
        for ($i = 1; $i <= 25; $i++) {
            $fixture->set([$path => [$before, $before, $after, $after], 'PUT ' . $path => $after]);
            $fixture->clearCalls();
            $start = hrtime(true);
            $result = $admin($i);
            $durations[] = (hrtime(true) - $start) / 1e6;
            $accepted += (int) !empty($result['rx_renewal']['verified']);
            $writes += count(core043Writes($fixture));
            $pdo->prepare('DELETE FROM renewal_operation WHERE op_id=?')->execute(['admin-test-' . $i]);
        }
        sort($durations, SORT_NUMERIC);
        echo json_encode(['requests' => count($durations), 'accepted' => $accepted, 'provider_writes' => $writes,
            'median_ms' => round($durations[12], 2)], JSON_THROW_ON_ERROR) . "\n";
        return;
    }

    $result = $admin(1);
    core043Check(($result['code'] ?? null) === 'renewal_in_progress' && core043Writes($fixture) === [] && $balance() === 99100,
        'An admin operation with the same ref cannot own the wallet funding row.');
    $fixture->set([$path => [$before, $before, $before, $after, $after, $after], 'PUT ' . $path => $after]);
    $product = ['code_product' => 'custom_volume', 'Volume_constraint' => 1, 'Service_time' => 15];
    $result = ProviderRenewal::apply($provider, $panel, $product, $invoice['username'], $plan,
        ['source' => 'wallet', 'ref' => $ref, 'op_id' => $ref, 'id_user' => '101']);
    $op = ReservationStore::opFind($pdo, $ref);
    core043Check(!empty($result['rx_renewal']['verified'])
        && (json_decode($op['target_state'], true)['_renewal_source_record'] ?? null) === ['service' => $funding['id']]
        && WalletRenewal::result($pdo, $funding, 'applied', true, $result) && count(core043Writes($fixture)) === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE direction='debit'")->fetchColumn() === 1,
        'The wallet worker owns the exact row id and records one debit and one provider mutation.');

    // This row represents a verified admin mutation interrupted before the independent finalizer.
    $draft = ['adm' => '102', 'u' => $invoice['username'], 't' => 'fixture', 'm' => 'reset_all', 'mode' => 'custom'];
    $built = ['method_label' => $panel['Methodextend'], 'policy' => 'reset_all', 'q' => [
        'product' => null, 'gb' => 1, 'days' => 15, 'keep_traffic' => false, 'keep_time' => false, 'code' => 'custom_volume',
    ]];
    $ctx = AdministrativeSettlement::arFinalizeContext($draft, $built, $invoice, $panel);
    $adminOp = 'verified-admin';
    $proof = $claim->invoiceEvidence($invoice);
    core043Check(ReservationStore::opStart($pdo, ['op_id' => $adminOp, 'source' => 'admin', 'ref' => $ctx['ref'],
        'service_key' => 'inv:typed-renewal', 'id_invoice' => 'typed-renewal', 'username' => $invoice['username'],
        'name_panel' => $panel['name_panel'], 'policy' => 'reset_all', 'before' => [],
        'target' => $plan + ['_rebecca' => $proof, '_rebecca_provider_id' => $proof['id']], 'finalize' => $ctx]),
        'Persist the real admin finalization context.');
    ReservationStore::opUpdate($pdo, $adminOp, ['state' => 'verified', 'stage' => 'done', 'result_state' => $applied]);
    $fixture->set([$path => $after]);
    $fixture->clearCalls();
    $pdo->exec("INSERT INTO cancel_service (id_invoice,id_user,username,status) VALUES ('typed-renewal','101','typed-fixture','waiting')");
    core043Check(AdministrativeSettlement::arFinalizeOperation($pdo, $adminOp)['status'] === 'pending'
        && $fixture->calls() === [], 'Independent finalization cannot skip a competing refund or read its way around it.');
    $pdo->exec("UPDATE cancel_service SET status='reject' WHERE id_invoice='typed-renewal'");
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim TO withdrawn_admin_fixture');
    $pdo->denyDdl = true;
    core043Check(AdministrativeSettlement::arFinalizeOperation($pdo, $adminOp)['status'] === 'pending'
        && $fixture->calls() === [], 'A verified staged admin result cannot finalize without its claim.');
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE withdrawn_admin_fixture TO rebecca_account_claim');
    $pdo->denyDdl = true;
    core043Check((AdministrativeSettlement::arFinalizePending($pdo, time())[$adminOp]['status'] ?? null) === 'done'
        && AdministrativeSettlement::arFinalizeOperation($pdo, $adminOp)['status'] === 'done'
        && core043Writes($fixture) === []
        && (int) $pdo->query("SELECT COUNT(*) FROM service_other WHERE type='extend_user_by_admin'")->fetchColumn() === 1,
        'Restored exact readback finalizes once and replay keeps a single history entry.');

    // Invoke the application monitor's real observation path without starting its scheduler.
    $reflection = new ReflectionClass(ServiceMonitor::class);
    $monitor = $reflection->newInstanceWithoutConstructor();
    $reflection->getProperty('pdo')->setValue($monitor, $pdo);
    $reflection->getProperty('Panel')->setValue($monitor, $provider);
    $observe = $reflection->getMethod('processInvoice');
    $current = core045Invoice($pdo, 'typed-renewal');
    $disabled = core044Json(200, array_replace($applied, ['status' => 'disabled']));
    $fixture->set([$path => $disabled]);
    $fixture->clearCalls();
    $pdo->exec("UPDATE invoice SET Status='disablebyadmin' WHERE id_invoice='typed-renewal'");
    core043Check($observe->invoke($monitor, $current) === null && $fixture->calls() === [],
        'The monitor discards a snapshot from an earlier local status.');
    $pdo->exec("UPDATE invoice SET Status='active' WHERE id_invoice='typed-renewal'");
    $lock = str_repeat('e', 32);
    core043Check(ReservationStore::lockAcquireExisting($pdo, 'inv:typed-renewal', $lock), 'Acquire competing observation lease.');
    core043Check($observe->invoke($monitor, $current) === false && $fixture->calls() === [],
        'A concurrent writer precludes an observer read and projection.');
    ReservationStore::lockRelease($pdo, 'inv:typed-renewal', $lock);
    core043Check(is_array($observe->invoke($monitor, $current))
        && $fixture->calls() === [['GET', $path]] && core045Invoice($pdo, 'typed-renewal')['Status'] === 'disabled',
        'Fresh observation projects the original ID from one read under the service lease.');
    core043Check(SubscriptionInvoice::savePanelSnapshot($pdo, $current, $applied) === 'disabled'
        && core045Invoice($pdo, 'typed-renewal')['Status'] === 'disabled', 'An old cached snapshot cannot undo that projection.');
    $fixture->clearCalls();
    $stalePresentation = SubscriptionInvoice::stagedPresentation($pdo, $current, $panel);
    core043Check($stalePresentation === ['live' => null, 'invoice_status' => 'disabled'] && $fixture->calls() === [],
        'The stale presentation returns the current persisted status without reopening the earlier provider view.');
    echo "CORE-048 renewal serialization passed\n";
} finally {
    $fixture->stop();
}
