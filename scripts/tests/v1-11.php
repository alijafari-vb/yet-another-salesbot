<?php

declare(strict_types=1);

use Faoxima\Admin\Telegram\Handlers\AdminOrderDirectory;
use Faoxima\Admin\Telegram\Handlers\ReceiptMaintenance;
use Faoxima\Admin\Telegram\Handlers\ReceiptRejectionAndInventory;
use Faoxima\Payments\Receipts\CardPaymentRecovery;
use Faoxima\Wallet\Balance\AgentBotWallet;

$mode = $argv[1] ?? null;
if ($mode === 'wallet-cache-throw') {
    eval('namespace Faoxima\Core\Database; final class SelectCache {
        public static function clearSelectCacheRow($table, $field, $value) {
            throw new \RuntimeException("cache_down");
        }
    }');
}

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
date_default_timezone_set('Asia/Tehran');
define('RX_APP_RUNTIME_LOADED', true);
define('REFACTORED_LEGACY_ROOT', dirname(__DIR__, 2));

if (!function_exists('sendmessage')) {
    function sendmessage($owner, $message, $keyboard = null, ...$args): array
    {
        $GLOBALS['v111Sent'][] = [$owner, $message, $keyboard];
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
if (!function_exists('deletemessage')) {
    function deletemessage($chat, $message): array
    {
        return ['ok' => true];
    }
}

function checkV111(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$GLOBALS['pdo'] = $pdo;

if ($mode === 'wallet-cache-throw') {
    [, , $operation, $agentId, $walletFile, $agentAmount, $customerAmount] = $argv;
    $result = $operation === 'credit'
        ? AgentBotWallet::credit($pdo, $agentId, $walletFile, (int) $agentAmount, (int) $customerAmount)
        : AgentBotWallet::charge($pdo, $agentId, $walletFile, (int) $agentAmount, (int) $customerAmount);
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
    return;
}
if ($mode === 'direct-pay') {
    require_once dirname(__DIR__, 2) . '/vpnbot/Default/func.php';
    [, , $gate, $cwd, $orderId] = $argv;
    chdir($cwd);
    $GLOBALS['from_id'] = 'admin-1';
    $GLOBALS['message_id'] = 0;
    $GLOBALS['Confirm_pay'] = '{}';
    $GLOBALS['textbotlang'] = ['Admin' => ['Payment' => ['reviewedpayment' => 'قبلاً بررسی شده است']]];
    $start = fopen($gate, 'r');
    echo "ready\n";
    flock($start, LOCK_SH);
    echo json_encode(DirectPaymentbot($orderId)), PHP_EOL;
    return;
}
if ($mode === 'recover') {
    [, , $gate, $orderId] = $argv;
    $start = fopen($gate, 'r');
    echo "ready\n";
    flock($start, LOCK_SH);
    echo json_encode(CardPaymentRecovery::recover($pdo, $orderId)), PHP_EOL;
    return;
}

$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE user (
    id VARCHAR(64) PRIMARY KEY,
    Balance BIGINT NOT NULL DEFAULT 0,
    agent VARCHAR(10) NOT NULL DEFAULT 'n',
    username VARCHAR(64) NOT NULL DEFAULT 'fixture',
    step VARCHAR(64) NULL,
    nav_state VARCHAR(64) NULL,
    step_stack TEXT NULL,
    Processing_value VARCHAR(255) NULL,
    Processing_value_one VARCHAR(255) NULL,
    Processing_value_tow VARCHAR(255) NULL,
    Processing_value_four VARCHAR(255) NULL
) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE Payment_report (
    id INT AUTO_INCREMENT PRIMARY KEY,
    id_order VARCHAR(191) NOT NULL,
    id_user VARCHAR(64) NOT NULL,
    id_invoice VARCHAR(191) NULL,
    payment_Status VARCHAR(30) NOT NULL,
    Payment_Method VARCHAR(50) NULL,
    price BIGINT NOT NULL,
    time VARCHAR(30) NULL,
    at_updated VARCHAR(30) NULL,
    dec_not_confirmed TEXT NULL,
    UNIQUE KEY uniq_id_order (id_order)
) ENGINE=InnoDB");

$addUser = $pdo->prepare('INSERT INTO user (id, Balance, agent, username, step, nav_state, step_stack, Processing_value)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$addUser->execute(['10', 0, 'f', 'admin', 'home', 'orders', '[]', '']);
$addUser->execute(['201', 0, 'n', 'pay201', 'home', 'orders', '[]', '']);
$addUser->execute(['202', 0, 'n', 'pay202', 'home', 'orders', '[]', '']);
$addUser->execute(['203', 0, 'n', 'pay203', 'home', 'orders', '[]', '']);
$addUser->execute(['204', 0, 'n', 'pay204', 'home', 'orders', '[]', '']);
$addUser->execute(['205', 0, 'n', 'pay205', 'home', 'orders', '[]', '']);
$addUser->execute(['206', 0, 'n', 'pay206', 'home', 'orders', '[]', '']);
$addUser->execute(['207', 0, 'n', 'pay207', 'home', 'orders', '[]', '']);
$addUser->execute(['208', 0, 'n', 'pay208', 'home', 'orders', '[]', '']);
$addUser->execute(['cache201', 1000, 'n', 'cache201', 'home', 'orders', '[]', '']);
$balanceOf = static fn (string $id): int => (int) $pdo->query(
    'SELECT Balance FROM user WHERE id=' . $pdo->quote($id))->fetchColumn();
$paymentStatus = static fn (string $order): string => (string) $pdo->query(
    'SELECT payment_Status FROM Payment_report WHERE id_order=' . $pdo->quote($order))->fetchColumn();
$paymentDec = static fn (string $order): ?string => (($row = $pdo->query(
    'SELECT dec_not_confirmed FROM Payment_report WHERE id_order=' . $pdo->quote($order))->fetch(PDO::FETCH_ASSOC)) !== false)
    ? $row['dec_not_confirmed'] : null;
$jsonBalance = static function (string $path): int {
    $data = json_decode((string) file_get_contents($path), true, 16, JSON_THROW_ON_ERROR);
    return (int) $data['Balance'];
};
$tableExists = static function (string $table) use ($pdo): bool {
    return $pdo->query("SHOW TABLES LIKE '" . str_replace("'", "''", $table) . "'")->fetchColumn() !== false;
};
$insertPayment = $pdo->prepare("INSERT INTO Payment_report
    (id_order, id_user, id_invoice, payment_Status, Payment_Method, price, time, at_updated, dec_not_confirmed)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
$paymentId = static fn (string $order): int => (int) $pdo->query(
    'SELECT id FROM Payment_report WHERE id_order=' . $pdo->quote($order))->fetchColumn();

$race = static function (array $calls): array {
    $file = tempnam(sys_get_temp_dir(), 'fx-v111-race-');
    $gate = fopen($file, 'r');
    flock($gate, LOCK_EX);
    $processes = [];
    try {
        foreach ($calls as $call) {
            $command = array_merge([getenv('FAOXIMA_TEST_PHP') ?: PHP_BINARY, __FILE__, $call[0], $file], array_slice($call, 1));
            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
            checkV111(is_resource($process), 'Could not start concurrent V1.11 worker');
            $processes[] = [$process, $pipes[1]];
            stream_set_timeout($pipes[1], 20);
        }
        foreach ($processes as [, $response]) {
            checkV111(fgets($response) === "ready\n", 'V1.11 worker reached the barrier');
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

$payRoot = sys_get_temp_dir() . '/v1-11-pay-' . bin2hex(random_bytes(6));
foreach (['201', '202', '203', '204', '205', '206', '207', '208'] as $payUser) {
    mkdir($payRoot . '/data/' . $payUser, 0700, true);
    file_put_contents($payRoot . '/data/' . $payUser . '/' . $payUser . '.json', json_encode(['Balance' => 0]));
}

// Auto-created claim schema and claimed -> restoring transitions.
$pdo->exec('DROP TABLE IF EXISTS payment_receipt_claim');
checkV111(!$tableExists(CardPaymentRecovery::TABLE), 'The claim table should not exist before the first confirmation');
$insertPayment->execute(['auto001', '201', 'inv-auto', 'waiting', 'cart to cart', 700, 'now', null, null]);
$autoClaim = CardPaymentRecovery::claim($pdo, 'auto001');
$autoStage = CardPaymentRecovery::stageFor($pdo, 'auto001');
checkV111(!empty($autoClaim['ok']) && $tableExists(CardPaymentRecovery::TABLE)
    && $paymentStatus('auto001') === 'approving'
    && ($autoStage['stage'] ?? '') === CardPaymentRecovery::STAGE_CLAIMED
    && ($autoStage['previous_status'] ?? '') === 'waiting',
    'First confirmation auto-creates the claim table and records the claimed stage before credit');
checkV111(!CardPaymentRecovery::markCredited($pdo, 'auto001')
    && (CardPaymentRecovery::stageFor($pdo, 'auto001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CLAIMED,
    'markCredited refuses a claimed stage until crediting has been recorded');
checkV111(CardPaymentRecovery::restoreClaim($pdo, 'auto001', 'waiting')
    && $paymentStatus('auto001') === 'waiting' && CardPaymentRecovery::stageFor($pdo, 'auto001') === null,
    'Restoring a failed claim clears the claimed stage for a later retry');

// Successful confirmation records credited and marks paid with exactly one wallet credit.
$insertPayment->execute(['success001', '201', 'inv-success', 'waiting', 'cart to cart', 700, 'now', null, null]);
$success = $race([['direct-pay', $payRoot, 'success001']])[0];
$successStage = CardPaymentRecovery::stageFor($pdo, 'success001');
checkV111(!empty($success['ok']) && $paymentStatus('success001') === 'paid'
    && $jsonBalance($payRoot . '/data/201/201.json') === 700
    && ($successStage['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITED
    && ($successStage['previous_status'] ?? '') === 'waiting',
    'A successful confirmation records claimed -> credited -> paid and credits the wallet once');

// Crash after claim and before credit: recovery restores the previous status for re-confirmation.
$insertPayment->execute(['claimed001', '202', 'inv-claimed', 'waiting', 'cart to cart', 300, 'now', null, null]);
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'claimed001')['ok'])
    && $paymentStatus('claimed001') === 'approving',
    'Claimed crash fixture reached approving');
$recoveredClaimed = CardPaymentRecovery::recover($pdo, 'claimed001');
checkV111(!empty($recoveredClaimed['ok']) && ($recoveredClaimed['reason'] ?? '') === 'restored'
    && $paymentStatus('claimed001') === 'waiting'
    && CardPaymentRecovery::stageFor($pdo, 'claimed001') === null
    && $jsonBalance($payRoot . '/data/202/202.json') === 0,
    'Recovering a claimed-only crash restores the previous status without any credit');
$claimedRetry = $race([['direct-pay', $payRoot, 'claimed001']])[0];
checkV111(!empty($claimedRetry['ok']) && $paymentStatus('claimed001') === 'paid'
    && $jsonBalance($payRoot . '/data/202/202.json') === 300
    && (CardPaymentRecovery::stageFor($pdo, 'claimed001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITED,
    'After claimed recovery the normal confirmation can run once and credit exactly once');

// Concurrent recoveries on a claimed stage: only one restores it.
$insertPayment->execute(['claimedrace', '202', 'inv-cr', 'waiting', 'cart to cart', 300, 'now', null, null]);
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'claimedrace')['ok']), 'Claimed race fixture reached approving');
$claimedRace = $race([['recover', 'claimedrace'], ['recover', 'claimedrace']]);
$claimedRaceOks = count(array_filter($claimedRace, static fn (array $r): bool => !empty($r['ok'])));
$claimedRaceRestored = count(array_filter($claimedRace, static fn (array $r): bool => ($r['reason'] ?? '') === 'restored'));
checkV111($claimedRaceOks === 1 && $claimedRaceRestored === 1 && $paymentStatus('claimedrace') === 'waiting'
    && CardPaymentRecovery::stageFor($pdo, 'claimedrace') === null,
    'Two simultaneous recoveries on claimed restore the row exactly once');

// Crash after credit starts and before markCredited: stage=crediting must never auto-restore or mark paid.
$insertPayment->execute(['crediting001', '206', 'inv-crediting', 'waiting', 'cart to cart', 550, 'now', null, null]);
$creditingPath = $payRoot . '/data/206/206.json';
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'crediting001')['ok'])
    && CardPaymentRecovery::markCrediting($pdo, 'crediting001')
    && $paymentStatus('crediting001') === 'approving'
    && (CardPaymentRecovery::stageFor($pdo, 'crediting001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITING,
    'Crediting crash fixture reached approving + crediting');
AgentBotWallet::creditUserFile($creditingPath, 550);
$recoveredCrediting = CardPaymentRecovery::recover($pdo, 'crediting001');
checkV111(empty($recoveredCrediting['ok']) && ($recoveredCrediting['reason'] ?? '') === 'manual_review'
    && $paymentStatus('crediting001') === 'approving'
    && (CardPaymentRecovery::stageFor($pdo, 'crediting001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITING
    && $jsonBalance($creditingPath) === 550
    && str_contains((string) ($recoveredCrediting['message'] ?? ''), 'manual review'),
    'Recovering a crediting-stage crash leaves the row unchanged for manual review and never restores or marks paid');
$repeatCrediting = CardPaymentRecovery::recover($pdo, 'crediting001');
checkV111(empty($repeatCrediting['ok']) && ($repeatCrediting['reason'] ?? '') === 'manual_review'
    && $paymentStatus('crediting001') === 'approving'
    && (CardPaymentRecovery::stageFor($pdo, 'crediting001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITING
    && $jsonBalance($creditingPath) === 550,
    'Repeating recovery on crediting leaves the row and wallet untouched');

// A real failed wallet write while stage is crediting restores the previous status and clears the stage.
$insertPayment->execute(['creditfail001', '208', 'inv-creditfail', 'waiting', 'cart to cart', 325, 'now', null, null]);
$creditFailPath = $payRoot . '/data/208/208.json';
file_put_contents($creditFailPath, '{broken');
$creditFail = $race([['direct-pay', $payRoot, 'creditfail001']])[0];
checkV111(empty($creditFail['ok']) && ($creditFail['reason'] ?? '') === 'credit_failed'
    && !empty($creditFail['claim_restored'])
    && $paymentStatus('creditfail001') === 'waiting'
    && CardPaymentRecovery::stageFor($pdo, 'creditfail001') === null,
    'A failed wallet credit during crediting restores the claim to waiting and removes the stage');

// Successful crediting -> credited -> paid flow with one wallet credit.
$insertPayment->execute(['flow001', '207', 'inv-flow', 'waiting', 'cart to cart', 250, 'now', null, null]);
$flowPath = $payRoot . '/data/207/207.json';
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'flow001')['ok'])
    && CardPaymentRecovery::markCrediting($pdo, 'flow001')
    && (CardPaymentRecovery::stageFor($pdo, 'flow001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITING,
    'Successful flow fixture reached claimed -> crediting');
AgentBotWallet::creditUserFile($flowPath, 250);
checkV111(CardPaymentRecovery::markCredited($pdo, 'flow001')
    && (CardPaymentRecovery::stageFor($pdo, 'flow001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITED,
    'After credit, markCredited conditionally moves crediting -> credited');
$flowPaid = CardPaymentRecovery::recover($pdo, 'flow001');
checkV111(!empty($flowPaid['ok']) && ($flowPaid['reason'] ?? '') === 'marked_paid'
    && $paymentStatus('flow001') === 'paid'
    && $jsonBalance($flowPath) === 250,
    'Recovery after crediting -> credited -> paid settles paid without crediting again');

// Crash after credit and before paid: recovery marks paid without crediting the wallet again.
$insertPayment->execute(['credited001', '203', 'inv-credited', 'waiting', 'cart to cart', 500, 'now', null, null]);
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'credited001')['ok'])
    && CardPaymentRecovery::markCrediting($pdo, 'credited001')
    && CardPaymentRecovery::markCredited($pdo, 'credited001')
    && $paymentStatus('credited001') === 'approving',
    'Credited crash fixture reached approving + credited');
$creditedPath = $payRoot . '/data/203/203.json';
AgentBotWallet::creditUserFile($creditedPath, 500);
$recoveredCredited = CardPaymentRecovery::recover($pdo, 'credited001');
checkV111(!empty($recoveredCredited['ok']) && ($recoveredCredited['reason'] ?? '') === 'marked_paid'
    && $paymentStatus('credited001') === 'paid' && $jsonBalance($creditedPath) === 500
    && (CardPaymentRecovery::stageFor($pdo, 'credited001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITED,
    'Recovering a credited crash marks paid without a second wallet credit');
$repeatCredited = CardPaymentRecovery::recover($pdo, 'credited001');
checkV111(empty($repeatCredited['ok']) && ($repeatCredited['reason'] ?? '') === 'not_needing_recovery'
    && $jsonBalance($creditedPath) === 500,
    'Repeating recovery on a paid row does nothing');

// Concurrent recoveries on credited stage: one marks paid, one observes no recovery needed, wallet unchanged.
$insertPayment->execute(['creditedrace', '204', 'inv-credrace', 'waiting', 'cart to cart', 400, 'now', null, null]);
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'creditedrace')['ok'])
    && CardPaymentRecovery::markCrediting($pdo, 'creditedrace')
    && CardPaymentRecovery::markCredited($pdo, 'creditedrace'), 'Credited race fixture reached credited');
$creditedRacePath = $payRoot . '/data/204/204.json';
AgentBotWallet::creditUserFile($creditedRacePath, 400);
$creditedRace = $race([['recover', 'creditedrace'], ['recover', 'creditedrace']]);
$creditedRaceMarked = count(array_filter($creditedRace, static fn (array $r): bool => ($r['reason'] ?? '') === 'marked_paid'));
$creditedRaceNoop = count(array_filter($creditedRace, static fn (array $r): bool => ($r['reason'] ?? '') === 'not_needing_recovery'));
checkV111($creditedRaceMarked === 1 && $creditedRaceNoop === 1 && $paymentStatus('creditedrace') === 'paid'
    && $jsonBalance($creditedRacePath) === 400,
    'Two simultaneous recoveries on credited mark paid once and never credit the wallet');

// Legacy/unknown approving rows without a usable stage require manual review and stay untouched.
$insertPayment->execute(['legacy001', '204', 'inv-legacy', 'approving', 'cart to cart', 100, 'now', null, null]);
$legacyRecover = CardPaymentRecovery::recover($pdo, 'legacy001');
checkV111(empty($legacyRecover['ok']) && ($legacyRecover['reason'] ?? '') === 'unknown_stage'
    && $paymentStatus('legacy001') === 'approving' && CardPaymentRecovery::stageFor($pdo, 'legacy001') === null,
    'An approving row without a claim stage is left unchanged with an unknown-stage warning');
$insertPayment->execute(['unknown001', '204', 'inv-unknown', 'approving', 'cart to cart', 100, 'now', null, null]);
$stageInsert = $pdo->prepare('INSERT INTO payment_receipt_claim (id_order, stage, previous_status, created_at, updated_at)
    VALUES (?, ?, ?, ?, ?)');
$stageInsert->execute(['unknown001', 'mystery', 'waiting', time(), time()]);
$unknownRecover = CardPaymentRecovery::recover($pdo, 'unknown001');
checkV111(empty($unknownRecover['ok']) && ($unknownRecover['reason'] ?? '') === 'unknown_stage'
    && $paymentStatus('unknown001') === 'approving'
    && (CardPaymentRecovery::stageFor($pdo, 'unknown001')['stage'] ?? '') === 'mystery',
    'An unknown claim stage value is left unchanged with a warning');

// Simultaneous confirmation and recovery on a claimed crash row must never double-credit.
$insertPayment->execute(['mix001', '205', 'inv-mix', 'waiting', 'cart to cart', 600, 'now', null, null]);
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'mix001')['ok']), 'Mixed race fixture reached claimed');
$mixResults = $race([
    ['direct-pay', $payRoot, 'mix001'],
    ['recover', 'mix001'],
]);
$mixStatus = $paymentStatus('mix001');
$mixWallet = $jsonBalance($payRoot . '/data/205/205.json');
$mixStage = CardPaymentRecovery::stageFor($pdo, 'mix001');
checkV111(
    ($mixStatus === 'waiting' && $mixWallet === 0 && $mixStage === null)
    || ($mixStatus === 'paid' && $mixWallet === 600
        && ($mixStage['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITED),
    'Concurrent confirmation and recovery either restore waiting with no credit or settle paid with one credit'
);

// Admin order directory shows approving rows as recovery-needed and exposes the safe recovery action.
$insertPayment->execute(['adminappr001', '201', 'getconfigafterpay|svc', 'waiting', 'cart to cart', 450, 'now', null, null]);
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'adminappr001')['ok']), 'Admin recovery fixture reached claimed');
$adminEntry = $paymentId('adminappr001');
$sourceMethod = new ReflectionMethod(AdminOrderDirectory::class, 'sources');
$sourceMethod->setAccessible(true);
[$receiptSql, $receiptParams] = $sourceMethod->invoke(null, 'receipts', null);
checkV111(str_contains($receiptSql, "payment_Status IN ('waiting','approving')"), 'Receipt list source includes approving rows');
$statusMethod = new ReflectionMethod(AdminOrderDirectory::class, 'status');
$statusMethod->setAccessible(true);
checkV111($statusMethod->invoke(null, 'r', 'approving') === ['⚠️', 'نیازمند بررسی/بازیابی'],
    'Approving receipts get the recovery-needed status label');
$GLOBALS['from_id'] = '10';
$GLOBALS['message_id'] = null;
$GLOBALS['callback_query_id'] = null;
$GLOBALS['v111Sent'] = [];
$detailsMethod = new ReflectionMethod(AdminOrderDirectory::class, 'details');
$detailsMethod->setAccessible(true);
$detailsMethod->invoke(null, $pdo, '10', 'r', (string) $adminEntry, 'oadm:receipts:t:d:1');
$detailsReply = $GLOBALS['v111Sent'][array_key_last($GLOBALS['v111Sent'] ?? [])] ?? null;
$detailsText = (string) ($detailsReply[1] ?? '');
$detailsKeyboard = json_encode($detailsReply[2] ?? [], JSON_UNESCAPED_UNICODE) ?: '';
checkV111(str_contains($detailsText, 'نیازمند بررسی/بازیابی')
    && str_contains($detailsText, 'claimed')
    && str_contains($detailsKeyboard, 'oadm_r:x:' . $adminEntry . ':receipts:t:d:1'),
    'Admin receipt details show the stage and the guarded recovery button');
$GLOBALS['v111Sent'] = [];
AdminOrderDirectory::handle($pdo, '10', 'oadm:receipts:t:d:1', [], ['id' => '10', 'Processing_value' => '']);
$listReply = $GLOBALS['v111Sent'][array_key_last($GLOBALS['v111Sent'] ?? [])] ?? null;
checkV111(str_contains(json_encode($listReply[2] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', 'oadm_d:r:' . $adminEntry . ':receipts:t:d:1')
    && str_contains(json_encode($listReply[2] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '', 'نیازمند بررسی/بازیابی'),
    'Receipt list displays approving rows with the recovery-needed label');
$GLOBALS['v111Sent'] = [];
$handled = AdminOrderDirectory::handle($pdo, '10', 'oadm_r:x:' . $adminEntry . ':receipts:t:d:1', [], ['id' => '10', 'Processing_value' => '']);
$recoveryReply = $GLOBALS['v111Sent'][array_key_last($GLOBALS['v111Sent'] ?? [])] ?? null;
checkV111($handled === true && $paymentStatus('adminappr001') === 'waiting'
    && CardPaymentRecovery::stageFor($pdo, 'adminappr001') === null
    && str_contains((string) ($recoveryReply[1] ?? ''), 'بازیابی انجام شد'),
    'The admin recovery callback restores a claimed receipt to waiting status');
$insertPayment->execute(['admincredit001', '201', 'getconfigafterpay|svc', 'waiting', 'cart to cart', 450, 'now', null, null]);
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'admincredit001')['ok'])
    && CardPaymentRecovery::markCrediting($pdo, 'admincredit001'), 'Admin crediting fixture reached crediting');
$adminCreditingEntry = $paymentId('admincredit001');
$GLOBALS['v111Sent'] = [];
$detailsMethod->invoke(null, $pdo, '10', 'r', (string) $adminCreditingEntry, 'oadm:receipts:t:d:1');
$creditingDetailsReply = $GLOBALS['v111Sent'][array_key_last($GLOBALS['v111Sent'] ?? [])] ?? null;
$creditingDetailsText = (string) ($creditingDetailsReply[1] ?? '');
$creditingDetailsKeyboard = json_encode($creditingDetailsReply[2] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
checkV111(str_contains($creditingDetailsText, 'crediting')
    && str_contains($creditingDetailsText, 'نیازمند بررسی دستی')
    && !str_contains($creditingDetailsKeyboard, 'oadm_r:x:' . $adminCreditingEntry),
    'Admin receipt details warn that a crediting stage requires manual review and hide the automatic recovery action');
$GLOBALS['v111Sent'] = [];
AdminOrderDirectory::handle($pdo, '10', 'oadm_r:x:' . $adminCreditingEntry . ':receipts:t:d:1', [], ['id' => '10', 'Processing_value' => '']);
$creditingRecoveryReply = $GLOBALS['v111Sent'][array_key_last($GLOBALS['v111Sent'] ?? [])] ?? null;
checkV111($paymentStatus('admincredit001') === 'approving'
    && (CardPaymentRecovery::stageFor($pdo, 'admincredit001')['stage'] ?? '') === CardPaymentRecovery::STAGE_CREDITING
    && str_contains((string) ($creditingRecoveryReply[1] ?? ''), 'نیازمند بررسی دستی'),
    'The admin recovery callback for a crediting stage returns a manual-review warning without changing the row');
$insertPayment->execute(['admincred001', '201', 'getconfigafterpay|svc', 'waiting', 'cart to cart', 450, 'now', null, null]);
checkV111(!empty(CardPaymentRecovery::claim($pdo, 'admincred001')['ok'])
    && CardPaymentRecovery::markCrediting($pdo, 'admincred001')
    && CardPaymentRecovery::markCredited($pdo, 'admincred001'), 'Admin credited recovery fixture reached credited');
$GLOBALS['v111Sent'] = [];
AdminOrderDirectory::handle($pdo, '10', 'oadm_r:x:' . $paymentId('admincred001') . ':receipts:t:d:1', [], ['id' => '10', 'Processing_value' => '']);
checkV111($paymentStatus('admincred001') === 'paid'
    && $jsonBalance($payRoot . '/data/201/201.json') === 700,
    'The admin recovery callback marks a credited receipt paid without another wallet credit');

// Direct status writes in receipt handlers cannot overwrite paid/approving rows.
$pdo->exec('DELETE FROM Payment_report');
$pdo->exec('DELETE FROM payment_receipt_claim');
$insertPayment->execute(['crypto-app', '203', 'c', 'approving', 'crypto', 100, 'now', null, 'old']);
$insertPayment->execute(['crypto-paid', '203', 'c', 'paid', 'crypto', 100, 'now', null, 'old']);
$insertPayment->execute(['crypto-wait', '203', 'c', 'manual_review', 'crypto', 100, 'now', null, 'old']);
checkV111(!ReceiptRejectionAndInventory::rejectManualCrypto($pdo, 'crypto-app', 'reason')
    && $paymentStatus('crypto-app') === 'approving' && $paymentDec('crypto-app') === 'old',
    'Manual crypto reject leaves approving rows untouched');
checkV111(!ReceiptRejectionAndInventory::rejectManualCrypto($pdo, 'crypto-paid', 'reason')
    && $paymentStatus('crypto-paid') === 'paid' && $paymentDec('crypto-paid') === 'old',
    'Manual crypto reject leaves paid rows untouched');
checkV111(ReceiptRejectionAndInventory::rejectManualCrypto($pdo, 'crypto-wait', 'reason')
    && $paymentStatus('crypto-wait') === 'reject' && $paymentDec('crypto-wait') === 'reason'
    && !ReceiptRejectionAndInventory::rejectManualCrypto($pdo, 'crypto-wait', 'again'),
    'Manual crypto reject atomically rejects only the allowed pending row');

$pdo->exec('DELETE FROM Payment_report');
$insertPayment->execute(['maint-wait', '203', 'c', 'waiting', 'cart to cart', 100, 'now', null, null]);
$insertPayment->execute(['maint-app', '203', 'c', 'approving', 'cart to cart', 100, 'now', null, null]);
$insertPayment->execute(['maint-paid', '203', 'c', 'paid', 'cart to cart', 100, 'now', null, null]);
$deletedPending = ReceiptMaintenance::softDeletePending($pdo);
checkV111($deletedPending === 1 && $paymentStatus('maint-wait') === 'reject'
    && $paymentStatus('maint-app') === 'approving' && $paymentStatus('maint-paid') === 'paid',
    'Bulk receipt maintenance rejects only waiting rows and preserves approving/paid rows');

// SelectCache failures after a committed wallet move must not turn success into db_error.
$cacheDir = sys_get_temp_dir() . '/v1-11-cache-' . bin2hex(random_bytes(6));
mkdir($cacheDir, 0700, true);
$cacheWallet = $cacheDir . '/cache.json';
file_put_contents($cacheWallet, json_encode(['Balance' => 1000]));
$php = getenv('FAOXIMA_TEST_PHP') ?: PHP_BINARY;
$runCache = static function (string $operation, int $agentAmount, int $customerAmount) use ($php, $cacheWallet): array {
    $process = proc_open([
        $php, __FILE__, 'wallet-cache-throw', $operation, 'cache201', $cacheWallet,
        (string) $agentAmount, (string) $customerAmount,
    ], [1 => ['pipe', 'w'], 2 => STDERR], $pipes);
    checkV111(is_resource($process), 'Could not start cache failure worker');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    $exit = proc_close($process);
    $decoded = json_decode(trim((string) $output), true);
    checkV111($exit === 0 && is_array($decoded), 'Cache failure worker returned JSON');
    return $decoded;
};
$cacheCharge = $runCache('charge', 300, 400);
checkV111(!empty($cacheCharge['ok']) && ($cacheCharge['reason'] ?? '') === 'charged'
    && $balanceOf('cache201') === 700 && $jsonBalance($cacheWallet) === 600,
    'A SelectCache failure after charge commit keeps the committed balances and returns success');
$cacheCredit = $runCache('credit', 300, 400);
checkV111(!empty($cacheCredit['ok']) && ($cacheCredit['reason'] ?? '') === 'credited'
    && $balanceOf('cache201') === 1000 && $jsonBalance($cacheWallet) === 1000,
    'A SelectCache failure after credit commit keeps the committed balances and returns success');

// Source wiring checks for the admin/receipt protections documented in the evidence.
$root = dirname(__DIR__, 2);
$adminDirectorySource = (string) file_get_contents($root . '/src/Admin/Telegram/Handlers/AdminOrderDirectory.php');
$rejectSource = (string) file_get_contents($root . '/src/Admin/Telegram/Handlers/ReceiptRejectionAndInventory.php');
$maintenanceSource = (string) file_get_contents($root . '/src/Admin/Telegram/Handlers/ReceiptMaintenance.php');
$tableSource = (string) file_get_contents($root . '/table.php');
$legacyFuncSource = (string) file_get_contents($root . '/vpnbot/Default/func.php');
checkV111(str_contains($adminDirectorySource, 'CardPaymentRecovery::ensureSchema')
    && str_contains($adminDirectorySource, 'CardPaymentRecovery::recover')
    && str_contains($adminDirectorySource, 'oadm_r:x:')
    && str_contains($rejectSource, "payment_Status NOT IN ('paid', 'approving', 'reject')")
    && !str_contains($rejectSource, 'Db::update("Payment_report", "payment_Status", "reject"')
    && str_contains($maintenanceSource, "payment_Status = 'waiting'")
    && str_contains($tableSource, 'payment_receipt_claim')
    && str_contains($legacyFuncSource, 'CardPaymentRecovery::markCrediting')
    && str_contains($legacyFuncSource, 'CardPaymentRecovery::markCredited'),
    'V1.11 recovery, status guards and schema wiring are present');

$removeTree = static function (string $path) use (&$removeTree): void {
    if (!is_dir($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item !== '.' && $item !== '..') {
            $removeTree($path . '/' . $item);
        }
    }
    @rmdir($path);
};
$removeTree($payRoot);
$removeTree($cacheDir);

echo "V1.11 card-payment claim recovery, admin recovery action, status write guards and post-commit cache handling passed.\n";
