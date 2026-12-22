<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutRefunds;
use Faoxima\Orders\Checkout\CustomerWallet;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerPeriodClose;
use Faoxima\Orders\Checkout\SellerPeriodJournal;
use Faoxima\Payments\Fulfillment\Store;

const SELLER = 991;
const OTHER_SELLER = 992;
const CUSTOMER = 'rollback-fixture-customer';
const LEGACY_RECEIPT = 'fixture-legacy-retail';
const LEGACY_SETTLEMENT = 'fixture-legacy-settlement';
const ADVANCE = 'agency:fixture-rollback-advance';
const MIXED_ORDER = 'fixture-mixed-wallet-order';
const WALLET_REFUND = 'fixture-mixed-wallet-refund';
const OPEN = 1700000000;
const CUT = OPEN + 3600;
const END = CUT + 3600;

function verify(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function installCheckout(PDO $db): void
{
    $db->exec(CheckoutDrafts::tableDdl());
    foreach (CheckoutInvoices::schema() as $ddl) $db->exec($ddl);
}

function issueInvoice(PDO $db, string $reference, int $retail, int $wholesale): string
{
    $now = time();
    $draft = CheckoutDrafts::open($db, SELLER, CUSTOMER, $reference, 'getconfigafterpay|trial', $retail,
        $now, null, null, $wholesale);
    $invoice = CheckoutInvoices::issue($db, SELLER, CUSTOMER, (int) $draft['id'], $now)['invoice_id'] ?? null;
    verify(is_string($invoice), 'Could not issue the fixture invoice');
    return $invoice;
}

function deliverInvoice(PDO $db, string $invoice, int $recordedAt): void
{
    $driver = new class implements CheckoutDeliveryDriver {
        public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void
        {
            verify($sellerId === SELLER && $customerId === CUSTOMER && $target === 'trial', 'Wrong synthetic delivery scope');
        }
    };
    verify(CheckoutDelivery::run($db, SELLER, $invoice, $driver) === 'delivered', 'Fixture delivery did not capture credit');
    // Fix the historical period cut after using the real payment and delivery entry points.
    $db->prepare('UPDATE checkout_seller_payment SET received_at=? WHERE invoice_id=UNHEX(?)')
        ->execute([$recordedAt, $invoice]);
    $db->prepare('UPDATE checkout_seller_credit_hold SET updated_at=? WHERE invoice_id=UNHEX(?)')
        ->execute([$recordedAt + 1, $invoice]);
}

function movement(string $kind, string $reference, int $amount): array
{
    return ['kind' => $kind, 'referenceHex' => bin2hex($reference), 'amountToman' => (string) $amount];
}

function control(?string $walletPayment = null): array
{
    $legacy = $walletPayment === null;
    return [
        'sellerId' => SELLER, 'unit' => 'whole_toman', 'from' => $legacy ? OPEN : CUT, 'until' => $legacy ? CUT : END,
        'openingRetailFundsToman' => $legacy ? '0' : '100000', 'closingRetailFundsToman' => $legacy ? '100000' : '120000',
        'openingWholesaleToman' => $legacy ? '0' : '15000', 'closingWholesaleToman' => $legacy ? '15000' : '13000',
        'movements' => $legacy ? [
            movement('retail_receipt', LEGACY_RECEIPT, 100000),
            movement('settlement', LEGACY_SETTLEMENT, 5000),
        ] : [
            movement('deposit', ADVANCE, 7000),
            movement('retail_receipt', $walletPayment, 40000),
            movement('retail_refund', WALLET_REFUND, 20000),
        ],
    ];
}

function verifyLegacySettlement(PDO $db): array
{
    $rows = $db->query('SELECT tenant_id,receipt_reference,amount_toman,recorded_at
        FROM checkout_seller_credit_settlement ORDER BY tenant_id,receipt_reference')->fetchAll(PDO::FETCH_ASSOC);
    verify($rows === [['tenant_id' => SELLER, 'receipt_reference' => LEGACY_SETTLEMENT,
        'amount_toman' => 5000, 'recorded_at' => OPEN + 3]], 'Historic settlement was changed or an advance was added to it');
    return $rows;
}

function closeReport(PDO $db, array $control): void
{
    $result = SellerPeriodClose::close($db, SELLER, $control, END + 1);
    verify($result['status'] === 'closed' && $result['report']['reconciled'], 'Period did not reconcile and close');
}

function seedLegacy(PDO $db): void
{
    verify($db->query('SHOW TABLES')->fetchColumn() === false, 'Use an empty, disposable fixture schema');
    installCheckout($db);
    SellerCredit::configure($db, SELLER, 50000, false);
    SellerCredit::configure($db, OTHER_SELLER, 50000, false);
    $invoice = issueInvoice($db, 'fixture-legacy-order', 100000, 20000);
    verify(CheckoutInvoices::acceptVerifiedPayment($db, SELLER, $invoice, LEGACY_RECEIPT, 100000) === 'ready_for_delivery',
        'Legacy retail payment failed');
    deliverInvoice($db, $invoice, OPEN + 1);
    verify(SellerCredit::settle($db, SELLER, LEGACY_SETTLEMENT, 5000, OPEN + 3) === 'recorded', 'Legacy settlement failed');
    verifyLegacySettlement($db);
    closeReport($db, control());
}

function postCandidate(PDO $db): void
{
    $legacy = SellerPeriodClose::snapshot($db, SELLER, CUT);
    verify($legacy !== null, 'Legacy close is missing');
    installCheckout($db);
    verify(SellerCredit::deposit($db, SELLER, ADVANCE, 7000, CUT) === 'recorded', 'Candidate advance failed');
    Store::tx($db, static function (PDO $db): void {
        verify(CustomerWallet::verifiedTopUp($db, SELLER, CUSTOMER, 'fixture-wallet-topup', 90000) === 'recorded',
            'Candidate wallet top-up failed');
    });
    $invoice = issueInvoice($db, MIXED_ORDER, 40000, 10000);
    verify(CustomerWallet::pay($db, SELLER, CUSTOMER, $invoice) === 'paid', 'Candidate wallet payment failed');
    deliverInvoice($db, $invoice, CUT + 1);
    $walletPayment = 'wallet/' . $invoice;
    verify(CheckoutRefunds::record($db, SELLER, $invoice, $walletPayment, WALLET_REFUND, 20000, CUT + 3) === 'recorded',
        'Candidate mixed-source refund failed');
    closeReport($db, control($walletPayment));
    verify(SellerPeriodClose::snapshot($db, SELLER, CUT) === $legacy, 'Candidate rewrote a previously closed period');
}

function readBalances(PDO $db, bool $depositAware): array
{
    $db->exec('START TRANSACTION READ ONLY');
    try {
        $statement = SellerCredit::statement($db, SELLER);
        $other = SellerCredit::statement($db, OTHER_SELLER);
        $wallet = CustomerWallet::balance($db, SELLER, CUSTOMER);
        verify($statement['prepaidToman'] === 3500 && $statement['outstandingToman'] === 16500
            && $statement['settledToman'] === 5000 && $statement['reconciled'] === $depositAware && $wallet === 70000,
            'Stored debt, advance, settlement or customer wallet changed');
        verify($other['reconciled'] && $other['outstandingToman'] === 0 && $other['prepaidToman'] === 0
            && CustomerWallet::balance($db, OTHER_SELLER, CUSTOMER) === 0, 'Another seller saw fixture funds');
        $legacy = SellerPeriodClose::snapshot($db, SELLER, CUT);
        verify($legacy['report'] === SellerPeriodJournal::reconcile($db, SELLER, control())
            && !isset($legacy['report']['wholesaleDepositsToman']), 'Legacy snapshot cannot be read with its original report shape');
        $settlements = verifyLegacySettlement($db);
        $next = SellerPeriodClose::snapshot($db, SELLER, END);
        verify($next !== null && SellerPeriodClose::snapshot($db, OTHER_SELLER, END) === null, 'Closed period isolation changed');
        if (!$depositAware) {
            return ['legacyReaderReconciled' => false, 'walletToman' => $wallet, 'legacyPeriodPreserved' => true];
        }
        $payment = $db->query("SELECT payment_id FROM checkout_seller_payment WHERE tenant_id=991 AND payment_id LIKE 'wallet/%'")
            ->fetchColumn();
        verify(is_string($payment), 'Wallet payment reference was not preserved');
        $journal = SellerCredit::journal($db, SELLER);
        $deposit = SellerCredit::journalDocument($db, SELLER, 'deposit', ADVANCE);
        verify($statement['depositedToman'] === 7000 && $journal['journalReceivableToman'] === '13000' && $journal['reconciled']
            && $deposit['lines'][1]['amountToman'] === '7000' && $deposit['invoiceId'] === null && $deposit['recordedAt'] === CUT
            && SellerCredit::journalDocument($db, OTHER_SELLER, 'deposit', ADVANCE) === null, 'Advance ledger or scope changed');
        verify($next['report'] === SellerPeriodJournal::reconcile($db, SELLER, control($payment))
            && $next['report']['wholesaleDepositsToman'] === '7000' && $next['report']['wholesaleSettlementsToman'] === '0'
            && $next['report']['closingWholesaleToman'] === '13000' && $next['report']['reconciled'],
            'Advance period no longer matches the original close');
        $capture = $db->query('SELECT applied_toman FROM checkout_seller_credit_prepaid_capture')->fetchAll(PDO::FETCH_COLUMN);
        verify($capture === [7000], 'The invoice-level funding allocation changed');
        $walletEntries = $db->query('SELECT kind,delta_toman FROM checkout_customer_wallet_entry ORDER BY kind')
            ->fetchAll(PDO::FETCH_KEY_PAIR);
        verify($walletEntries === ['topup' => 90000, 'purchase' => -40000, 'refund' => 20000], 'Wallet ledger entries changed');
        return compact('statement', 'other', 'wallet', 'journal', 'deposit', 'legacy', 'next', 'settlements', 'capture', 'walletEntries');
    } finally {
        $db->rollBack();
    }
}

$phase = $argv[1] ?? '';
$product = $argv[2] ?? '';
$dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
verify($argc === 3 && in_array($phase, ['seed', 'post', 'read', 'legacy-read'], true) && is_file($product . '/src/bootstrap.php'),
    'Usage: php scripts/tests/funding-rollback.php <seed|post|read|legacy-read> <product-checkout>');
verify(preg_match('/\Amysql:host=127\.0\.0\.1;dbname=yasb_funding_rollback_[a-z0-9_]+;charset=utf8mb4\z/', $dsn) === 1,
    'Use a disposable loopback funding rollback schema');
require $product . '/src/bootstrap.php';
restore_exception_handler();

$db = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: '', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false]);
if ($phase === 'seed') {
    seedLegacy($db);
    echo "Legacy sale, settlement and period close preserved.\n";
} elseif ($phase === 'post') {
    postCandidate($db);
    echo "Candidate advance, wallet charge and mixed-source refund posted.\n";
} else {
    echo json_encode(readBalances($db, $phase === 'read'), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT), PHP_EOL;
}
