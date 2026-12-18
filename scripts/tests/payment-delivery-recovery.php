<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\DashboardQueue;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Orders\Checkout\Settlement as CheckoutSettlement;
use Faoxima\Orders\Discounts\SellDiscounts;
use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\PaymentBinding;
use Faoxima\Payments\Fulfillment\Recovery;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\Settlement;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Gateways\Rialit\WebhookQueue;
use Faoxima\Payments\Settlement\Confirmation;
use Faoxima\Payments\Settlement\Refunds;
use Faoxima\Wallet\Ledger\FulfillmentCredit;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function check(bool $condition, string $description): void
{
    if (!$condition) {
        throw new RuntimeException($description);
    }
}

final class FixtureConnection extends PDO
{
    public array $orderLocks = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (preg_match('/\bFROM (Payment_report|payment_fulfillment)\b.*FOR UPDATE/s', $query, $match)) {
            $this->orderLocks[] = $match[1];
        }
        return parent::prepare($query, $options);
    }
}

$pdo = new FixtureConnection(
    getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty test database is required.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
);
$pdo->exec("CREATE TABLE Payment_report (id INT UNSIGNED PRIMARY KEY, id_order VARCHAR(191) NOT NULL,
    id_user VARCHAR(30), id_invoice VARCHAR(191), payment_Status VARCHAR(30), Payment_Method VARCHAR(20),
    price INT, direct_payment_done INT NOT NULL DEFAULT 0) ENGINE=InnoDB");
$pdo->exec(str_replace('payment_binding CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,', '', Schema::tableDdl()));
$pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY,
    username VARCHAR(80), id_user VARCHAR(30), Status VARCHAR(20)) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE user (id VARCHAR(30) PRIMARY KEY, Balance BIGINT NOT NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE fixture_effects (id_order VARCHAR(191) NOT NULL, amount INT NOT NULL) ENGINE=InnoDB");
$pdo->exec("INSERT INTO Payment_report VALUES (1,'buy','101','getconfigafterpay|customer','Unpaid','rialit',1200,0),
    (2,'renew','101','getextenduser|customer%quote','Unpaid','rialit',2400,0),
    (3,'credit','101','wallet','Unpaid','rialit',700,0)");
$pdo->exec("INSERT INTO user VALUES ('101',1000)");
$queue = static fn (): array => $pdo->query('SELECT id_order FROM Payment_report WHERE ' . DashboardQueue::deliveryScope()
    . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$expectedLocks = ['Payment_report', 'payment_fulfillment'];

$event = WebhookQueue::storeWebhookEvent($pdo, 'evt:buy', 'payment.paid', 'fixture-token', 'buy', '{}');
$replay = WebhookQueue::storeWebhookEvent($pdo, 'evt:buy', 'payment.paid', 'fixture-token', 'buy', '{}');
check($event['ok'] && !$event['duplicate'] && $replay['ok'] && $replay['duplicate'], 'A gateway event is enqueued once');
check((int) $pdo->query('SELECT COUNT(*) FROM rialit_webhook_event')->fetchColumn() === 1, 'Replay adds no event row');

$paid = Confirmation::recordPaid($pdo, $pdo, 'buy');
check($paid['ok'] && $paid['transitioned'] && $queue() === ['buy'], 'Verified purchase enters the delivery queue');
$active = Claims::begin($pdo, 'buy', null);
check($active['proceed'] && $active['phase'] === 'fresh', 'One worker claims the confirmed purchase');
check(Claims::begin($pdo, 'buy', null)['result']['status'] === 'already_processing', 'A second worker cannot take the live lease');
check(Settlement::prepare($pdo, 'buy', $active['token'], ['exists' => false], ['username' => 'customer']), 'Record before and target state before provider write');
$pdo->orderLocks = [];
check(Settlement::reconcileLater($pdo, 'buy', $active['token'], 'fixture: provider accepted but response lost')['status'] === 'requires_reconciliation',
    'An uncertain delivery stays recoverable');
check($pdo->orderLocks === $expectedLocks, 'Transition and confirmation use the same lock order');
$uncertain = Store::fetch($pdo, 'buy');
$again = Confirmation::recordPaid($pdo, $pdo, 'buy');
check($again['ok'] && !$again['transitioned'] && Store::fetch($pdo, 'buy') === $uncertain && $queue() === ['buy'],
    'Duplicate confirmation preserves the active reconciliation record and queue entry');
check(Recovery::recover($pdo, 'buy')['status'] === 'busy', 'Recovery respects an active lease');

$pdo->exec("UPDATE payment_fulfillment SET lease_expires_at = 1 WHERE id_order = 'buy'");
$recovery = Recovery::recover($pdo, 'buy');
check($recovery['status'] === 'reconcile' && $recovery['token'] !== $active['token'], 'Recovery gets a new lease on the same recorded order');
check(Claims::begin($pdo, 'buy', $recovery['token'])['phase'] === 'reconcile', 'Recovered delivery starts in reconciliation mode');
check(Settlement::complete($pdo, 'buy', $active['token']) === 'not_owner', 'The expired owner cannot finish a reclaimed payment');

$result = ['invoice_id' => 'fixture-buy-invoice'];
$mutation = ['INSERT INTO fixture_effects VALUES (?,?)', ['buy', 1200]];
$invalid = ['INSERT INTO absent_fixture_table VALUES (?)', [1]];
$pdo->orderLocks = [];
check(Settlement::complete($pdo, 'buy', $recovery['token'], $result, [$mutation, $invalid]) === 'error', 'A failing write prevents settlement');
check($pdo->orderLocks === $expectedLocks, 'Completion uses the same lock order');
check((int) $pdo->query('SELECT COUNT(*) FROM fixture_effects')->fetchColumn() === 0 && $queue() === ['buy'],
    'A failed write leaves no financial effect and keeps the entry recoverable');
check(Settlement::complete($pdo, 'buy', $recovery['token'], $result, [$mutation]) === 'completed', 'Recovery finalizes the original purchase once');
check(Settlement::complete($pdo, 'buy', $recovery['token'], $result, [$mutation]) === 'already_completed', 'Retry returns the previous result');
check(Confirmation::recordPaid($pdo, $pdo, 'buy')['was_delivered'] && $queue() === []
    && (int) $pdo->query('SELECT SUM(amount) FROM fixture_effects')->fetchColumn() === 1200, 'One financial effect and no open delivery after completion');

check(Confirmation::recordPaid($pdo, $pdo, 'renew')['ok'], 'Renewal payment is acknowledged');
$renewal = Claims::begin($pdo, 'renew', null);
check($renewal['proceed'] && Settlement::manualReview($pdo, 'renew', $renewal['token'], 'fixture: renewal state ambiguous')['status'] === 'manual_review',
    'Unverifiable renewal remains in manual review');
check(Confirmation::recordPaid($pdo, $pdo, 'renew')['ok'] && Claims::begin($pdo, 'renew', null)['result']['status'] === 'manual_review'
    && $queue() === ['renew'] && (int) $pdo->query("SELECT direct_payment_done FROM Payment_report WHERE id_order = 'renew'")->fetchColumn() === 0,
    'Replay cannot deliver a renewal pending manual review');

check(Confirmation::recordPaid($pdo, $pdo, 'credit')['ok'], 'Wallet payment is acknowledged');
$wallet = Claims::begin($pdo, 'credit', null);
$pdo->orderLocks = [];
check($wallet['proceed'] && FulfillmentCredit::walletCredit($pdo, 'credit', $wallet['token'], '101', 700, 'topup_gateway', 'Fixture') === 'credited',
    'Wallet payment is credited');
check($pdo->orderLocks === $expectedLocks, 'Wallet credit uses the same lock order');
check(FulfillmentCredit::walletCredit($pdo, 'credit', $wallet['token'], '101', 700, 'topup_gateway', 'Fixture') === 'already_completed'
    && (int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === 1700
    && (int) $pdo->query('SELECT COUNT(*) FROM wallet_ledger')->fetchColumn() === 1, 'Wallet replay leaves exactly one credit');

$pdo->exec("INSERT INTO Payment_report VALUES (4,'proof','101','wallet','Unpaid','rialit',1200,0)");
$rejected = Confirmation::recordPaid($pdo, $pdo, 'proof', str_repeat('0', 64));
check($rejected === ['ok' => false, 'reason' => 'payment_binding_changed']
    && Store::fetch($pdo, 'proof') === null
    && $pdo->query("SELECT payment_Status FROM Payment_report WHERE id_order = 'proof'")->fetchColumn() === 'Unpaid',
    'A payment with stale verification evidence stays unpaid and has no fulfillment record');

$pdo->exec('ALTER TABLE Payment_report ADD COLUMN charge_bonus INT DEFAULT 0, ADD COLUMN rialit_abandoned_at INT DEFAULT 0');
$select = static fn (int $id): array => $pdo->query("SELECT * FROM Payment_report WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
check($pdo->query("SHOW FULL COLUMNS FROM payment_fulfillment LIKE 'payment_binding'")->fetch(PDO::FETCH_ASSOC)['Collation'] === 'ascii_bin'
    && Store::fetch($pdo, 'buy')['payment_binding'] === null, 'Upgrade adds a nullable binding while preserving legacy rows');
$proof = PaymentBinding::fingerprint($select(4));
check(Confirmation::recordPaid($pdo, $pdo, 'proof', $proof)['ok'] && Store::fetch($pdo, 'proof')['payment_binding'] === $proof,
    'Confirmation persists the verified binding on its fulfillment record');
$lease = Claims::begin($pdo, 'proof', null);
check($lease['proceed'] && (int) $lease['payment']['id'] === 4, 'Delivery receives the locked payment snapshot');
$pdo->exec("UPDATE Payment_report SET id_user = '202' WHERE id = 4");
check(!Settlement::prepare($pdo, 'proof', $lease['token'], null, null)
    && Settlement::complete($pdo, 'proof', $lease['token'], null, [['INSERT INTO fixture_effects VALUES (?,?)', ['proof', 1200]]]) === 'payment_binding_changed'
    && FulfillmentCredit::walletCredit($pdo, 'proof', $lease['token'], '101', 1200, 'topup_gateway', 'Fixture') === 'payment_binding_changed'
    && Refunds::paymentOnce($pdo, 'proof', '101', 1200, 'Fixture') === 'failed', 'A changed owner cannot reach a provider call, local completion, wallet credit or refund');
check(Recovery::recover($pdo, 'proof')['reason'] === 'payment_binding_changed'
    && Store::fetch($pdo, 'proof')['state'] === 'manual_review'
    && (int) $pdo->query('SELECT SUM(amount) FROM fixture_effects')->fetchColumn() === 1200, 'Recovery holds the stale claim without applying any effect');

$pdo->exec("INSERT INTO Payment_report (id,id_order,id_user,id_invoice,payment_Status,Payment_Method,price,rialit_abandoned_at,charge_bonus)
    VALUES (5,'late','101','wallet','cancelled','rialit',300,1,50), (6,'rename','101','getconfigafterpay|old-name','Unpaid','rialit',800,0,0),
    (7,'alias','101','wallet','Unpaid','rialit',600,0,0)");
$proof = PaymentBinding::fingerprint($select(5));
check(!Confirmation::recordPaid($pdo, $pdo, 'late', $proof)['ok'] && Confirmation::recordPaid($pdo, $pdo, 'late', $proof, true)['ok'],
    'Verified late payment can be recorded through the explicit late path');
$late = Claims::begin($pdo, 'late', null);
check(FulfillmentCredit::walletCredit($pdo, 'late', $late['token'], '101', 350, 'topup_gateway', 'Fixture') === 'payment_binding_changed'
    && FulfillmentCredit::walletCredit($pdo, 'late', $late['token'], '101', 300, 'topup_gateway', 'Fixture') === 'credited'
    && FulfillmentCredit::walletCredit($pdo, 'late', $late['token'], '101', 300, 'topup_gateway', 'Fixture') === 'already_completed'
    && (int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === 2000, 'Late payment credits principal once and excludes its normal top-up bonus');

$pdo->exec("INSERT INTO invoice VALUES ('purchase-invoice','old-name','101','Unpaid')");
check(Confirmation::recordPaid($pdo, $pdo, 'rename', PaymentBinding::fingerprint($select(6)))['ok'], 'Bind a purchase for the authorized rename');
$purchase = Claims::begin($pdo, 'rename', null);
check(!Settlement::renameBoundPurchase($pdo, 'rename', 'wrong-lease', 'purchase-invoice', 'old-name', 'new-name')
    && Settlement::renameBoundPurchase($pdo, 'rename', $purchase['token'], 'purchase-invoice', 'old-name', 'new-name')
    && $select(6)['id_invoice'] === 'getconfigafterpay|new-name'
    && Store::fetch($pdo, 'rename')['payment_binding'] === PaymentBinding::fingerprint($select(6))
    && Settlement::prepare($pdo, 'rename', $purchase['token'], ['exists' => false], ['username' => 'new-name'])
    && Settlement::renameBoundPurchase($pdo, 'rename', $purchase['token'], 'purchase-invoice', 'new-name', 'provider-name')
    && Claims::decode(Store::fetch($pdo, 'rename')['target_state'])['username'] === 'provider-name'
    && Settlement::complete($pdo, 'rename', $purchase['token']) === 'completed', 'Only the current lease can rename a bound purchase and complete it');

check(Confirmation::recordPaid($pdo, $pdo, 'alias', PaymentBinding::fingerprint($select(7)))['ok'], 'Bind a unique payment reference');
$pdo->exec("INSERT INTO Payment_report (id,id_order,id_user,id_invoice,payment_Status,Payment_Method,price) VALUES (8,'alias','202','wallet','Unpaid','other',600)");
check(Claims::begin($pdo, 'alias', null)['result']['reason'] === 'payment_binding_changed'
    && $select(8)['payment_Status'] === 'Unpaid', 'A second record with the same reference blocks a bound delivery');

$pdo->exec("INSERT INTO Payment_report (id,id_order,id_user,id_invoice,payment_Status,Payment_Method,price,charge_bonus)
    VALUES (9,'bonus','101','wallet','Unpaid','rialit',100,20)");
check(Confirmation::recordPaid($pdo, $pdo, 'bonus', PaymentBinding::fingerprint($select(9)))['ok'], 'Bind the configured top-up bonus');
$bonus = Claims::begin($pdo, 'bonus', null);
check(FulfillmentCredit::walletCredit($pdo, 'bonus', $bonus['token'], '101', 120, 'topup_gateway', 'Fixture') === 'credited'
    && (int) $pdo->query('SELECT Balance FROM user')->fetchColumn() === 2120, 'A verified regular top-up retains its configured bonus');

echo "Payment delivery recovery, queue, replay, rollback, and lock order passed.\n";

check(CheckoutSchema::ensureSchema($pdo), 'Could not initialize checkout schema for mixed compensation');
$pdo->exec('ALTER TABLE Payment_report ADD COLUMN dec_not_confirmed TEXT NULL');
$pdo->exec('CREATE TABLE DiscountSell (id INT AUTO_INCREMENT PRIMARY KEY, codeDiscount VARCHAR(80) UNIQUE,
    limitDiscount INT NOT NULL, usedDiscount INT NOT NULL, useuser INT NOT NULL) ENGINE=InnoDB');
$pdo->exec("CREATE TABLE Giftcodeconsumed (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(30), code VARCHAR(80),
    kind VARCHAR(10), related_order VARCHAR(80), consumed_at INT, released TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB");
$pdo->exec("INSERT INTO DiscountSell (codeDiscount, limitDiscount, usedDiscount, useuser) VALUES ('mixed-capacity',1,0,1), ('gift-free',1,0,1)");
$pdo->exec("INSERT INTO user VALUES ('303',400)");
$pdo->exec("INSERT INTO Payment_report (id,id_order,id_user,id_invoice,payment_Status,Payment_Method,price)
    VALUES (10,'mixed-failure','303','getconfigafterpay|mixed-fixture','Unpaid','rialit',600)");
$checkoutId = str_repeat('a', 32);
$pdo->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,wallet_choice,wallet_amount,external_amount,
    status,payment_order_id,meta,expires_at,created_at,updated_at) VALUES (?,'303','getconfigafterpay','getconfigafterpay|mixed-fixture',
    1000,'use',400,600,'confirmed','mixed-failure',?,?,?,?)")
    ->execute([$checkoutId, json_encode(['discount_code' => 'mixed-capacity'], JSON_THROW_ON_ERROR), time() + 600, time(), time()]);
check(Confirmation::recordPaid($pdo, $pdo, 'mixed-failure', PaymentBinding::fingerprint($select(10)))['ok'], 'Verify external share of mixed checkout');
$claim = Claims::begin($pdo, 'mixed-failure', null);
$oldToken = $claim['token'];
$balance = static fn (): int => (int) $pdo->query("SELECT Balance FROM user WHERE id = '303'")->fetchColumn();
$discountUse = static fn (): int => (int) $pdo->query("SELECT usedDiscount FROM DiscountSell WHERE codeDiscount = 'mixed-capacity'")->fetchColumn();
check(CheckoutSettlement::gateFulfillment($pdo, $select(10), $oldToken)['code'] === 'settled'
    && CheckoutSettlement::gateFulfillment($pdo, $select(10), $oldToken)['code'] === 'resumed'
    && $balance() === 0 && $discountUse() === 1, 'Mixed debit and discount reserve must each apply once');
check((SellDiscounts::discountMarkUsedAtomic($pdo, 'mixed-capacity', '304', 'sell', 'checkout:other')['reason'] ?? '') === 'capacity',
    'Another buyer cannot reserve the occupied discount');

$pdo->exec("UPDATE payment_fulfillment SET lease_expires_at = 1 WHERE id_order = 'mixed-failure'");
check(CheckoutSettlement::gateFulfillment($pdo, $select(10), $oldToken)['action'] === 'error'
    && Refunds::paymentOnce($pdo, 'mixed-failure', '303', 600, 'expired worker', null, $oldToken) === 'failed'
    && Settlement::fail($pdo, 'mixed-failure', $oldToken, 'expired worker')['status'] === 'already_processing'
    && $balance() === 0 && $discountUse() === 1, 'An expired worker cannot release funds or discount');
$replacement = Claims::begin($pdo, 'mixed-failure', null);
check($replacement['proceed'] && $replacement['token'] !== $oldToken, 'A replacement worker reclaims the same payment');
check(Settlement::fail($pdo, 'mixed-failure', $oldToken, 'replaced worker')['status'] === 'already_processing'
    && Refunds::paymentOnce($pdo, 'mixed-failure', '303', 600, 'replaced worker', null, $oldToken) === 'failed'
    && $balance() === 0 && $discountUse() === 1, 'The replaced worker cannot release the current worker’s funds or discount');

$pdo->exec("CREATE TRIGGER fixture_fail_external_refund BEFORE INSERT ON wallet_ledger FOR EACH ROW
    BEGIN IF NEW.id_order = 'mixed-failure' AND NEW.ref_table = 'Payment_report' THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture rollback after wallet restoration'; END IF; END");
try {
    check(Refunds::paymentOnce($pdo, 'mixed-failure', '303', 600, 'fixture failure', null, $replacement['token']) === 'failed'
        && $balance() === 0 && $discountUse() === 1 && (int) $select(10)['direct_payment_done'] === 0,
        'An interrupted external credit must roll back wallet restoration, discount release and claim');
} finally {
    $pdo->exec('DROP TRIGGER fixture_fail_external_refund');
}
check(Refunds::paymentOnce($pdo, 'mixed-failure', '303', 600, 'fixture retry', null, $replacement['token']) === 'refunded'
    && Refunds::paymentOnce($pdo, 'mixed-failure', '303', 600, 'fixture replay', null, $replacement['token']) === 'duplicate'
    && $balance() === 1000 && $discountUse() === 0, 'Both collected shares return together, once');
$effects = $pdo->query("SELECT direction, ref_table, amount FROM wallet_ledger WHERE id_order = 'mixed-failure' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
check(array_map(static fn (array $row): array => [$row['direction'], $row['ref_table'], (int) $row['amount']], $effects) === [
    ['debit', 'checkout_order', 400], ['credit', 'checkout_order', 400], ['credit', 'Payment_report', 600],
], 'Compensation journal did not preserve the two original funding amounts');
check(Settlement::fail($pdo, 'mixed-failure', $replacement['token'], 'fixture finished', 'refunded')['status'] === 'refunded'
    && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_order = 'mixed-failure'")->fetchColumn() === 3,
    'Finalizing the failure repeats no financial effect');

check(SellDiscounts::discountMarkUsedAtomic($pdo, 'gift-free', '303', 'sell', 'gift-order')['ok']
    && Refunds::walletChargeOnce($pdo, ['id' => '303'], 'gift-order', 'gift-invoice', 0.0, 'gift-free', 'fixture gift cancellation') === 'refunded'
    && Refunds::walletChargeOnce($pdo, ['id' => '303'], 'gift-order', 'gift-invoice', 0.0, 'gift-free', 'fixture gift replay') === 'refunded'
    && (int) $pdo->query("SELECT usedDiscount FROM DiscountSell WHERE codeDiscount = 'gift-free'")->fetchColumn() === 0
    && $balance() === 1000, 'A free entitlement releases its discount without creating cash');
echo "Mixed checkout: one 400-toman wallet reversal and one 600-toman external-share credit, atomic rollback, lease fencing, and one discount release. Free gift: no cash credit.\n";
