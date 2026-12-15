<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Services\Fulfillment\Purchase;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;

require_once __DIR__ . '/core-044-rebecca-account-claims.php';
require_once dirname(__DIR__, 2) . '/jdf.php';

function core044FundingFixture(PDO $pdo): void
{
    $pdo->exec("ALTER TABLE invoice ADD id_user VARCHAR(40), ADD Status VARCHAR(24), ADD name_product VARCHAR(70),
        ADD price_product VARCHAR(24), ADD time_sell VARCHAR(30), ADD Volume VARCHAR(16), ADD Service_time VARCHAR(16),
        ADD Volume_unit VARCHAR(10) DEFAULT 'GB', ADD discount_amount VARCHAR(20), ADD discount_code VARCHAR(20)");
    $pdo->exec("ALTER TABLE service_other MODIFY id INT NOT NULL AUTO_INCREMENT,
        ADD id_user VARCHAR(40), ADD value VARCHAR(200), ADD type VARCHAR(50), ADD time VARCHAR(30),
        ADD price VARCHAR(30), ADD status VARCHAR(30), ADD output MEDIUMTEXT");
    $pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, Balance BIGINT NOT NULL, agent VARCHAR(5), maxbuyagent VARCHAR(20))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO user VALUES ('101', 100000, 'f', '0')");
    $pdo->exec("CREATE TABLE wallet_ledger (id_user VARCHAR(40), direction VARCHAR(10), amount BIGINT, balance_after BIGINT,
        category VARCHAR(40), description TEXT, id_order VARCHAR(40), ref_table VARCHAR(40), ref_id VARCHAR(40))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE Payment_report (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_order VARCHAR(191),
        id_user VARCHAR(40), id_invoice VARCHAR(200), payment_Status VARCHAR(30), direct_payment_done INT DEFAULT 0, dec_not_confirmed TEXT)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    core043Check(Schema::ensureSchema($pdo), 'Install the payment journal and report index before the recovery fixture runs.');
    $pdo->exec(Statistics::rx_stats_sales_history_schema());
    $pdo->exec('CREATE TABLE affiliates (porsant_one_buy VARCHAR(32))');
    $pdo->exec("ALTER TABLE marzban_panel ADD config VARCHAR(16) DEFAULT 'offconfig', ADD sublink VARCHAR(16) DEFAULT 'offsublink',
        ADD auto_file VARCHAR(16) DEFAULT 'offautofile', ADD MethodUsername VARCHAR(80) DEFAULT ''");
}

function core044Invoice(PDO $pdo, string $invoice, string $name, string $panel = 'staged Rebecca'): void
{
    $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Service_location,Status,name_product,price_product,
        time_sell,Volume,Service_time,discount_amount,discount_code) VALUES (?,'101',?,?,'unpaid','🛍 حجم دلخواه',1000,?,0.009765625,30,0,NULL)")
        ->execute([$invoice, $name, $panel, time()]);
}

function core044PaidContext(PDO $pdo, object $provider, string $id, string $name, string $phase): array
{
    return ['payment' => ['order_id' => $id, 'report' => ['id_user' => '101', 'price' => 1000, 'Payment_Method' => 'fixture'],
        'invoice_tag' => ['getconfigafterpay', $name], 'customer' => ['id' => '101', 'Balance' => 100000, 'username' => 'fixture', 'agent' => 'f', 'number' => ''],
        'checkout' => null],
        'fulfillment' => ['token' => str_repeat('b', 32), 'phase' => $phase, 'before' => null, 'target' => null],
        'provider' => ['database' => $pdo, 'panel' => $provider, 'commission_settings' => []],
        'presentation' => ['settings' => ['Channel_Report' => '', 'scorestatus' => 0], 'language' => ['users' => ['stateus' => ['Unlimited' => 'unlimited']]],
            'templates' => ['textafterpay' => 'Order {username}'], 'keyboard' => null, 'image' => null,
            'price_display' => 1000, 'payment_note' => '', 'receipt' => null],
        'reporting' => ['administrators' => [], 'purchase' => '', 'general' => '', 'error' => '', 'affiliate' => '']];
}

function sendmessage(...$args): array
{
    $GLOBALS['core044Messages'][] = $args[0];
    return ['ok' => true, 'result' => ['message_id' => 1], '_rx_confirmed_text_chunks' => 1];
}

$pdo = core044Db('writer_integration');
$fixture = new Core041RebeccaFixture();
try {
    $panel = core044Setup($pdo, $fixture->origin);
    $GLOBALS['setting']['keyboardmain'] = '{}';
    core044FundingFixture($pdo);
    Claims::install($pdo);
    $pdo->denyDdl = true;
    $provider = new class {
        public function DataUser(): never
        {
            throw new RuntimeException('Unexpected legacy provider lookup.');
        }

        public function createUser(): never
        {
            throw new RuntimeException('Unexpected legacy provider create.');
        }
    };
    $GLOBALS['ManagePanel'] = $provider;
    $customer = ['id' => '101', 'agent' => 'f', 'maxbuyagent' => '0'];
    $startBalance = 100000;
    $balances = static fn (): int => (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn();
    $walletRows = static fn (): int => (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger")->fetchColumn();
    $status = static fn (string $invoice): string => $pdo->query("SELECT Status FROM invoice WHERE id_invoice=" . $pdo->quote($invoice))->fetchColumn();
    $fund = static fn (string $invoice, string $name, string $confirmation): array => Purchase::fundWalletInvoice(
        $pdo, $customer, $invoice, $panel['name_panel'], $name, 1000, '', 'fixture', $confirmation, [], $panel
    );
    $payload = core044Payload();
    $product = ['code_product' => 'fixture'];
    foreach (['telegram:one' => 'single', 'bulk:row-one' => 'grouped', 'api:one' => 'api'] as $confirmation => $flow) {
        $invoice = 'order-' . $flow;
        $name = $flow . '_fixture';
        core044Invoice($pdo, $invoice, $name);
        $id = 9007199254740993 + $walletRows();
        $fixture->set(core044FixtureRoutes($name, $id));
        $fixture->clearCalls();
        core043Check($fund($invoice, $name, $confirmation)['ok'] === true && $status($invoice) === 'processing', "$flow charged and reserved.");
        core043Check($fund($invoice, $name, $confirmation)['reason'] === 'invoice_already_claimed', "$flow cannot fund twice.");
        $result = Purchase::provisionFunded($pdo, '101', $invoice, $provider, $panel, $product, $name, $payload);
        core043Check(!$result['uncertain'] && $result['remote']['panel_user_id'] === (string) $id
            && Purchase::finishWalletInvoice($pdo, '101', $invoice, 'active', $result['identity']), "$flow uses shared stable-ID writer and projection.");
        core043Check($status($invoice) === 'active' && count(core043Writes($fixture)) === 1, "$flow one provider write.");
        $cache = $pdo->query('SELECT user_info FROM invoice WHERE id_invoice=' . $pdo->quote($invoice))->fetchColumn();
        core043Check(json_decode($cache, true)['panel_user_id'] === (string) $id && $balances() === $startBalance - 1000 * $walletRows(),
            "$flow exact provider evidence and one debit.");
    }

    $invoice = 'order-recovery';
    $name = 'recover_fixture';
    core044Invoice($pdo, $invoice, $name);
    $fixture->set(array_replace(core044FixtureRoutes($name, 201), ['/api/users/by-id/201' => [503, '{}']]));
    $fixture->clearCalls();
    core043Check($fund($invoice, $name, 'bulk:row-recover')['ok'] === true, 'Interrupted wallet funding committed once.');
    $pending = Purchase::provisionFunded($pdo, '101', $invoice, $provider, $panel, $product, $name, $payload);
    core043Check($pending['uncertain'] && Purchase::finishWalletInvoice($pdo, '101', $invoice, 'manual_review'), 'Missing postcondition holds for read-only recovery.');
    $fixture->set(core044FixtureRoutes($name, 201));
    core043Check(Purchase::recoverWalletInvoice($pdo, '101', $invoice, $provider, $panel) && $status($invoice) === 'active'
        && !Purchase::recoverWalletInvoice($pdo, '101', $invoice, $provider, $panel) && count(core043Writes($fixture)) === 1,
        'Wallet recovery uses recorded provider ID once without new financial writes.');

    $unknownInvoice = 'historical-wallet';
    core044Invoice($pdo, $unknownInvoice, 'legacy_alias');
    $pdo->exec("UPDATE invoice SET Status='manual_review' WHERE id_invoice='historical-wallet'");
    $pdo->exec("INSERT INTO service_other (id_user,username,value,type,time,price,status,output) VALUES
        ('101','legacy','historical-wallet','wallet_purchase','2024-01-01',1000,'applying','{\"confirmed_username\":\"legacy_alias\",\"confirmed_at\":1}')");
    $fixture->clearCalls();
    $before = $balances();
    core043Check(!Purchase::recoverWalletInvoice($pdo, '101', $unknownInvoice, $provider, $panel) && $status($unknownInvoice) === 'manual_review'
        && $fixture->calls() === [] && $before === $balances(), 'Historical alias-only wallet proof never activates or charges.');

    // Enter the real paid reconciliation use case without any payment-callback wrapper.
    $paid = 'paid-recovery';
    $paidName = 'paid_stable';
    core044Invoice($pdo, $paid, $paidName);
    $identity = Claims::forPanel($pdo, $panel);
    $identity->reserve(Claims::INVOICE, $paid, $paidName);
    $fixture->set(core044FixtureRoutes($paidName, 202));
    core043Check($identity->provision(Claims::INVOICE, $paid, $paidName, [], $payload)['panel_user_id'] === '202', 'Stage a historically acknowledged ID.');
    $paidRows = $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,id_invoice,payment_Status) VALUES (?,'101',?,'processing')");
    $paidRows->execute([$paid, 'getconfigafterpay|' . $paidName]);
    $paidOperation = $pdo->prepare("INSERT INTO payment_fulfillment
        (id_order,payment_report_id,operation_type,state,processing_token,lease_expires_at,created_at,updated_at)
        VALUES (?,?,'getconfigafterpay','reconciling',?,?,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())");
    $paymentId = $pdo->lastInsertId();
    $paidOperation->execute([$paid, $paymentId, str_repeat('b', 32), time() + RX_PF_LEASE_SECONDS]);
    $fixture->clearCalls();
    Purchase::purchase(core044PaidContext($pdo, $provider, $paid, $paidName, 'reconcile'));
    core043Check($status($paid) === 'active' && $fixture->calls() === [['GET', '/api/users/by-id/202']]
        && $balances() === $before && $walletRows() === 4 && ($GLOBALS['core044Messages'] ?? []) === ['101'],
        'Paid recovery requires one same-ID read, one delivery and preserves wallet state.');
    $confirmed = $pdo->prepare("SELECT p.id,p.id_invoice,p.direct_payment_done,f.payment_report_id,f.state,h.price_product,h.id_user
        FROM Payment_report p JOIN payment_fulfillment f ON BINARY f.id_order=BINARY p.id_order
        JOIN invoice_sales_history h ON BINARY h.id_invoice=BINARY p.id_order WHERE p.id_order=?");
    $confirmed->execute([$paid]);
    $rows = $confirmed->fetchAll(PDO::FETCH_ASSOC);
    core043Check(count($rows) === 1 && (string) $rows[0]['id'] === $paymentId
        && (string) $rows[0]['payment_report_id'] === $paymentId && $rows[0]['id_invoice'] === 'getconfigafterpay|' . $paidName
        && $rows[0]['state'] === 'completed' && (int) $rows[0]['direct_payment_done'] === 1
        && $rows[0]['price_product'] === '1000' && $rows[0]['id_user'] === '101',
        'Paid recovery links its original payment and fulfillment journal to the recorded purchase amount and owner.');

    $oldPaid = 'paid-historical';
    core044Invoice($pdo, $oldPaid, 'paid_old');
    $paidRows->execute([$oldPaid, 'getconfigafterpay|paid_old']);
    $paidOperation->execute([$oldPaid, $pdo->lastInsertId(), str_repeat('b', 32), time() + RX_PF_LEASE_SECONDS]);
    $fixture->clearCalls();
    Purchase::purchase(core044PaidContext($pdo, $provider, $oldPaid, 'paid_old', 'reconcile'));
    core043Check($status($oldPaid) === 'unpaid' && $fixture->calls() === [] && $balances() === $before,
        'Paid historical reconciliation made no provider call, charge or delivery.');

    $manual = 'abcd000000000001';
    $manualName = 'manual_claimed';
    $expires = time() + 86400;
    core043Seed($pdo, $manual, '203', $manualName);
    $pdo->prepare("UPDATE admin_manual_sale SET state='review',delivery_at=NULL WHERE id=?")->execute([$manual]);
    $fixture->set(core044FixtureRoutes($manualName, 203, ['expire' => $expires]));
    $identity->reserve(Claims::MANUAL, $manual, $manualName);
    $manualPayload = array_replace($payload, ['expire' => $expires]);
    core043Check($identity->provision(Claims::MANUAL, $manual, $manualName, [], $manualPayload)['panel_user_id'] === '203', 'Manual write has its own claim owner.');
    $fixture->clearCalls();
    core043Check(ManualSaleProvisioning::verify($pdo, $provider, $manual)['state'] === 'delivered'
        && ManualSales::subscription($pdo, $manual)['provider_id'] === '203'
        && $fixture->calls() === [['GET','/api/users/by-id/203']], 'Actual manual reconciliation projects the recorded claim.');
    $fixture->clearCalls();
    $delivery = ManualSaleProvisioning::deliverySnapshot($pdo, $provider, $manual);
    core043Check($delivery['subscription']['id'] === $manual && $delivery['subscription']['provider_id'] === '203'
        && $delivery['snapshot']['link'] === $fixture->origin . '/fake/' . $manualName
        && $fixture->calls() === [['GET', '/api/users/by-id/203']],
        'Manual sharing obtains the current credential by stable ID without invoking the alias provider.');
    $caught = false;
    try {
        ManualSaleProvisioning::registerDebt($pdo, $provider, '101', 'abcd000000000002', 'rebecca:r1:210:external_new', 100);
    } catch (InvalidArgumentException $error) {
        $caught = $error->getMessage() === 'اتصال حساب به دفتر فروش دستی تأیید نشد.';
    }
    core043Check($caught && ManualSales::find($pdo, 'abcd000000000002') === null, 'An external account cannot gain a manual association.');

    $current = static fn (int $id, string $name): array => ['panel_user_id' => (string) $id, 'username' => $name, 'status' => 'active',
        'data_limit' => 10485760, 'used_traffic' => 0, 'expire' => time() + 86400, 'subscription_url' => 'https://fixture.invalid/' . $name];
    $manualProvider = new class($current) {
        public function __construct(private Closure $current) {}
        public function DataUser(string $panel, string $name): array
        {
            return ($this->current)($name === 'api_fixture' ? 9007199254740995 : 203, $name);
        }
        public function applyRenewalPlan(): never
        {
            throw new RuntimeException('Unexpected renewal write.');
        }
        public function RemoveUser(): never
        {
            throw new RuntimeException('Unexpected username-based removal.');
        }
    };
    $fixture->set(core044FixtureRoutes('api_fixture', 9007199254740995));
    $fixture->clearCalls();
    $debt = ManualSaleProvisioning::registerDebt($pdo, $manualProvider, '101', 'abcd000000000003', 'invoice:order-api', 784);
    core043Check($debt['state'] === 'delivered' && $debt['order_kind'] === 'debt'
        && ManualSales::subscription($pdo, $debt['subscription_id'])['source_invoice'] === 'order-api'
        && $fixture->calls() === [['GET', '/api/users/by-id/9007199254740995']] && $balances() === $before,
        'A verified bot account can keep its ownership claim while acquiring a manual debt record.');

    $fixture->set(['/api/users/by-id/203' => core043Row(204, $manualName)]);
    $fixture->clearCalls();
    $caught = false;
    try {
        ManualSaleProvisioning::submit($pdo, $manualProvider, '101',
            ['id' => 'abcd000000000004', 'target' => $manual, 'volume' => 2, 'days' => 30, 'price' => 500, 'paid' => true]);
    } catch (InvalidArgumentException $error) {
        $caught = $error->getMessage() === 'rebecca_claim_unverified';
    }
    core043Check($caught && ManualSales::find($pdo, 'abcd000000000004') === null
        && $fixture->calls() === [['GET', '/api/users/by-id/203']], 'A mismatched stable ID blocks a real manual renewal entry point.');

    $fixture->set([
        'GET /api/users/by-id/203' => [core043Row(203, $manualName), [404, '{"detail":"User not found"}']],
        'DELETE /api/users/by-id/203' => [204, ''],
    ]);
    $fixture->clearCalls();
    ManualSaleProvisioning::deleteSubscription($pdo, $manual, $manualProvider);
    core043Check(ManualSales::subscription($pdo, $manual) === null && ManualSales::find($pdo, $manual, includeDeleted: true)['state'] === 'deleted'
        && $pdo->query("SELECT state FROM rebecca_account_claim WHERE owner_kind='manual' AND owner_id='$manual'")->fetchColumn() === 'retired'
        && $fixture->calls() === [['GET','/api/users/by-id/203'], ['DELETE','/api/users/by-id/203','',''], ['GET','/api/users/by-id/203']],
        'Manual removal uses the immutable ID, verifies absence and retires the claim without unlinking financial history.');
    echo "CORE-044 wallet writers, paid recovery and manual same-ID projection preserved exact financial effects.\n";
} finally {
    $fixture->stop();
}
