<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutRefunds;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerPeriodClose;

function exerciseSellerPeriodClose(PDO $pdo, CheckoutDeliveryDriver $driver, array $alpha, array $beta,
    string $alphaInvoice, string $betaInvoice, string $betaNext): void
{
    $cut = $alpha['until'];
    $end = $cut + 3600;
    $now = time();
    $badAmount = $alpha;
    $badAmount['movements'][0]['amountToman'] = '94999';
    $mismatch = SellerPeriodClose::close($pdo, 31, $badAmount, $now);
    checkCredit($mismatch['status'] === 'mismatch' && count($mismatch['report']['movementDifferences']) === 1
        && SellerPeriodClose::snapshot($pdo, 31, $cut) === null, 'A mismatched statement was closed');

    $alphaInput = json_encode($alpha, JSON_THROW_ON_ERROR);
    $betaInput = json_encode($beta, JSON_THROW_ON_ERROR);
    $outcomes = compete($pdo, [[31, 'close', $alphaInput], [32, 'close', $betaInput],
        [32, 'close', $betaInput], [31, 'close', $alphaInput]]);
    foreach ([31 => [$outcomes[0], $outcomes[3]], 32 => [$outcomes[1], $outcomes[2]]] as $seller => $results) {
        $snapshot = SellerPeriodClose::snapshot($pdo, $seller, $cut);
        $status = array_column(array_column($results, 'value'), 'status');
        sort($status);
        checkCredit($snapshot !== null && $status === ['closed', 'replayed'], 'Each seller needs one close and one replay');
        foreach ($results as ['value' => $result]) {
            checkCredit($result['closedAt'] === $snapshot['closedAt'] && $result['report'] === $snapshot['report'],
                'Concurrent replay did not return the original close for this seller');
        }
    }
    $alphaClosed = SellerPeriodClose::snapshot($pdo, 31, $cut);
    $betaClosed = SellerPeriodClose::snapshot($pdo, 32, $cut);
    $differentClose = array_replace($alpha, ['openingRetailFundsToman' => '70001', 'closingRetailFundsToman' => '146001']);
    checkCredit(creditAttempt(static fn () => SellerPeriodClose::close($pdo, 31, $differentClose, $now))
        === ['conflict' => 'closed_journal_changed'] && SellerPeriodClose::snapshot($pdo, 31, $cut) === $alphaClosed,
        'A different but internally balanced statement changed the original close');
    checkCredit(SellerPeriodClose::snapshot($pdo, 24, $cut) === null, 'A different seller read this close');

    checkCredit(CheckoutRefunds::record($pdo, 31, $alphaInvoice, 'bank-receipt', 'carry-refund', 9500, $cut) === 'recorded',
        'Alpha refund for the preceding period did not post at the cutoff');
    periodSale($pdo, $driver, 31, 'next-sale', 30000, 18000, $cut + 30);
    checkCredit(CheckoutDelivery::run($pdo, 32, $betaNext, $driver) === 'delivered', 'Boundary receipt did not deliver');
    $pdo->prepare('UPDATE checkout_seller_credit_hold SET updated_at = ? WHERE tenant_id = ? AND invoice_id = UNHEX(?)')
        ->execute([$cut + 1, 32, $betaNext]);
    checkCredit(CheckoutRefunds::record($pdo, 32, $betaInvoice, 'bank-receipt', 'carry-refund', 4000, $cut + 12) === 'recorded'
        && SellerCredit::settle($pdo, 31, 'next-settlement', 7000, $cut + 90) === 'recorded'
        && SellerCredit::settle($pdo, 32, 'next-settlement', 5000, $cut + 90) === 'recorded', 'Second period movements did not post');

    // Independent controls for the second period, including the movements at the exact boundary.
    $alphaNext = [
        'sellerId' => 31, 'unit' => 'whole_toman', 'from' => $cut, 'until' => $end,
        'openingRetailFundsToman' => '146000', 'closingRetailFundsToman' => '166500',
        'openingWholesaleToman' => '50000', 'closingWholesaleToman' => '55000',
        'movements' => [
            ['kind' => 'retail_refund', 'referenceHex' => bin2hex('carry-refund'), 'amountToman' => '9500'],
            ['kind' => 'retail_receipt', 'referenceHex' => bin2hex('next-sale'), 'amountToman' => '30000'],
            ['kind' => 'settlement', 'referenceHex' => bin2hex('next-settlement'), 'amountToman' => '7000'],
        ],
    ];
    $betaNextStatement = [
        'sellerId' => 32, 'unit' => 'whole_toman', 'from' => $cut, 'until' => $end,
        'openingRetailFundsToman' => '105000', 'closingRetailFundsToman' => '102000',
        'openingWholesaleToman' => '20500', 'closingWholesaleToman' => '14400',
        'movements' => [
            ['kind' => 'retail_receipt', 'referenceHex' => bin2hex('at-next-cut'), 'amountToman' => '1000'],
            ['kind' => 'retail_refund', 'referenceHex' => bin2hex('carry-refund'), 'amountToman' => '4000'],
            ['kind' => 'settlement', 'referenceHex' => bin2hex('next-settlement'), 'amountToman' => '5000'],
        ],
    ];
    $wrongCarry = array_replace($alphaNext, ['openingRetailFundsToman' => '146001', 'closingRetailFundsToman' => '166501']);
    checkCredit(creditAttempt(static fn () => SellerPeriodClose::close($pdo, 31, $wrongCarry, $now))
        === ['conflict' => 'journal_opening_mismatch'] && SellerPeriodClose::snapshot($pdo, 31, $end) === null,
        'Equal movement totals masked a wrong carry-forward');

    // Simulate a late, backdated posting in the fixture, then return it to its real accounting period.
    $late = periodSale($pdo, $driver, 31, 'late-receipt', 500, 300, $cut - 1, false);
    checkCredit(creditAttempt(static fn () => SellerPeriodClose::close($pdo, 31, $alphaNext, $now))
        === ['conflict' => 'closed_journal_changed'] && SellerPeriodClose::snapshot($pdo, 31, $cut) === $alphaClosed
        && SellerPeriodClose::snapshot($pdo, 31, $end) === null, 'Drift silently changed a close or allowed the next close');
    $pdo->prepare('UPDATE checkout_seller_payment SET received_at = ? WHERE tenant_id = 31 AND invoice_id = UNHEX(?)')
        ->execute([$end, $late]);

    foreach ([[$alphaNext, $alphaClosed, 'retail_refund', $alphaInvoice], [$betaNextStatement, $betaClosed, 'retail_receipt', $betaNext]]
        as [$control, $first, $boundaryKind, $boundaryInvoice]) {
        $seller = $control['sellerId'];
        $close = SellerPeriodClose::close($pdo, $seller, $control, $now);
        $report = $close['report'];
        $previous = $first['report'];
        $boundary = array_filter($report['documents'], static fn (array $doc): bool => $doc['kind'] === $boundaryKind
            && $doc['recordedAt'] === $cut && $doc['invoiceId'] === $boundaryInvoice);
        $credit = SellerCredit::statement($pdo, $seller);
        checkCredit($close['status'] === 'closed' && $report['reconciled'] && count($boundary) === 1
            && count($report['documents']) === 7 && max(array_column($previous['documents'], 'recordedAt')) < $cut
            && $previous['closingRetailFundsToman'] === $report['openingRetailFundsToman']
            && $previous['closingWholesaleToman'] === $report['openingWholesaleToman']
            && $report['closingRetailFundsToman'] === $control['closingRetailFundsToman']
            && $report['closingWholesaleToman'] === $control['closingWholesaleToman']
            && (string) ($credit['outstandingToman'] - $credit['prepaidToman']) === $report['closingWholesaleToman'],
            'Boundary movements or closing balances did not carry to a reconciled second period');
        checkCredit(SellerPeriodClose::close($pdo, $seller, $control, $now + 5)
            === array_replace($close, ['status' => 'replayed']) && SellerPeriodClose::snapshot($pdo, $seller, $cut) === $first,
            'Replaying a close changed its snapshot, time, or prior period');
        printf("Seller %d closed both periods: retail %s to %s, wholesale %s to %s, no balance or reference differences.\n",
            $seller, $report['openingRetailFundsToman'], $report['closingRetailFundsToman'],
            $report['openingWholesaleToman'], $report['closingWholesaleToman']);
    }

    $empty = array_replace($betaNextStatement, ['from' => $end, 'until' => $end + 20, 'movements' => [],
        'openingRetailFundsToman' => '102000', 'openingWholesaleToman' => '14400']);
    foreach ([$end - 1, $end + 1] as $wrongStart) {
        $wrongRange = array_replace($empty, ['from' => $wrongStart]);
        checkCredit(creditAttempt(static fn () => SellerPeriodClose::close($pdo, 32, $wrongRange, $now))
            === ['conflict' => 'journal_period_not_contiguous'], 'A gap or overlap entered the chain of closes');
    }
    try {
        SellerPeriodClose::close($pdo, 32, array_replace($empty, ['until' => $now + 30]), $now);
        throw new RuntimeException('An active period was closed');
    } catch (InvalidArgumentException $error) {
        checkCredit($error->getMessage() === 'journal_period_not_finished', 'Wrong error for active period');
    }
    checkCredit((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_period_close')->fetchColumn() === 4,
        'A retry, wrong statement, or invalid window produced an extra close');
    echo "Seller period close passed: cutoff, carry-forward, concurrent replay, drift, overlap, gap and seller isolation.\n";
}
