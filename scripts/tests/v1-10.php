<?php

declare(strict_types=1);

use Faoxima\Api\Management\AgentBotManagement;
use Faoxima\Api\Management\UserFunds;
use Faoxima\Orders\Checkout\OwnerReport;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Wallet\Balance\AgentBotWallet;
use Faoxima\Wallet\Ledger\Ledger;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
date_default_timezone_set('Asia/Tehran');
define('RX_APP_RUNTIME_LOADED', true);
define('REFACTORED_LEGACY_ROOT', dirname(__DIR__, 2));

if (!function_exists('sendmessage')) {
    function sendmessage($owner, $message, $keyboard = null, ...$args): array
    {
        $GLOBALS['v110Sent'][] = [$owner, $message];
        return ['ok' => true];
    }
}
if (!function_exists('Editmessagetext')) {
    function Editmessagetext($chatId, $messageId, $text, $keyboard = null, ...$args): array
    {
        return ['ok' => true];
    }
}
if (!function_exists('telegram')) {
    function telegram($method, $data = [], $token = null): array
    {
        return ['ok' => true];
    }
}

function checkV110(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.');
$dbUser = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
$dbPass = getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO($dsn, $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$GLOBALS['pdo'] = $pdo;

$mode = $argv[1] ?? null;
if ($mode === 'wallet-charge') {
    [, , $gate, $agentId, $userFile, $agentAmount, $customerAmount] = $argv;
    $start = fopen($gate, 'r');
    echo "ready\n";
    flock($start, LOCK_SH);
    echo json_encode(AgentBotWallet::charge($pdo, $agentId, $userFile, (int) $agentAmount, (int) $customerAmount)), PHP_EOL;
    return;
}
if ($mode === 'wallet-adjust') {
    [, , $gate, $userFile, $delta] = $argv;
    $start = fopen($gate, 'r');
    echo "ready\n";
    flock($start, LOCK_SH);
    echo json_encode(AgentBotWallet::adjustUserFile($userFile, (int) $delta, true)), PHP_EOL;
    return;
}
if ($mode === 'funds') {
    [, , $operation, $chatId] = $argv;
    $data = ['chat_id' => $chatId];
    if (isset($argv[4])) {
        $data['amount'] = $argv[4];
    }
    if ($operation === 'add') {
        UserFunds::addBalance($pdo, 'POST', $data);
    } elseif ($operation === 'withdraw') {
        UserFunds::withdrawal($pdo, 'POST', $data);
    } else {
        UserFunds::zeroBalance('POST', $data, $pdo);
    }
    return;
}
if ($mode === 'legacy-bot') {
    AgentBotManagement::activeBotAgent($pdo, 'POST', [
        'chat_id' => '123456',
        'token' => '123456:' . str_repeat('a', 24),
    ], 'example.test');
    return;
}
if ($mode === 'direct-pay') {
    require_once dirname(__DIR__, 2) . '/vpnbot/Default/func.php';
    [, , $gate, $cwd, $orderId] = $argv;
    chdir($cwd);
    $GLOBALS['from_id'] = 'admin-1';
    $GLOBALS['message_id'] = 1;
    $GLOBALS['Confirm_pay'] = '{}';
    $GLOBALS['textbotlang'] = ['Admin' => ['Payment' => ['reviewedpayment' => 'قبلاً بررسی شده است']]];
    $start = fopen($gate, 'r');
    echo "ready\n";
    flock($start, LOCK_SH);
    echo json_encode(DirectPaymentbot($orderId)), PHP_EOL;
    return;
}
if ($mode === 'reject-pay') {
    require_once dirname(__DIR__, 2) . '/vpnbot/Default/func.php';
    [, , $gate, $orderId] = $argv;
    $start = fopen($gate, 'r');
    echo "ready\n";
    flock($start, LOCK_SH);
    echo json_encode(faoximaDirectPaymentReject($orderId)), PHP_EOL;
    return;
}
if ($mode === 'allocate') {
    $method = new ReflectionMethod(OwnerReport::class, 'allocate');
    $method->setAccessible(true);
    $s = PHP_INT_MAX;
    $case1 = $method->invoke(null, [
        ['key' => 'a', 'weight' => $s - 1, 'source' => 'retail'],
        ['key' => 'b', 'weight' => 1, 'source' => 'retail'],
    ], $s);
    $case2 = $method->invoke(null, [
        ['key' => 'a', 'weight' => $s - 1, 'source' => 'retail'],
        ['key' => 'b', 'weight' => 1, 'source' => 'retail'],
    ], $s - 2);
    $case3 = $method->invoke(null, [
        ['key' => 'a', 'weight' => $s, 'source' => 'retail'],
        ['key' => 'b', 'weight' => $s, 'source' => 'retail'],
    ], $s);
    echo json_encode(['case1' => $case1, 'case2' => $case2, 'case3' => $case3], JSON_THROW_ON_ERROR), PHP_EOL;
    return;
}

$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE user (id VARCHAR(64) PRIMARY KEY, Balance BIGINT NOT NULL DEFAULT 0,
    agent VARCHAR(10) NOT NULL DEFAULT 'n', username VARCHAR(64) NOT NULL DEFAULT 'fixture',
    Processing_value VARCHAR(128) NULL, Processing_value_one VARCHAR(128) NULL,
    Processing_value_tow VARCHAR(128) NULL, Processing_value_four VARCHAR(128) NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE wallet_ledger (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    id_user VARCHAR(64) NOT NULL,
    direction VARCHAR(10) NOT NULL,
    amount BIGINT NOT NULL,
    balance_after BIGINT NULL,
    category VARCHAR(50) NOT NULL,
    description VARCHAR(500) NULL,
    id_order VARCHAR(64) NULL,
    ref_table VARCHAR(50) NULL,
    ref_id VARCHAR(100) NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB");

$addUser = $pdo->prepare('INSERT INTO user (id, Balance, agent) VALUES (?, ?, ?)');
$addUser->execute(['reseller', 1000, 'n']);
$addUser->execute(['reseller2', 400, 'n']);
$addUser->execute(['reseller-n2', 100, 'n2']);
$addUser->execute(['u_add', 100, 'n']);
$addUser->execute(['u_with', 100, 'n']);
$addUser->execute(['u_zero', 100, 'n']);
$addUser->execute(['u_ok', 250, 'n']);
$addUser->execute(['u_big', '9007199254740993', 'n']);
$addUser->execute(['u_big2', 0, 'n']);
$addUser->execute(['pay_race_user', 0, 'n']);
$addUser->execute(['pay_retry_user', 0, 'n']);
$balanceOf = static fn (string $id): int => (int) $pdo->query(
    'SELECT Balance FROM user WHERE id=' . $pdo->quote($id))->fetchColumn();
$jsonBalance = static function (string $path): int {
    $data = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    return (int) $data['Balance'];
};

$walletDir = sys_get_temp_dir() . '/v1-10-wallet-' . bin2hex(random_bytes(6));
mkdir($walletDir, 0700, true);
$walletFile = $walletDir . '/user.json';
AgentBotWallet::ensureUserFile($walletFile, 1000);

$legacyIndex = (string) file_get_contents(dirname(__DIR__, 2) . '/vpnbot/Default/index.php');
checkV110(substr_count($legacyIndex, 'AgentBotWallet::charge') >= 2
    && substr_count($legacyIndex, 'faoximaAgentBotRefundOrReport') >= 2
    && !str_contains($legacyIndex, '$Balancebot = $userbotbalance[\'Balance\'] -')
    && !str_contains($legacyIndex, 'file_put_contents("data/$from_id/$from_id.json"'),
    'Legacy purchase and renewal paths use the atomic wallet and no absolute balance write');

// Atomic agent+customer charge: refuse insufficient customer or reseller, then debit both.
$shortUser = AgentBotWallet::charge($pdo, 'reseller', $walletFile, 600, 2000);
checkV110(!$shortUser['ok'] && $shortUser['reason'] === 'insufficient_user'
    && $balanceOf('reseller') === 1000 && $jsonBalance($walletFile) === 1000,
    'A customer balance shortfall leaves both balances untouched');
$pdo->exec("UPDATE user SET Balance=400 WHERE id='reseller'");
$shortAgent = AgentBotWallet::charge($pdo, 'reseller', $walletFile, 600, 500);
checkV110(!$shortAgent['ok'] && $shortAgent['reason'] === 'insufficient_agent'
    && $balanceOf('reseller') === 400 && $jsonBalance($walletFile) === 1000,
    'A reseller balance shortfall leaves both balances untouched');
$pdo->exec("UPDATE user SET Balance=1000 WHERE id='reseller'");
$charged = AgentBotWallet::charge($pdo, 'reseller', $walletFile, 300, 400);
checkV110(!empty($charged['ok']) && $balanceOf('reseller') === 700 && $jsonBalance($walletFile) === 600,
    'A successful charge debits both the reseller DB row and the customer JSON wallet');
$missingAgent = AgentBotWallet::charge($pdo, 'missing-agent', $walletFile, 100, 100);
checkV110(!$missingAgent['ok'] && $missingAgent['reason'] === 'db_error'
    && $jsonBalance($walletFile) === 600,
    'A DB failure rolls back without writing the customer JSON balance');
$refunded = AgentBotWallet::credit($pdo, 'reseller', $walletFile, 300, 400);
checkV110(!empty($refunded['ok']) && $balanceOf('reseller') === 1000 && $jsonBalance($walletFile) === 1000,
    'Compensating credit restores both sides after a failed provider call');
$n2 = AgentBotWallet::charge($pdo, 'reseller-n2', $walletFile, 600, 100);
checkV110(!empty($n2['ok']) && $balanceOf('reseller-n2') === -500 && $jsonBalance($walletFile) === 900,
    'An n2 reseller keeps the existing negative-credit behavior atomically');
$refunded = AgentBotWallet::credit($pdo, 'reseller-n2', $walletFile, 600, 100);
checkV110($balanceOf('reseller-n2') === 100 && $jsonBalance($walletFile) === 1000,
    'The n2 compensating credit restores both balances');

$race = static function (array $calls): array {
    $file = tempnam(sys_get_temp_dir(), 'fx-v110-race-');
    $gate = fopen($file, 'r');
    flock($gate, LOCK_EX);
    $processes = [];
    try {
        foreach ($calls as $call) {
            $command = array_merge([getenv('FAOXIMA_TEST_PHP') ?: PHP_BINARY, __FILE__, $call[0], $file], array_slice($call, 1));
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            checkV110(is_resource($process), 'Could not start concurrent wallet worker');
            $processes[] = [$process, $pipes[1]];
            stream_set_timeout($pipes[1], 15);
        }
        foreach ($processes as [, $response]) {
            checkV110(fgets($response) === "ready\n", 'Wallet worker reached the start barrier');
        }
        flock($gate, LOCK_UN);
        $results = [];
        foreach ($processes as [$process, $response]) {
            $line = fgets($response);
            $results[] = json_decode((string) $line, true, 512, JSON_THROW_ON_ERROR);
        }
        return $results;
    } finally {
        flock($gate, LOCK_UN);
        fclose($gate);
        foreach ($processes as [$process, $response]) {
            fclose($response);
            proc_close($process);
        }
        unlink($file);
    }
};

$pdo->exec("UPDATE user SET Balance=1000, agent='n' WHERE id='reseller'");
file_put_contents($walletFile, json_encode(['Balance' => 1000]));
$concurrent = $race([
    ['wallet-charge', 'reseller', $walletFile, 600, 600],
    ['wallet-charge', 'reseller', $walletFile, 600, 600],
]);
$successCount = count(array_filter($concurrent, static fn (array $result): bool => !empty($result['ok'])));
checkV110($successCount === 1 && $balanceOf('reseller') === 400 && $jsonBalance($walletFile) === 400,
    'Two simultaneous purchases debit exactly once instead of losing an update');

$jsonRaceFile = $walletDir . '/race.json';
file_put_contents($jsonRaceFile, json_encode(['Balance' => 0]));
$adjustRace = $race([
    ['wallet-adjust', $jsonRaceFile, 100],
    ['wallet-adjust', $jsonRaceFile, 100],
]);
checkV110(count(array_filter($adjustRace, static fn (array $result): bool => !empty($result['ok']))) === 2
    && $jsonBalance($jsonRaceFile) === 200,
    'The JSON wallet lock prevents lost updates from simultaneous writers');

// Card-to-card confirmation must atomically claim before crediting, restore on credit failure, and retry.
$pdo->exec("CREATE TABLE Payment_report (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_order VARCHAR(100) NOT NULL,
    id_user VARCHAR(64) NOT NULL,
    id_invoice VARCHAR(100) NULL,
    payment_Status VARCHAR(30) NOT NULL,
    Payment_Method VARCHAR(50) NULL,
    price BIGINT NOT NULL,
    time VARCHAR(30) NULL,
    dec_not_confirmed TEXT NULL,
    UNIQUE KEY uniq_id_order (id_order)
) ENGINE=InnoDB");
$insertPayment = $pdo->prepare("INSERT INTO Payment_report
    (id_order, id_user, id_invoice, payment_Status, Payment_Method, price, time, dec_not_confirmed)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
$paymentStatus = static fn (string $order): string => (string) $pdo->query(
    "SELECT payment_Status FROM Payment_report WHERE id_order=" . $pdo->quote($order))->fetchColumn();
$payRoot = sys_get_temp_dir() . '/v1-10-pay-' . bin2hex(random_bytes(6));
mkdir($payRoot . '/data/pay_race_user', 0700, true);
mkdir($payRoot . '/data/pay_retry_user', 0700, true);
$payRaceFile = $payRoot . '/data/pay_race_user/pay_race_user.json';
$payRetryFile = $payRoot . '/data/pay_retry_user/pay_retry_user.json';
file_put_contents($payRaceFile, json_encode(['Balance' => 0]));
$insertPayment->execute(['payrace001', 'pay_race_user', 'inv-race', 'waiting', 'cart to cart', 1000, 'now', null]);
$payRace = $race([
    ['direct-pay', $payRoot, 'payrace001'],
    ['direct-pay', $payRoot, 'payrace001'],
]);
$payRaceSuccess = count(array_filter($payRace, static fn (array $result): bool => !empty($result['ok'])));
$payRaceStatuses = array_map(static fn (array $result): string => (string) ($result['reason'] ?? ''), $payRace);
checkV110($payRaceSuccess === 1 && $paymentStatus('payrace001') === 'paid'
    && $jsonBalance($payRaceFile) === 1000
    && count(array_intersect($payRaceStatuses, ['in_progress', 'already_reviewed'])) === 1,
    'Two simultaneous card-payment confirmations credit the wallet exactly once');

file_put_contents($payRetryFile, '{broken');
$insertPayment->execute(['payretry001', 'pay_retry_user', 'inv-retry', 'waiting', 'cart to cart', 500, 'now', null]);
$failedConfirm = $race([['direct-pay', $payRoot, 'payretry001']])[0];
checkV110(empty($failedConfirm['ok']) && ($failedConfirm['reason'] ?? '') === 'credit_failed'
    && !empty($failedConfirm['claim_restored']) && $paymentStatus('payretry001') === 'waiting',
    'A failed wallet credit restores the approving claim to the previous status');
file_put_contents($payRetryFile, json_encode(['Balance' => 50]));
$retryConfirm = $race([['direct-pay', $payRoot, 'payretry001']])[0];
checkV110(!empty($retryConfirm['ok']) && $paymentStatus('payretry001') === 'paid'
    && $jsonBalance($payRetryFile) === 550,
    'A card-payment confirmation can be retried after the failed credit restored the claim');

$insertPayment->execute(['payapprove1', 'pay_race_user', 'inv-app', 'approving', 'cart to cart', 100, 'now', null]);
$rejectApproving = $race([['reject-pay', 'payapprove1']])[0];
checkV110(empty($rejectApproving['ok']) && ($rejectApproving['reason'] ?? '') === 'in_progress'
    && $paymentStatus('payapprove1') === 'approving',
    'Rejecting an approving payment has no effect');
$insertPayment->execute(['paypaid001', 'pay_race_user', 'inv-paid', 'paid', 'cart to cart', 100, 'now', null]);
$rejectPaid = $race([['reject-pay', 'paypaid001']])[0];
checkV110(empty($rejectPaid['ok']) && ($rejectPaid['reason'] ?? '') === 'already_reviewed'
    && $paymentStatus('paypaid001') === 'paid',
    'Rejecting a paid payment has no effect');
$insertPayment->execute(['payreject1', 'pay_race_user', 'inv-rej', 'waiting', 'cart to cart', 100, 'now', null]);
$rejected = $race([['reject-pay', 'payreject1']])[0];
$rejectAgain = $race([['reject-pay', 'payreject1']])[0];
checkV110(!empty($rejected['ok']) && $paymentStatus('payreject1') === 'reject'
    && empty($rejectAgain['ok']) && ($rejectAgain['reason'] ?? '') === 'already_reviewed',
    'Rejecting a pending payment is atomic and a second reject is ignored');

require_once dirname(__DIR__, 2) . '/vpnbot/Default/func.php';
$adminSource = (string) file_get_contents(dirname(__DIR__, 2) . '/vpnbot/Default/admin.php');
$paymentSource = (string) file_get_contents(dirname(__DIR__, 2) . '/vpnbot/Default/func.php');
$legacyIndexSource = (string) file_get_contents(dirname(__DIR__, 2) . '/vpnbot/Default/index.php');
checkV110(str_contains($adminSource, 'faoximaDirectPaymentReject')
    && str_contains($adminSource, 'faoximaDirectPaymentFailureReason')
    && !str_contains($adminSource, 'Db::update("Payment_report", "payment_Status", "paid"')
    && str_contains($paymentSource, 'faoximaDirectPaymentClaim')
    && str_contains($legacyIndexSource, 'faoximaAgentBotRefundOrReport')
    && substr_count($legacyIndexSource, 'catch (\\Throwable $providerError)') >= 2,
    'Payment confirmation and provider failures use the guarded helpers and refund path');
$GLOBALS['v110Sent'] = [];
$refundFailure = faoximaAgentBotRefundOrReport(
    'تست بازگشت وجه', $pdo, 'missing-agent', $walletFile, 100, 100, 'pay_race_user', ['admin-1'], [], null, null
);
checkV110(empty($refundFailure['ok']) && count($GLOBALS['v110Sent']) === 1
    && str_contains((string) ($GLOBALS['v110Sent'][0][1] ?? ''), 'خطای بحرانی'),
    'A failed refund logs critically and notifies the administrator');
$removePayTree = static function (string $path) use (&$removePayTree): void {
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item !== '.' && $item !== '..') {
            $removePayTree($path . '/' . $item);
        }
    }
    @rmdir($path);
};
$removePayTree($payRoot);

// Old funds API must roll back balance changes when the ledger insert fails.
$pdo->exec("ALTER TABLE wallet_ledger ADD CONSTRAINT v110_reject CHECK (
    NOT (id_user='u_add' AND direction='credit')
    AND NOT (id_user='u_with' AND direction='debit')
    AND NOT (id_user='u_zero' AND direction='debit'))");
$runFunds = static function (string $operation, string $chatId, ?string $amount = null): array {
    $command = [getenv('FAOXIMA_TEST_PHP') ?: PHP_BINARY, __FILE__, 'funds', $operation, $chatId];
    if ($amount !== null) {
        $command[] = $amount;
    }
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    checkV110(is_resource($process), 'Could not start funds worker');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    proc_close($process);
    $decoded = json_decode(trim((string) $output), true);
    checkV110(is_array($decoded), 'Funds worker did not return JSON');
    return $decoded;
};
$failedAdd = $runFunds('add', 'u_add', '50');
checkV110(($failedAdd['status'] ?? null) === false && $balanceOf('u_add') === 100
    && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_user='u_add'")->fetchColumn() === 0,
    'addBalance rolls back the balance when Ledger::record fails');
$failedWithdraw = $runFunds('withdraw', 'u_with', '50');
checkV110(($failedWithdraw['status'] ?? null) === false && $balanceOf('u_with') === 100
    && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_user='u_with'")->fetchColumn() === 0,
    'withdrawal rolls back the balance when Ledger::record fails');
$failedZero = $runFunds('zero', 'u_zero');
checkV110(($failedZero['status'] ?? null) === false && $balanceOf('u_zero') === 100
    && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_user='u_zero'")->fetchColumn() === 0,
    'zeroBalance rolls back the balance when Ledger::record fails');

$added = $runFunds('add', 'u_ok', '50');
$withdrawn = $runFunds('withdraw', 'u_ok', '20');
checkV110(($added['status'] ?? null) === true && ($withdrawn['status'] ?? null) === true && $balanceOf('u_ok') === 280,
    'Successful management fund endpoints update balance and ledger together');
$zeroed = $runFunds('zero', 'u_ok');
$zeroLedger = $pdo->query("SELECT direction, amount, balance_after, category FROM wallet_ledger
    WHERE id_user='u_ok' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
checkV110(($zeroed['status'] ?? null) === true && $balanceOf('u_ok') === 0 && $zeroLedger
    && $zeroLedger['direction'] === 'debit' && (int) $zeroLedger['amount'] === 280
    && (int) $zeroLedger['balance_after'] === 0 && $zeroLedger['category'] === 'admin_debit',
    'zeroBalance records the removed amount in the wallet ledger');

$big = '9007199254740993';
checkV110(Ledger::record($pdo, 'u_big', 'credit', $big, 'test_big', 'big amount') === true,
    'Ledger accepts exact large integer strings without float rounding');
$bigRow = $pdo->query("SELECT CAST(amount AS CHAR) AS amount, CAST(balance_after AS CHAR) AS balance_after
    FROM wallet_ledger WHERE id_user='u_big' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
checkV110($bigRow && $bigRow['amount'] === $big && $bigRow['balance_after'] === $big,
    'Large ledger amounts and balance_after remain exact above 2^53');
$max = (string) PHP_INT_MAX;
checkV110(Ledger::record($pdo, 'u_big2', 'debit', $max, 'test_max', 'max amount') === true
    && !Ledger::record($pdo, 'u_big2', 'credit', '1.5', 'test_bad', 'fraction')
    && !Ledger::record($pdo, 'u_big2', 'credit', '9223372036854775808', 'test_bad', 'overflow')
    && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE id_user='u_big2'")->fetchColumn() === 1,
    'Ledger accepts PHP_INT_MAX and rejects fractional or out-of-range amounts');

// Owner report allocation must not overflow on large totals/weights, with or without bcmath.
$allocateMethod = new ReflectionMethod(OwnerReport::class, 'allocate');
$allocateMethod->setAccessible(true);
$s = PHP_INT_MAX;
$largeEntries = [
    ['key' => 'a', 'weight' => $s - 1, 'source' => 'retail'],
    ['key' => 'b', 'weight' => 1, 'source' => 'retail'],
];
$allocatedMax = $allocateMethod->invoke(null, $largeEntries, $s);
checkV110($allocatedMax['allocatedToman'] === $s
    && $allocatedMax['shares'][0]['allocatedToman'] === $s - 1
    && $allocatedMax['shares'][1]['allocatedToman'] === 1,
    'Largest-remainder allocation stays exact when total equals the weight sum near PHP_INT_MAX');
$allocatedBelow = $allocateMethod->invoke(null, $largeEntries, $s - 2);
checkV110($allocatedBelow['allocatedToman'] === $s - 2
    && $allocatedBelow['shares'][0]['allocatedToman'] === $s - 3
    && $allocatedBelow['shares'][1]['allocatedToman'] === 1
    && array_sum(array_column($allocatedBelow['shares'], 'allocatedToman')) === $s - 2,
    'Overflowing total*weight products allocate and distribute the remainder exactly');
$sumOverflow = $allocateMethod->invoke(null, [
    ['key' => 'a', 'weight' => $s, 'source' => 'retail'],
    ['key' => 'b', 'weight' => $s, 'source' => 'retail'],
], $s);
checkV110($sumOverflow['allocatedToman'] === $s
    && (string) $sumOverflow['weightToman'] === '18446744073709551614'
    && array_sum(array_column($sumOverflow['shares'], 'allocatedToman')) === $s
    && $sumOverflow['shares'][0]['allocatedToman'] === 4611686018427387904
    && $sumOverflow['shares'][1]['allocatedToman'] === 4611686018427387903,
    'Weights whose sum exceeds PHP_INT_MAX still allocate exactly');

$php = getenv('FAOXIMA_TEST_PHP') ?: PHP_BINARY;
$fallback = proc_open([
    $php, '-d', 'disable_functions=bcmul,bcdiv,bcmod,bcadd,bccomp',
    '-d', 'auto_prepend_file=', __FILE__, 'allocate',
], [1 => ['pipe', 'w'], 2 => STDERR], $fallbackPipes);
checkV110(is_resource($fallback), 'Could not start allocation fallback worker');
$fallbackOutput = stream_get_contents($fallbackPipes[1]);
fclose($fallbackPipes[1]);
$fallbackExit = proc_close($fallback);
$fallbackData = json_decode(trim((string) $fallbackOutput), true);
checkV110($fallbackExit === 0 && is_array($fallbackData)
    && $fallbackData['case1']['shares'][0]['allocatedToman'] === $s - 1
    && $fallbackData['case1']['shares'][1]['allocatedToman'] === 1
    && $fallbackData['case2']['shares'][0]['allocatedToman'] === $s - 3
    && $fallbackData['case2']['shares'][1]['allocatedToman'] === 1
    && (string) $fallbackData['case3']['weightToman'] === '18446744073709551614'
    && array_sum(array_column($fallbackData['case3']['shares'], 'allocatedToman')) === $s,
    'The non-bcmath decimal fallback gives identical exact allocations');

// Checkout schema must release only expired reservations, never active ones.
$pdo->exec(CheckoutSchema::tableDdl());
$now = time();
$insertOrder = $pdo->prepare("INSERT INTO checkout_order
    (checkout_id, id_user, operation, op_key, final_price, status, reservation_state, reservation_expires_at, created_at, updated_at)
    VALUES (?, 'u1', 'buy', ?, 1000, 'awaiting_choice', ?, ?, ?, ?)");
$insertOrder->execute(['ck-valid', 'op-valid', 'reserved', $now + 3600, $now, $now]);
$insertOrder->execute(['ck-expired', 'op-expired', 'reserved', $now - 5, $now, $now]);
$insertOrder->execute(['ck-null', 'op-null', 'reserved', null, $now, $now]);
$insertOrder->execute(['ck-released', 'op-released', 'released', null, $now, $now]);
checkV110(CheckoutSchema::ensureSchema($pdo), 'Checkout schema ensure succeeds');
$stateRows = [];
foreach ($pdo->query('SELECT checkout_id, reservation_state, reservation_expires_at FROM checkout_order') as $row) {
    $stateRows[$row['checkout_id']] = $row;
}
checkV110($stateRows['ck-valid']['reservation_state'] === 'reserved'
    && (int) $stateRows['ck-valid']['reservation_expires_at'] === $now + 3600,
    'A valid checkout reservation survives ensureSchema');
checkV110($stateRows['ck-expired']['reservation_state'] === 'released'
    && $stateRows['ck-expired']['reservation_expires_at'] === null,
    'An expired checkout reservation is released by ensureSchema');
checkV110($stateRows['ck-null']['reservation_state'] === 'reserved',
    'A reservation without an expiry timestamp is not silently released');

// Legacy reseller bot creation is disabled by default and explicit opt-in works.
putenv('FAOXIMA_LEGACY_AGENT_BOTS_ENABLED');
checkV110(AgentBotManagement::legacyAgentBotsEnabled() === false,
    'Legacy agent bot creation is disabled unless explicitly enabled');
putenv('FAOXIMA_LEGACY_AGENT_BOTS_ENABLED=1');
checkV110(AgentBotManagement::legacyAgentBotsEnabled() === true,
    'Legacy agent bot creation can be explicitly enabled for an operator');
putenv('FAOXIMA_LEGACY_AGENT_BOTS_ENABLED');
$blockedProcess = proc_open([$php, __FILE__, 'legacy-bot'], [1 => ['pipe', 'w'], 2 => STDERR], $blockedPipes);
checkV110(is_resource($blockedProcess), 'Could not start legacy bot guard worker');
$blockedOutput = stream_get_contents($blockedPipes[1]);
fclose($blockedPipes[1]);
proc_close($blockedProcess);
$blocked = json_decode(trim((string) $blockedOutput), true);
checkV110(is_array($blocked) && ($blocked['status'] ?? null) === false
    && str_contains((string) ($blocked['msg'] ?? ''), 'disabled'),
    'The management endpoint rejects legacy agent bot creation before network or DB work');

// Rebecca TLS defaults to verification; explicit config/env opt-out is required.
putenv('FAOXIMA_REBECCA_VERIFY_TLS');
putenv('BOT_CURL_VERIFY_TLS');
$tlsConfig = ['panel' => ['url_panel' => 'https://127.0.0.1:1', 'api_key' => 'fixture'], 'api_key' => 'fixture'];
checkV110(Rebecca::rebeccaVerifyTls($tlsConfig) === true,
    'Rebecca requests verify TLS by default');
$explicitOff = $tlsConfig;
$explicitOff['verify_tls'] = false;
checkV110(Rebecca::rebeccaVerifyTls($explicitOff) === false,
    'An explicit panel config can turn Rebecca TLS verification off');
$panelOff = $tlsConfig;
$panelOff['panel']['verify_tls'] = '0';
checkV110(Rebecca::rebeccaVerifyTls($panelOff) === false,
    'An explicit panel record flag can turn Rebecca TLS verification off');
putenv('FAOXIMA_REBECCA_VERIFY_TLS=0');
checkV110(Rebecca::rebeccaVerifyTls($tlsConfig) === false,
    'The explicit environment flag can turn Rebecca TLS verification off');
putenv('FAOXIMA_REBECCA_VERIFY_TLS');
putenv('FAOXIMA_REBECCA_VERIFY_TLS=1');
checkV110(Rebecca::rebeccaVerifyTls($explicitOff) === false,
    'An explicit panel opt-out still wins over the environment');
putenv('FAOXIMA_REBECCA_VERIFY_TLS');

$rebeccaSource = file_get_contents(dirname(__DIR__, 2) . '/src/Services/Panels/Drivers/Rebecca.php');
checkV110(str_contains($rebeccaSource, 'CURLOPT_SSL_VERIFYHOST => 2'),
    'rebeccaDownloadConfigFile checks the peer and host name');
$hasOpenssl = false;
if (function_exists('exec')) {
    exec('openssl version 2>&1', $opensslOut, $opensslCode);
    $hasOpenssl = $opensslCode === 0;
}
if ($hasOpenssl) {
    $tlsDir = sys_get_temp_dir() . '/v1-10-tls-' . bin2hex(random_bytes(6));
    mkdir($tlsDir, 0700, true);
    $cert = $tlsDir . '/cert.pem';
    $key = $tlsDir . '/key.pem';
    $gen = proc_open(['openssl', 'req', '-x509', '-newkey', 'rsa:2048', '-nodes',
        '-subj', '/CN=127.0.0.1', '-keyout', $key, '-out', $cert, '-days', '1'],
        [1 => ['file', $tlsDir . '/gen.log', 'a'], 2 => ['file', $tlsDir . '/gen.log', 'a']], $genPipes);
    $genCode = is_resource($gen) ? proc_close($gen) : 1;
    checkV110($genCode === 0 && is_file($cert) && is_file($key), 'Could not create the TLS fixture certificate');
    $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $port = (int) substr(strrchr($address, ':'), 1);
    $server = proc_open(['openssl', 's_server', '-quiet', '-accept', '127.0.0.1:' . $port,
        '-cert', $cert, '-key', $key, '-www'],
        [1 => ['file', $tlsDir . '/server.log', 'a'], 2 => ['file', $tlsDir . '/server.log', 'a']], $serverPipes);
    try {
        checkV110(is_resource($server), 'Could not start the TLS fixture server');
        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($socket) {
                fclose($socket);
                $ready = true;
                break;
            }
            usleep(50000);
        }
        checkV110($ready, 'TLS fixture server did not start');
        $live = ['panel' => ['url_panel' => 'https://127.0.0.1:' . $port, 'api_key' => 'fixture'], 'api_key' => 'fixture'];
        $rejected = Rebecca::rebeccaApiRequest($live, 'GET', '/api/system', null, true, true, 3);
        checkV110((int) ($rejected['status'] ?? 0) === 0 && !empty($rejected['error']),
            'Default Rebecca API requests reject an untrusted self-signed certificate');
        $live['verify_tls'] = false;
        $accepted = Rebecca::rebeccaApiRequest($live, 'GET', '/api/system', null, true, true, 3);
        checkV110((int) ($accepted['status'] ?? 0) >= 200 && empty($accepted['error']),
            'Explicit TLS opt-out still works for a legacy self-signed Rebecca panel');
    } finally {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
        foreach (glob($tlsDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($tlsDir);
    }
}

// Installer defaults to this repository and refuses a silent upstream replacement.
$repoRoot = dirname(__DIR__, 2);
$installSource = (string) file_get_contents($repoRoot . '/install.sh');
checkV110(str_contains($installSource, 'readonly FAOXIMA_PROJECT_REPOSITORY="alijafari-vb/yet-another-salesbot"')
    && str_contains($installSource, 'FAOXIMA_ALLOW_UPSTREAM_REPOSITORY'),
    'Installer points at the project repository and guards the upstream fallback');
$bash = getenv('FAOXIMA_TEST_BASH') ?: 'bash';
if (PHP_OS_FAMILY === 'Windows' && !is_file($bash)) {
    foreach (['C:/Program Files/Git/usr/bin/bash.exe', 'C:/Program Files/Git/bin/bash.exe'] as $candidate) {
        if (is_file($candidate)) {
            $bash = $candidate;
            break;
        }
    }
}
$syntax = proc_open([$bash, '-n', $repoRoot . '/install.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $syntaxPipes);
$syntaxOut = stream_get_contents($syntaxPipes[1]) . stream_get_contents($syntaxPipes[2]);
fclose($syntaxPipes[1]);
fclose($syntaxPipes[2]);
checkV110(is_resource($syntax) && proc_close($syntax) === 0, 'install.sh shell syntax is valid: ' . $syntaxOut);
$blockedEnv = getenv();
unset($blockedEnv['FAOXIMA_ALLOW_UPSTREAM_REPOSITORY']);
$blockedEnv['FAOXIMA_REPOSITORY'] = 'Mmd-Amir/Faoxima';
$upstream = proc_open([$bash, $repoRoot . '/install.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $upstreamPipes, $repoRoot, $blockedEnv);
$upstreamOut = stream_get_contents($upstreamPipes[1]) . stream_get_contents($upstreamPipes[2]);
fclose($upstreamPipes[1]);
fclose($upstreamPipes[2]);
checkV110(is_resource($upstream) && proc_close($upstream) !== 0
    && str_contains($upstreamOut, 'Refusing to update from upstream'),
    'Installer refuses an unapproved upstream repository override');

// Run the real table.php upgrade pass against an existing checkout_order table.
$upgradeNow = time();
$insertOrder->execute(['up-valid', 'op-up-valid', 'reserved', $upgradeNow + 3600, $upgradeNow, $upgradeNow]);
$insertOrder->execute(['up-expired', 'op-up-expired', 'reserved', $upgradeNow - 10, $upgradeNow, $upgradeNow]);
$insertOrder->execute(['up-null', 'op-up-null', 'reserved', null, $upgradeNow, $upgradeNow]);
$tableDir = sys_get_temp_dir() . '/v1-10-table-' . bin2hex(random_bytes(6));
mkdir($tableDir, 0700, true);
$copyTree = static function (string $from, string $to) use (&$copyTree): void {
    if (!is_dir($to)) {
        mkdir($to, 0700, true);
    }
    foreach (scandir($from) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $source = $from . '/' . $item;
        $target = $to . '/' . $item;
        if (is_dir($source)) {
            $copyTree($source, $target);
        } else {
            copy($source, $target);
        }
    }
};
$removeTree = static function (string $path) use (&$removeTree): void {
    if (is_link($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $removeTree($path . '/' . $item);
    }
    @rmdir($path);
};
copy($repoRoot . '/table.php', $tableDir . '/table.php');
copy($repoRoot . '/function.php', $tableDir . '/function.php');
file_put_contents($tableDir . '/config.php', "<?php\n");
file_put_contents($tableDir . '/botapi.php', "<?php\n");
if (!@symlink($repoRoot . '/src', $tableDir . '/src')) {
    $copyTree($repoRoot . '/src', $tableDir . '/src');
}
if (!@symlink($repoRoot . '/lib', $tableDir . '/lib')) {
    $copyTree($repoRoot . '/lib', $tableDir . '/lib');
}
file_put_contents($tableDir . '/prepend.php', <<<'PHP'
<?php
function telegram($method, $data = [], $token = null) { return ['ok' => true]; }
$domainhosts = 'fixture.invalid';
$dsn = getenv('FAOXIMA_TEST_DSN');
$user = getenv('FAOXIMA_TEST_DB_USER') ?: 'root';
$pass = getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '';
$pdo = new PDO($dsn, $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
preg_match('/host=([^;]+);(?:port=([^;]+);)?(?:dbname=([^;]+))/', $dsn, $m);
$host = $m[1] ?? '127.0.0.1'; $port = (int)($m[2] ?? 3306); $db = $m[3] ?? '';
$connect = new mysqli($host, $user, $pass, $db, $port);
$connect->set_charset('utf8mb4');
$GLOBALS['pdo'] = $pdo; $GLOBALS['connect'] = $connect;
PHP);
$tableProcess = proc_open([
    $php, '-d', 'auto_prepend_file=' . $tableDir . '/prepend.php', '-d', 'display_errors=0', $tableDir . '/table.php',
], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $tablePipes, $tableDir);
$tableOut = stream_get_contents($tablePipes[1]) . stream_get_contents($tablePipes[2]);
fclose($tablePipes[1]);
fclose($tablePipes[2]);
$tableCode = is_resource($tableProcess) ? proc_close($tableProcess) : 1;
$upgradeRows = [];
foreach ($pdo->query("SELECT checkout_id, reservation_state, reservation_expires_at FROM checkout_order
    WHERE checkout_id IN ('up-valid','up-expired','up-null')") as $row) {
    $upgradeRows[$row['checkout_id']] = $row;
}
checkV110($tableCode === 0 && !str_contains($tableOut, 'Internal error')
    && $upgradeRows['up-valid']['reservation_state'] === 'reserved'
    && (int) $upgradeRows['up-valid']['reservation_expires_at'] === $upgradeNow + 3600
    && $upgradeRows['up-expired']['reservation_state'] === 'released'
    && $upgradeRows['up-expired']['reservation_expires_at'] === null
    && $upgradeRows['up-null']['reservation_state'] === 'reserved',
    'The table.php upgrade keeps valid reservations and releases only expired rows: ' . substr($tableOut, 0, 300));
$removeTree($tableDir);

foreach (glob($walletDir . '/*') ?: [] as $file) {
    @unlink($file);
}
@rmdir($walletDir);

echo "V1.10 legacy wallet atomicity, funds ledger rollback, exact allocation, reservation safety, Rebecca TLS and installer repository guards passed.\n";
