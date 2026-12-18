<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerCreditConflict;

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
        'buy' => issueCredit($pdo, (int) $seller, (int) $input),
        'settle' => SellerCredit::settle($pdo, (int) $seller, $input, 20000, time()),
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
        $pdo->query('SELECT tenant_id FROM checkout_seller_credit WHERE tenant_id IN (21,22) FOR UPDATE')->fetchAll();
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

function creditQuote(PDO $pdo, int $seller, string $reference, ?int $cost = 60000, ?int $at = null): int
{
    $quote = CheckoutDrafts::open($pdo, $seller, 'fixture-customer', $reference, 'getconfigafterpay|trial', 95000,
        $at ?? time(), null, null, $cost);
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
SellerCredit::configure($pdo, 21, 60000, false);
SellerCredit::configure($pdo, 22, 60000, false);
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
