<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Api\Management\InvoiceManagement;
use Faoxima\Cron\Runtime\CronRuntime;
use Faoxima\Cron\Services\TestServiceCleaner;
use Faoxima\Services\Fulfillment\Inventory;
use Faoxima\Services\Fulfillment\InventoryProvisioning;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionRelocation;
use Faoxima\Services\TestAccounts\TestAccountPolicy;

require_once __DIR__ . '/core-045-rebecca-writer-boundaries.php';

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
core043Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_plat_037_rebecca_writer_coverage;charset=utf8mb4\z/', $dsn) === 1,
    'Use the exact isolated PLAT-037 loopback database.');
$pdo = new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$provider = new ManagePanel();
const PLAT037_ORDER = 'trial-coverage';
const PLAT037_PROVIDER = '9007199254740993';

if (($argv[1] ?? '') === '--management') {
    $pdo->denyDdl = true;
    $GLOBALS['setting'] = ['panel_curl_timeout' => 2];
    InvoiceManagement::dispatch($pdo, 'POST', ['actions' => 'change_status_config', 'id_invoice' => PLAT037_ORDER,
        'desired_status' => 'disabled'], $provider, [], null);
    exit;
}

function plat037Management(): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--management'],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', 'php://stderr', 'a']], $pipes);
    core043Check(is_resource($process), 'Start the actual management dispatcher in a separate connection.');
    $reply = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    core043Check(proc_close($process) === 0, 'Management dispatcher process completes.');
    return json_decode($reply, true, flags: JSON_THROW_ON_ERROR);
}

function plat037Snapshot(PDO $pdo): array
{
    $snapshot = [];
    foreach (['user' => 'id', 'wallet_ledger' => 'id_user,ref_id', 'admin_manual_sale' => 'id',
        'admin_manual_sale_payment' => 'id', 'admin_manual_subscription_person' => 'subscription_id',
        'admin_manual_order_debtor' => 'order_id', 'nm_config_stock' => 'assigned_invoice', 'test_account_reservation' => 'id'] as $table => $order) {
        $snapshot[$table] = $pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $snapshot;
}

$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    $pdo->exec('ALTER TABLE marzban_panel ADD shop_features TEXT');
    RebeccaAccountClaims::install($pdo);
    ManualSalesPeople::install($pdo);
    $manual = 'ab37000000000001';
    core043Seed($pdo, $manual, '9007199254741000', 'manual-history');
    $pdo->prepare('UPDATE admin_manual_sale SET amount=18446744073709551615 WHERE id=?')->execute([$manual]);
    $person = ManualSalesPeople::createPerson($pdo, 'Current fixture owner');
    $debtor = ManualSalesPeople::createPerson($pdo, 'Historical fixture debtor');
    ManualSalesPeople::linkSubscription($pdo, $manual, $person, '101');
    ManualSalesPeople::linkOrderDebtor($pdo, $manual, $manual, $debtor, '101');
    $pdo->exec("INSERT INTO nm_config_stock VALUES ('stock-fixture-order')");
    $pdo->exec("INSERT INTO test_account_reservation (user_id,code_panel,quota_mode,quota_generation,state)
        VALUES ('101','r1','legacy',1,'reserved')");
    $trial = ['id' => (int) $pdo->lastInsertId(), 'state' => 'reserved'];
    $pdo->denyDdl = true;
    core043Check(!Inventory::verifyInstalled($pdo) && InventoryProvisioning::existingStockAssignment($pdo, 'stock-fixture-order')
        && !InventoryProvisioning::canRecoverProviderPurchase($pdo, 'stock-fixture-order'),
        'Even a surviving assignment in incomplete stock schema prevents provider recovery.');
    $name = 'trial-coverage-alias';
    $path = '/api/users/by-id/' . PLAT037_PROVIDER;
    $fixture->set(core044FixtureRoutes($name, (int) PLAT037_PROVIDER, ['data_limit' => null, 'expire' => 2112596893]));
    $issued = TestAccountPolicy::rx_test_provision(['id' => '101'], $panel, ['time_unlimited' => true, 'volume_unlimited' => true],
        $trial, $name, PLAT037_ORDER);
    $invoice = core045Invoice($pdo, PLAT037_ORDER);
    core043Check($issued['ok'] && $trial['state'] === 'created' && $invoice['Status'] === 'active'
        && json_decode($invoice['user_info'], true)['panel_user_id'] === PLAT037_PROVIDER
        && count(core043Writes($fixture)) === 1, 'Trial writer records one creation and the exact large ID.');
    $before = plat037Snapshot($pdo);
    $status = static fn (): string => core045Invoice($pdo, PLAT037_ORDER)['Status'];
    $live = ['id' => (int) PLAT037_PROVIDER, 'username' => $name, 'status' => 'expired', 'expire' => 1000,
        'data_limit' => null, 'used_traffic' => 0];
    $expired = core044Json(200, $live);
    $wrongId = core044Json(200, array_replace($live, ['id' => (int) PLAT037_PROVIDER + 1]));
    $absent = [404, '{"detail":"User not found"}'];
    $cleaner = new TestServiceCleaner($pdo, $provider, []);
    // Exercise the real per-invoice cron action without scheduling, cursor files or notifications.
    $inspect = new ReflectionMethod(TestServiceCleaner::class, 'inspect');
    $clean = static function () use ($inspect, $cleaner, $pdo): void {
        CronRuntime::rx_cron_deadline(10);
        $inspect->invoke($cleaner, core045Invoice($pdo, PLAT037_ORDER));
    };
    $fixture->clearCalls();
    $fixture->set([$path => $expired]);
    $lease = bin2hex(random_bytes(16));
    $key = ReservationStore::serviceKey(PLAT037_ORDER, '', '');
    core043Check(ReservationStore::lockAcquireExisting($pdo, $key, $lease), 'Fixture holds the invoice service lease.');
    try {
        core043Check(!plat037Management()['status'] && $fixture->calls() === [],
            'Independent management connection cannot write while the invoice lease is held.');
        core044Denied($clean, 'Trial cron contends for the same invoice lease');
        core043Check($fixture->calls() === [['GET', $path]] && $status() === 'active'
            && SubscriptionInvoice::archiveAttempt(core045Invoice($pdo, PLAT037_ORDER)) === null,
            'Contended cron only observes the original ID and creates no removal intent.');
    } finally {
        ReservationStore::lockRelease($pdo, $key, $lease);
    }
    core043Check(plat037Snapshot($pdo) === $before, 'Contending writers preserve balances, quota, inventory and debtor.');

    $fixture->clearCalls();
    $fixture->set([$path => $wrongId]);
    core044Denied($clean, 'Trial cron wrong provider ID despite same alias');
    core043Check($fixture->calls() === [['GET', $path]] && $status() === 'active', 'No alias-based fallback or archive.');

    $fixture->clearCalls();
    $product = ['code_product' => 'fixture-plan', 'price_product' => 1000];
    $customer = ['id' => '101', 'Balance' => 100000];
    core043Check(InventoryProvisioning::nmStockConvertInvoiceToPanelService($provider, null, null, $pdo, [], '101',
        $customer, $invoice, $panel, $product) === false
        && InventoryProvisioning::nmStockFallbackForInvoice($pdo, $invoice, $product) === false
        && InventoryProvisioning::nmStockCompleteBuyFromInventory($pdo, '101', $customer, $panel, $product, PLAT037_ORDER) === false,
        'Conversion, fallback and fresh stock completion refuse the staged account.');
    $move = SubscriptionRelocation::move($pdo, $provider, $invoice, $customer, $panel,
        ['name_panel' => 'fixture-destination', 'url_panel' => $fixture->origin], [], 1000);
    core043Check(str_contains($move['error'] ?? '', 'ثبت جداگانه') && $fixture->calls() === [] && plat037Snapshot($pdo) === $before
        && $status() === 'active', 'Stock and move guards preserve inventory, invoices, quota, finance and debtor.');

    $start = hrtime(true);
    $fixture->set([$path => [$expired, $expired, [503, '{}']], 'DELETE ' . $path => [503, '{}']]);
    $clean();
    $pending = core045Invoice($pdo, PLAT037_ORDER);
    $intent = SubscriptionInvoice::archiveAttempt($pending);
    core043Check($pending['Status'] === 'active' && ($intent['identity']['id'] ?? '') === PLAT037_PROVIDER
        && ($intent['identity']['actor'] ?? '') === '101' && ($intent['identity']['invoice'] ?? '') === PLAT037_ORDER
        && ($intent['status'] ?? '') === 'disabled', 'Unknown deletion retains the exact archive journal and active local invoice.');
    $writes = core043Writes($fixture);
    core043Check(count($writes) === 1 && array_slice($writes[0], 0, 2) === ['DELETE', $path],
        'The only write addresses the original ID.');
    $firstMs = (hrtime(true) - $start) / 1e6;

    $fixture->clearCalls();
    $fixture->set([$path => $absent]);
    core043Check(!plat037Management()['status'] && $fixture->calls() === [], 'Open archive blocks management status before provider I/O.');
    // Recovery may not use a different local actor's prior journal.
    $storedJournal = $pending['notifctions'];
    $badJournal = json_decode($storedJournal, true, flags: JSON_THROW_ON_ERROR);
    $badJournal['rebecca_archive']['identity']['actor'] = 'mismatched-fixture-actor';
    $journalUpdate = $pdo->prepare("UPDATE invoice SET notifctions=? WHERE id_invoice=?");
    $journalUpdate->execute([json_encode($badJournal, JSON_THROW_ON_ERROR), PLAT037_ORDER]);
    $clean();
    core043Check($fixture->calls() === [] && $status() === 'active' && plat037Snapshot($pdo) === $before,
        'Trial archive recovery rejects mismatched journal identity before provider I/O.');
    $journalUpdate->execute([$storedJournal, PLAT037_ORDER]);
    $start = hrtime(true);
    $clean();
    $after = core045Invoice($pdo, PLAT037_ORDER);
    $claim = $pdo->prepare("SELECT state, provider_id FROM rebecca_account_claim WHERE owner_kind='invoice' AND owner_id=?");
    $claim->execute([PLAT037_ORDER]);
    core043Check($after['Status'] === 'disabled' && SubscriptionInvoice::archiveAttempt($after) === null
        && $claim->fetch(PDO::FETCH_ASSOC) === ['state' => 'retired', 'provider_id' => PLAT037_PROVIDER]
        && $fixture->calls() === [['GET', $path], ['GET', $path]] && plat037Snapshot($pdo) === $before,
        'Typed absence on the original ID resolves the archive without a second write or a financial/debtor effect.');
    $recoveryMs = (hrtime(true) - $start) / 1e6;
    printf("PLAT-037 passed (%s, PHP %s): 1 trial create; 1 exact DELETE across attempt and recovery; 0 recovery writes; %.2f ms attempt / %.2f ms recovery\n",
        $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), PHP_VERSION, $firstMs, $recoveryMs);
} finally {
    $fixture->stop();
}
