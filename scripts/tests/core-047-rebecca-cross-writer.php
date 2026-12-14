<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Api\Management\InvoiceManagement;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Fulfillment\WalletExtensions;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionAccess;
use Faoxima\Services\Subscriptions\SubscriptionCleanup;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionTransfer;

require_once __DIR__ . '/core-046-rebecca-extension-status.php';

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core043Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_047_rebecca_cross_writer;charset=utf8mb4\z/', $dsn) === 1,
    'Use the exact isolated CORE-047 loopback database.');
$pdo = new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$provider = new ManagePanel();
if (($argv[1] ?? '') === '--management') {
    $pdo->denyDdl = true;
    $GLOBALS['setting'] = ['panel_curl_timeout' => 1];
    InvoiceManagement::dispatch($pdo, 'POST', json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR), $provider, [], null);
    exit;
}

function core047Manage(string $id, string $desired): array
{
    $params = ['actions' => 'change_status_config', 'id_invoice' => $id, 'desired_status' => $desired];
    $process = proc_open([PHP_BINARY, __FILE__, '--management', json_encode($params, JSON_THROW_ON_ERROR)],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', 'php://stderr', 'a']], $pipes);
    core043Check(is_resource($process), 'Start the real management action.');
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    core043Check(proc_close($process) === 0, 'Management process completes.');
    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    $pdo->exec('ALTER TABLE marzban_panel ADD shop_features TEXT');
    RebeccaAccountClaims::install($pdo);
    $pdo->denyDdl = true;
    $GLOBALS['setting'] = ['panel_curl_timeout' => 1];
    $id = 9007199254740993;
    $invoice = core045Seed($pdo, $panel, $fixture, 'shared-1', 'shared-fixture', $id);
    $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
    $path = '/api/users/by-id/' . $id;
    $live = core046Live($invoice, $id);
    $active = core044Json(200, $live);
    $disabled = core044Json(200, array_replace($live, ['status' => 'disabled']));
    $local = static fn (): array => core045Invoice($pdo, 'shared-1');
    $status = static fn (string $desired = 'disabled'): array => core047Manage('shared-1', $desired);
    $balance = static fn (): int => (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn();

    if (($argv[1] ?? '') === '--benchmark') {
        $claim->withInvoiceWriter($invoice,
            static fn (array $current, string $lease): int => $claim->startControl($current, $lease, 'subscription_rotate', str_repeat('f', 64)));
        $change = new ReflectionMethod(InvoiceManagement::class, 'changeRebeccaStatus');
        $times = [];
        $accepted = 0;
        $writes = 0;
        for ($i = 0; $i < 25; $i++) {
            $fixture->clearCalls();
            $fixture->set([$path => [$active, $active, $disabled], 'PUT ' . $path => $disabled]);
            $pdo->exec("UPDATE invoice SET Status='active' WHERE id_invoice='shared-1'");
            $before = $local();
            $start = hrtime(true);
            try {
                $result = $change->invoke(null, $pdo, $provider, $claim, $before, 'shared-1', 'disabled');
            } catch (InvalidArgumentException $blocked) {
                core043Check($blocked->getMessage() === 'rebecca_control_pending', 'Benchmark reached the competing control guard.');
                $result = ['code' => 409];
            }
            $times[] = (hrtime(true) - $start) / 1e6;
            $accepted += (int) ($result['code'] === 200);
            $writes += count(core043Writes($fixture));
        }
        sort($times, SORT_NUMERIC);
        echo json_encode(['requests' => count($times), 'accepted' => $accepted, 'provider_writes' => $writes,
            'median_ms' => round($times[12], 2)], JSON_THROW_ON_ERROR) . "\n";
        return;
    }

    $fixture->set([$path => $active, 'PUT ' . $path => [200, $disabled[1], 1250000]]);
    $result = $status();
    $journal = $pdo->query("SELECT * FROM service_other WHERE type='subscription_status'")->fetch(PDO::FETCH_ASSOC);
    $intent = json_decode($journal['value'] ?? '', true);
    core043Check(!$result['status'] && $local()['Status'] === 'active' && ($journal['status'] ?? '') === 'review'
        && ($intent['identity']['id'] ?? '') === (string) $id && ($intent['local_status'] ?? '') === 'disablebyadmin'
        && count(core043Writes($fixture)) === 1, 'Timeout retains management status evidence and no local success.');

    $fixture->clearCalls();
    $fixture->set([$path => $active]);
    $order = core046Order($invoice, str_repeat('d', 32));
    core043Check(SubscriptionInvoice::savePanelSnapshot($pdo, $invoice,
        ['status' => 'disabled', 'panel_user_id' => (string) $id, 'username' => $invoice['username']]) === 'active'
        && $local()['Status'] === 'active',
        'An observer without the service lease cannot project success for a pending status.');
    core043Check(!WalletExtensions::reserve($pdo, core046Actor(), $invoice['username'], $order, 'extra_user', 500, 'f', 'Fixture')['ok']
        && $balance() === 100000 && SubscriptionAccess::rotate($pdo, $provider, $invoice, $panel)['status'] === 'Unsuccessful'
        && SubscriptionCleanup::process($pdo, $provider, $invoice, 'rebecca', ['remove' => true], ['removedayc' => 0]) === 'skipped',
        'Status evidence blocks competing debit, credential rotation and cleanup.');
    $transfer = SubscriptionTransfer::toUser($pdo, $provider, $invoice, '101', '102');
    core043Check($transfer !== '' && $local()['id_user'] === '101' && core043Writes($fixture) === [],
        'Transfer cannot move a service with an outstanding control.');

    $draft = ['id' => str_repeat('c', 16), 'target' => 'invoice:shared-1', 'volume' => 2, 'days' => 15, 'price' => 123, 'paid' => false];
    try {
        ManualSaleProvisioning::submit($pdo, $provider, '101', $draft);
        throw new RuntimeException('Contending manual renewal unexpectedly succeeded.');
    } catch (InvalidArgumentException $expected) {
        core043Check((int) $pdo->query('SELECT COUNT(*) FROM admin_manual_sale')->fetchColumn() === 0,
            'Contending manual renewal creates no local order.');
    }

    $fixture->clearCalls();
    $fixture->set([$path => $disabled]);
    $pdo->exec("UPDATE invoice SET id_user='102' WHERE id_invoice='shared-1'");
    core043Check(!$status()['status'] && $fixture->calls() === [], 'A new owner cannot resume the prior actor journal.');
    $pdo->exec("UPDATE invoice SET id_user='101' WHERE id_invoice='shared-1'");
    $pdo->exec("UPDATE invoice SET Status='expired' WHERE id_invoice='shared-1'");
    core043Check(!$status()['status'] && !$status('active')['status'] && $fixture->calls() === [],
        'A stale local status or a different requested outcome cannot complete the original journal.');
    $pdo->exec("UPDATE invoice SET Status='active' WHERE id_invoice='shared-1'");
    $binding = $intent['identity']['binding'];
    $pdo->exec("UPDATE rebecca_account_claim SET binding=REPEAT('0',64)");
    core043Check(!$status()['status'] && $fixture->calls() === [], 'The original binding is mandatory for recovery.');
    $pdo->prepare('UPDATE rebecca_account_claim SET binding=?')->execute([$binding]);
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim TO rebecca_account_claim_fixture');
    $pdo->denyDdl = true;
    core043Check(!$status()['status'] && $fixture->calls() === [] && $local()['Status'] === 'active',
        'Withdrawing the optional schema keeps the staged status pending.');
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim_fixture TO rebecca_account_claim');
    $pdo->denyDdl = true;
    $fixture->set([$path => core044Json(200, array_replace($live, ['id' => $id + 1, 'status' => 'disabled']))]);
    core043Check(!$status()['status'] && $local()['Status'] === 'active', 'An alias match with a different ID proves nothing.');
    $fixture->set([$path => $disabled]);
    core043Check($status()['status'] && $status()['status'] && $local()['Status'] === 'disablebyadmin'
        && core043Writes($fixture) === [] && $pdo->query("SELECT status FROM service_other WHERE type='subscription_status'")->fetchColumn() === 'done',
        'Same-ID readback completes the original journal once. Replay is read-only.');

    $fixture->clearCalls();
    $idle = core044Json(200, array_replace($live, ['used_traffic' => 0]));
    $fixture->set([$path => $idle, 'PUT ' . $path => [200, '{}']]);
    core043Check($status('active')['status'], 'Administrative enable can project an already active exact account.');
    $manual = ManualSaleProvisioning::submit($pdo, $provider, '101', $draft);
    $manualOp = ReservationStore::opFind($pdo, $draft['id']);
    $target = json_decode($manualOp['target_state'] ?? '', true);
    core043Check($manual['state'] === 'review' && ($target['_rebecca']['invoice'] ?? null) === 'shared-1'
        && ReservationStore::opStage($manualOp) === 'modify_sent' && count(core043Writes($fixture)) === 1,
        'Linked manual renewal uses the invoice lease and exact provider journal.');
    $fixture->clearCalls();
    core043Check(!$status()['status'] && core043Writes($fixture) === [], 'An unresolved linked manual order cannot be overtaken by management.');
    $afterManual = array_replace($live, ['used_traffic' => 0, 'data_limit' => $target['data_limit'], 'expire' => $target['expire']]);
    $fixture->set([$path => core044Json(200, $afterManual)]);
    $recovered = ManualSaleProvisioning::verify($pdo, $provider, $draft['id']);
    core043Check($recovered['state'] === 'delivered' && core043Writes($fixture) === [] && $balance() === 100000,
        'The exact manual order completes without another mutation or any wallet entry.');

    $fixture->clearCalls();
    $pdo->exec("INSERT INTO cancel_service (id_invoice,id_user,username,status) VALUES ('shared-1','101','shared-fixture','waiting')");
    $refund = (int) $pdo->lastInsertId();
    $fixture->set([$path => $active, 'DELETE ' . $path => [200, '{}']]);
    $result = SubscriptionRefunds::approve($pdo, $provider, $refund, 300, actor: '101');
    core043Check($result['status'] === 'processing' && $balance() === 100000 && count(core043Writes($fixture)) === 1,
        'A staged refund retains its own request and original debit history until exact absence is verified.');
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim TO rebecca_account_claim_fixture');
    $pdo->denyDdl = true;
    $fixture->set([$path => [404, '{"detail":"User not found"}']]);
    core043Check(SubscriptionRefunds::approve($pdo, $provider, $refund, 300, actor: '101')['status'] === 'review_required'
        && $balance() === 100000, 'Legacy fallback cannot settle the original staged refund.');
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim_fixture TO rebecca_account_claim');
    $pdo->denyDdl = true;
    core043Check(SubscriptionRefunds::approve($pdo, $provider, $refund, 300, actor: '101')['status'] === 'refunded'
        && SubscriptionRefunds::approve($pdo, $provider, $refund, 300, actor: '101')['status'] === 'closed'
        && $balance() === 100300 && count(core043Writes($fixture)) === 1, 'One exact absence produces one credit and no second DELETE.');

    $archive = core045Seed($pdo, $panel, $fixture, 'archive-2', 'archive-fixture', $id + 2);
    $archiveClaim = RebeccaAccountClaims::forInvoice($pdo, $archive);
    $archivePath = '/api/users/by-id/' . ($id + 2);
    $fixture->set([$archivePath => core044Json(200, core046Live($archive, $id + 2)), 'DELETE ' . $archivePath => [200, '{}']]);
    core043Check(!$archiveClaim->archiveInvoice($archive, 'removebyadmin')
        && SubscriptionInvoice::archiveAttempt(core045Invoice($pdo, 'archive-2'))['status'] === 'removebyadmin'
        && count(core043Writes($fixture)) === 1, 'An unverified standalone archive leaves its original request outstanding.');
    $fixture->set([$archivePath => [404, '{"detail":"User not found"}']]);
    core043Check(!$archiveClaim->archiveInvoice($archive, 'removebyuser')
        && $archiveClaim->archiveInvoice($archive, 'removebyadmin')
        && SubscriptionInvoice::archiveAttempt(core045Invoice($pdo, 'archive-2')) === null
        && count(core043Writes($fixture)) === 1, 'Only the same archive intent can project verified removal.');
    echo "CORE-047 management and cross-writer boundaries passed\n";
} finally {
    $fixture->stop();
}
