<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Payments\Fulfillment\Schema as PaymentSchema;
use Faoxima\Payments\Fulfillment\WalletSchema;
use Faoxima\Services\Fulfillment\PaymentDelivery;
use Faoxima\Services\Fulfillment\ServiceExtensions;
use Faoxima\Services\Fulfillment\WalletExtensions;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\AdministrativeSettlement;
use Faoxima\Services\Renewal\Plans;
use Faoxima\Services\Renewal\ProviderRenewal;
use Faoxima\Services\Renewal\ReservationRecovery;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Renewal\WalletRenewal;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Telegram\Support\PaymentPresentation;

require_once __DIR__ . '/core-046-rebecca-extension-status.php';

function core046Payment(PDO $pdo, string $ref, string $token, array $invoice, string $type, string $arguments): array
{
    $tag = [$type, $invoice['username'] . '%' . $arguments];
    $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,id_invoice,payment_Status,direct_payment_done)
        VALUES (?,'101',?,'processing',0)")->execute([$ref, implode('|', $tag)]);
    $pdo->prepare("INSERT INTO payment_fulfillment (id_order,operation_type,state,processing_token,created_at,updated_at,lease_expires_at)
        VALUES (?,?,'claimed',?,?,?,?)")->execute([$ref, $type, $token, time(), time(), time() + RX_PF_LEASE_SECONDS]);
    $checkoutId = substr(hash('sha256', $ref), 0, 16);
    $meta = json_encode(['invoice_id' => $invoice['id_invoice'], 'invoice_panel' => $invoice['Service_location']]);
    $pdo->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,status,settle_order_id,meta,created_at,updated_at)
        VALUES (?,'101',?,?,1300,'confirmed',?,?,?,?)")->execute([$checkoutId, $type, implode('|', $tag), $ref, $meta, time(), time()]);
    return ['payment' => ['order_id' => $ref, 'report' => ['id_order' => $ref, 'id_user' => '101',
        'price' => 1300, 'Payment_Method' => 'sandbox'],
        'invoice_tag' => $tag, 'customer' => ['id' => '101', 'Balance' => 100000, 'username' => 'fixture', 'agent' => 'f', 'number' => ''],
        'checkout' => ['meta' => $meta, 'checkout_id' => $checkoutId, 'final_price' => 1300]],
        'fulfillment' => ['token' => $token, 'phase' => 'apply', 'before' => null, 'target' => null],
        'provider' => ['database' => $pdo, 'panel' => $GLOBALS['ManagePanel'], 'commission_settings' => []],
        'presentation' => ['settings' => ['Channel_Report' => '', 'scorestatus' => 0],
            'language' => ['users' => ['stateus' => ['backservice' => 'back', 'backlist' => 'orders', 'Unlimited' => 'unlimited']]],
            'templates' => ['textafterpay' => 'Order {username}'], 'keyboard' => null, 'renewal_keyboard' => null,
            'price_display' => 1300, 'payment_note' => '', 'receipt' => null, 'request_user' => '101'],
        'reporting' => ['administrators' => [], 'purchase' => '', 'extension' => '', 'general' => '', 'error' => '', 'affiliate' => '']];
}

function core046PaymentState(PDO $pdo, string $ref): array
{
    $read = $pdo->prepare('SELECT * FROM payment_fulfillment WHERE id_order=?');
    $read->execute([$ref]);
    return $read->fetch(PDO::FETCH_ASSOC);
}

function core046SetupDispatcher(PDO $pdo): void
{
    $pdo->exec('DROP TABLE wallet_ledger');
    $pdo->exec(WalletSchema::walletDefinition()['table']);
    $pdo->exec("ALTER TABLE Payment_report ADD price INT DEFAULT 1300, ADD Payment_Method VARCHAR(32) DEFAULT 'sandbox'");
    $pdo->exec("ALTER TABLE user ADD username VARCHAR(40), ADD number VARCHAR(40)");
    $pdo->exec("CREATE TABLE setting (Channel_Report VARCHAR(24), scorestatus INT, panel_curl_timeout INT,
        redis_enabled VARCHAR(8), keyboard_styles_all TEXT, config_file_custom_status VARCHAR(16))");
    $pdo->exec("INSERT INTO setting VALUES ('',0,5,'off',NULL,'off')");
    $pdo->exec("CREATE TABLE textbot (id_text VARCHAR(100), text TEXT)");
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40))");
    $pdo->exec("CREATE TABLE topicid (report VARCHAR(30), idreport VARCHAR(24))");
    $pdo->exec("INSERT INTO topicid VALUES ('buyreport',''),('otherservice',''),('otherreport',''),('errorreport',''),('porsantreport','')");
    core043Check(PaymentSchema::ensureSchema($pdo), 'Install fulfillment metadata during fixture setup.');
}

function core046Dispatch(PDO $pdo, array $context): array
{
    $provider = $GLOBALS['ManagePanel'];
    $presentation = $context['presentation'];
    $confirmation = $messageId = null;
    $telegram = new PaymentPresentation($presentation['language'], $presentation['renewal_keyboard'], $presentation['keyboard'],
        $confirmation, $presentation['request_user'], $messageId, $presentation['templates'], []);
    return PaymentDelivery::deliver($pdo, $provider, $telegram, $context['payment']['order_id'],
        rxToken: $context['fulfillment']['token']);
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$pdo = core045Db('upstream_recovery', '046');
$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    $pdo->exec("ALTER TABLE marzban_panel ADD inboundid VARCHAR(64) DEFAULT 'fixture'");
    $pdo->exec("ALTER TABLE Payment_report ADD direct_payment_done INT DEFAULT 0, ADD dec_not_confirmed TEXT");
    $pdo->exec(PaymentSchema::tableDdl());
    $pdo->exec(CheckoutSchema::tableDdl());
    core046SetupDispatcher($pdo);
    RebeccaAccountClaims::install($pdo);
    $pdo->denyDdl = true;
    $provider = new ManagePanel();
    $GLOBALS['ManagePanel'] = $provider;

    // Real paid extension, interrupted after the write-ahead step. The worker may only read it back.
    $id = 9007199254740993;
    $invoice = core045Seed($pdo, $panel, $fixture, 'paid-addon', 'paid-addon-owner', $id);
    $path = '/api/users/by-id/' . $id;
    $account = core046Live($invoice, $id);
    $before = core044Json(200, $account);
    $after = core044Json(200, array_replace($account, ['data_limit' => $account['data_limit'] + RX_PF_GIB]));
    $token = str_repeat('a', 32);
    $ref = 'paid-extension';
    $context = core046Payment($pdo, $ref, $token, $invoice, 'getextravolumeuser', '1');
    $fixture->set([$path => $before, 'PUT ' . $path => [200, '{}']]);
    $result = ServiceExtensions::addVolume($context);
    $payment = core046PaymentState($pdo, $ref);
    $target = json_decode($payment['target_state'], true);
    core043Check($payment['state'] === 'reconciling' && ($target['_rebecca']['id'] ?? '') === (string) $id
        && count(core043Writes($fixture)) === 1, 'Paid attempt retains the exact ID before losing its acknowledgement. ' . json_encode($result));
    $context['fulfillment'] = ['token' => $token, 'phase' => 'reconcile',
        'before' => json_decode($payment['before_state'], true), 'target' => $target];
    $fixture->set([$path => $after]);
    $result = ServiceExtensions::addVolume($context);
    core043Check(($result['status'] ?? '') === 'completed' && core046PaymentState($pdo, $ref)['state'] === 'completed'
        && count(core043Writes($fixture)) === 1 && (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === 100000,
        'Paid recovery reads the original ID, finishes once and preserves the funding route. ' . json_encode($result));

    // A prior alias-only recovery journal with matching quantities cannot mark a paid order done.
    $fixture->clearCalls();
    $context = core046Payment($pdo, 'old-paid-extension', $token, $invoice, 'getextravolumeuser', '1');
    $pdo->exec("UPDATE payment_fulfillment SET state='reconciling' WHERE id_order='old-paid-extension'");
    unset($target['_rebecca']);
    $context['fulfillment'] = ['token' => $token, 'phase' => 'reconcile', 'before' => [], 'target' => $target];
    $fixture->set([$path => $after, '/api/user/paid-addon-owner' => $after]);
    ServiceExtensions::addVolume($context);
    core043Check(core046PaymentState($pdo, 'old-paid-extension')['state'] === 'manual_review'
        && core043Writes($fixture) === [], 'Historical paid completion remains in review without exact staged evidence.');

    // A verified payment-linked renewal also requires a fresh proof before local completion.
    $id = 9007199254740997;
    $invoice = core045Seed($pdo, $panel, $fixture, 'paid-renewal-invoice', 'paid-renew-owner', $id);
    $path = '/api/users/by-id/' . $id;
    $account = core046Live($invoice, $id, ['used_traffic' => 0]);
    $before = core044Json(200, $account);
    $after = core044Json(200, array_replace($account, ['data_limit' => RX_PF_GIB, 'expire' => null]));
    $meta = ['invoice_id' => $invoice['id_invoice'], 'id_order' => 'pricing-quote', 'code_product' => 'custom_volume',
        'volumebuy' => 1, 'Service_time' => 0, 'renewal_bonus_applied' => true];
    $pdo->prepare("INSERT INTO service_other (id_user,username,value,type,time,price,status)
        VALUES ('101',?,?,'extend_user','fixture','1300','pending')")->execute([$invoice['username'], json_encode($meta, JSON_THROW_ON_ERROR)]);
    $context = core046Payment($pdo, 'paid-renewal', $token, $invoice, 'getextenduser', 'pricing-quote');
    $fixture->set([$path => [$before, $before, $before, $before, $after, $after, $after], 'PUT ' . $path => $after]);
    $result = core046Dispatch($pdo, $context);
    $paidOp = ReservationStore::opFindByRef($pdo, 'payment', 'paid-renewal', 'inv:paid-renewal-invoice');
    core043Check((json_decode($paidOp['target_state'] ?? '', true)['_renewal_source_record'] ?? null) === ['payment' => 'paid-renewal'],
        'The paid renewal binds only its own fulfillment record.');
    core043Check(($result['status'] ?? '') === 'completed' && core046PaymentState($pdo, 'paid-renewal')['state'] === 'completed'
        && count(core043Writes($fixture)) === 1 && core043Writes($fixture)[0][1] === $path,
        'Paid renewal writes the bound account and settles its real payment operation. ' . json_encode($result));

    // Cron renewal recovery must verify the interrupted operation on the original ID.
    $id = 9007199254740999;
    $invoice = core045Seed($pdo, $panel, $fixture, 'wallet-recovery-invoice', 'wallet-recover-owner', $id);
    $path = '/api/users/by-id/' . $id;
    $account = core046Live($invoice, $id, ['used_traffic' => 0]);
    $before = core044Json(200, $account);
    $plan = Plans::renewalCompute(time(), 'reset_all', false,
        \Faoxima\Services\Fulfillment\ProviderState::snapshotFromDatauser($account), 1, 15, ['panel_type' => 'rebecca']);
    $after = core044Json(200, array_replace($account, ['data_limit' => $plan['data_limit'], 'expire' => $plan['expire']]));
    $fixture->set([$path => $before, 'PUT ' . $path => [200, '{}']]);
    $opId = str_repeat('c', 32);
    $funding = WalletRenewal::reserve($pdo, core046Actor(), $invoice, $opId, 1200, '', 'Fixture wallet renewal');
    core043Check($funding['ok'] && WalletRenewal::claim($pdo, $funding), 'Wallet renewal ready for dispatch.');
    $options = ['source' => 'wallet', 'ref' => $opId, 'op_id' => $opId, 'id_user' => '101'];
    $product = ['code_product' => 'custom_volume', 'Volume_constraint' => 1, 'Service_time' => 15];
    $result = ProviderRenewal::apply($provider, $panel, $product, $invoice['username'], $plan, $options);
    core043Check(!empty($result['pending_verification']) && WalletRenewal::result($pdo, $funding, 'pending')
        && count(core043Writes($fixture)) === 1, 'Wallet renewal kept one debit after unknown result. ' . json_encode($result));
    $pdo->prepare("UPDATE renewal_operation SET next_attempt_at=1 WHERE op_id=?")->execute([$opId]);
    $fixture->set([$path => $after]);
    $results = ReservationRecovery::renewalOpsReconcile($pdo, $provider, time());
    $row = $pdo->query("SELECT * FROM service_other WHERE id=" . (int) $funding['id'])->fetch(PDO::FETCH_ASSOC);
    $pdo->prepare("INSERT INTO cancel_service (id_invoice,id_user,username,status) VALUES (?,'101',?,'waiting')")
        ->execute([$invoice['id_invoice'], $invoice['username']]);
    $refund = $pdo->lastInsertId();
    core043Check(!WalletRenewal::recover($pdo, $row)
        && $pdo->query('SELECT status FROM service_other WHERE id=' . (int) $funding['id'])->fetchColumn() === 'pending',
        'An unrelated refund holds a verified renewal pending without financial effects.');
    $pdo->prepare("UPDATE cancel_service SET status='reject' WHERE id=?")->execute([$refund]);
    core043Check(count($results) === 1 && $results[0]['outcome'] === 'verified'
        && WalletRenewal::recover($pdo, $row) && count(core043Writes($fixture)) === 1
        && (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === 98800,
        'Cron and wallet only settle typed same-ID evidence from the original operation. ' . json_encode($results));

    $id = 9007199254741001;
    $invoice = core045Seed($pdo, $panel, $fixture, 'admin-renewal-invoice', 'admin-renew-owner', $id);
    $path = '/api/users/by-id/' . $id;
    $account = core046Live($invoice, $id, ['used_traffic' => 0]);
    $before = core044Json(200, $account);
    $after = core044Json(200, array_replace($account, ['data_limit' => 2 * RX_PF_GIB, 'expire' => null]));
    $fixture->set([$path => [$before, $before, $before, $after, $after, $after, $after], 'PUT ' . $path => $after]);
    $draft = ['adm' => '102', 'u' => $invoice['username'], 't' => 'fixture', 'm' => 'reset_all', 'mode' => 'custom'];
    $built = ['method_label' => $panel['Methodextend'], 'policy' => 'reset_all', 'q' => [
        'product' => null, 'gb' => 2, 'days' => 0, 'keep_traffic' => false, 'keep_time' => false, 'code' => 'custom_volume',
    ]];
    $result = AdministrativeSettlement::arRun($provider, $panel, $invoice, $draft, $built);
    $updated = core045Invoice($pdo, 'admin-renewal-invoice');
    core043Check($result['state'] === 'verified' && $updated['Volume'] === '2' && $updated['price_product'] === '0'
        && count(core043Writes($fixture)) === 1 && (int) $pdo->query("SELECT COUNT(*) FROM service_other WHERE type='extend_user_by_admin'")->fetchColumn() === 1,
        'Admin dispatch and history projection share the verified ID and held lease. ' . json_encode($result));

    echo "CORE-046 upstream paid and renewal recovery passed\n";
} finally {
    $fixture->stop();
}
