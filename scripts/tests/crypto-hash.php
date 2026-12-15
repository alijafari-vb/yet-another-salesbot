<?php

declare(strict_types=1);

use Faoxima\Cron\Services\CryptoCheck;
use Faoxima\Payments\Crypto\Bep20Hash;
use Faoxima\Payments\Crypto\ChainAmount;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Settlement\Confirmation;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
define('RX_CRON_INIT_LOADED', true);
define('REFACTORED_LEGACY_ROOT', dirname(__DIR__, 2));
date_default_timezone_set('Asia/Tehran');

function checkHash(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function sendmessage(...$args): array
{
    return ['ok' => true];
}
function Editmessagetext(...$args): array
{
    return ['ok' => true];
}
function rx_log_event($event, $message, ...$args): void
{
    error_log($event . ' ' . $message);
}
final class HashFixtureRates
{
    public static function requireTronRates(array $keys): array
    {
        return ['USD'=>100000, 'TRX'=>25000];
    }
}

$tx = str_repeat('c', 64);
$to = 'TJRabPrwbZy45sbavfcjinPJC18kjpRTv8';
$now = time();
$attached = ['payment_Status' => 'AwaitingHash', 'crypto_currency' => 'TRX',
    'time' => (string) ($now - ManualCrypto::HASH_TTL - 60), 'crypto_hash_at' => $now - ManualCrypto::HASH_TTL];
checkHash(ManualCrypto::crypto_hash_can_submit($attached, $now), 'The automated replacement window includes its final second');
checkHash(!ManualCrypto::crypto_hash_can_submit($attached, $now + 1), 'After the automated hash window there is no replacement');
checkHash(ManualCrypto::crypto_hash_can_submit(['crypto_verification_mode' => 'manual'] + $attached, $now + 1),
    'The existing manual replacement window is governed by invoice age, not the automated hash timer');
$tron = ['hash'=>$tx, 'confirmed'=>true, 'contractRet'=>'SUCCESS', 'contractType'=>1, 'timestamp'=>$now * 1000,
    'toAddress'=>$to, 'contractData'=>['amount'=>1200001]];
checkHash(ManualCrypto::crypto_verify_tron_response($tron, $tx, $to, '1.200001')['ok'], 'TRX checks exact SUN and destination');
checkHash(ManualCrypto::crypto_verify_tron_response($tron, $tx, strtolower($to), '1.200001')['reason'] === 'wrong-recipient',
    'TRON addresses are case-sensitive');
checkHash(ManualCrypto::crypto_verify_tron_response($tron, $tx, $to, '1.200000')['reason'] === 'amount-mismatch', 'A difference of one SUN is not accepted');
checkHash(ManualCrypto::crypto_verify_tron_response(array_replace($tron, ['confirmed'=>false,'confirmations'=>5]), $tx, $to, '1.200001')['reason'] === 'tx-not-confirmed',
    'An inconclusive TRX confirmation must not settle');
checkHash(ManualCrypto::crypto_verify_tron_response(array_replace($tron, ['hash'=>str_repeat('f',64)]), $tx, $to, '1.200001')['reason'] === 'api-unreachable', 'TRX result binds the requested hash');

$wallet = '0x' . str_repeat('a', 40);
$sender = '0x' . str_repeat('b', 40);
$block = ['number'=>'0x10', 'timestamp'=>'0x'.dechex($now), 'hash'=>'0x'.str_repeat('e',64)];
$final = ['number'=>'0x11'];
$log = ['address'=>Bep20Hash::TOKEN, 'topics'=>[
    '0xddf252ad1be2c89b69c2b068fc378daa952ba7f163c4a11628f55a4df523b3ef',
    '0x'.str_repeat('0',24).substr($sender,2), '0x'.str_repeat('0',24).substr($wallet,2),
], 'data'=>'0x'.str_pad(dechex(1012345000000000000),64,'0',STR_PAD_LEFT)];
$receipt = ['transactionHash'=>'0x'.$tx, 'blockNumber'=>$block['number'], 'blockHash'=>$block['hash'], 'status'=>'0x1', 'logs'=>[$log]];
$run = static function (array $candidate, mixed $finalBlock, array $minedBlock) use ($wallet, $tx): array {
    $rpc = static fn (string $method, array $params): mixed => match ($method) {
        'eth_chainId' => '0x38',
        'eth_getTransactionReceipt' => $candidate,
        'eth_getBlockByNumber' => $params[0] === 'finalized' ? $finalBlock : $minedBlock,
    };
    return Bep20Hash::check($rpc, $tx, $wallet, '1.012345000');
};
checkHash($run($receipt, $final, $block)['detail']['sender'] === $sender, 'Exact BEP20 log in a finalized canonical block is accepted');
checkHash($run(array_replace($receipt,['status'=>'0x0']), $final, $block)['reason'] === 'tx-failed', 'A reverted transaction is rejected');
checkHash($run($receipt, ['number'=>'0xf'], $block)['reason'] === 'tx-not-confirmed', 'A recent BEP20 block stays pending');
checkHash($run($receipt, $final, array_replace($block,['hash'=>'0x'.str_repeat('f',64)]))['reason'] === 'tx-not-confirmed', 'Orphaned receipts stay pending');
checkHash($run(array_replace($receipt,['logs'=>[$log,$log]]), $final, $block)['reason'] === 'ambiguous-transfer', 'Multiple exact transfers require review');
checkHash($run(array_replace($receipt,['logs'=>[array_replace($log,['address'=>$wallet])]]), $final, $block)['reason'] === 'no-matching-bep20-transfer',
    'A token with a different contract is rejected');
checkHash($run(array_replace($receipt,['logs'=>[array_replace($log,['data'=>'0x'.str_repeat('0',63).'1'])]]), $final, $block)['reason'] === 'amount-mismatch',
    'BEP20 verification compares all 18 digits as integers');
checkHash(strlen(ChainAmount::fromHex(str_repeat('f', 64))) === 78, 'Maximum uint256 remains exact without bcmath');

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
]);
define('RX_APP_RUNTIME_LOADED', true);
if (($argv[1] ?? null) === 'race') {
    [, , $gate, $operation, $order, $hash, $owner] = $argv;
    $start = fopen($gate, 'r');
    echo "ready\n";
    flock($start, LOCK_SH);
    if ($operation === 'attach') {
        echo json_encode(ManualCrypto::crypto_attach_hash($order, $hash, $owner)), PHP_EOL;
    } else {
        $query = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order=?');
        $query->execute([$order]);
        echo json_encode(CryptoCheck::recordVerifiedPayment($pdo, $query->fetch(PDO::FETCH_ASSOC),
            ['ok' => true, 'detail' => ['sender' => $sender]])), PHP_EOL;
    }
    return;
}

$pdo->exec("CREATE TABLE Payment_report (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), id_order VARCHAR(191) UNIQUE,
    time VARCHAR(24), price INT, payment_Status VARCHAR(24), Payment_Method VARCHAR(40), id_invoice VARCHAR(200),
    crypto_currency VARCHAR(20), crypto_network VARCHAR(20), crypto_amount DECIMAL(30,9), crypto_wallet_to VARCHAR(255),
    crypto_tx_hash VARCHAR(100) UNIQUE, crypto_hash_at BIGINT, direct_payment_done INT DEFAULT 0, at_updated VARCHAR(24),
    dec_not_confirmed TEXT, crypto_check_count INT DEFAULT 0, crypto_last_error TEXT, crypto_sender_address VARCHAR(255),
    crypto_verification_mode VARCHAR(10) NULL, crypto_iranian_mode TINYINT, crypto_rate_irt DECIMAL(20,4),
    source VARCHAR(12), message_id BIGINT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$pdo->exec("CREATE TABLE crypto_verified_hashes (tx_hash VARCHAR(255) PRIMARY KEY,currency VARCHAR(20),network VARCHAR(20),wallet_to VARCHAR(255),
    sender_address VARCHAR(255),amount_coin DECIMAL(30,9),amount_irr BIGINT,order_id VARCHAR(64),user_id VARCHAR(64),verification_source VARCHAR(40),
    KEY idx_cvh_order (order_id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(16))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE PaySetting (NamePay VARCHAR(60) PRIMARY KEY, ValuePay VARCHAR(190))");
$pdo->exec("INSERT INTO PaySetting VALUES ('digistatus','ondigi'),('minbalancedigitaltron','20000'),('maxbalancedigitaltron','1000000'),
    ('cryptocheck_amount_tolerance','1'),('cryptocheck_overpay_tolerance','1')");
checkHash(ManualCrypto::crypto_pay_setting('cryptocheck_amount_tolerance') === '1', 'A legacy tolerance is enabled for the comparison');
checkHash(ManualCrypto::crypto_verify_tron_response($tron, $tx, $to, '1.200001')['ok']
    && ManualCrypto::crypto_verify_tron_response($tron, $tx, $to, '1.200002')['reason'] === 'amount-mismatch'
    && ManualCrypto::crypto_verify_tron_response($tron, $tx, $to, '1.200000')['reason'] === 'amount-mismatch',
    'Underpayment and overpayment settings do not allow overlap between exact TRX quotes');
$pdo->exec("CREATE TABLE crypto_wallets (id INT AUTO_INCREMENT PRIMARY KEY, currency VARCHAR(20) UNIQUE, network VARCHAR(20),
    wallet_address VARCHAR(255), enabled TINYINT, verification_mode VARCHAR(10), rate_irt_override DECIMAL(20,4))");
$pdo->prepare("INSERT INTO crypto_wallets(currency,network,wallet_address,enabled,verification_mode) VALUES ('USDT_BEP20','BEP20',?,1,'automated')")
    ->execute([$wallet]);
class_alias(HashFixtureRates::class, \Faoxima\Payments\Gateways\Tronado\Runtime::class);
$issued = ManualCrypto::crypto_create_invoice('11', 100000, 'USDT_BEP20', '0|0', false, 'miniapp');
$issuedAgain = ManualCrypto::crypto_create_invoice('12', 100000, 'USDT_BEP20', '0|0', false, 'miniapp');
checkHash(!empty($issued['ok']) && $issued['verification_mode'] === 'automated' && !empty($issuedAgain['ok'])
    && $issued['amount_coin'] !== $issuedAgain['amount_coin'], 'Live invoice issuance stores its hash mode and reserves separate amounts');
$pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, Balance BIGINT, username VARCHAR(40)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO user VALUES ('10',0,'bep20_fixture')");
$pdo->exec("CREATE TABLE topicid (idreport VARCHAR(30), report VARCHAR(32))");
$pdo->exec("INSERT INTO topicid VALUES ('0','buyreport'),('0','otherservice'),('0','otherreport'),('0','errorreport'),('0','porsantreport')");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40))");
$pdo->exec("CREATE TABLE textbot (id_text VARCHAR(80), text TEXT)");
checkHash(Schema::ensureSchema($pdo), 'Fulfillment schema is installed');
$insert = $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,time,price,payment_Status,Payment_Method,id_invoice,
    crypto_currency,crypto_network,crypto_amount,crypto_wallet_to,crypto_verification_mode)
    VALUES (?,'10',?,100000,'Unpaid','arze digital offline','0|0','USDT_BEP20','BEP20','1.012345',?,?)");
$insert->execute(['one', date('Y/m/d H:i:s', $now - 20), $wallet, 'automated']);
$insert->execute(['two', date('Y/m/d H:i:s', $now - 20), $wallet, 'automated']);
$insert->execute(['legacy', date('Y/m/d H:i:s', $now - 20), $wallet, null]);
$pdo->prepare("UPDATE Payment_report SET payment_Status='AwaitingHash', crypto_hash_at=?, crypto_tx_hash=? WHERE id_order='legacy'")
    ->execute([$now, '0x'.str_repeat('f',64)]);
$first = static fn (): array => $pdo->query("SELECT * FROM Payment_report WHERE id_order='one'")->fetch(PDO::FETCH_ASSOC);
checkHash(ManualCrypto::crypto_attach_hash('one', $tx, '66')['error'] === 'order-not-pending', 'Hash submission requires invoice ownership');
checkHash(ManualCrypto::crypto_attach_hash('one', $tx, '10')['hash'] === '0x'.$tx, 'Plain EVM hash is normalized');
checkHash(ManualCrypto::crypto_attach_hash('two','0x'.$tx,'10')['error'] === 'hash-already-used', 'Prefix aliases are deduplicated');
$old = $first();
$new = str_repeat('d', 64);
checkHash(ManualCrypto::crypto_attach_hash('one', $new, '10')['ok'], 'A pending hash can be replaced');
$result = ['ok'=>true,'detail'=>['sender'=>$sender]];
checkHash(!CryptoCheck::recordVerifiedPayment($pdo, $old, $result), 'Verification of a replaced hash cannot settle');
$checked = $first();
$worker = new CryptoCheck($pdo, [], null, sys_get_temp_dir());
checkHash(array_column($worker->fetchPending(), 'id_order') === ['one'], 'The cron handles new BEP20 hash invoices and leaves legacy manual receipts alone');
$pdo->exec("UPDATE Payment_report SET payment_Status='cancelled' WHERE id_order='one'");
checkHash(!CryptoCheck::recordVerifiedPayment($pdo, $checked, $result), 'Verification cannot cancel a cancellation');
$pdo->exec("UPDATE Payment_report SET payment_Status='AwaitingHash' WHERE id_order='one'");
$pdo->exec("CREATE TRIGGER fixture_fail_crypto_evidence BEFORE INSERT ON crypto_verified_hashes FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rollback'");
checkHash(!CryptoCheck::recordVerifiedPayment($pdo, $checked, $result) && $first()['payment_Status'] === 'AwaitingHash'
    && Store::fetch($pdo, 'one') === null, 'Failed evidence write rolls back payment and delivery claim');
$pdo->exec("DROP TRIGGER fixture_fail_crypto_evidence");
checkHash(CryptoCheck::recordVerifiedPayment($pdo, $checked, $result), 'Finalized evidence and delivery claim are committed together');
checkHash(!CryptoCheck::recordVerifiedPayment($pdo, $checked, $result), 'A confirmed hash is not confirmed twice');
$delivery = Confirmation::attemptDelivery('one', $first(), false);
checkHash($delivery[1] && Confirmation::attemptDelivery('one',$first(),false)[1]
    && (int) $pdo->query("SELECT Balance FROM user WHERE id='10'")->fetchColumn() === 100000,
    'The existing fulfillment path credits the wallet only once, delivery outcome ' . $delivery[0]);
checkHash(ManualCrypto::crypto_invoice_is_manual($pdo->query("SELECT * FROM Payment_report WHERE id_order='legacy'")->fetch(PDO::FETCH_ASSOC)),
    'Existing manual BEP20 invoices keep their workflow');

$payment = static function (string $order) use ($pdo): array {
    $query = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order=?');
    $query->execute([$order]);
    return $query->fetch(PDO::FETCH_ASSOC);
};
$insert->execute(['old-unpaid', date('Y/m/d H:i:s', $now - 21600), $wallet, 'automated']);
$insert->execute(['old-epoch', (string) ($now - 21600), $wallet, 'automated']);
checkHash(ManualCrypto::crypto_attach_hash('old-unpaid', $tx, '10')['error'] === 'order-not-pending',
    'An old, unpaid invoice cannot accept a new hash when the expiry worker was offline');
$worker->expireStaleUnpaid();
checkHash($payment('old-unpaid')['payment_Status'] === 'expire' && $payment('old-epoch')['payment_Status'] === 'expire',
    'The expiry worker catches up on calendar and epoch timestamps after downtime');

foreach (['stale-holder' => 'expire', 'cancelled-holder' => 'cancelled'] as $holder => $expectedStatus) {
    $reusable = hash('sha256', $holder);
    $insert->execute([$holder, date('Y/m/d H:i:s', $now - 21600), $wallet, 'automated']);
    $asStored = '0x' . $reusable;
    $pdo->prepare('UPDATE Payment_report SET payment_Status=?, crypto_tx_hash=?, crypto_hash_at=? WHERE id_order=?')
        ->execute([$holder === 'stale-holder' ? 'AwaitingHash' : 'cancelled', $asStored, $now - 1801, $holder]);
    $worker->expireStaleAwaitingHash();
    checkHash($payment($holder)['payment_Status'] === $expectedStatus, 'An obsolete invoice reaches its terminal status');
    checkHash(ManualCrypto::crypto_attach_hash('two', $reusable, '10')['ok'], 'An unverified terminal reservation is transferable');
    $oldRow = $payment($holder);
    checkHash($oldRow['crypto_tx_hash'] === null && json_decode($oldRow['crypto_last_error'], true)['submitted_hash'] === $asStored,
        'Reservation release preserves the previous hash for support');
}
checkHash(ManualCrypto::crypto_attach_hash('two', 'https://bscscan.com/tx/0x' . strtoupper($new), '10')['error'] === 'hash-already-used',
    'A paid hash stays spent even after resubmission as an explorer URL with uppercase digits');

$insert->execute(['old-proof', date('Y/m/d H:i:s', $now - 30), $wallet, 'automated']);
$legacyProof = '0x' . hash('sha256', 'old-proof');
$pdo->prepare("UPDATE Payment_report SET payment_Status='AwaitingHash', crypto_tx_hash=?, crypto_hash_at=? WHERE id_order='old-proof'")
    ->execute([$legacyProof, $now]);
checkHash(CryptoCheck::recordVerifiedPayment($pdo, $payment('old-proof'), $result), 'Legacy prefixed payment accepts canonical evidence');
$pdo->exec("UPDATE payment_fulfillment SET state='released', attempt_count=8, updated_at=UNIX_TIMESTAMP()-120 WHERE id_order='old-proof'");
$worker->recoverVerified();
checkHash((int) $payment('old-proof')['direct_payment_done'] === 1 && (int) $pdo->query("SELECT Balance FROM user WHERE id='10'")->fetchColumn() === 200000,
    'Recovery works across production collations and past the previous retry limit');

$retryHash = hash('sha256', 'review');
$insert->execute(['review', date('Y/m/d H:i:s', $now - 20), $wallet, 'automated']);
checkHash(ManualCrypto::crypto_attach_hash('review', $retryHash, '10')['ok']
    && CryptoCheck::recordVerifiedPayment($pdo, $payment('review'), $result), 'Review fixture starts with an authenticated transaction');
$pdo->prepare("UPDATE payment_fulfillment SET state='released', attempt_count=?, updated_at=UNIX_TIMESTAMP()-120,
    lease_expires_at=UNIX_TIMESTAMP()+120 WHERE id_order='review'")->execute([RX_PF_MAX_ATTEMPTS]);
$worker->recoverVerified();
checkHash($payment('review')['payment_Status'] === 'paid', 'Recovery respects an active delivery lease');
$pdo->exec("UPDATE payment_fulfillment SET lease_expires_at=NULL WHERE id_order='review'");
$pdo->prepare("UPDATE payment_fulfillment SET attempt_count=? WHERE id_order='review'")->execute([RX_PF_MAX_ATTEMPTS - 1]);
$pdo->exec("CREATE TRIGGER fixture_fail_crypto_ledger BEFORE INSERT ON wallet_ledger FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture ledger failure'");
$worker->recoverVerified();
checkHash((int) Store::fetch($pdo, 'review')['attempt_count'] === RX_PF_MAX_ATTEMPTS && $payment('review')['payment_Status'] === 'paid',
    'Failure during the last delivery attempt keeps the verified payment available for recovery');
$pdo->exec('DROP TRIGGER fixture_fail_crypto_ledger');
$pdo->exec("UPDATE payment_fulfillment SET updated_at=UNIX_TIMESTAMP()-120 WHERE id_order='review'");
$worker->recoverVerified();
$worker->recoverVerified();
checkHash($payment('review')['payment_Status'] === 'manual_review'
    && Store::fetch($pdo, 'review')['state'] === 'manual_review'
    && ManualCrypto::crypto_attach_hash('two', '0x' . $retryHash, '10')['error'] === 'hash-already-used'
    && (int) $pdo->query("SELECT Balance FROM user WHERE id='10'")->fetchColumn() === 200000,
    'Recovery budget exhaustion preserves the proof and enters support review without an extra credit');

$pdo->prepare("UPDATE Payment_report SET payment_Status='reject', crypto_tx_hash=NULL, crypto_last_error=? WHERE id_order='two'")
    ->execute([json_encode(['submitted_hash' => '0x' . $new])]);
checkHash(!ManualCrypto::cm_apply_payment('two', 999999, 'admin', '', [], null, null, null)
    && (int) $payment('two')['price'] === 100000 && $payment('two')['payment_Status'] === 'reject',
    'Manual approval cannot reuse another invoice’s confirmed hash or overwrite the rejected amount');
$pdo->prepare('DELETE FROM crypto_verified_hashes WHERE tx_hash=?')->execute([$new]);
checkHash(!ManualCrypto::cm_apply_payment('two', 999999, 'admin', '', [], null, null, null),
    'A legacy paid invoice still blocks manual hash reuse when previous maintenance pruned its verification record');
$pdo->exec("INSERT INTO user VALUES ('13',0,'manual_fixture')");
$insert->execute(['manual-fresh', date('Y/m/d H:i:s', $now - 20), $wallet, 'manual']);
$pdo->exec("UPDATE Payment_report SET id_user='13' WHERE id_order='manual-fresh'");
$manualHash = hash('sha256', 'manual-fresh');
checkHash(ManualCrypto::crypto_attach_hash('manual-fresh', $manualHash, '13')['ok']
    && ManualCrypto::cm_apply_payment('manual-fresh', 110000, 'admin', '', [], null, null, null)
    && !ManualCrypto::cm_apply_payment('manual-fresh', 110000, 'admin', '', [], null, null, null)
    && (int) $pdo->query("SELECT Balance FROM user WHERE id='13'")->fetchColumn() === 110000
    && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_order='manual-fresh' AND amount=110000 AND category='topup_crypto'")->fetchColumn() === 1,
    'A valid manual receipt can still be approved once, including a manual amount adjustment');

$insert->execute(['wallet-race', date('Y/m/d H:i:s', $now - 10), $wallet, 'automated']);
$insert->execute(['renew-race', date('Y/m/d H:i:s', $now - 10), $wallet, 'automated']);
$pdo->exec("UPDATE Payment_report SET source='miniapp' WHERE id_order='wallet-race'");
$pdo->exec("UPDATE Payment_report SET id_user='12', source='telegram', id_invoice='getextenduser|example',
    crypto_currency='TRX', crypto_network='TRON', crypto_wallet_to='TJRabPrwbZy45sbavfcjinPJC18kjpRTv8' WHERE id_order='renew-race'");
$race = static function (string $operation, string $sameHash): array {
    $file = tempnam(sys_get_temp_dir(), 'fx-crypto-race-');
    $gate = fopen($file, 'r');
    flock($gate, LOCK_EX);
    $processes = [];
    try {
        foreach (['wallet-race' => '10', 'renew-race' => '12'] as $order => $owner) {
            $input = $owner === '10' ? 'https://bscscan.com/tx/0x' . strtoupper($sameHash) : $sameHash;
            $proc = proc_open([getenv('FAOXIMA_TEST_PHP') ?: PHP_BINARY, __FILE__, 'race', $file, $operation, $order, $input, $owner],
                [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            $processes[] = [$proc, $pipes[1]];
            stream_set_timeout($pipes[1], 10);
        }
        foreach ($processes as [, $response]) {
            checkHash(fgets($response) === "ready\n", 'Both concurrent workers reach the start barrier');
        }
        flock($gate, LOCK_UN);
        $results = [];
        foreach ($processes as [$proc, $response]) {
            $results[] = json_decode((string) fgets($response), true, 512, JSON_THROW_ON_ERROR);
        }
        return $results;
    } finally {
        fclose($gate);
        foreach ($processes as [$proc, $response]) {
            fclose($response);
            proc_close($proc);
        }
        unlink($file);
    }
};
$simultaneous = hash('sha256', 'race');
$attached = $race('attach', $simultaneous);
checkHash(count(array_filter($attached, static fn (array $out): bool => $out['ok'])) === 1
    && count(array_filter($attached, static fn (array $out): bool => ($out['error'] ?? '') === 'hash-already-used')) === 1,
    'Same price and hash across account, currency, bot and mini app have at most one concurrent reservation');
$pdo->prepare("UPDATE Payment_report SET crypto_tx_hash=NULL WHERE id_order IN ('wallet-race','renew-race')")->execute();
$setLegacy = $pdo->prepare("UPDATE Payment_report SET payment_Status='AwaitingHash', crypto_tx_hash=?, crypto_hash_at=? WHERE id_order=?");
$setLegacy->execute(['0x' . $simultaneous, $now, 'wallet-race']);
$setLegacy->execute([$simultaneous, $now, 'renew-race']);
$confirmed = $race('confirm', $simultaneous);
checkHash(count(array_filter($confirmed)) === 1, 'Even legacy simultaneous prefixed and unprefixed reservations settle only once');
checkHash((int) $pdo->query("SELECT COUNT(*) FROM payment_fulfillment WHERE id_order IN ('wallet-race','renew-race')")->fetchColumn() === 1,
    'Concurrent confirmations create a single delivery claim');
echo "TRX and BEP20 verification, expiration, concurrent hash reuse, recovery, manual review and exactly-once wallet credit passed.\n";
