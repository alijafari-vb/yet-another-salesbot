<?php

declare(strict_types=1);

use Faoxima\Payments\Receipts\DepositMatching;
use Faoxima\Payments\Receipts\ReceiptOrders;
use Faoxima\Payments\Receipts\Settings;

// One identification amount makes the last available reservation deterministic.
define('RX_SBV_FEE_MIN', 1);
define('RX_SBV_FEE_MAX', 1);
require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkCardHold(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable card fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("CREATE TABLE Payment_report (id INT AUTO_INCREMENT PRIMARY KEY, id_order VARCHAR(191) UNIQUE,
    id_user VARCHAR(64), id_invoice VARCHAR(191), payment_Status VARCHAR(30), Payment_Method VARCHAR(20),
    direct_payment_done INT DEFAULT 0, dec_not_confirmed TEXT NULL, source VARCHAR(20) DEFAULT 'fixture',
    report_message_id INT DEFAULT 0, private_receipt_targets TEXT NULL) ENGINE=InnoDB
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
checkCardHold(Settings::ensureSchema($pdo), 'Could not initialize receipt verification schema');
$report = $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,id_invoice,payment_Status,Payment_Method)
    VALUES (?,?,'cart-fixture','Unpaid','cart to cart')");
$reserve = static fn (string $order, string $user, int $principal): array => ReceiptOrders::prepare($pdo, $order, $user, $principal);
$slot = static function (int $rial) use ($pdo): array {
    $read = $pdo->prepare('SELECT id_order, reusable_after FROM card_sms_amount WHERE scope = ? AND payable_rial = ?');
    $read->execute([RX_SBV_SCOPE, $rial]);
    return $read->fetch(PDO::FETCH_ASSOC) ?: [];
};

$first = $reserve('card-first', 'fixture-a', 50000);
checkCardHold($first['ok'], 'Could not reserve the first card amount');
$report->execute(['card-first', 'fixture-a']);
$amount = $first['payment']['payable_rial'];
checkCardHold((ReceiptOrders::findReusable($pdo, 'fixture-a', 'cart-fixture', 50000)['id_order'] ?? '') === 'card-first'
    && $reserve('card-first', 'fixture-a', 50000)['reason'] === 'active_exists'
    && $reserve('card-second', 'fixture-b', 50000)['reason'] === 'exhausted', 'The last card amount was duplicated');
checkCardHold($reserve('card-first', 'fixture-b', 60000)['reason'] === 'db_error'
    && $slot(600010) === [], 'Failed order insert left an orphan amount reservation');

$expire = static fn (): ?string => DepositMatching::tx($pdo,
    static fn (PDO $pdo): ?string => ReceiptOrders::cancelGuard($pdo, $pdo, 'card-first', 'timeout', 'expire'));
checkCardHold($expire() === 'verify_window_active' && $slot($amount)['reusable_after'] === null,
    'Timeout released an active amount');
$pdo->prepare('UPDATE card_sms_payment SET expires_at = ? WHERE id_order = ?')->execute([time() - RX_SBV_EXPIRE_GRACE, 'card-first']);
checkCardHold($expire() === null, 'The due amount did not enter cooldown');
$released = $slot($amount);
checkCardHold((int) $released['reusable_after'] >= time() + RX_SBV_REUSE_COOLDOWN - 1
    && $expire() === 'verify_locked' && $slot($amount) === $released
    && $reserve('card-second', 'fixture-b', 50000)['reason'] === 'exhausted', 'Replay changed the cooldown or reused the amount too soon');
ReceiptOrders::abandon($pdo, 'card-first');
checkCardHold($slot($amount) === $released, 'Abandon replay changed a closed amount');

$pdo->prepare('UPDATE card_sms_amount SET reusable_after = ? WHERE scope = ? AND payable_rial = ?')
    ->execute([time(), RX_SBV_SCOPE, $amount]);
checkCardHold($reserve('card-second', 'fixture-b', 50000)['ok'], 'Amount could not be reused after the cooldown');
$report->execute(['card-second', 'fixture-b']);
ReceiptOrders::abandon($pdo, 'card-first');
checkCardHold($slot($amount) === ['id_order' => 'card-second', 'reusable_after' => null], 'Stale release reopened a reassigned amount');

$pdo->exec("UPDATE card_sms_payment SET state = 'matched', deposit_id = 123 WHERE id_order = 'card-second'");
ReceiptOrders::abandon($pdo, 'card-second');
checkCardHold($slot($amount) === ['id_order' => 'card-second', 'reusable_after' => null]
    && ReceiptOrders::get($pdo, 'card-second')['state'] === 'matched'
    && $reserve('card-third', 'fixture-c', 50000)['reason'] === 'exhausted', 'Abandon released a matched receipt reservation');

$unused = $reserve('card-unused', 'fixture-c', 70000);
checkCardHold($unused['ok'], 'Could not reserve the unused payment');
ReceiptOrders::abandon($pdo, 'card-unused');
$unusedSlot = $slot($unused['payment']['payable_rial']);
ReceiptOrders::abandon($pdo, 'card-unused');
checkCardHold(ReceiptOrders::get($pdo, 'card-unused')['state'] === 'void'
    && $unusedSlot['reusable_after'] !== null && $slot($unused['payment']['payable_rial']) === $unusedSlot,
    'Abandon must release an unused payment exactly once');
echo "Card identification amount: one active hold, failed-order rollback, expiry cooldown, safe reuse, and no release after stale or matched replay.\n";
