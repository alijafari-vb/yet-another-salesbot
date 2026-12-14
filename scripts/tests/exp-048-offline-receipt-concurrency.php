<?php

declare(strict_types=1);

use Faoxima\Payments\Fulfillment\Store;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function check048(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
    $GLOBALS['checks048']++;
}

/**
 * Test-only model of the proposed durable receipt boundary. It has no application,
 * HTTP or Telegram adapter. Only a committed claim can authorize the test counter.
 */
final class ReceiptClaimFixture
{
    public function __construct(private PDO $pdo) {}

    public function load(string $sql, array $params = []): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private function write(string $sql, array $params): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);
        return $statement->rowCount();
    }

    public function reserve(string $order, string $owner, string $proof, string $digest, array $recipients): string
    {
        return Store::tx($this->pdo, function () use ($order, $owner, $proof, $digest, $recipients): string {
            $payment = Store::lockPayment($this->pdo, $order);
            if ($payment === null || (string) $payment['id_order'] !== $order || (string) $payment['id_user'] !== $owner
                || $payment['crypto_tx_hash'] !== $proof || $payment['payment_Status'] !== 'AwaitingHash') {
                return 'unavailable';
            }
            $id = $payment['id'];
            $review = $this->load('SELECT * FROM receipt_review_fixture WHERE payment_id=? FOR UPDATE', [$id]);
            if ($review !== null) {
                return $review['proof'] === $proof && $review['digest'] === $digest ? 'existing' : 'conflict';
            }
            if ($payment['card_photo_file_id'] !== null) {
                return 'existing';
            }
            $this->write('INSERT INTO receipt_review_fixture VALUES (?, ?, ?)', [$id, $proof, $digest]);
            foreach (array_unique($recipients) as $recipient) {
                $this->write("INSERT INTO receipt_dispatch_fixture VALUES (?, ?, 'ready', NULL)", [$id, $recipient]);
            }
            return 'reserved';
        });
    }

    public function begin(int $payment, string $recipient): bool
    {
        return $this->write("UPDATE receipt_dispatch_fixture SET state='in_flight'
            WHERE payment_id=? AND recipient=? AND state='ready'", [$payment, $recipient]) === 1;
    }

    public function hold(int $payment, string $recipient): bool
    {
        return $this->write("UPDATE receipt_dispatch_fixture SET state='review'
            WHERE payment_id=? AND recipient=? AND state='in_flight'", [$payment, $recipient]) === 1;
    }

    public function accept(int $payment, string $recipient, string $message, string $file, bool $failProjection = false): bool
    {
        return Store::tx($this->pdo, function () use ($payment, $recipient, $message, $file, $failProjection): bool {
            $current = $this->load('SELECT * FROM Payment_report WHERE id=? FOR UPDATE', [$payment]);
            $review = $this->load('SELECT * FROM receipt_review_fixture WHERE payment_id=? FOR UPDATE', [$payment]);
            if ($current === null || $review === null || $current['crypto_tx_hash'] !== $review['proof']
                || $current['payment_Status'] !== 'AwaitingHash') {
                return false;
            }
            if ($this->write("UPDATE receipt_dispatch_fixture SET state='accepted', message_ref=?
                WHERE payment_id=? AND recipient=? AND state='in_flight'", [$message, $payment, $recipient]) !== 1) {
                return false;
            }
            if ($failProjection) {
                throw new RuntimeException('fixture_projection_failure');
            }
            $this->write('UPDATE Payment_report SET card_photo_file_id=? WHERE id=? AND card_photo_file_id IS NULL', [$file, $payment]);
            return true;
        });
    }

    public function callbackAllowed(int $payment, string $recipient, string $message, string $proof, bool $authorized): bool
    {
        return $authorized && $this->load("SELECT 1 FROM receipt_dispatch_fixture d
            JOIN receipt_review_fixture r ON r.payment_id=d.payment_id
            JOIN Payment_report p ON p.id=r.payment_id
            WHERE d.payment_id=? AND d.recipient=? AND d.message_ref=? AND d.state='accepted'
              AND r.proof=? AND p.crypto_tx_hash=r.proof AND p.payment_Status='AwaitingHash'",
            [$payment, $recipient, $message, $proof]) !== null;
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
if (!preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=faoxima_exp_048_offline_receipt_concurrency(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn)) {
    throw new RuntimeException('Use an empty, dedicated EXP-048 loopback test schema.');
}
$connect = static fn (): PDO => new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo = $connect();
$contender = $connect();
if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('The EXP-048 fixture requires an empty schema.');
}
$contender->exec('SET SESSION innodb_lock_wait_timeout=1');
$tables = [
    'Payment_report' => "id INT PRIMARY KEY, id_order VARCHAR(60) NOT NULL, id_user VARCHAR(30) NOT NULL,
        crypto_tx_hash VARBINARY(64) NOT NULL, payment_Status VARCHAR(24) NOT NULL, card_photo_file_id VARCHAR(60) NULL,
        KEY (id_order)",
    'receipt_review_fixture' => 'payment_id INT PRIMARY KEY, proof VARBINARY(64) NOT NULL, digest VARBINARY(64) NOT NULL',
    'receipt_dispatch_fixture' => 'payment_id INT NOT NULL, recipient VARBINARY(30) NOT NULL, state VARCHAR(20) NOT NULL,
        message_ref VARBINARY(60) NULL, PRIMARY KEY (payment_id, recipient)',
    'receipt_ledger_fixture' => 'id INT PRIMARY KEY, balance DECIMAL(20,0) NOT NULL',
];
$created = [];
$checks048 = 0;
try {
    foreach ($tables as $table => $columns) {
        $pdo->exec("CREATE TABLE `$table` ($columns) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $created[] = $table;
    }
    $proof = hash('sha256', 'fixture payment proof');
    $digest = hash('sha256', 'fixture receipt bytes');
    $seed = $pdo->prepare("INSERT INTO Payment_report VALUES (?, ?, 'owner', ?, 'AwaitingHash', NULL)");
    foreach ([1 => 'ExactOrder', 2 => 'LostAck', 3 => 'Projection', 4 => 'StaleProof'] as $id => $order) {
        $seed->execute([$id, $order, $proof]);
    }
    $pdo->exec('INSERT INTO receipt_ledger_fixture VALUES (1, 29999)');
    $ledger = $pdo->query('SELECT * FROM receipt_ledger_fixture')->fetchAll(PDO::FETCH_ASSOC);
    $first = new ReceiptClaimFixture($pdo);
    $second = new ReceiptClaimFixture($contender);
    $admins = ['admin-a', 'admin-b', 'admin-a'];

    check048($second->reserve('ExactOrder', 'someone-else', $proof, $digest, $admins) === 'unavailable', 'Foreign owner cannot create a claim');
    check048($second->reserve('ExactOrder', 'owner', 'other-proof', $digest, $admins) === 'unavailable', 'Wrong proof cannot create a claim');
    check048($second->reserve('exactorder', 'owner', $proof, $digest, $admins) === 'unavailable', 'Collation aliases do not match the exact order');
    check048($first->reserve('ExactOrder', 'owner', $proof, $digest, $admins) === 'reserved', 'First valid claim');
    check048($second->reserve('ExactOrder', 'owner', $proof, $digest, ['other-admin']) === 'existing', 'Repeat does not expand the frozen recipient set');
    check048($second->reserve('ExactOrder', 'owner', $proof, 'different-digest', $admins) === 'conflict', 'Changed receipt bytes do not replace the claim');
    check048((int) $pdo->query('SELECT COUNT(*) FROM receipt_dispatch_fixture')->fetchColumn() === 2, 'One row per distinct authorized recipient');

    $pdo->beginTransaction();
    check048($first->begin(1, 'admin-a'), 'Worker reserves the ready recipient');
    $blocked = false;
    try {
        $second->begin(1, 'admin-a');
    } catch (PDOException $error) {
        $blocked = (int) ($error->errorInfo[1] ?? 0) === 1205;
    }
    check048($blocked, 'A second database connection cannot reserve the same in-flight recipient');
    $pdo->commit();
    $sends = ['primary' => 1];
    check048(!$second->begin(1, 'admin-a'), 'Committed dispatch claim fences a later retry');
    check048(!$second->begin(1, 'other-admin'), 'An unauthorized recipient cannot dispatch');
    check048($first->accept(1, 'admin-a', 'msg-a', 'file-a'), 'Known acknowledgement and marker commit together');
    check048($second->begin(1, 'admin-b'), 'A distinct authorized recipient may dispatch independently');
    $sends['secondary'] = 1;
    check048($second->accept(1, 'admin-b', 'msg-b', 'file-b'), 'Secondary acknowledgement is recorded');
    check048($first->load('SELECT card_photo_file_id FROM Payment_report WHERE id=1')['card_photo_file_id'] === 'file-a',
        'Secondary notification does not replace the recorded file marker');
    check048($first->callbackAllowed(1, 'admin-a', 'msg-a', $proof, true), 'Exact authenticated reviewed evidence can proceed to existing settlement');
    check048(!$first->callbackAllowed(1, 'admin-a', 'msg-b', $proof, true)
        && !$first->callbackAllowed(1, 'admin-a', 'msg-a', 'old-proof', true)
        && !$first->callbackAllowed(1, 'admin-a', 'msg-a', $proof, false), 'Callback needs the exact recipient, message, proof and current role');

    foreach ([2 => 'LostAck', 3 => 'Projection', 4 => 'StaleProof'] as $id => $order) {
        check048($first->reserve($order, 'owner', $proof, $digest, ['admin-a']) === 'reserved' && $first->begin($id, 'admin-a'),
            $order . ' begins with a committed dispatch claim');
        $sends[$order] = 1;
        if ($order === 'Projection') {
            $failed = false;
            try {
                $first->accept($id, 'admin-a', 'message', 'file', failProjection: true);
            } catch (RuntimeException $error) {
                $failed = $error->getMessage() === 'fixture_projection_failure';
            }
            check048($failed && $first->load('SELECT state FROM receipt_dispatch_fixture WHERE payment_id=?', [$id])['state'] === 'in_flight',
                'Projection failure rolls back the acknowledgement');
        }
        if ($order === 'StaleProof') {
            $pdo->exec("UPDATE Payment_report SET crypto_tx_hash='new-proof' WHERE id=4");
            check048(!$first->accept($id, 'admin-a', 'message', 'file'), 'The original message cannot project onto a different proof');
        }
        check048($second->hold($id, 'admin-a') && !$first->begin($id, 'admin-a'), $order . ' is held without replay');
        check048($first->load('SELECT card_photo_file_id FROM Payment_report WHERE id=?', [$id])['card_photo_file_id'] === null
            && !$first->callbackAllowed($id, 'admin-a', 'message', $proof, true), $order . ' cannot claim receipt or settlement');
    }
    check048($pdo->query('SELECT * FROM receipt_ledger_fixture')->fetchAll(PDO::FETCH_ASSOC) === $ledger,
        'Model notification handling leaves the ledger byte-for-byte unchanged');

    $samples = [];
    for ($i = 0; $i < 25; $i++) {
        $start = hrtime(true);
        check048($second->reserve('ExactOrder', 'owner', $proof, $digest, $admins) === 'existing', 'Duplicate claim is a no-op');
        $samples[] = (hrtime(true) - $start) / 1e6;
    }
    sort($samples);
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    foreach (array_reverse($created) as $table) {
        $pdo->exec("DROP TABLE `$table`");
    }
}
check048($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture removes only its tables');
printf("EXP-048 defensive SQL model: %d assertions, %s; 25 existing-claim reads median %.3f ms; PHP %s / %s\n",
    $checks048, json_encode($sends, JSON_THROW_ON_ERROR), $samples[12], PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
