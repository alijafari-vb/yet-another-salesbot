<?php

declare(strict_types=1);

use Faoxima\Api\Handlers\CryptoCancelInvoiceHandler;
use Faoxima\Api\Handlers\CryptoReceiptUploadHandler;
use Faoxima\Api\Handlers\CryptoSubmitHashHandler;
use Faoxima\Api\Handlers\PaymentStatusHandler;
use Faoxima\Api\Runtime\Logger;
use Faoxima\Core\Cache\RedisCache;
use Faoxima\Payments\Fulfillment\Schema;

$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
if (!preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=faoxima_exp_047_crypto_resume_contract(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn)) {
    throw new RuntimeException('Use the dedicated disposable loopback EXP-047 schema.');
}
$fixtureRoot = getenv('EXP047_CODE_ROOT') ?: dirname(__DIR__, 2);
require_once $fixtureRoot . '/src/bootstrap.php';
restore_exception_handler();
define('RX_APP_RUNTIME_LOADED', true);
Logger::init(sys_get_temp_dir());
Logger::setMinLevel(Logger::CRITICAL);

final class Exp047Pdo extends PDO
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

$pdo = new Exp047Pdo($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
$tgCalls = 0;
function telegram(string $action, array $payload, string $token): array
{
    global $tgCalls;
    if (getenv('EXP047_EXPECT_SEND') !== '1' || $action !== 'sendPhoto'
        || $token !== 'synthetic-only' || $payload['chat_id'] !== '999100'
        || !$payload['photo'] instanceof CURLFile) {
        throw new RuntimeException('Unexpected fixture Telegram call.');
    }
    $tgCalls++;
    return ['ok' => true, 'result' => ['photo' => [['file_id' => 'opaque-fixture-file-id']]]];
}

if (($argv[1] ?? '') === 'request') {
    [, , $action, $order, $owner] = $argv;
    $cache = json_decode(getenv('EXP047_CACHED_REPORT') ?: 'null', true, 512, JSON_THROW_ON_ERROR);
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
        'cancel' => CryptoCancelInvoiceHandler::class,
    };
    $started = hrtime(true);
    register_shutdown_function(static function () use ($pdo, $started, &$tgCalls): void {
        fwrite(STDOUT, "\n" . json_encode([
            'code' => http_response_code(), 'sends' => $tgCalls, 'reads' => $pdo->reportReads,
            'ms' => (hrtime(true) - $started) / 1e6,
        ], JSON_THROW_ON_ERROR));
    });
    (new $class(['id' => $owner], ['order_id' => $order, 'hash' => hash('sha256', $order)]))->handle();
    return;
}

$checks = 0;
function verify047(bool $valid, string $message): void
{
    global $checks;
    $checks++;
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(16))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40))");
$pdo->exec("INSERT INTO admin VALUES ('999100')");
$pdo->exec("CREATE TABLE Payment_report (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), id_order VARCHAR(191),
    time VARCHAR(24), price VARCHAR(30), payment_Status VARCHAR(24), Payment_Method VARCHAR(40), id_invoice VARCHAR(200),
    crypto_currency VARCHAR(20), crypto_amount DECIMAL(30,9), crypto_wallet_to VARCHAR(255),
    crypto_tx_hash VARCHAR(100) UNIQUE, crypto_hash_at BIGINT NULL, direct_payment_done INT NULL,
    crypto_check_count INT DEFAULT 0, crypto_last_error TEXT, crypto_verification_mode VARCHAR(20),
    card_photo_file_id VARCHAR(500), source VARCHAR(12), atlaspay_order_id VARCHAR(40),
    tonpay_gateway_mode VARCHAR(20), atlaspay_gateway_mode VARCHAR(20), KEY idx_pr_id_order (id_order)) ENGINE=InnoDB
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE crypto_verified_hashes (tx_hash VARCHAR(255) PRIMARY KEY)");
$pdo->exec(Schema::tableDdl());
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
$request = static function (string $action, string $order, string $owner = '42', ?array $cache = null, bool $send = false): array {
    putenv('EXP047_CACHED_REPORT=' . json_encode($cache, JSON_THROW_ON_ERROR));
    putenv('EXP047_EXPECT_SEND=' . ($send ? '1' : '0'));
    $proc = proc_open([PHP_BINARY, __FILE__, 'request', $action, $order, $owner], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Unable to start a native handler fixture.');
    }
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0) {
        throw new RuntimeException('Fixture handler failed: ' . $action . '/' . $order);
    }
    [$body, $trace] = explode("\n", $output, 2);
    return json_decode($trace, true, 512, JSON_THROW_ON_ERROR) + ['body' => json_decode($body, true, 512, JSON_THROW_ON_ERROR)];
};
$resume = static fn (array $out): ?array => $out['body']['obj']['crypto_resume_v1'] ?? null;

$stale = $seed('benchmark', $await('benchmark'));
$pdo->exec("UPDATE Payment_report SET card_photo_file_id='prior-receipt' WHERE id_order='benchmark'");
$baseline = ($argv[1] ?? '') === 'baseline';
$samples = [];
for ($i = 0; $i < 25; $i++) {
    $out = $request('status', 'benchmark', cache: $stale);
    verify047($out['code'] === 200 && $out['sends'] === 0, 'Status must perform no Telegram call');
    $samples[] = $out['ms'];
}
sort($samples);
$encoded = strlen(json_encode($out['body'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
$benchmark = sprintf("EXP-047 %s cached status fixture: 25 samples, median %.3f ms, %d payment-row reads/request, %d JSON bytes\n",
    $baseline ? 'baseline' : 'candidate', $samples[12], $out['reads'], $encoded);
if ($baseline) {
    verify047($resume($out) === null && $out['reads'] === 0, 'Baseline trusts the stale cached row and supplies no continuation');
    echo $benchmark;
    exit;
}
verify047($out['reads'] === 1 && $resume($out)['receipt_received'] && !$resume($out)['can_upload_receipt'],
    'An owned stale pre-receipt snapshot does not override the persisted marker');
verify047(!str_contains(json_encode($out['body'], JSON_THROW_ON_ERROR), 'prior-receipt'), 'Receipt storage identifier is not exposed');
verify047($request('status', 'benchmark', '43', $stale)['code'] === 404, 'Foreign cache row cannot disclose an invoice');
verify047($request('status', 'BENCHMARK')['code'] === 404, 'A collation alias is not an exact reference');
$pdo->exec("UPDATE Payment_report SET payment_Status='paid' WHERE id_order='benchmark'");
$settled = $request('status', 'benchmark', cache: $stale);
verify047($settled['body']['obj']['payment_status'] === 'paid' && !$resume($settled)['can_upload_receipt'],
    'A stale AwaitingHash cache entry cannot undo a terminal payment status');

$seed('manual-flow', ['id_invoice' => 'getconfigafterpay|fixture']);
$first = $request('status', 'manual-flow');
verify047($first['body']['obj']['flow'] === 'direct_buy' && $first['body']['obj']['amount'] === 24000
    && $first['body']['obj']['crypto_amount'] === '0.012340000' && $resume($first)['can_submit_hash'],
    'A newly issued payment with a NULL delivery flag retains the base fields and permits hash');
verify047($request('hash', 'manual-flow', '43')['code'] === 404, 'Foreign hash submission is rejected');
$hash = $request('hash', 'manual-flow');
verify047($hash['code'] === 200 && $hash['body']['obj']['kind'] === 'hash_submitted_receipt_required', 'Real hash handler stores its reservation and requires a receipt');
$checked = $request('status', 'manual-flow');
verify047($resume($checked)['can_upload_receipt'] && !$resume($checked)['receipt_received'], 'Manual receipt is eligible only after recorded hash');
verify047(!str_contains(json_encode($checked['body'], JSON_THROW_ON_ERROR), $hash['body']['obj']['hash']), 'Status does not expose the transaction hash');
verify047($request('receipt', 'manual-flow', '43')['code'] === 404, 'Foreign receipt submission is rejected');
$receipt = $request('receipt', 'manual-flow', send: true);
verify047($receipt['code'] === 200 && $receipt['sends'] === 1, 'Real PHP handler uses the existing receipt path and records one simulated send');
verify047($resume($request('status', 'manual-flow'))['receipt_received'], 'Receipt can be read immediately without a cached pending state');
verify047($resume($request('status', 'manual-flow'))['receipt_confirmation'] === 'recorded'
    && $request('cancel', 'manual-flow')['code'] === 409, 'Recorded receipt is not a cancellable invoice');
verify047($request('receipt', 'manual-flow')['code'] === 409 && $request('hash', 'manual-flow')['code'] === 409,
    'The recorded receipt prevents sequential re-submission and replacement of its hash');

$seed('automatic-renewal', ['id_invoice' => 'getextenduser|fixture', 'crypto_verification_mode' => 'automated']);
$hash = $request('hash', 'automatic-renewal');
verify047($hash['code'] === 200 && $hash['body']['obj']['kind'] === 'hash_submitted', 'Automated hash acknowledgement is unchanged');
$status = $request('status', 'automatic-renewal');
verify047($status['body']['obj']['flow'] === 'pending_action' && $resume($status)['can_submit_hash']
    && !$resume($status)['can_upload_receipt'] && $request('receipt', 'automatic-renewal')['code'] === 422,
    'Automatic renewal uses the existing hash window and no manual receipt');
verify047($request('cancel', 'automatic-renewal')['code'] === 409, 'A submitted hash stays available for reconciliation');
$seed('fresh-cancel');
verify047($resume($request('status', 'fresh-cancel'))['can_cancel'] && $request('cancel', 'fresh-cancel', '43')['code'] === 404,
    'Only the owner can cancel an untouched invoice');
verify047($request('cancel', 'FRESH-CANCEL')['code'] === 404 && $request('cancel', 'fresh-cancel')['body']['obj']['kind'] === 'cancelled'
    && $request('cancel', 'fresh-cancel')['body']['obj']['kind'] === 'already_finalized', 'Cancellation targets the exact order and remains replay-safe');
$seed('existing-operation');
$pdo->exec("INSERT INTO payment_fulfillment (id_order, operation_type, state, created_at, updated_at)
    VALUES ('existing-operation', 'getextenduser', 'manual_review', 1, 1)");
$held = $resume($request('status', 'existing-operation'));
verify047(!$held['can_cancel'] && !$held['can_submit_hash'] && $request('cancel', 'existing-operation')['code'] === 409
    && $request('hash', 'existing-operation')['code'] === 409, 'An installed prior operation suppresses new intents in status and both writers');
$seed('legacy-manual', ['crypto_currency' => 'USDT_BEP20', 'crypto_verification_mode' => null,
    'time' => (string) ($now - 15000)] + $await('legacy-manual', $now - 14500));
verify047($resume($request('status', 'legacy-manual'))['can_upload_receipt'],
    'Legacy manual identification keeps its existing open receipt window after hash expiry applicable to automated payments');

foreach ([
    'unpaid-aged' => ['time' => (string) ($now - 15000)],
    'future' => ['time' => (string) ($now + 200)],
    'paid' => ['payment_Status' => 'paid'],
    'refunded' => ['payment_Status' => 'refunded'],
    'expired' => ['payment_Status' => 'expire'],
    'cancelled' => ['payment_Status' => 'cancelled'],
    'review' => ['payment_Status' => 'manual_review'],
    'done' => ['direct_payment_done' => 1],
    'bad-mode' => ['crypto_verification_mode' => 'unknown'],
    'no-currency' => ['crypto_currency' => null] + $await('no-currency'),
    'no-wallet' => ['crypto_wallet_to' => null] + $await('no-wallet'),
    'no-amount' => ['crypto_amount' => null],
    'no-hash' => ['payment_Status' => 'AwaitingHash', 'crypto_hash_at' => $now - 30],
    'malformed-hash' => ['crypto_tx_hash' => 'text ' . hash('sha256', 'malformed')] + $await('malformed-hash'),
    'no-time' => ['crypto_hash_at' => null] + $await('no-time'),
    'impossible-hash-time' => $await('impossible-hash-time', $now - 500),
    'stale-auto' => ['crypto_verification_mode' => 'automated', 'time' => (string) ($now - 2500)] + $await('stale-auto', $now - 2000),
] as $label => $row) {
    $seed($label, $row);
    $view = $resume($request('status', $label));
    verify047($view !== null && !$view['can_submit_hash'] && !$view['can_upload_receipt'], $label . ' has no continuation authority');
    verify047($request('hash', $label)['code'] === 409 && in_array($request('receipt', $label)['code'], [409, 422], true),
        $label . ' cannot invoke the existing hash or receipt action');
}
$seed('foreign-source', ['source' => 'telegram'] + $await('foreign-source'));
$status = $request('status', 'foreign-source');
verify047($status['body']['obj']['read_only'] && $resume($status) === null
    && $request('receipt', 'foreign-source')['code'] === 404, 'Telegram-origin invoice remains read-only in Mini App');
$seed('duplicate');
$seed('duplicate', ['id_user' => '43']);
verify047($request('status', 'duplicate')['code'] === 404 && $request('hash', 'duplicate')['code'] === 404
    && $request('receipt', 'duplicate')['code'] === 404, 'An ambiguous historical reference authorizes no action');
$old = $seed('other-method', ['Payment_Method' => 'plisio']);
$payment = $request('status', 'other-method', cache: $old);
verify047($payment['code'] === 200 && $payment['reads'] === 0 && $resume($payment) === null, 'Other methods keep the owned cache path and legacy fields');
echo $benchmark;
printf("EXP-047 native handlers: %d assertions passed on PHP %s / %s\n", $checks, PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
