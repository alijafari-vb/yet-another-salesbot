<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerCreditConflict;
use Faoxima\Orders\Checkout\SellerPeriodClose;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function checkCredit(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function creditDb(): PDO
{
    return new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database'),
        getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_EMULATE_PREPARES => false]);
}

function creditAttempt(callable $action): array
{
    try {
        return ['value' => $action()];
    } catch (SellerCreditConflict $error) {
        return ['conflict' => $error->getMessage()];
    }
}

function issueCredit(PDO $pdo, int $seller, int $draft): ?string
{
    return CheckoutInvoices::issue($pdo, $seller, 'fixture-customer', $draft, time())['invoice_id'] ?? null;
}

if (($argv[1] ?? null) === '--worker') {
    [, , $barrier, $seller, $operation, $input] = $argv;
    $pdo = creditDb();
    touch($barrier);
    echo json_encode(creditAttempt(static fn () => match ($operation) {
        'owner-confirm' => \Faoxima\Orders\Checkout\OwnerOrder::confirm($pdo, 'erfshop', 77101, $input),
        'owner-quote' => \Faoxima\Orders\Checkout\OwnerQuote::open($pdo, 'erfshop', 77101, $input, 'office', 'ali'),
        'buy' => issueCredit($pdo, (int) $seller, (int) $input),
        'pay' => CheckoutInvoices::acceptVerifiedPayment($pdo, (int) $seller, $input, 'verified-receipt', 95000),
        'expire' => CheckoutDrafts::expire($pdo, (int) $seller, (int) $input, time()),
        'deposit' => SellerCredit::deposit($pdo, (int) $seller, $input, 20000, time()),
        'settle' => SellerCredit::settle($pdo, (int) $seller, $input, 20000, time()),
        'refund' => applyFixtureRefund($pdo, (int) $seller, substr($input, 0, 32), 'verified-receipt', substr($input, 33), 40000),
        'close' => SellerPeriodClose::close($pdo, (int) $seller, json_decode($input, true, 16, JSON_THROW_ON_ERROR), time()),
    }), JSON_THROW_ON_ERROR);
    exit;
}

// Hold the same account locks every worker needs until all processes have reached the checkout step.
function compete(PDO $pdo, array $operations, ?int $suspendSeller = null): array
{
    $directory = sys_get_temp_dir() . '/yasb-credit-' . bin2hex(random_bytes(12));
    checkCredit(mkdir($directory, 0700), 'Could not create the worker barrier');
    $workers = [];
    try {
        $pdo->beginTransaction();
        $sellers = array_values(array_unique(array_column($operations, 0)));
        $placeholders = implode(',', array_fill(0, count($sellers), '?'));
        $locks = $pdo->prepare("SELECT tenant_id FROM checkout_seller_credit WHERE tenant_id IN ($placeholders) ORDER BY tenant_id FOR UPDATE");
        $locks->execute($sellers);
        $locks->fetchAll();
        foreach ($operations as $index => [$seller, $operation, $input]) {
            $marker = "$directory/$index";
            $process = proc_open([PHP_BINARY, __FILE__, '--worker', $marker, (string) $seller, $operation, (string) $input],
                [1 => ['pipe', 'w'], 2 => ['file', "$directory/$index.log", 'w']], $pipes);
            checkCredit(is_resource($process), 'Could not start a finance worker');
            $workers[] = [$process, $pipes[1], $marker];
        }
        foreach ($workers as [, , $marker]) {
            $deadline = microtime(true) + 10;
            while (!is_file($marker) && microtime(true) < $deadline) {
                usleep(10000);
                clearstatcache(true, $marker);
            }
            checkCredit(is_file($marker), 'A worker did not reach the barrier');
        }
        if ($suspendSeller !== null) {
            $pdo->prepare('UPDATE checkout_seller_credit SET suspended = 1 WHERE tenant_id = ?')->execute([$suspendSeller]);
        }
        $pdo->commit();
        $results = [];
        foreach ($workers as [$process, $pipe, $marker]) {
            $output = stream_get_contents($pipe);
            fclose($pipe);
            checkCredit(proc_close($process) === 0, 'Worker failed: ' . file_get_contents($marker . '.log'));
            $results[] = json_decode($output, true, 8, JSON_THROW_ON_ERROR);
        }
        return $results;
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        foreach ($workers as [$process, $pipe]) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
            if (is_resource($process)) {
                proc_terminate($process);
                proc_close($process);
            }
        }
        foreach (glob("$directory/*") as $entry) {
            unlink($entry);
        }
        rmdir($directory);
    }
}

$pdo = creditDb();
$pdo->exec(CheckoutDrafts::tableDdl());
foreach (CheckoutInvoices::schema() as $statement) {
    $pdo->exec($statement);
}

function creditQuote(PDO $pdo, int $seller, string $reference, ?int $cost = 60000, ?int $at = null, ?int $points = null): int
{
    $quote = CheckoutDrafts::open($pdo, $seller, 'fixture-customer', $reference, 'getconfigafterpay|trial', 95000,
        $at ?? time(), null, null, $cost, $points);
    checkCredit($quote !== null, 'Could not create a quote');
    return (int) $quote['id'];
}

function assertStatement(PDO $pdo, int $seller, int $held, int $debt, int $settled, int $available): void
{
    $statement = SellerCredit::statement($pdo, $seller);
    foreach (['reservedToman' => $held, 'outstandingToman' => $debt, 'settledToman' => $settled,
        'availableToman' => $available, 'capturedToman' => $debt + $settled, 'reconciled' => true] as $key => $value) {
        checkCredit(($statement[$key] ?? null) === $value, "Unexpected seller $seller statement at $key");
    }
}

checkCredit(SellerCredit::statement($pdo, 21) === null, 'Unregistered seller has a statement');
checkCredit(SellerCredit::journal($pdo, 21) === null, 'Unregistered seller has a wholesale journal');
SellerCredit::configure($pdo, 21, 60000, false);
SellerCredit::configure($pdo, 22, 60000, false);
foreach ([21, 22] as $seller) {
    $opening = SellerCredit::journal($pdo, $seller);
    checkCredit($opening['totalDebitToman'] === '0' && $opening['totalCreditToman'] === '0'
        && $opening['journalReceivableToman'] === '0' && $opening['reconciled'], 'Credit limits generated opening revenue');
}
$operations = [];
foreach ([21, 22] as $seller) {
    foreach (['first', 'second'] as $reference) {
        $operations[] = [$seller, 'buy', creditQuote($pdo, $seller, $reference)];
    }
}
$invoices = $winningDrafts = [];
foreach (compete($pdo, $operations) as $index => $outcome) {
    [$seller, , $draft] = $operations[$index];
    if (isset($outcome['value'])) {
        checkCredit(!isset($invoices[$seller]) && is_string($outcome['value']), 'Seller spent the same last credit twice');
        $invoices[$seller] = $outcome['value'];
        $winningDrafts[$seller] = $draft;
    } else {
        checkCredit($outcome === ['conflict' => 'credit_limit'], 'Wrong competing purchase result');
    }
}
checkCredit(count($invoices) === 2, 'Expected one purchase per seller');
checkCredit((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn() === 2, 'Rejected purchases left invoices');
foreach ([21, 22] as $seller) {
    assertStatement($pdo, $seller, 60000, 0, 0, 0);
    checkCredit(issueCredit($pdo, $seller, $winningDrafts[$seller]) === $invoices[$seller], 'Invoice retry changed its ID');
}
checkCredit(creditAttempt(fn () => SellerCredit::configure($pdo, 21, 59999, false)) === ['conflict' => 'credit_limit'], 'Reduced limit under exposure');
checkCredit(creditAttempt(fn () => SellerCredit::settle($pdo, 21, 'not-yet-debt', 1, time())) === ['conflict' => 'settlement_exceeds_debt'], 'Settlement consumed a hold');
checkCredit(CheckoutInvoices::acceptVerifiedPayment($pdo, 21, $invoices[22], 'wrong-seller', 95000) === 'not_found', 'Cross-seller payment accepted');

$driver = new class implements CheckoutDeliveryDriver {
    public bool $fail = false;

    public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void
    {
        if ($this->fail) {
            throw new RuntimeException('Synthetic provider retry');
        }
    }
};

foreach ([21, 22] as $seller) {
    $invoice = $invoices[$seller];
    checkCredit(CheckoutInvoices::acceptVerifiedPayment($pdo, $seller, $invoice, 'verified-receipt', 95000) === 'ready_for_delivery',
        'Verified payment did not open delivery');
    checkCredit(CheckoutDrafts::expire($pdo, $seller, $winningDrafts[$seller], time() + RX_CK_CHOICE_TTL), 'Paid draft did not expire');
    assertStatement($pdo, $seller, 60000, 0, 0, 0);
    checkCredit(SellerCredit::journalDocument($pdo, $seller, 'capture', $invoice) === null,
        'Payment alone posted a wholesale delivery');
    $beforeDelivery = SellerCredit::journal($pdo, $seller);
    checkCredit($beforeDelivery['totalDebitToman'] === '0' && $beforeDelivery['heldToman'] === '60000'
        && $beforeDelivery['reserveDifferenceToman'] === '0', 'A credit hold entered the wholesale journal');
}
$suspendedDraft = creditQuote($pdo, 21, 'suspension');
checkCredit(compete($pdo, [[21, 'buy', $suspendedDraft]], 21) === [['conflict' => 'seller_suspended']],
    'A purchase waiting on the credit lock bypassed suspension');
foreach ([21, 22] as $seller) {
    assertStatement($pdo, $seller, 60000, 0, 0, 0);
    $driver->fail = true;
    checkCredit(CheckoutDelivery::run($pdo, $seller, $invoices[$seller], $driver) === 'retry', 'Synthetic delivery did not retry');
    assertStatement($pdo, $seller, 60000, 0, 0, 0);
    $driver->fail = false;
    checkCredit(CheckoutDelivery::run($pdo, $seller, $invoices[$seller], $driver) === 'delivered', 'Paid delivery stopped after suspension');
    checkCredit(CheckoutDelivery::run($pdo, $seller, $invoices[$seller], $driver) === 'delivered', 'Delivered invoice replay changed state');
    assertStatement($pdo, $seller, 0, 60000, 0, 0);
}
checkCredit((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn() === 2, 'Suspension left an extra invoice');

$settlements = compete($pdo, [[21, 'settle', 'transfer-1'], [21, 'settle', 'transfer-1'], [22, 'settle', 'transfer-1'], [22, 'settle', 'transfer-1']]);
foreach ([21, 22] as $index => $seller) {
    $outcomes = array_column(array_slice($settlements, $index * 2, 2), 'value');
    sort($outcomes);
    checkCredit($outcomes === ['recorded', 'replayed'], 'Each seller should record one of the repeated settlements');
    assertStatement($pdo, $seller, 0, 40000, 20000, 20000);
    checkCredit(creditAttempt(fn () => SellerCredit::settle($pdo, $seller, 'transfer-1', 1, time())) === ['conflict' => 'settlement_reference_conflict'],
        'Changed settlement replay was accepted');
    checkCredit(creditAttempt(fn () => SellerCredit::settle($pdo, $seller, 'too-much', 40001, time())) === ['conflict' => 'settlement_exceeds_debt'],
        'Oversettlement was accepted');
}
checkCredit(creditAttempt(fn () => issueCredit($pdo, 21, creditQuote($pdo, 21, 'held-back', 20000))) === ['conflict' => 'seller_suspended'],
    'Settlement inadvertently restored a suspended seller');
$draft = creditQuote($pdo, 22, 'expiry', 20000, time() - RX_CK_CHOICE_TTL + 30);
$invoice = issueCredit($pdo, 22, $draft);
checkCredit(is_string($invoice), 'Second seller could not spend its newly available credit');
assertStatement($pdo, 22, 20000, 40000, 20000, 0);
checkCredit(CheckoutDrafts::expire($pdo, 22, $draft, time() + 31), 'Unpaid draft did not expire');
checkCredit(!CheckoutDrafts::expire($pdo, 22, $draft, time() + 31), 'Expiry ran again');
checkCredit(CheckoutInvoices::acceptVerifiedPayment($pdo, 22, $invoice, 'late-receipt', 95000) === 'conflict', 'Expired hold accepted payment');
assertStatement($pdo, 22, 0, 40000, 20000, 20000);
assertStatement($pdo, 21, 0, 40000, 20000, 20000);
checkCredit(creditAttempt(fn () => issueCredit($pdo, 22, creditQuote($pdo, 22, 'missing-price', null))) === ['conflict' => 'credit_terms_unavailable'],
    'An enrolled seller could issue without wholesale terms');
checkCredit(creditAttempt(fn () => issueCredit($pdo, 23, creditQuote($pdo, 23, 'missing-account'))) === ['conflict' => 'credit_terms_unavailable'],
    'Wholesale was ignored for a seller without an account');
checkCredit(is_string(issueCredit($pdo, 23, creditQuote($pdo, 23, 'legacy', null))), 'Legacy checkout path changed');

$competingRepayments = compete($pdo, [[21, 'settle', 'transfer-2'], [21, 'settle', 'transfer-3'], [21, 'settle', 'transfer-4']]);
checkCredit(array_count_values(array_column($competingRepayments, 'value')) === ['recorded' => 2]
    && array_count_values(array_column($competingRepayments, 'conflict')) === ['settlement_exceeds_debt' => 1],
    'Distinct repayments exceeded remaining debt');
assertStatement($pdo, 21, 0, 0, 60000, 60000);
assertStatement($pdo, 22, 0, 40000, 20000, 20000);

echo "Seller credit passed: 4 simultaneous purchases, 2 invoices, blocked suspension, 2 captures, 4 recorded repayments, 1 expired hold. Final debt/available in toman: seller 21 0/60000, seller 22 40000/20000.\n";

function applyFixtureRefund(PDO $pdo, int $seller, string $invoice, string $payment, string $receipt, int $amount): string
{
    return \Faoxima\Orders\Checkout\CheckoutRefunds::record($pdo, $seller, $invoice, $payment, $receipt, $amount, time());
}

checkCredit(applyFixtureRefund($pdo, 21, $invoices[22], 'verified-receipt', 'refund-a', 30000) === 'not_found',
    'A matching amount and payment reference did not authorize refund of another seller');
checkCredit(applyFixtureRefund($pdo, 21, $invoices[21], 'wrong-payment', 'refund-a', 30000) === 'payment_mismatch',
    'Wrong payment reference was accepted');
checkCredit(applyFixtureRefund($pdo, 22, $invoice, 'verified-receipt', 'not-paid', 1) === 'not_refundable',
    'An expired unpaid invoice was refunded');
$pdo->exec("CREATE TRIGGER reject_refund_credit BEFORE UPDATE ON checkout_seller_credit FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture reversal failure'");
try {
    applyFixtureRefund($pdo, 21, $invoices[21], 'verified-receipt', 'refund-a', 30000);
    throw new RuntimeException('An error recording the reversal did not stop the refund');
} catch (PDOException $error) {
    checkCredit($error->getCode() === '45000', 'Unexpected error on the reversal failure path');
}
$pdo->exec('DROP TRIGGER reject_refund_credit');
checkCredit((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_refund')->fetchColumn() === 0,
    'Failed wholesale reversal left a refund receipt');
checkCredit(applyFixtureRefund($pdo, 21, $invoices[21], 'verified-receipt', 'refund-a', 30000) === 'recorded',
    'Partial refund after debt was settled could not be recorded');
checkCredit(applyFixtureRefund($pdo, 21, $invoices[21], 'verified-receipt', 'refund-a', 30000) === 'replayed',
    'Refund was not idempotent');
checkCredit(applyFixtureRefund($pdo, 21, $invoices[21], 'verified-receipt', 'refund-a', 30001) === 'reference_conflict',
    'A changed refund with the same receipt was accepted');
checkCredit(applyFixtureRefund($pdo, 21, $invoices[21], 'verified-receipt', 'refund-over', 65001) === 'exceeds_payment',
    'Refund exceeded the original payment');
$statement = SellerCredit::statement($pdo, 21);
checkCredit($statement['refundedWholesaleToman'] === 18947 && $statement['prepaidToman'] === 18947
    && $statement['outstandingToman'] === 0 && $statement['availableToman'] === 60000 && $statement['reconciled'],
    'Refund after settlement was not recorded as seller credit');
checkCredit(applyFixtureRefund($pdo, 21, $invoices[21], 'verified-receipt', 'refund-b', 65000) === 'recorded',
    'The final refund could not recover the rounding remainder');
$statement = SellerCredit::statement($pdo, 21);
checkCredit($statement['prepaidToman'] === 60000 && $statement['refundedWholesaleToman'] === 60000 && $statement['reconciled'],
    'A full refund did not reverse the full original wholesale amount');
checkCredit(applyFixtureRefund($pdo, 22, $invoices[22], 'verified-receipt', 'refund-a', 19000) === 'recorded',
    'Another seller should be able to use an independent receipt with the same reference');
$statement = SellerCredit::statement($pdo, 22);
checkCredit($statement['prepaidToman'] === 0 && $statement['refundedWholesaleToman'] === 12000
    && $statement['outstandingToman'] === 28000 && $statement['availableToman'] === 32000 && $statement['reconciled'],
    'Refund should first reduce the unsettled amount for the same seller');
$alphaSale = CheckoutInvoices::find($pdo, 21, 'fixture-customer', $invoices[21]);
$betaSale = CheckoutInvoices::find($pdo, 22, 'fixture-customer', $invoices[22]);
checkCredit((int) $alphaSale['refunded_toman'] === 95000 && (int) $betaSale['refunded_toman'] === 19000,
    'Invoice did not track customer refund independently of the wholesale reversal');

SellerCredit::configure($pdo, 21, 60000, false);
$newSale = issueCredit($pdo, 21, creditQuote($pdo, 21, 'use-prepaid', 25000));
checkCredit(is_string($newSale) && CheckoutInvoices::acceptVerifiedPayment($pdo, 21, $newSale, 'new-payment', 95000) === 'ready_for_delivery'
    && CheckoutDelivery::run($pdo, 21, $newSale, $driver) === 'delivered', 'A follow-up delivery could not use seller credit');
$statement = SellerCredit::statement($pdo, 21);
checkCredit($statement['prepaidToman'] === 35000 && $statement['outstandingToman'] === 0 && $statement['availableToman'] === 60000
    && $statement['reconciled'], 'Settled refund credit was not carried to the next sale');
echo "Refund tracking passed: seller 21 retail refund 95000, wholesale reversal 60000, next-sale prepaid 35000. Seller 22 retail refund 19000, wholesale reversal 12000, debt 28000.\n";

$outcomes = array_column(compete($pdo, [[22, 'refund', $invoices[22] . ':racing-1'], [22, 'refund', $invoices[22] . ':racing-2']]), 'value');
sort($outcomes);
checkCredit($outcomes === ['exceeds_payment', 'recorded'], 'Concurrent refunds exceeded the remaining payment');
$statement = SellerCredit::statement($pdo, 22);
checkCredit($statement['outstandingToman'] === 2737 && $statement['refundedWholesaleToman'] === 37263 && $statement['reconciled'],
    'Concurrent refund was posted more than once');
echo "Concurrent refunds: one 40000-toman refund recorded, one rejected, seller 22 ending debt 2737.\n";

foreach ([21 => ['205000', '-35000'], 22 => ['117263', '2737']] as $seller => [$turnover, $netReceivable]) {
    $journal = SellerCredit::journal($pdo, $seller);
    checkCredit($journal['totalDebitToman'] === $turnover && $journal['totalCreditToman'] === $turnover
        && $journal['journalReceivableToman'] === $netReceivable
        && $journal['receivableDifferenceToman'] === '0' && $journal['reserveDifferenceToman'] === '0'
        && $journal['reconciled'], 'Wholesale journal did not balance after retries and refunds');
    $capture = SellerCredit::journalDocument($pdo, $seller, 'capture', $invoices[$seller]);
    checkCredit($capture['invoiceId'] === $invoices[$seller] && $capture['lines'] === [
        ['account' => 'seller_receivable', 'side' => 'debit', 'amountToman' => '60000'],
        ['account' => 'wholesale_sales', 'side' => 'credit', 'amountToman' => '60000'],
    ], 'Capture did not produce the expected document');
    $settlement = SellerCredit::journalDocument($pdo, $seller, 'settlement', 'transfer-1');
    checkCredit($settlement['invoiceId'] === null && $settlement['lines'] === [
        ['account' => 'settlement_clearing', 'side' => 'debit', 'amountToman' => '20000'],
        ['account' => 'seller_receivable', 'side' => 'credit', 'amountToman' => '20000'],
    ], 'Settlement was attributed to the wrong accounting document');
    $amount = $seller === 21 ? '18947' : '12000';
    $refund = SellerCredit::journalDocument($pdo, $seller, 'refund', 'refund-a');
    checkCredit($refund['invoiceId'] === $invoices[$seller] && $refund['lines'] === [
        ['account' => 'wholesale_returns', 'side' => 'debit', 'amountToman' => $amount],
        ['account' => 'seller_receivable', 'side' => 'credit', 'amountToman' => $amount],
    ], 'Same-named refund documents crossed seller scopes or used retail amounts');
}
checkCredit(SellerCredit::journalDocument($pdo, 21, 'capture', $invoices[22]) === null
    && SellerCredit::journalDocument($pdo, 22, 'settlement', 'transfer-2') === null
    && SellerCredit::journalDocument($pdo, 22, 'refund', 'refund-b') === null, 'Cross-seller documents were exposed');

$pdo->beginTransaction();
try {
    $pdo->exec('UPDATE checkout_seller_credit SET outstanding_toman = outstanding_toman + 7, reserved_toman = 11 WHERE tenant_id = 22');
    $journal = SellerCredit::journal($pdo, 22);
    checkCredit($journal['receivableDifferenceToman'] === '-7' && $journal['reserveDifferenceToman'] === '-11'
        && !$journal['reconciled'] && !SellerCredit::statement($pdo, 22)['reconciled'], 'A stored discrepancy was hidden');
} finally {
    $pdo->rollBack();
}

$largeAmount = 6000000000000000000;
SellerCredit::configure($pdo, 24, $largeAmount, false);
foreach (['large-1', 'large-2'] as $reference) {
    $quote = CheckoutDrafts::open($pdo, 24, 'fixture-customer', $reference, 'getconfigafterpay|trial', $largeAmount,
        time(), null, null, $largeAmount);
    $largeInvoice = issueCredit($pdo, 24, (int) $quote['id']);
    checkCredit(is_string($largeInvoice) && CheckoutInvoices::acceptVerifiedPayment($pdo, 24, $largeInvoice, $reference, $largeAmount) === 'ready_for_delivery'
        && CheckoutDelivery::run($pdo, 24, $largeInvoice, $driver) === 'delivered'
        && SellerCredit::settle($pdo, 24, $reference, $largeAmount, time()) === 'recorded', 'Large-value checkout did not complete');
}
$journal = SellerCredit::journal($pdo, 24);
checkCredit($journal['totalDebitToman'] === '24000000000000000000' && $journal['totalCreditToman'] === '24000000000000000000'
    && $journal['journalReceivableToman'] === '0' && $journal['reconciled'], 'Journal totals exceeded integer precision');
echo "Wholesale journal passed: two isolated sellers, balanced capture/settlement/refund documents, zero unexplained differences, detected injected discrepancies, exact large totals.\n";

require __DIR__ . '/fixtures/seller-period-journal.php';
require __DIR__ . '/fixtures/seller-period-close.php';
exerciseSellerPeriodJournal($pdo, $driver);

require __DIR__ . '/fixtures/seller-refund-reservation.php';
exerciseSellerRefundReservation($pdo, $driver);

require __DIR__ . '/fixtures/seller-membership.php';
exerciseSellerMembership($pdo);
require __DIR__ . '/fixtures/owner-quote.php';


SellerCredit::configure($pdo, 51, 0, false);
SellerCredit::configure($pdo, 52, 0, false);
$depositRef = 'agency:fixture-transfer-1';
$recordedAt = time();
$deposits = compete($pdo, [[51, 'deposit', $depositRef], [51, 'deposit', $depositRef]]);
$results = array_column($deposits, 'value');
sort($results);
checkCredit($results === ['recorded', 'replayed'], 'Each verified central transfer must post exactly once');
checkCredit(creditAttempt(fn () => SellerCredit::deposit($pdo, 52, $depositRef, 20000, time())) ===
    ['conflict' => 'deposit_reference_conflict'], 'Another shop reused the central receipt');
SellerCredit::configure($pdo, 53, 0, false);
SellerCredit::configure($pdo, 54, 0, false);
$sharedRef = 'agency:fixture-transfer-tenant-race';
$tenantRace = compete($pdo, [[53, 'deposit', $sharedRef], [54, 'deposit', $sharedRef]]);
checkCredit(array_column($tenantRace, 'value') === ['recorded']
    && array_column($tenantRace, 'conflict') === ['deposit_reference_conflict'],
    'Two shops posted the same verified transfer concurrently');
checkCredit(creditAttempt(fn () => SellerCredit::deposit($pdo, 51, $depositRef, 20001, time())) ===
    ['conflict' => 'deposit_reference_conflict'], 'A changed amount reused the central receipt');
checkCredit(creditAttempt(fn () => SellerCredit::settle($pdo, 51, $depositRef, 1, time())) ===
    ['conflict' => 'settlement_reference_conflict'], 'A deposit reference entered the settlement rail');
$journal = SellerCredit::journal($pdo, 51);
checkCredit($journal['reconciled'] && $journal['recordedPrepaidToman'] === '20000'
    && $journal['journalReceivableToman'] === '-20000', 'Prepayment was not separately reconciled');
$document = SellerCredit::journalDocument($pdo, 51, 'deposit', $depositRef);
checkCredit($document['invoiceId'] === null
    && $document['lines'][1] === ['account' => 'seller_receivable', 'side' => 'credit', 'amountToman' => '20000']
    && SellerCredit::journalDocument($pdo, 52, 'deposit', $depositRef) === null, 'Receipt scope changed');
$report = \Faoxima\Orders\Checkout\SellerPeriodJournal::reconcile($pdo, 51, [
    'sellerId' => 51, 'unit' => 'whole_toman', 'from' => $recordedAt - 1, 'until' => time() + 1,
    'openingRetailFundsToman' => '0', 'closingRetailFundsToman' => '0',
    'openingWholesaleToman' => '0', 'closingWholesaleToman' => '-20000',
    'movements' => [['kind' => 'deposit', 'referenceHex' => bin2hex($depositRef), 'amountToman' => '20000']],
]);
checkCredit($report['reconciled'] && $report['wholesaleDepositsToman'] === '20000'
    && $report['retailReceiptsToman'] === '0' && $report['wholesaleSettlementsToman'] === '0',
    'A deposit was omitted from the period or treated as retail income or repaid debt');

$quotes = [
    creditQuote($pdo, 51, 'use-deposit-1', 14000),
    creditQuote($pdo, 51, 'use-deposit-2', 14000),
];
$competing = compete($pdo, array_map(fn ($draft) => [51, 'buy', $draft], $quotes));
checkCredit(count(array_column($competing, 'value')) === 1
    && array_column($competing, 'conflict') === ['credit_limit'], 'One advance funded two competing holds');
$invoice = array_column($competing, 'value')[0];
checkCredit(CheckoutInvoices::acceptVerifiedPayment($pdo, 51, $invoice, 'verified-retail-sale', 95000) === 'ready_for_delivery'
    && CheckoutDelivery::run($pdo, 51, $invoice, $driver) === 'delivered', 'Prepaid order did not complete');
$balance = SellerCredit::statement($pdo, 51);
checkCredit($balance['reconciled'] && $balance['prepaidToman'] === 6000 && $balance['outstandingToman'] === 0
    && $balance['reservedToman'] === 0 && $balance['depositedToman'] === 20000
    && $balance['purchaseCapacityToman'] === 6000,
    'A captured sale did not consume the advance exactly once');
echo "Verified advance passed: one whole-toman posting, receipt and tenant isolation, separate journal, and one competing capture.\n";

SellerCredit::configure($pdo, 55, 50000, false);
$purchase = static function (string $reference, int $cost) use ($pdo, $driver): string {
    $id = issueCredit($pdo, 55, creditQuote($pdo, 55, $reference, $cost));
    checkCredit(is_string($id) && CheckoutInvoices::acceptVerifiedPayment($pdo, 55, $id, $reference, 95000) === 'ready_for_delivery'
        && CheckoutDelivery::run($pdo, 55, $id, $driver) === 'delivered', 'Funding allocation fixture could not deliver');
    return $id;
};
$purchase('earlier-debt', 20000);
SellerCredit::deposit($pdo, 55, 'agency:fixture-mixed-refund', 7000, time());
$mixed = $purchase('mixed-funding', 14000);
checkCredit(applyFixtureRefund($pdo, 55, $mixed, 'mixed-funding', 'half-refund', 47500) === 'recorded'
    && SellerCredit::statement($pdo, 55)['prepaidToman'] === 3500
    && SellerCredit::statement($pdo, 55)['outstandingToman'] === 23500,
    'Partial refund settled unrelated debt or failed to restore the advance share');
checkCredit(applyFixtureRefund($pdo, 55, $mixed, 'mixed-funding', 'rest-refund', 47500) === 'recorded'
    && SellerCredit::statement($pdo, 55)['prepaidToman'] === 7000
    && SellerCredit::statement($pdo, 55)['outstandingToman'] === 20000
    && SellerCredit::statement($pdo, 55)['reconciled'],
    'Full refund of mixed funding failed to restore the original advance and debt balances');
echo "Mixed funding refunded to its original advance and debt shares without changing earlier debt.\n";
