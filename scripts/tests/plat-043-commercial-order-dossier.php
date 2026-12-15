<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\CommercialOrderDossier as Dossier;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Services\Fulfillment\Inventory;
use Faoxima\Services\Panels\ManagePanel;

require_once __DIR__ . '/plat-042-commercial-reconciliation.php';

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
journeySame(PHP_SAPI === 'cli' && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=\d+;)?dbname=faoxima_plat_043_commercial_order_dossier;charset=utf8mb4\z/', $dsn) === 1,
    true, 'Use only the disposable PLAT-043 loopback database');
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
    journeySame(Inventory::nmStockEnsureSchema($pdo), true, 'Install stock during fixture setup');
    $pdo->exec("ALTER TABLE Payment_report ADD direct_payment_done INT DEFAULT 0, ADD dec_not_confirmed TEXT, ADD at_updated VARCHAR(200)");
    $pdo->exec('CREATE TABLE shopSetting (Namevalue VARCHAR(64) PRIMARY KEY, value TEXT)');
    $pdo->exec("ALTER TABLE product ADD Location VARCHAR(64) DEFAULT '/all', ADD agent VARCHAR(32) DEFAULT 'all'");
    $pdo->exec(CheckoutSchema::tableDdl());
    core046SetupDispatcher($pdo);
    $pdo->exec("ALTER TABLE Payment_report MODIFY price VARCHAR(200) DEFAULT '1300'");
    People::install($pdo);
    $pdo->prepare("INSERT INTO marzban_panel (id,code_panel,name_panel,type,status,url_panel,national_net_status)
        VALUES (2,'legacy','Legacy stock','marzban','active',?,'on_national_net')")->execute([$provider->origin]);
    $legacy = plat038Panel($pdo, 2);

    [$ids, $current, $debtor, $archiveDebtor] = commercialFixtureManual($pdo);
    [$sale, $renewal, , $archived] = $ids;
    $private = 'fixture-private-note-3589';
    for ($revision = 1; $revision < 10; $revision++) {
        ManualSales::changePayment($pdo, $renewal, '101', $revision, $revision % 2 === 0, $private);
    }
    $archive = Dossier::manual($pdo, $archiveDebtor, $archived);
    $archiveSource = $pdo->prepare('SELECT CAST(amount AS CHAR), paid_at, delivery_at FROM admin_manual_sale WHERE id=?');
    $archiveSource->execute([$archived]);
    [$recordedDebt, $paidAt, $deliveredAt] = $archiveSource->fetch(PDO::FETCH_NUM);
    journeySame([$archive['state'], $archive['identity']['historical_debtor_id'], $archive['identity']['current_owner_id'],
        $archive['receivable']['ledger']['basis'], $archive['receivable']['ledger']['outstanding'], $archive['receivable']['paid_at'],
        $archive['receivable']['delivery_at']], ['available', $archiveDebtor, null, 'archived', $recordedDebt, $paidAt, (string) $deliveredAt],
        'Archive-only debt agrees with the original order and historical debtor');
    journeySame(Dossier::manual($pdo, $current, $sale)['state'], 'absent', 'Current owner does not inherit the historical order');
    $first = Dossier::manual($pdo, $debtor, $renewal);
    $tail = Dossier::manual($pdo, $debtor, $renewal, 1);
    $revisions = $pdo->prepare('SELECT revision, CAST(amount AS CHAR) AS amount FROM admin_manual_sale_payment WHERE sale_id=? ORDER BY revision DESC');
    $revisions->execute([$renewal]);
    $original = $revisions->fetchAll(PDO::FETCH_ASSOC);
    $events = [...$first['history']['events'], ...$tail['history']['events']];
    journeySame(array_map(static fn (array $row): array => array_intersect_key($row, ['revision' => true, 'amount' => true]), $events),
        $original, 'Bounded manual event pages reconstruct original revisions and signed amounts');
    journeySame([$first['identity']['current_owner_id'], count($first['history']['events']), $first['history']['more'], $tail['history']['more'],
        str_contains(json_encode($events, JSON_THROW_ON_ERROR), $private)], [$current, 8, true, false, false], 'Manual history keeps pagination and omits notes');

    $secret = 'https://private-fixture.invalid/delivered-key';
    $pdo->prepare("INSERT INTO nm_config_stock (codepanel,codeproduct,tier,content) VALUES ('legacy','fixture-plan','10-10',?)")->execute([$secret]);
    $stockId = $pdo->lastInsertId();
    $dispatch = static fn (string $ref): array => core046Dispatch($pdo, ['payment' => ['order_id' => $ref], 'fulfillment' => ['token' => null],
        'presentation' => ['language' => ['users' => ['selectoption' => 'menu']], 'renewal_keyboard' => null,
            'keyboard' => null, 'request_user' => '101', 'templates' => []]]);
    plat039Paid($pdo, 'dossier-mixed', 'invoice-mixed', $legacy, 300);
    journeySame($dispatch('dossier-mixed')['status'], 'completed', 'Admitted checkout funds and delivers the original invoice');
    plat039Paid($pdo, 'dossier-empty', 'invoice-empty', $legacy, 300);
    journeySame($dispatch('dossier-empty')['status'], 'refunded', 'Admitted mixed checkout refunds after known-empty');
    $settled = commercialFixtureSnapshot($pdo);
    $dispatch('dossier-mixed');
    $dispatch('dossier-empty');
    journeySame(commercialFixtureSnapshot($pdo), $settled, 'Normal checkout replay changes no source rows');

    plat039Paid($pdo, 'dossier-unbound', 'invoice-unbound', $legacy, 300, prior: true);
    journeySame($dispatch('dossier-unbound')['status'], 'manual_review', 'Existing journal without a proven report stays in review');
    plat039Paid($pdo, 'dossier-orphan', 'invoice-orphan', $legacy);
    $pdo->exec("DELETE FROM invoice WHERE id_invoice='invoice-orphan'");
    journeySame(Dossier::checkout($pdo, '101', 'invoice-mixed')['state'], 'snapshot_required', 'A multi-source read requires the caller transaction');
    journeySame(Dossier::invoice($pdo, '101', 'invoice-mixed')['state'], 'snapshot_required', 'Invoice evidence requires the same caller contract');

    $before = commercialFixtureSnapshot($pdo);
    $pdo->denyDdl = true;
    $writesBefore = $pdo->writeStatements;
    $samples = [];
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        $mixed = Dossier::checkout($pdo, '101', 'invoice-mixed', 'invoice-mixed');
        $checkout = $pdo->query("SELECT CAST(final_price AS CHAR),CAST(wallet_amount AS CHAR),CAST(external_amount AS CHAR),payment_order_id
            FROM checkout_order WHERE checkout_id='invoice-mixed'")->fetch(PDO::FETCH_NUM);
        $payment = $pdo->query("SELECT CAST(id AS CHAR),price FROM Payment_report WHERE id_order='dossier-mixed'")->fetch(PDO::FETCH_NUM);
        $journalId = $pdo->query("SELECT CAST(id AS CHAR) FROM payment_fulfillment WHERE id_order='dossier-mixed'")->fetchColumn();
        journeySame([$mixed['state'], $mixed['obligation']['amount'], $mixed['obligation']['planned_wallet'], $mixed['obligation']['planned_external'],
            $mixed['payment']['order_id'], $mixed['payment']['report_id'], $mixed['payment']['recorded_amount'], $mixed['payment']['journal_id'],
            $mixed['payment']['state']], ['available', ...$checkout, ...$payment, $journalId, 'verified'], 'Original checkout, payment and journal remain distinct');
        journeySame([$mixed['identity']['billing_owner_id'], $mixed['identity']['historical_debtor_id'], $mixed['wallet']['page_totals']['wallet_debit'],
            $mixed['stock']['stock_state'], $mixed['stock']['assignments'][0]['stock_id']],
            ['101', null, '300', 'delivered', $stockId], 'No inferred manual ownership or folded wallet amounts');
        journeySame(str_contains(json_encode($mixed, JSON_THROW_ON_ERROR), $secret), false, 'Private delivery material is excluded');

        $empty = Dossier::checkout($pdo, '101', 'invoice-empty', 'invoice-empty', walletLimit: 1);
        $refundSource = $pdo->query("SELECT CAST(id AS CHAR),CAST(amount AS CHAR) FROM wallet_ledger
            WHERE id_user='101' AND id_order='dossier-empty' AND ref_table='invoice' AND ref_id='invoice-empty' AND direction='credit'")->fetch(PDO::FETCH_NUM);
        journeySame([$empty['wallet']['more'], count($empty['wallet']['rows']), $empty['stock']['stock_state'], $empty['refund']['state'],
            $empty['refund']['wallet_event_id'], $empty['refund']['amount']], [true, 1, 'known_empty', 'verified', ...$refundSource],
            'Refund proof remains available independently of wallet pagination');
        $next = Dossier::checkout($pdo, '101', 'invoice-empty', 'invoice-empty', $empty['wallet']['next'], 1);
        journeySame([$next['wallet']['rows'][0]['cursor'] > $empty['wallet']['rows'][0]['cursor'], $next['refund'], $next['obligation']],
            [true, $empty['refund'], $empty['obligation']], 'Next page preserves the original references and independent sections');

        $wrong = Dossier::checkout($pdo, '101', 'invoice-mixed', 'invoice-empty');
        journeySame([$wrong['state'], $wrong['reference']['checkout_id'], $wrong['reference']['invoice_id'], $wrong['wallet']['rows'], $wrong['stock']['events']],
            ['conflict', null, null, [], []], 'Mismatched invoice exposes no dossier sections');
        journeySame(Dossier::checkout($pdo, '102', 'invoice-mixed')['state'], 'absent', 'Other owner receives no checkout dossier');
        journeySame(Dossier::invoice($pdo, '102', 'invoice-mixed')['state'], 'absent', 'Other owner receives no invoice dossier');
        journeySame(Dossier::checkout($pdo, '101', 'INVOICE-MIXED')['state'], 'absent', 'Checkout identifiers compare exactly');
        $byInvoice = Dossier::invoice($pdo, '101', 'invoice-mixed');
        journeySame([$byInvoice['state'], $byInvoice['stock']['stock_state'], $byInvoice['obligation']['state'], $byInvoice['wallet']['rows']],
            ['available', 'delivered', 'unresolved', []], 'Invoice-only view preserves stock without guessing its checkout');
        journeySame(Dossier::checkout($pdo, '101', 'invoice-unbound')['payment']['state'], 'unresolved', 'Missing report binding stays unresolved');
        $orphan = Dossier::checkout($pdo, '101', 'invoice-orphan');
        journeySame([$orphan['state'], $orphan['reference']['invoice_state'], $orphan['stock']['state']],
            ['available', 'unresolved', 'unresolved'], 'An exact checkout can outlive its local invoice');
        journeySame(Dossier::checkout($pdo, '101', 'invoice-orphan', 'invoice-orphan')['state'], 'unresolved', 'The requested original invoice still needs proof');

        for ($i = 0; $i < 25; $i++) {
            $start = hrtime(true);
            journeySame(Dossier::checkout($pdo, '101', 'invoice-mixed', 'invoice-mixed'), $mixed, 'Consistent dossier on repeated reads');
            $samples[] = (hrtime(true) - $start) / 1e6;
        }
        $other = plat039Db((string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'));
        $other->exec("UPDATE Payment_report SET price='1299' WHERE id_order='dossier-mixed'");
        journeySame(Dossier::checkout($pdo, '101', 'invoice-mixed', 'invoice-mixed'), $mixed, 'Committed change outside the caller snapshot does not splice evidence');
        journeySame($pdo->inTransaction(), true, 'The dossier leaves the caller transaction open');
    } finally {
        $pdo->rollBack();
    }
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        $changed = Dossier::checkout($pdo, '101', 'invoice-mixed')['payment'];
        journeySame([$changed['state'], $changed['recorded_amount']], ['conflict', '1299'], 'The following snapshot sees the contradictory payment');
    } finally {
        $pdo->rollBack();
        $other->exec("UPDATE Payment_report SET price='1300' WHERE id_order='dossier-mixed'");
    }
    journeySame([$pdo->ddlAttempts, $pdo->writeStatements - $writesBefore, $provider->calls()], [0, 0, []], 'Dossier reads have no DDL, DML or remote calls');
    journeySame(commercialFixtureSnapshot($pdo), $before, 'All source bytes agree after observation and restoring fixture-only price');

    $pdo->denyDdl = false;
    $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE admin_manual_sale SET subscription_id=? WHERE id=?')->execute(['1000000000000002', $renewal]);
        $contradictory = Dossier::manual($pdo, $debtor, $renewal);
        journeySame([$contradictory['receivable']['state'], $contradictory['receivable']['recorded_amount'], $contradictory['receivable']['ledger'],
            $contradictory['reference']['recorded_subscription_id'], $contradictory['identity']['current_owner_id']],
            ['conflict', '120', null, '1000000000000001', null], 'Legacy manual reference conflict preserves original amount without asserting attribution');
        $pdo->prepare('DELETE FROM admin_manual_sale WHERE id=?')->execute([$renewal]);
        $missing = Dossier::manual($pdo, $debtor, $renewal);
        journeySame([$missing['reference']['manual_order_id'], $missing['receivable']['state'], $missing['receivable']['recorded_amount'],
            $missing['receivable']['ledger'], count($missing['history']['events'])],
            [$renewal, 'unresolved', null, null, 8], 'An orphan order mapping preserves history without a synthetic zero balance');
    } finally {
        $pdo->rollBack();
    }
    $pdo->exec('DROP TABLE wallet_ledger');
    $pdo->exec('DROP TABLE nm_config_stock_log');
    $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
    try {
        $partial = Dossier::checkout($pdo, '101', 'invoice-mixed', 'invoice-mixed');
        journeySame([$partial['state'], $partial['obligation']['amount'], $partial['payment']['state'], $partial['wallet']['state'],
            $partial['wallet']['page_totals'], $partial['stock']['state'], $partial['refund']['state']],
            ['available', '1600', 'verified', 'unavailable', null, 'unavailable', 'unavailable'], 'Loss of one source never creates zero or hides a separate source');
    } finally {
        $pdo->rollBack();
    }
    $pdo->exec('DROP TABLE admin_manual_sale_payment');
    journeySame(Dossier::manual($pdo, $debtor, $sale)['state'], 'unavailable', 'Absent manual journal is typed separately from missing order');

    sort($samples);
    printf("PLAT-043 native PHP %s / %s: original dossier rows, private fields, replay and consistent snapshot verified; 25 reads median=%.3f ms p95=%.3f ms.\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $samples[12], $samples[23]);
} finally {
    $provider->stop();
}
