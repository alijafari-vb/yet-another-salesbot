<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutRefunds;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerPeriodJournal;

function periodSale(PDO $pdo, CheckoutDeliveryDriver $driver, int $seller, string $receipt, int $retail, int $wholesale, int $at, bool $deliver = true): string
{
    $draft = CheckoutDrafts::open($pdo, $seller, 'fixture-customer', $receipt, 'getconfigafterpay|trial', $retail,
        time(), null, null, $wholesale);
    $invoice = issueCredit($pdo, $seller, (int) $draft['id']);
    checkCredit(is_string($invoice) && CheckoutInvoices::acceptVerifiedPayment($pdo, $seller, $invoice, $receipt, $retail) === 'ready_for_delivery',
        'Fixture payment was not accepted');

    // Keep the accounting cut reproducible after using the real payment and delivery entry points.
    $pdo->prepare('UPDATE checkout_seller_payment SET received_at = ? WHERE tenant_id = ? AND invoice_id = UNHEX(?)')
        ->execute([$at, $seller, $invoice]);
    if ($deliver) {
        checkCredit(CheckoutDelivery::run($pdo, $seller, $invoice, $driver) === 'delivered', 'Fixture delivery did not capture credit');
        $pdo->prepare('UPDATE checkout_seller_credit_hold SET updated_at = ? WHERE tenant_id = ? AND invoice_id = UNHEX(?)')
            ->execute([$at + 1, $seller, $invoice]);
    }
    return $invoice;
}

function exerciseSellerPeriodJournal(PDO $pdo, CheckoutDeliveryDriver $driver): void
{
    $from = 1776000000;
    $until = $from + 3600;
    SellerCredit::configure($pdo, 31, 120000, false);
    SellerCredit::configure($pdo, 32, 120000, false);

    $before = $from - 100;
    periodSale($pdo, $driver, 31, 'before-open', 50000, 20000, $before);
    $betaBefore = periodSale($pdo, $driver, 32, 'before-open', 40000, 15000, $before);
    checkCredit(SellerCredit::settle($pdo, 31, 'historical-settlement', 8000, $before + 2) === 'recorded'
        && SellerCredit::settle($pdo, 32, 'historical-settlement', 15000, $before + 2) === 'recorded'
        && CheckoutRefunds::record($pdo, 32, $betaBefore, 'before-open', 'historical-refund', 8000, $before + 3) === 'recorded',
        'Prior activity did not establish opening balances');
    checkCredit(SellerCredit::statement($pdo, 31)['outstandingToman'] === 12000
        && SellerCredit::statement($pdo, 32)['prepaidToman'] === 3000, 'Independent opening wholesale snapshots differ');

    $alphaInvoice = periodSale($pdo, $driver, 31, 'bank-receipt', 95000, 60000, $from);
    $betaInvoice = periodSale($pdo, $driver, 32, 'bank-receipt', 80000, 42000, $from + 1);
    foreach ([31 => [$alphaInvoice, 19000, 10000], 32 => [$betaInvoice, 20000, 8000]] as $seller => [$invoice, $refund, $settlement]) {
        checkCredit(CheckoutRefunds::record($pdo, $seller, $invoice, 'bank-receipt', 'bank-refund', $refund, $from + 10) === 'recorded'
            && SellerCredit::settle($pdo, $seller, 'bank-settlement', $settlement, $from + 11) === 'recorded', 'Period movements were not posted');
    }
    checkCredit(SellerCredit::statement($pdo, 31)['outstandingToman'] === 50000
        && SellerCredit::statement($pdo, 32)['outstandingToman'] === 21250
        && SellerCredit::statement($pdo, 32)['prepaidToman'] === 750, 'Independent closing wholesale snapshots differ');
    $betaNext = periodSale($pdo, $driver, 32, 'at-next-cut', 1000, 1000, $until, false);

    // Independent normalized statement fixture. The amounts and references do not come from database queries.
    $alpha = [
        'sellerId' => 31, 'unit' => 'whole_toman', 'from' => $from, 'until' => $until,
        'openingRetailFundsToman' => '70000', 'closingRetailFundsToman' => '146000',
        'openingWholesaleToman' => '12000', 'closingWholesaleToman' => '50000',
        'movements' => [
            ['kind' => 'retail_receipt', 'referenceHex' => bin2hex('bank-receipt'), 'amountToman' => '95000'],
            ['kind' => 'retail_refund', 'referenceHex' => bin2hex('bank-refund'), 'amountToman' => '19000'],
            ['kind' => 'settlement', 'referenceHex' => bin2hex('bank-settlement'), 'amountToman' => '10000'],
        ],
    ];
    $beta = [
        'sellerId' => 32, 'unit' => 'whole_toman', 'from' => $from, 'until' => $until,
        'openingRetailFundsToman' => '45000', 'closingRetailFundsToman' => '105000',
        'openingWholesaleToman' => '-3000', 'closingWholesaleToman' => '20500',
        'movements' => [
            ['kind' => 'retail_receipt', 'referenceHex' => bin2hex('bank-receipt'), 'amountToman' => '80000'],
            ['kind' => 'retail_refund', 'referenceHex' => bin2hex('bank-refund'), 'amountToman' => '20000'],
            ['kind' => 'settlement', 'referenceHex' => bin2hex('bank-settlement'), 'amountToman' => '8000'],
        ],
    ];

    foreach ([[$alpha, $alphaInvoice, 278000], [$beta, $betaInvoice, 208500]] as [$statement, $invoice, $turnover]) {
        $seller = $statement['sellerId'];
        $report = SellerPeriodJournal::reconcile($pdo, $seller, $statement);
        checkCredit($report['reconciled'] && count($report['documents']) === 7
            && $report['closingRetailFundsToman'] === $statement['closingRetailFundsToman']
            && $report['openingWholesaleToman'] === $statement['openingWholesaleToman']
            && $report['closingWholesaleToman'] === $statement['closingWholesaleToman'], 'Period report did not explain both cash and wholesale balances');

        $debits = $credits = 0;
        foreach ($report['documents'] as $document) {
            [$debit, $credit] = $document['lines'];
            checkCredit($debit['side'] === 'debit' && $credit['side'] === 'credit' && $debit['amountToman'] === $credit['amountToman'],
                'A source reference produced an unbalanced document');
            checkCredit($document['invoiceId'] === null || $document['invoiceId'] === $invoice, 'Another period or seller entered the journal');
            $debits += (int) $debit['amountToman'];
            $credits += (int) $credit['amountToman'];
        }
        checkCredit($debits === $credits && $debits === $turnover, 'Period turnover disagrees with independently expected postings');
        if ($seller === 32) {
            checkCredit($report['documents'][1]['lines'][1] === ['account' => 'seller_receivable', 'side' => 'credit', 'amountToman' => '3000'],
                'Prepayment opening did not post on the credit side');
        }

        [$receipt, $refund, $settlement] = array_map(static fn (array $movement): int => (int) $movement['amountToman'], $statement['movements']);
        checkCredit(CheckoutInvoices::acceptVerifiedPayment($pdo, $seller, $invoice, 'bank-receipt', $receipt) === 'delivered'
            && CheckoutDelivery::run($pdo, $seller, $invoice, $driver) === 'delivered'
            && CheckoutRefunds::record($pdo, $seller, $invoice, 'bank-receipt', 'bank-refund', $refund, $from + 50) === 'replayed'
            && SellerCredit::settle($pdo, $seller, 'bank-settlement', $settlement, $from + 50) === 'replayed'
            && SellerPeriodJournal::reconcile($pdo, $seller, $statement) === $report,
            'Replaying a reference changed a period journal document');
        printf("Seller %d: funds %s + %s - %s = %s; wholesale %s to %s; debit and credit %d toman each.\n",
            $seller, $report['openingRetailFundsToman'], $report['retailReceiptsToman'], $report['retailRefundsToman'],
            $report['closingRetailFundsToman'], $report['openingWholesaleToman'], $report['closingWholesaleToman'], $turnover);
    }

    $wrongReference = $alpha;
    $wrongReference['movements'][0]['referenceHex'] = bin2hex('unmatched-bank-receipt');
    $mismatch = SellerPeriodJournal::reconcile($pdo, 31, $wrongReference);
    checkCredit(!$mismatch['reconciled'] && count($mismatch['movementDifferences']) === 2
        && $mismatch['balanceDifferencesToman']['closingRetailFundsToman'] === '0', 'Equal totals masked unmatched references');

    $badBalances = $beta;
    $badBalances['openingRetailFundsToman'] = '45001';
    $badBalances['openingWholesaleToman'] = '-3001';
    $badBalances['closingWholesaleToman'] = '20502';
    $mismatch = SellerPeriodJournal::reconcile($pdo, 32, $badBalances);
    checkCredit(!$mismatch['reconciled'] && $mismatch['balanceDifferencesToman'] === [
        'closingRetailFundsToman' => '1', 'openingWholesaleToman' => '1', 'closingWholesaleToman' => '-2',
    ], 'Wrong opening and closing balances were not flagged');

    $duplicate = $alpha;
    $duplicate['movements'][] = $duplicate['movements'][0];
    foreach ([[31, $beta, 'invalid_journal_statement'], [31, $duplicate, 'duplicate_journal_movement']] as [$seller, $invalid, $expected]) {
        try {
            SellerPeriodJournal::reconcile($pdo, $seller, $invalid);
            throw new RuntimeException('An invalid independent statement was accepted');
        } catch (InvalidArgumentException $error) {
            checkCredit($error->getMessage() === $expected, 'Wrong statement validation failure');
        }
    }
    echo "Seller period journals passed: independent statements, zero balance and reference differences, half-open cut, replay and seller isolation.\n";
    exerciseSellerPeriodClose($pdo, $driver, $alpha, $beta, $alphaInvoice, $betaInvoice, $betaNext);
}
