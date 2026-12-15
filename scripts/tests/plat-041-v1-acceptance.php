<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Services\Fulfillment\Inventory;
use Faoxima\Services\Fulfillment\InventoryProvisioning as Stock;

require_once __DIR__ . '/plat-039-installed-stock-boundary.php';
require_once __DIR__ . '/plat-040-v1-journey.php';

function finalAcceptanceTotals(PDO $pdo, array $originalIds): array
{
    $markers = implode(',', array_fill(0, count($originalIds), '?'));
    $query = $pdo->prepare("SELECT COUNT(*) AS orders, CAST(SUM(amount) AS CHAR) AS booked,
        CAST(SUM(IF(paid_at IS NULL,0,amount)) AS CHAR) AS paid,
        CAST(SUM(IF(paid_at IS NULL,amount,0)) AS CHAR) AS outstanding FROM admin_manual_sale WHERE id IN ($markers)");
    $query->execute($originalIds);
    return $query->fetch(PDO::FETCH_ASSOC);
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
journeySame(PHP_SAPI === 'cli' && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=\d+;)?dbname=faoxima_plat_041_v1_acceptance;charset=utf8mb4\z/', $dsn) === 1,
    true, 'PLAT-041 requires its disposable loopback database');
$pdo = plat039Db((string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'));
journeySame($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Fixture schema must start empty');
define('RX_APP_RUNTIME_LOADED', true);
$provider = new Core041RebeccaFixture();
try {
    core045Setup($pdo, $provider->origin);
    $pdo->exec('DROP TABLE nm_config_stock');
    journeySame(Inventory::nmStockEnsureSchema($pdo), true, 'Install stock through the existing explicit path');
    core046SetupDispatcher($pdo);
    $pdo->exec("ALTER TABLE Payment_report ADD direct_payment_done INT DEFAULT 0, ADD dec_not_confirmed TEXT");
    $pdo->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value TEXT)');
    $pdo->exec(CheckoutSchema::tableDdl());
    People::install($pdo);
    $pdo->prepare("INSERT INTO marzban_panel (id,code_panel,name_panel,type,status,url_panel,national_net_status)
        VALUES (2,'legacy','Legacy stock','marzban','active',?,'on_national_net')")->execute([$provider->origin]);
    $legacy = plat038Panel($pdo, 2);
    $owner = People::createPerson($pdo, 'مالک جاری آزمایشی');
    $debtor = People::createPerson($pdo, 'بدهکار تاریخی آزمایشی');
    $service = '1000000000000001';
    $archive = '1000000000000002';
    $ids = ['2000000000000001', '2000000000000002', '2000000000000003', '2000000000000004', '2000000000000005'];
    [$sale, $renewal, $orphan, $archived, $failed] = $ids;
    $sub = $pdo->prepare("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at,provider_id)
        VALUES (?,'legacy','Legacy stock',?,100,?)");
    $sub->execute([$service, 'fixture-current', '9007199254740993']);
    $sub->execute([$archive, 'fixture-archive', '9007199254740994']);
    $order = $pdo->prepare("INSERT INTO admin_manual_sale
        (id,subscription_id,order_kind,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at)
        VALUES (?,?,?,'101','legacy','Legacy stock',?,1,30,?,1,?,100,?)");
    foreach ([[$sale, $service, 'sale', 'fixture-current', '18446744073709551615', 'delivered', 100],
        [$renewal, $service, 'renew', 'fixture-current', '100', 'delivered', 100],
        [$orphan, '1000000000000003', 'sale', 'fixture-legacy', '20', 'delivered', 100],
        [$archived, $archive, 'sale', 'fixture-archive', '40', 'delivered', 100],
        [$failed, $service, 'sale', 'fixture-current', '9', 'failed', null]] as $row) {
        $order->execute($row);
    }
    People::linkSubscription($pdo, $service, $owner, 'fixture');
    People::linkSubscription($pdo, $archive, $owner, 'fixture');
    foreach ([[$sale, $service], [$renewal, $service], [$archived, $archive]] as [$orderId, $source]) {
        People::linkOrderDebtor($pdo, $orderId, $source, $debtor, 'fixture');
    }
    ManualSales::changePayment($pdo, $renewal, '101', 0, true, 'Fixture renewal receipt');
    ManualSales::changeAmount($pdo, $renewal, '101', 1, 120, 'Fixture renewal correction');
    ManualSales::changePayment($pdo, $renewal, '101', 3, true, 'Fixture corrected receipt');
    ManualSales::removeSubscription($pdo, $archive, null);
    $beforeStock = journeySnapshot($pdo);

    $stock = $pdo->prepare("INSERT INTO nm_config_stock (codepanel,codeproduct,tier,content) VALUES ('legacy','fixture-plan',?,?)");
    $stock->execute(['50-60', 'https://fixture.invalid/unrelated-tier']);
    $stock->execute(['10-10', " \t "]);
    journeySame(Inventory::nmStockHasAvailableForProduct($pdo, $legacy, PLAT039_PRODUCT), false, 'Availability agrees with known-empty selection');
    $stock->execute(['10-10', 'https://fixture.invalid/available']);
    $chosenId = (string) $pdo->lastInsertId();
    journeySame(Inventory::nmStockHasAvailableForProduct($pdo, $legacy, PLAT039_PRODUCT), true, 'The applicable stock is visible');
    $user = $pdo->query("SELECT * FROM user WHERE id='101'")->fetch(PDO::FETCH_ASSOC);
    foreach (['fixture-buy', 'fixture-empty'] as $invoice) {
        plat038Invoice($pdo, $invoice, $legacy);
    }
    $pdo->denyDdl = true;
    $purchase = static fn (string $invoice) => Stock::nmStockCompleteBuyFromInventory($pdo, '101', $user, $legacy,
        PLAT039_PRODUCT, $invoice, 'alias-' . $invoice);
    $delivered = $purchase('fixture-buy');
    journeySame((string) $delivered['id'], $chosenId, 'The original purchase receives the eligible stock');
    $snapshot = plat039Effects($pdo);
    journeySame([$purchase('fixture-buy'), $purchase('fixture-empty')], [false, false], 'Repeating a completed purchase and using an empty pool have no new effect');
    journeySame(plat039Effects($pdo), $snapshot, 'Wallet, stock, checkout and invoice bytes agree after both controls');
    $wallet = $pdo->query('SELECT direction, CAST(amount AS CHAR), ref_id FROM wallet_ledger')->fetchAll(PDO::FETCH_NUM);
    journeySame($wallet, [['debit', '1300', 'fixture-buy']], 'Exactly one debit stays bound to its original invoice');
    journeySame([count($GLOBALS['plat039Notifications']), $provider->calls(), $pdo->ddlAttempts], [1, [], 0],
        'One delivery, zero provider requests, installed schema only');
    $afterStock = journeySnapshot($pdo);
    unset($beforeStock['invoice'], $afterStock['invoice']);
    journeySame($afterStock, $beforeStock, 'Stock purchase keeps the manual business ledger and debtor links byte-identical');

    $start = hrtime(true);
    $ledger = People::reconcile($pdo);
    foreach (['active' => [$sale, $renewal, $orphan], 'ledger' => [$sale, $renewal, $orphan, $archived],
        'ledger_assigned' => [$sale, $renewal, $archived], 'ledger_unassigned' => [$orphan]] as $bucket => $originalIds) {
        journeySame($ledger[$bucket], finalAcceptanceTotals($pdo, $originalIds), 'Reconcile original IDs in ' . $bucket);
    }
    journeySame($ledger['ledger'], journeyBalance(4, '18446744073709551795', '120', '18446744073709551675'), 'Exact independently selected complete ledger');
    journeySame(People::dossier($pdo, $debtor)['ledger'], $ledger['ledger_assigned'], 'Historical debtor agrees with the assigned partition');
    $subscriptions = People::dossierSubscriptions($pdo, $debtor);
    journeySame([$subscriptions[0]['current_owner_id'], $subscriptions[0]['provider_id'], $subscriptions[1]['attributed']['outstanding']],
        [$owner, '9007199254740993', '40'], 'Current owner and provider ID remain distinct from historical debt');
    $detail = People::dossierOrderHistory($pdo, $debtor, $renewal);
    journeySame([$detail['order']['order_id'], $detail['order']['current_owner_id'], $detail['order']['ledger']['paid'],
        array_column($detail['events'], 'amount')], [$renewal, $owner, '120', ['120', '20', '-100', '100']], 'Renewal, price and receipt agree in one snapshot');
    $history = ManualSales::subscriptionOrders($pdo, $service);
    journeySame(array_column($history['rows'], 'id'), [$sale, $renewal, $failed], 'Subscription overview retains exact order IDs including failed evidence');
    journeySame(Inventory::nmStockForInvoice($pdo, core045Invoice($pdo, 'fixture-buy'))['id'], $delivered['id'], 'A later invoice read finds the same delivered stock');
    printf("PLAT-041 native PHP %s / %s: exact accepted ledger, receipt, stock sale/empty/replay, and retained source IDs in %.3f ms.\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), (hrtime(true) - $start) / 1e6);
} finally {
    $provider->stop();
}
