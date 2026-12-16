<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\DashboardQueue;
use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Recovery;
use Faoxima\Payments\Fulfillment\Settlement;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Gateways\Rialit\WebhookQueue;
use Faoxima\Payments\Settlement\Confirmation;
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
$pdo->exec("CREATE TABLE Payment_report (id INT UNSIGNED PRIMARY KEY, id_order VARCHAR(191) NOT NULL UNIQUE,
    id_user VARCHAR(30), id_invoice VARCHAR(191), payment_Status VARCHAR(30), Payment_Method VARCHAR(20),
    price INT, direct_payment_done INT NOT NULL DEFAULT 0) ENGINE=InnoDB");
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

echo "Payment delivery recovery, queue, replay, rollback, and lock order passed.\n";
