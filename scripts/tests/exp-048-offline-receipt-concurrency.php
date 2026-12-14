<?php

declare(strict_types=1);

use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Api\Handlers\CryptoReceiptUploadHandler;
use Faoxima\Api\Handlers\CryptoSubmitHashHandler;
use Faoxima\Api\Handlers\PaymentStatusHandler;
use Faoxima\Api\Runtime\Logger;
use Faoxima\Core\Cache\RedisCache;

// Actual-handler reproduction, isolated from the proposed SQL model below.
if (in_array($argv[1] ?? '', ['actual','actual-request'], true)) {
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
if (!preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=faoxima_exp_048_offline_receipt_concurrency(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn)) {
    throw new RuntimeException('Use the dedicated disposable loopback EXP-048 schema.');
}
$fixtureRoot = dirname(__DIR__, 2);
require_once $fixtureRoot . '/src/bootstrap.php';
restore_exception_handler();
define('RX_APP_RUNTIME_LOADED', true);
Logger::init(sys_get_temp_dir());
Logger::setMinLevel(Logger::CRITICAL);

final class Exp048ActualPdo extends PDO
{
    public int $reportReads = 0;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if (preg_match('/\ASELECT .*?\bFROM Payment_report\b/is', $query)) {
            $this->reportReads++;
        }
        return parent::prepare($query, $options);
    }
}

$pdo = new Exp048ActualPdo($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$tgCalls = 0;
function telegram(string $action, array $payload, string $token): array
{
    global $tgCalls;
    $dir = getenv('EXP048_TRACE_DIR');
    $worker = getenv('EXP048_WORKER');
    $mode = getenv('EXP048_TRANSPORT_MODE');
    $primary = $payload['photo'] instanceof CURLFile;
    if (!is_string($dir) || !is_dir($dir) || !preg_match('/\A[a-z0-9]+\z/', (string)$worker)
        || $action !== 'sendPhoto' || $token !== 'synthetic-only'
        || !in_array((string)$payload['chat_id'], ['999100','999101'], true)
        || (!$primary && !is_string($payload['photo'])) || $mode === 'deny') {
        throw new RuntimeException('Unexpected fixture Telegram call');
    }
    $tgCalls++;
    $record = ['worker'=>$worker, 'recipient'=>(string)$payload['chat_id'],
        'primary'=>$primary, 'call'=>$tgCalls, 'simulated_acceptance'=>true];
    if (file_put_contents($dir.'/'.$worker.'.jsonl', json_encode($record, JSON_THROW_ON_ERROR)."\n", FILE_APPEND|LOCK_EX) === false) {
        throw new RuntimeException('Trace write failed');
    }
    if ($mode === 'race' && $primary) {
        if (file_put_contents($dir.'/'.$worker.'.arrived', '1', LOCK_EX) === false) {
            throw new RuntimeException('Barrier write failed');
        }
        $deadline = hrtime(true) + 10_000_000_000;
        while (true) {
            clearstatcache();
            if (is_file($dir.'/left.arrived') && is_file($dir.'/right.arrived')) break;
            if (hrtime(true) >= $deadline) throw new RuntimeException('Actual handler barrier timed out');
            usleep(10000);
        }
    }
    if ($mode === 'lostack') {
        return ['ok'=>false, 'description'=>'synthetic acknowledgement lost'];
    }
    return ['ok'=>true,'result'=>['photo'=>[['file_id'=>'opaque-'.$worker]]]];
}

if (($argv[1] ?? '') === 'actual-request') {
    [, , $action, $order, $owner] = $argv;
    $cache = json_decode(getenv('EXP048_CACHED_REPORT') ?: 'null', true, 512, JSON_THROW_ON_ERROR);
    $redis =& RedisCache::rx_redis_state();
    $redis['resolved'] = true;
    $redis['client'] = new class($cache, RedisCache::rx_redis_key(RedisCache::rx_payment_status_cache_key($order, $owner))) {
        public function __construct(private ?array $row, private string $key) {}
        public function get(string $key): string|false
        {
            if ($key !== $this->key) {
                throw new LogicException('Expected an owner-scoped cache key.');
            }
            return $this->row === null ? false : json_encode($this->row, JSON_THROW_ON_ERROR);
        }
        public function setex(string $key, int $ttl, string $value): bool
        {
            return $key === $this->key && $ttl === 3;
        }
    };
    $APIKEY = 'synthetic-only';
    $_SERVER['REQUEST_METHOD'] = $action === 'status' ? 'GET' : 'POST';
    $_POST = ['order_id' => $order];
    $_FILES['photo'] = ['error' => UPLOAD_ERR_OK, 'size' => 68, 'tmp_name' => __FILE__, 'type' => 'image/png'];
    $class = match ($action) {
        'status' => PaymentStatusHandler::class,
        'hash' => CryptoSubmitHashHandler::class,
        'receipt' => CryptoReceiptUploadHandler::class,
    };
    $started = hrtime(true);
    register_shutdown_function(static function () use ($pdo, $started, &$tgCalls): void {
        fwrite(STDOUT, "\n" . json_encode([
            'code' => http_response_code(), 'sends' => $tgCalls, 'reads' => $pdo->reportReads,
            'ms' => (hrtime(true) - $started) / 1e6,
        ], JSON_THROW_ON_ERROR));
    });
    (new $class(['id' => $owner], ['order_id' => $order, 'hash' => hash('sha256', $order)]))->handle();
    exit;
}


function actualAssert048(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException('EXP-048 actual handler: '.$test);
}
function startActual048(string $dir, string $worker, string $mode, string $order, string $owner='42'): array
{
    $env = getenv();
    $env['EXP048_TRACE_DIR'] = $dir;
    $env['EXP048_WORKER'] = $worker;
    $env['EXP048_TRANSPORT_MODE'] = $mode;
    $env['EXP048_CACHED_REPORT'] = 'null';
    $proc = proc_open([PHP_BINARY,__FILE__,'actual-request','receipt',$order,$owner],
        [0=>['file','/dev/null','r'],1=>['file',$dir.'/'.$worker.'.out','w'],
         2=>['file',$dir.'/'.$worker.'.err','w']], $pipes, null, $env);
    if (!is_resource($proc)) throw new RuntimeException('Worker launch failed');
    return [$proc,$worker];
}
function collectActual048(string $dir, array $workers): array
{
    $results = [];
    $deadline = hrtime(true) + 20_000_000_000;
    try {
        foreach ($workers as [$proc,$worker]) {
            do {
                $state = proc_get_status($proc);
                if (!$state['running']) break;
                if (hrtime(true) >= $deadline) throw new RuntimeException('Worker timeout: '.$worker);
                usleep(10000);
            } while (true);
            if ($state['exitcode'] !== 0) {
                throw new RuntimeException('Worker failed: '.$worker.' '.substr((string)file_get_contents($dir.'/'.$worker.'.err'),0,1000));
            }
            [$body,$trace] = explode("\n",(string)file_get_contents($dir.'/'.$worker.'.out'),2);
            $result = json_decode($trace,true,512,JSON_THROW_ON_ERROR)
                + ['body'=>json_decode($body,true,512,JSON_THROW_ON_ERROR)];
            $tracePath = $dir.'/'.$worker.'.jsonl';
            $result['transport'] = is_file($tracePath)
                ? array_map(static fn(string $line): array => json_decode($line,true,512,JSON_THROW_ON_ERROR),file($tracePath,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES)) : [];
            actualAssert048($result['sends'] === count($result['transport']), 'transport trace count matches worker');
            $results[$worker] = $result;
        }
    } finally {
        foreach ($workers as [$proc,$worker]) {
            if (is_resource($proc)) {
                if (proc_get_status($proc)['running']) proc_terminate($proc);
                proc_close($proc);
            }
        }
    }
    return $results;
}
function paymentActual048(PDO $pdo,string $order): array
{
    $q=$pdo->prepare('SELECT * FROM Payment_report WHERE id_order=?');
    $q->execute([$order]);
    $row=$q->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row)) throw new RuntimeException('Missing actual fixture payment');
    return $row;
}
function withoutMarker048(array $row): array
{
    unset($row['card_photo_file_id']);
    return $row;
}
if ($pdo->query('SHOW FULL TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Actual EXP-048 fixture requires an empty schema');
}
$createdActual=[];
$dir=sys_get_temp_dir().'/exp048-'.bin2hex(random_bytes(12));
if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create private trace directory');
try {
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(16))");
$createdActual[] = 'setting';
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40))");
$createdActual[] = 'admin';
$pdo->exec("INSERT INTO admin VALUES ('999100')");
$pdo->exec("CREATE TABLE Payment_report (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), id_order VARCHAR(191),
    time VARCHAR(24), price VARCHAR(30), payment_Status VARCHAR(24), Payment_Method VARCHAR(40), id_invoice VARCHAR(200),
    crypto_currency VARCHAR(20), crypto_amount DECIMAL(30,9), crypto_wallet_to VARCHAR(255),
    crypto_tx_hash VARCHAR(100) UNIQUE, crypto_hash_at BIGINT NULL, direct_payment_done INT NULL,
    crypto_check_count INT DEFAULT 0, crypto_last_error TEXT, crypto_verification_mode VARCHAR(20),
    card_photo_file_id VARCHAR(500), source VARCHAR(12), KEY idx_pr_id_order (id_order)) ENGINE=InnoDB
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$createdActual[] = 'Payment_report';
$pdo->exec("CREATE TABLE crypto_verified_hashes (tx_hash VARCHAR(255) PRIMARY KEY)");
$createdActual[] = 'crypto_verified_hashes';
$now = time();
$seed = static function (string $order, array $overrides = []) use ($pdo, $now): array {
    $row = $overrides + ['id_order' => $order, 'id_user' => '42', 'time' => (string) ($now - 200),
        'price' => '24000', 'payment_Status' => 'Unpaid', 'Payment_Method' => 'arze digital offline',
        'id_invoice' => '', 'crypto_currency' => 'TRX', 'crypto_amount' => '0.012340000',
        'crypto_wallet_to' => 'synthetic-wallet', 'crypto_tx_hash' => null, 'crypto_hash_at' => null,
        'direct_payment_done' => null, 'crypto_check_count' => 0, 'crypto_verification_mode' => 'manual',
        'card_photo_file_id' => null, 'source' => 'miniapp'];
    $stmt = $pdo->prepare('INSERT INTO Payment_report (' . implode(',', array_keys($row)) . ') VALUES ('
        . implode(',', array_fill(0, count($row), '?')) . ')');
    $stmt->execute(array_values($row));
    return $row;
};
$await = static fn (string $id, ?int $at = null): array => [
    'payment_Status' => 'AwaitingHash', 'crypto_tx_hash' => hash('sha256', 'fixture ' . $id), 'crypto_hash_at' => $at ?? $now - 50,
];

    $pdo->exec("INSERT INTO admin VALUES ('999101')");
    $seed('race-order',$await('race-order'));
    $before=paymentActual048($pdo,'race-order');
    $hashes=$pdo->query('SELECT * FROM crypto_verified_hashes ORDER BY tx_hash')->fetchAll(PDO::FETCH_ASSOC);
    $left=startActual048($dir,'left','race','race-order');
    try {
        $right=startActual048($dir,'right','race','race-order');
    } catch (Throwable $e) {
        proc_terminate($left[0]); proc_close($left[0]); throw $e;
    }
    $race=collectActual048($dir,[$left,$right]);
    $counts=[];
    foreach ($race as $result) {
        actualAssert048($result['code']===200 && $result['sends']===2,'both current handlers return success and notify two admins');
        actualAssert048(count(array_filter($result['transport'],static fn(array $t): bool=>$t['primary']))===1,'one primary send per worker');
        foreach ($result['transport'] as $t) $counts[$t['recipient']]=($counts[$t['recipient']]??0)+1;
    }
    actualAssert048(($counts['999100']??0)===2 && ($counts['999101']??0)===2,'duplicate simulated notifications per admin');
    $after=paymentActual048($pdo,'race-order');
    actualAssert048(in_array($after['card_photo_file_id'],['opaque-left','opaque-right'],true),'CAS records one marker only');
    actualAssert048(withoutMarker048($after)===withoutMarker048($before),'race does not change other payment fields');
    $pdo->exec("DELETE FROM admin WHERE id_admin='999101'");
    $seed('lost-order',$await('lost-order'));
    $beforeLost=paymentActual048($pdo,'lost-order');
    $lost=collectActual048($dir,[startActual048($dir,'lost','lostack','lost-order')])['lost'];
    actualAssert048($lost['code']===502 && $lost['sends']===1,'lost acknowledgement yields failed response despite simulated acceptance');
    actualAssert048(paymentActual048($pdo,'lost-order')===$beforeLost,'no marker or payment change after lost acknowledgement');
    $foreign=collectActual048($dir,[startActual048($dir,'foreign','deny','lost-order','43')])['foreign'];
    actualAssert048($foreign['code']===404 && $foreign['sends']===0,'foreign owner rejected before transport');
    $retry=collectActual048($dir,[startActual048($dir,'retry','success','lost-order')])['retry'];
    actualAssert048($retry['code']===200 && $retry['sends']===1,'explicit retry sends again');
    $afterLost=paymentActual048($pdo,'lost-order');
    actualAssert048($afterLost['card_photo_file_id']==='opaque-retry' && withoutMarker048($afterLost)===withoutMarker048($beforeLost),'retry records only its marker');
    $repeat=collectActual048($dir,[startActual048($dir,'repeat','deny','lost-order')])['repeat'];
    actualAssert048($repeat['code']===409 && $repeat['sends']===0,'sequential replay rejected after marker');
    actualAssert048($pdo->query('SELECT * FROM crypto_verified_hashes ORDER BY tx_hash')->fetchAll(PDO::FETCH_ASSOC)===$hashes,'verified hash records unchanged');
    printf("EXP-048 actual vulnerable handler: concurrent HTTP %d/%d, recipients %s, lost acknowledgement HTTP %d + explicit retry HTTP %d; payment fields excluding marker and verified hashes unchanged; PHP %s / %s\n",
        $race['left']['code'],$race['right']['code'],json_encode($counts,JSON_THROW_ON_ERROR),$lost['code'],$retry['code'],PHP_VERSION,$pdo->query('SELECT VERSION()')->fetchColumn());
} finally {
    foreach (array_reverse($createdActual) as $table) $pdo->exec("DROP TABLE \x60".$table."\x60");
    foreach (glob($dir.'/*') ?: [] as $file) unlink($file);
    rmdir($dir);
}
actualAssert048($pdo->query('SHOW FULL TABLES')->fetchColumn()===false,'actual fixture cleanup');
exit;
}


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


// Run the actual handler in an isolated process after the model drops its tables.
$actualProc = proc_open([PHP_BINARY, __FILE__, 'actual'], [0=>['file','/dev/null','r'],1=>STDOUT,2=>STDERR], $actualPipes);
if (!is_resource($actualProc) || proc_close($actualProc) !== 0) {
    throw new RuntimeException('EXP-048 actual handler reproduction failed');
}
