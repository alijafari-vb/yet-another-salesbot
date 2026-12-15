<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\CommercialReconciliationReport as Report;
use Faoxima\Admin\Reporting\CommercialStockReport as Stock;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Services\Fulfillment\Inventory;
use Faoxima\Services\Panels\ManagePanel;

require_once __DIR__ . '/plat-039-installed-stock-boundary.php';
require_once __DIR__ . '/plat-040-v1-journey.php';

if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

function commercialFixtureManual(PDO $pdo): array
{
    $owner = People::createPerson($pdo, 'مالک جاری');
    $debtor = People::createPerson($pdo, 'بدهکار تاریخی');
    $archiveDebtor = People::createPerson($pdo, 'بدهکار بایگانی');
    $service = '1000000000000001';
    $archive = '1000000000000002';
    $pdo->prepare("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at)
        VALUES (?,'legacy','Legacy stock','synthetic',100),(?,'legacy','Legacy stock','synthetic',100)")->execute([$service, $archive]);
    $write = $pdo->prepare("INSERT INTO admin_manual_sale (id,subscription_id,order_kind,admin_id,panel_code,panel_name,username,
        gigabytes,days,amount,ip_limit,state,created_at,delivery_at) VALUES (?,?,?,'101','legacy','Legacy stock','synthetic',1,30,?,1,?,100,?)");
    $ids = ['2000000000000001', '2000000000000002', '2000000000000003', '2000000000000004', '2000000000000005'];
    [$sale, $renewal, $orphan, $archived, $failed] = $ids;
    foreach ([[$sale, $service, 'sale', '18446744073709551615', 'delivered', 100], [$renewal, $service, 'renew', '120', 'delivered', 101],
        [$orphan, '1000000000000003', 'sale', '20', 'delivered', 100], [$archived, $archive, 'sale', '40', 'delivered', 100],
        [$failed, $service, 'sale', '9', 'failed', null]] as $row) {
        $write->execute($row);
    }
    People::linkSubscription($pdo, $service, $owner, 'fixture');
    People::linkSubscription($pdo, $archive, $owner, 'fixture');
    People::linkOrderDebtor($pdo, $sale, $service, $debtor, 'fixture');
    People::linkOrderDebtor($pdo, $renewal, $service, $debtor, 'fixture');
    People::linkOrderDebtor($pdo, $archived, $archive, $archiveDebtor, 'fixture');
    ManualSales::changePayment($pdo, $renewal, '101', 0, true, 'Fixture renewal receipt');
    ManualSales::removeSubscription($pdo, $archive, null);
    return [$ids, $owner, $debtor, $archiveDebtor, $service];
}

function commercialFixtureTotals(PDO $pdo, array $originalIds): array
{
    $markers = implode(',', array_fill(0, count($originalIds), '?'));
    $sql = "SELECT COUNT(*) AS orders, CAST(SUM(amount) AS CHAR) AS booked,
        CAST(SUM(IF(paid_at IS NULL,0,amount)) AS CHAR) AS paid,
        CAST(SUM(IF(paid_at IS NULL,amount,0)) AS CHAR) AS outstanding FROM admin_manual_sale WHERE id IN ($markers)";
    $query = $pdo->prepare($sql);
    $query->execute($originalIds);
    return $query->fetch(PDO::FETCH_ASSOC);
}

function commercialFixtureSnapshot(PDO $pdo): array
{
    return [plat039Effects($pdo), journeySnapshot($pdo),
        $pdo->query('SELECT * FROM payment_fulfillment ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)];
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
journeySame(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=\d+;)?dbname=faoxima_plat_042_commercial_reconciliation;charset=utf8mb4\z/', $dsn),
    1, 'Use only the disposable PLAT-042 loopback database');
$pdo = plat039Db((string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'));
journeySame($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Fixture schema must start empty');
define('RX_APP_RUNTIME_LOADED', true);
$GLOBALS['ManagePanel'] = new ManagePanel();
$GLOBALS['textbotlang'] = [];
$GLOBALS['datatextbot'] = [];
$provider = new Core041RebeccaFixture();
try {
    core045Setup($pdo, $provider->origin);
    $pdo->exec('DROP TABLE nm_config_stock');
    journeySame(Inventory::nmStockEnsureSchema($pdo), true, 'Install stock on fixture setup');
    $pdo->exec("ALTER TABLE Payment_report ADD direct_payment_done INT DEFAULT 0, ADD dec_not_confirmed TEXT, ADD at_updated VARCHAR(200)");
    $pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value TEXT)");
    $pdo->exec("ALTER TABLE product ADD Location VARCHAR(64) DEFAULT '/all', ADD agent VARCHAR(32) DEFAULT 'all'");
    $pdo->exec(CheckoutSchema::tableDdl());
    core046SetupDispatcher($pdo);
    $pdo->exec('ALTER TABLE Payment_report MODIFY price VARCHAR(200) DEFAULT \'1300\'');
    People::install($pdo);
    $pdo->prepare("INSERT INTO marzban_panel (id,code_panel,name_panel,type,status,url_panel,national_net_status)
        VALUES (2,'legacy','Legacy stock','marzban','active',?,'on_national_net')")->execute([$provider->origin]);
    $legacy = plat038Panel($pdo, 2);
    [$ids, $current, $debtor, $archiveDebtor, $service] = commercialFixtureManual($pdo);
    [$sale, $renewal, $orphan, $archived] = $ids;

    $stock = $pdo->prepare("INSERT INTO nm_config_stock (codepanel,codeproduct,tier,content) VALUES ('legacy','fixture-plan',?,?)");
    $stock->execute(['50-60', 'https://private-fixture.invalid/other-tier']);
    $stock->execute(['10-10', " \t "]);
    journeySame(Stock::availability($pdo, 'legacy', PLAT039_PRODUCT)['state'], 'unverified', 'No match provides no positive stock evidence');
    $stock->execute(['10-10', 'https://private-fixture.invalid/usable']);
    $stockId = $pdo->lastInsertId();
    journeySame(Stock::availability($pdo, 'legacy', PLAT039_PRODUCT)['state'], 'available', 'Actual usable stock is visible');

    plat038Invoice($pdo, 'release-invoice', $legacy);
    $reservation = Inventory::nmStockReserveForProduct($pdo, $legacy, PLAT039_PRODUCT, '101', 'release-invoice', holdUnverified: true);
    journeySame((string) $reservation['id'], $stockId, 'Reservation uses the actual eligible row');
    $reserved = Stock::invoice($pdo, '101', 'release-invoice');
    journeySame([$reserved['stock_state'], array_column($reserved['events'], 'action')], ['reserved', ['reserved']], 'Scoped reservation');
    journeySame(Inventory::nmStockReleaseReservation($pdo, $reservation), true, 'Existing release path');
    $released = Stock::invoice($pdo, '101', 'release-invoice');
    journeySame([$released['assignments'], $released['release_state']], [[], 'unverified'], 'Blank release log cannot be attributed');
    $releaseLog = $pdo->query("SELECT id_invoice,id_user,CAST(stock_id AS CHAR) FROM nm_config_stock_log WHERE action='released'")->fetch(PDO::FETCH_NUM);
    journeySame($releaseLog, ['', '', $stockId], 'Underlying release deliberately has no invoice or owner');
    // Historical installations can contain a positively scoped release event.
    $pdo->prepare("INSERT INTO nm_config_stock_log (stock_id,id_user,id_invoice,action,created_at) VALUES (?,'101','release-invoice','released',200)")
        ->execute([$stockId]);
    journeySame(Stock::invoice($pdo, '101', 'release-invoice')['release_state'], 'recorded', 'An existing scoped release is visible');

    $paid = static fn (string $ref): array => core046Dispatch($pdo, ['payment' => ['order_id' => $ref], 'fulfillment' => ['token' => null],
        'presentation' => ['language' => ['users' => ['selectoption' => 'menu']], 'renewal_keyboard' => null,
            'keyboard' => null, 'request_user' => '101', 'templates' => []]]);
    plat039Paid($pdo, 'paid-mixed', 'invoice-mixed', $legacy, 300);
    journeySame($paid('paid-mixed')['status'], 'completed', 'Admitted mixed funding and original stock assignment');
    plat039Paid($pdo, 'paid-empty', 'invoice-empty', $legacy);
    journeySame($paid('paid-empty')['status'], 'refunded', 'Admitted known-empty checkout refunds once');
    $settled = commercialFixtureSnapshot($pdo);
    $paid('paid-mixed');
    $paid('paid-empty');
    journeySame(commercialFixtureSnapshot($pdo), $settled, 'Replaying both orders preserves all rows');

    plat039Paid($pdo, 'paid-held', 'invoice-held', $legacy, 300, prior: true);
    journeySame($paid('paid-held')['status'], 'manual_review', 'Existing uncertain stock returns to review');
    plat039Paid($pdo, 'held-unbound', 'invoice-held-unbound', $legacy, 300, prior: true);
    journeySame($paid('held-unbound')['status'], 'manual_review', 'An older unbound attempt also stays in review');
    $pdo->exec("UPDATE payment_fulfillment j JOIN Payment_report p ON p.id_order=j.id_order
        SET j.payment_report_id=p.id WHERE j.id_order='paid-held'");
    plat039Paid($pdo, 'wrong-report', 'wrong-cycle', $legacy);
    $wrongReport = $pdo->query("SELECT CAST(id AS CHAR) FROM Payment_report WHERE id_order='wrong-report'")->fetchColumn();
    $pdo->exec("UPDATE checkout_order SET id_user='102' WHERE checkout_id='wrong-cycle'");
    $pdo->prepare("INSERT INTO payment_fulfillment (id_order,payment_report_id,operation_type,state,created_at,updated_at)
        VALUES ('wrong-report',?,'getconfigafterpay','completed',100,100)")->execute([$wrongReport]);
    $largeCheckout = $pdo->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,wallet_amount,external_amount,status,expires_at,created_at,updated_at)
        VALUES (?,'109','getconfigafterpay',?,?,?,0,'completed',100,100,100)");
    $largeWallet = $pdo->prepare("INSERT INTO wallet_ledger (id_user,direction,amount,category,id_order,ref_table,ref_id)
        VALUES ('109','debit',?,'checkout',?,'checkout_order',?)");
    $maximum = '9223372036854775807';
    foreach (['fixture-max-a', 'fixture-max-b'] as $fixtureId) {
        $largeCheckout->execute([$fixtureId, $fixtureId, $maximum, $maximum]);
        $largeWallet->execute([$maximum, $fixtureId, $fixtureId]);
    }
    $before = commercialFixtureSnapshot($pdo);
    $pdo->denyDdl = true;
    $writesBefore = $pdo->writeStatements;
    $samples = [];
    $pdo->exec('START TRANSACTION READ ONLY');
    try {
        $summary = Report::receivables($pdo);
        $totals = $summary['totals'];
        journeySame($summary['state'], 'available', 'Manual receivables available');
        foreach (['active' => [$sale, $renewal, $orphan], 'ledger' => [$sale, $renewal, $orphan, $archived],
            'ledger_assigned' => [$sale, $renewal, $archived], 'ledger_unassigned' => [$orphan]] as $bucket => $originalIds) {
            journeySame($totals[$bucket], commercialFixtureTotals($pdo, $originalIds), 'Independent original-row total ' . $bucket);
        }
        journeySame($totals['ledger'], journeyBalance(4, '18446744073709551795', '120', '18446744073709551675'), 'Exact retained total');
        $person = Report::person($pdo, $debtor, limit: 1);
        journeySame([$person['subscriptions'][0]['subscription_id'], $person['subscriptions'][0]['current_owner_id'],
            $person['orders'][0]['debtor_id'], $person['more_orders'], $person['more_subscriptions']],
            [$service, $current, $debtor, true, false], 'Historical order scope and independent current owner');
        journeySame(Report::person($pdo, $archiveDebtor)['person']['ledger']['outstanding'], '40', 'Archived-only debtor');
        journeySame(Report::person($pdo, $current)['person']['ledger']['outstanding'], '0', 'Present owner verified zero');
        journeySame(Report::person($pdo, 'ffffffffffffffff')['state'], 'absent', 'Absent person is different from zero');

        $first = Report::checkouts($pdo, '101', limit: 2);
        journeySame(array_column($first['rows'], 'checkout_id'), ['invoice-mixed', 'invoice-empty'], 'Exact owner checkout page');
        journeySame($first['page_totals']['checkout_commitments'], '2900', 'Bounded recorded obligations');
        journeySame(array_column($first['rows'], 'planned_external'), ['1300', '1300'], 'Original funding splits');
        $settlement = $pdo->query("SELECT CAST(SUM(CAST(price AS DECIMAL(20,0))) AS CHAR) FROM Payment_report
            WHERE id_order IN ('paid-mixed','paid-empty') AND payment_Status='paid'")->fetchColumn();
        journeySame($first['page_totals']['verified_external'], $settlement, 'Compare recognized payment subtotal from original reports');
        journeySame(Report::checkouts($pdo, '101', $first['next'])['rows'][0]['checkout_id'], 'invoice-held', 'No overlap at checkout page continuation');
        $wallet = Report::wallet($pdo, '101');
        $walletTotals = $pdo->query("SELECT CAST(SUM(IF(direction='debit',amount,0)) AS CHAR),
            CAST(SUM(IF(direction='credit',amount,0)) AS CHAR) FROM wallet_ledger WHERE id_user='101'")->fetch(PDO::FETCH_NUM);
        journeySame([$wallet['page_totals']['wallet_debit'], $wallet['page_totals']['wallet_credit']], $walletTotals, 'Separate exact wallet facts');
        journeySame($walletTotals, ['300', '1300'], 'One mixed debit and one known-empty refund');
        journeySame(Report::wallet($pdo, '102')['page_totals']['wallet_credit'], '0', 'Known zero scoped to secondary owner');
        journeySame([Report::checkouts($pdo, '109')['page_totals']['checkout_commitments'], Report::wallet($pdo, '109')['page_totals']['wallet_debit']],
            ['18446744073709551614', '18446744073709551614'], 'Each page independently sums past the PHP signed integer range');
        $oneMovement = Report::wallet($pdo, '109', limit: 1);
        journeySame([$oneMovement['page_totals']['wallet_debit'], $oneMovement['more'],
            Report::wallet($pdo, '109', $oneMovement['next'], 1)['rows'][0]['id_order']],
            [$maximum, true, 'fixture-max-b'], 'The lookahead is excluded from wallet totals and remains on the next page');
        journeySame(Report::checkout($pdo, '101', 'INVOICE-MIXED')['state'], 'absent', 'Case-distinct checkout does not bind');
        journeySame(Report::checkout($pdo, '102', 'wrong-cycle')['checkout']['payment']['report_id'], null, 'Other actor report is hidden');
        journeySame(Report::checkout($pdo, '102', 'invoice-mixed')['state'], 'absent', 'Checkout cannot cross owner scope');

        $delivered = Stock::invoice($pdo, '101', 'invoice-mixed', 'invoice-mixed');
        journeySame([$delivered['stock_state'], $delivered['assignments'][0]['stock_id'], array_column($delivered['events'], 'action')],
            ['delivered', $stockId, ['delivered', 'reserved']], 'Delivered stock follows its exact reused row and invoice');
        $empty = Stock::invoice($pdo, '101', 'invoice-empty', 'invoice-empty');
        journeySame([$empty['stock_state'], $empty['refund']['state'], $empty['refund']['amount'], $empty['refund']['order_id']],
            ['known_empty', 'verified', '1300', 'paid-empty'], 'Recorded refund ties to the original funded cycle');
        journeySame(Stock::invoice($pdo, '101', 'invoice-held', 'invoice-held')['stock_state'], 'held', 'Uncertain checkout remains held');
        journeySame(Stock::invoice($pdo, '101', 'invoice-held-unbound', 'invoice-held-unbound')['stock_state'], 'unresolved',
            'Older unbound journal remains unresolved without borrowing another actor identity');
        journeySame(Stock::invoice($pdo, '101', 'invoice-mixed', 'invoice-empty')['refund']['state'], 'conflict', 'Foreign invoice correlation denied');
        journeySame(Stock::invoice($pdo, '102', 'invoice-mixed')['state'], 'absent', 'Stock invoice cannot cross owner scope');
        journeySame(str_contains(json_encode([$delivered, $empty], JSON_THROW_ON_ERROR), 'private-fixture.invalid'), false, 'No configuration content or provider credentials');
        $fresh = Report::wallet($pdo, '101', checkout: 'invoice-empty');
        journeySame(array_column($fresh['rows'], 'id_order'), ['paid-empty'], 'Wallet references scoped to the exact checkout cycle');

        for ($i = 0; $i < 25; $i++) {
            $start = hrtime(true);
            Report::receivables($pdo);
            Report::checkouts($pdo, '101');
            Report::wallet($pdo, '101');
            Stock::invoice($pdo, '101', 'invoice-empty', 'invoice-empty');
            $samples[] = (hrtime(true) - $start) / 1e6;
        }
    } finally {
        $pdo->rollBack();
    }
    journeySame([$pdo->ddlAttempts, $pdo->writeStatements - $writesBefore, $provider->calls()], [0, 0, []], 'Read-only data path has no write or provider requests');
    journeySame(commercialFixtureSnapshot($pdo), $before, 'All source bytes are unchanged after reads');
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE checkout_order SET payment_order_id='paid-mixed' WHERE checkout_id='invoice-held'");
        journeySame(Report::checkout($pdo, '101', 'invoice-mixed')['checkout']['payment']['report_id'], null,
            'An ambiguous shared payment reference must not duplicate verified payment');
    } finally {
        $pdo->rollBack();
    }

    // Removing an evidence source must never supply a synthetic zero.
    $pdo->denyDdl = false;
    $pdo->exec('DROP TABLE wallet_ledger');
    journeySame(Report::wallet($pdo, '101')['page_totals'], null, 'Unavailable wallet evidence has no totals');
    journeySame(Stock::invoice($pdo, '101', 'invoice-empty', 'invoice-empty')['stock_state'], 'unresolved', 'Known-empty refund waits for wallet proof');
    $pdo->exec('DROP TABLE payment_fulfillment');
    journeySame(Report::checkouts($pdo, '101')['state'], 'unavailable', 'Missing journal is not a verified empty list');
    $pdo->exec('DROP TABLE nm_config_stock_log');
    journeySame(Stock::invoice($pdo, '101', 'invoice-mixed')['state'], 'unavailable', 'Incompatible stock source is unavailable');

    sort($samples);
    printf("PLAT-042 PHP %s / %s: exact independent ledger, checkout, funding and stock/refund, readonly parity; 25 timed samples, median=%.3f ms p95=%.3f ms.\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $samples[12], $samples[23]);
} finally {
    $provider->stop();
}
