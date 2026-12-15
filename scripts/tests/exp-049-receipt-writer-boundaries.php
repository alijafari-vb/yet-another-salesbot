<?php

declare(strict_types=1);

use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Admin\Telegram\Routing\ReceiptRejectionAndInventory;
use Faoxima\Core\Cache\RedisCache;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\WalletSchema;

$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
if (!preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=faoxima_exp_049_receipt_writer_boundaries(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn)) {
    throw new RuntimeException('Use an empty dedicated EXP-049 loopback schema.');
}
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
define('RX_APP_RUNTIME_LOADED', true);

$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Use an empty dedicated schema.');
}

$cache =& RedisCache::rx_redis_state();
$cache['resolved'] = true;
$cache['client'] = null;
$events = [];
$checks = 0;
function telegram(string $action, array $data, ...$args): array
{
    global $events;
    if (!in_array($action, ['answerCallbackQuery', 'editMessageCaption', 'editMessageText', 'editMessageReplyMarkup', 'sendmessage'], true)) {
        throw new RuntimeException('Unexpected fixture Telegram call.');
    }
    $events[] = [strtolower($action), $data];
    return ['ok' => true];
}
function sendmessage($chat, $text, ...$args): array
{
    return telegram('sendmessage', ['chat_id' => $chat, 'text' => $text]);
}
function Editmessagetext($chat, $message, $text, ...$args): array
{
    return telegram('editMessageText', ['chat_id' => $chat, 'message_id' => $message, 'text' => $text]);
}
function assert049(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
    $GLOBALS['checks']++;
}

$pdo->exec("CREATE TABLE user (id VARCHAR(30) PRIMARY KEY, Balance BIGINT NOT NULL, username VARCHAR(40),
    step VARCHAR(80) NOT NULL DEFAULT 'home', Processing_value_four TEXT NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(30) PRIMARY KEY, rule VARCHAR(40) NOT NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(16))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("INSERT INTO user (id,Balance,username) VALUES ('42',1000,'owner'),('43',2000,'other'),
    ('101',0,'operator'),('102',0,'second'),('103',0,'reader')");
$pdo->exec("INSERT INTO admin VALUES ('101','administrator'),('102','Seller'),('103','viewer')");
$pdo->exec("CREATE TABLE Payment_report (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_order VARCHAR(191) COLLATE utf8mb4_unicode_ci, id_user VARCHAR(30),
    price VARCHAR(30), time VARCHAR(24), payment_Status VARCHAR(24), Payment_Method VARCHAR(40), source VARCHAR(12),
    id_invoice VARCHAR(200), crypto_currency VARCHAR(20), crypto_network VARCHAR(20), crypto_amount DECIMAL(30,9),
    crypto_wallet_to VARCHAR(120), crypto_tx_hash VARCHAR(100) UNIQUE, crypto_hash_at BIGINT NULL,
    crypto_verification_mode VARCHAR(20), crypto_last_error TEXT, crypto_check_count INT DEFAULT 0, direct_payment_done INT NULL,
    card_photo_file_id VARCHAR(500), at_updated VARCHAR(24), dec_not_confirmed TEXT, KEY idx_pr_id_order (id_order)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec(Schema::tableDdl());
$pdo->exec(WalletSchema::walletDefinition()['table']);
$pdo->exec("ALTER TABLE wallet_ledger ADD CONSTRAINT fixture_amount CHECK (amount <> 14000)");
$pdo->exec("CREATE TABLE crypto_verified_hashes (tx_hash VARCHAR(255) PRIMARY KEY, currency VARCHAR(20),
    network VARCHAR(20), wallet_to VARCHAR(255), sender_address VARCHAR(255), amount_coin DECIMAL(30,9), amount_irr BIGINT,
    order_id VARCHAR(64), user_id VARCHAR(40), verification_source VARCHAR(40)) ENGINE=InnoDB");

$now = time();
$seed = static function (string $order, array $extra = []) use ($pdo, $now): array {
    $values = $extra + ['id_order' => $order, 'id_user' => '42', 'price' => '12000', 'time' => (string) ($now - 100),
        'payment_Status' => 'AwaitingHash', 'Payment_Method' => ManualCrypto::METHOD, 'source' => 'miniapp',
        'id_invoice' => '0|0', 'crypto_currency' => 'TRX', 'crypto_network' => 'TRON', 'crypto_amount' => '0.012340000',
        'crypto_wallet_to' => 'fixture-wallet', 'crypto_tx_hash' => hash('sha256', $order), 'crypto_hash_at' => $now - 50,
        'crypto_verification_mode' => 'manual', 'card_photo_file_id' => 'photo-' . $order];
    $pdo->prepare('INSERT INTO Payment_report (' . implode(',', array_keys($values)) . ') VALUES ('
        . implode(',', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
    return $values;
};
$row = static function (string $order) use ($pdo): array {
    $statement = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order=?');
    $statement->execute([$order]);
    return $statement->fetch(PDO::FETCH_ASSOC);
};
$state = static function () use ($pdo): array {
    return [
        $pdo->query("SELECT id,Balance FROM user ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query("SELECT id_user,direction,amount,balance_after,category,id_order FROM wallet_ledger ORDER BY id")->fetchAll(PDO::FETCH_ASSOC),
        $pdo->query("SELECT tx_hash,order_id,user_id,amount_irr FROM crypto_verified_hashes ORDER BY tx_hash")->fetchAll(PDO::FETCH_ASSOC),
    ];
};
$dispatch = static function (string $actor, ?string $data, array $message, string $text = '') use ($pdo): void {
    $statement = $pdo->prepare('SELECT * FROM user WHERE id=?');
    $statement->execute([$actor]);
    $user = $statement->fetch(PDO::FETCH_ASSOC);
    $statement = $pdo->prepare('SELECT rule FROM admin WHERE id_admin=?');
    $statement->execute([$actor]);
    $role = $statement->fetchColumn();
    $route = false;
    $action = null;
    $update = $data === null ? ['message' => $message + ['chat' => ['id' => $actor], 'from' => ['id' => $actor]]]
        : ['callback_query' => ['from' => ['id' => $actor], 'message' => $message + ['chat' => ['id' => $actor]], 'data' => $data]];
    ReceiptRejectionAndInventory::handle($action, TelegramAccess::forSender($actor, ['101','102','103']), $route,
        ['rule' => $role], [], $data === null ? null : 'fixture-callback', $data, $actor, [], $message['message_id'],
        null, ['Channel_Report' => ''], $text, '', $update, $user, 'fixture');
};
$receiptMessage = static fn (string $order, int $id = 100): array => ['message_id' => $id,
    'photo' => [['file_id' => 'photo-' . $order]], 'caption' => 'Receipt ' . $order];
$start = hrtime(true);
$seed('manualwallet');
$before = $state();
$receipt = $receiptMessage('manualwallet');
$dispatch('101', 'confirmcryptomanual_manualwallet', $receipt);
assert049($events[array_key_last($events) - 1][0] === 'editmessagecaption', 'The existing photo stays bound to its approval menu');
$dispatch('101', 'cmauto_manualwallet', ['message_id' => 101]);
assert049($state() === $before && $row('manualwallet')['payment_Status'] === 'AwaitingHash', 'A different message cannot finalize a receipt');
$dispatch('102', 'rejectcryptomanual_manualwallet', $receiptMessage('manualwallet', 120));
$dispatch('101', 'cmmanual_manualwallet', $receipt);
$dispatch('101', null, ['message_id' => 105], '۱۳۵۰۰');
assert049($state() === $before, 'Invalid amount leaves the authorized draft available');
$dispatch('101', null, ['message_id' => 106], '13500');
$paid = $state();
assert049($row('manualwallet')['payment_Status'] === 'paid' && (int) $row('manualwallet')['price'] === 13500
    && (int) array_column($paid[0], 'Balance', 'id')['42'] === 14500 && count($paid[1]) === 1 && count($paid[2]) === 1,
    'One existing owner receives one exact wallet ledger entry and one proof');
$dispatch('102', null, ['message_id' => 125], 'late review decision');
$dispatch('101', 'cmauto_manualwallet', $receipt);
assert049($state() === $paid && $row('manualwallet')['payment_Status'] === 'paid', 'A stale competing review and repeat leave settlement intact');

$seed('rejected');
$dispatch('101', 'rejectcryptomanual_rejected', $receiptMessage('rejected', 200));
$dispatch('101', null, ['message_id' => 201], 'receipt does not match');
assert049($row('rejected')['payment_Status'] === 'reject' && $row('rejected')['dec_not_confirmed'] === 'receipt does not match'
    && $state() === $paid, 'Valid rejection records the reason without financial effects');

$seed('reviewrole');
$dispatch('102', 'confirmcryptomanual_reviewrole', $receiptMessage('reviewrole'));
$dispatch('102', 'cmmanual_reviewrole', $receiptMessage('reviewrole'));
$pdo->exec("UPDATE admin SET rule='viewer' WHERE id_admin='102'");
$dispatch('102', null, ['message_id' => 130], '15000');
assert049($row('reviewrole')['payment_Status'] === 'AwaitingHash' && $state() === $paid, 'Text input revalidates the current admin role');
$pdo->exec("UPDATE admin SET rule='Seller' WHERE id_admin='102'");

$seed('changedproof');
$dispatch('101', 'rejectcryptomanual_changedproof', $receiptMessage('changedproof', 300));
$pdo->exec("UPDATE Payment_report SET card_photo_file_id='new-proof' WHERE id_order='changedproof'");
$dispatch('101', null, ['message_id' => 301], 'obsolete decision');
assert049($row('changedproof')['payment_Status'] === 'AwaitingHash' && $state() === $paid, 'A changed proof blocks a stale text decision');
$dispatch('101', 'confirmcryptomanual_changedproof', $receiptMessage('changedproof', 300));
$dispatch('101', 'cmauto_changedproof', $receiptMessage('changedproof', 300));
assert049($state() === $paid, 'The initial notification must contain the currently recorded receipt file');

$seed('changedowner');
$dispatch('101', 'confirmcryptomanual_changedowner', $receiptMessage('changedowner', 350));
$dispatch('101', 'cmauto_changedowner', ['message_id' => 350, 'chat' => ['id' => '103']]);
assert049($state() === $paid && $row('changedowner')['payment_Status'] === 'AwaitingHash', 'A different chat cannot use the review');
$pdo->exec("UPDATE Payment_report SET id_user='43' WHERE id_order='changedowner'");
$dispatch('101', 'cmauto_changedowner', $receiptMessage('changedowner', 350));
assert049($state() === $paid && $row('changedowner')['id_user'] === '43', 'A live owner change holds the original approval');

$seed('rollback');
$dispatch('101', 'confirmcryptomanual_rollback', $receiptMessage('rollback', 400));
$dispatch('101', 'cmmanual_rollback', $receiptMessage('rollback', 400));
$dispatch('101', null, ['message_id' => 401], '14000');
assert049($row('rollback')['payment_Status'] === 'AwaitingHash' && $state() === $paid,
    'Native ledger constraint rolls back wallet, hash evidence and payment status');

$seed('hold', ['id_invoice' => 'getextenduser|service-fixture']);
$id = $row('hold')['id'];
$pdo->prepare("INSERT INTO payment_fulfillment (id_order,payment_report_id,operation_type,state,created_at,updated_at)
    VALUES ('hold',?,'getextenduser','manual_review',?,?)")->execute([$id, $now, $now]);
$dispatch('101', 'confirmcryptomanual_hold', $receiptMessage('hold', 500));
$dispatch('101', 'cmauto_hold', $receiptMessage('hold', 500));
assert049($row('hold')['payment_Status'] === 'AwaitingHash' && $state() === $paid, 'An existing uncertain service operation stops manual finalization');

$seed('missingtarget', ['id_invoice' => 'getextenduser|']);
$dispatch('101', 'confirmcryptomanual_missingtarget', $receiptMessage('missingtarget', 510));
$dispatch('101', 'cmauto_missingtarget', $receiptMessage('missingtarget', 510));
assert049($row('missingtarget')['payment_Status'] === 'AwaitingHash' && $state() === $paid, 'Incomplete service target never falls back to wallet credit');

$legacy = $seed('legacy', ['source' => 'telegram', 'card_photo_file_id' => null]);
$dispatch('101', 'confirmcryptomanual_legacy', ['message_id' => 600, 'text' => 'Receipt legacy ' . $legacy['crypto_tx_hash']]);
$dispatch('101', 'cmauto_legacy', ['message_id' => 600]);
assert049($row('legacy')['payment_Status'] === 'paid' && count($state()[1]) === 2, 'The existing Telegram text receipt path retains one credit');

$recheck = $seed('recheck', ['source' => null, 'Payment_Method' => 'manual crypto recheck', 'payment_Status' => 'ManualPending', 'card_photo_file_id' => null]);
$beforeRecheck = $state();
$msg = ['message_id' => 700, 'text' => 'Receipt recheck ' . $recheck['crypto_tx_hash']];
$dispatch('101', 'confirmcryptomanual_recheck', $msg);
$dispatch('101', 'cmauto_recheck', $msg);
assert049($row('recheck')['payment_Status'] === 'ManualPending' && $state() === $beforeRecheck, 'Recheck does not acquire a new credit authority');
$dispatch('101', 'rejectcryptomanual_recheck', $msg);
$dispatch('101', null, ['message_id' => 701], 'review closed');
assert049($row('recheck')['payment_Status'] === 'reject' && $state() === $beforeRecheck, 'The existing manual recheck can still be rejected');

printf("EXP-049 defensive writer controls: %d assertions, %.2f ms, PHP %s / %s\n", $checks, (hrtime(true) - $start) / 1e6,
    PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
