<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerCredit;

function exerciseSellerRefundReservation(PDO $pdo, CheckoutDeliveryDriver $driver): void
{
    foreach ([41, 42] as $seller) {
        SellerCredit::configure($pdo, $seller, 60000, false);
    }
    $draft = creditQuote($pdo, 41, 'same-boundary-quote');
    $outcomes = array_column(compete($pdo, [[41, 'buy', $draft], [41, 'buy', $draft]]), 'value');
    checkCredit(count($outcomes) === 2 && is_string($outcomes[0]) && $outcomes[0] === $outcomes[1],
        'Concurrent retries of one quote issued different invoices');
    assertStatement($pdo, 41, 60000, 0, 0, 0);
    $unpaid = $outcomes[0];

    $cutoff = time();
    $pdo->prepare('UPDATE checkout_draft SET expires_at = ? WHERE id = ?')->execute([$cutoff, $draft]);
    checkCredit(!CheckoutDrafts::expire($pdo, 41, $draft, $cutoff - 1), 'A hold was released before the inclusive expiry boundary');
    $outcomes = compete($pdo, [[41, 'expire', $draft], [41, 'expire', $draft], [41, 'pay', $unpaid]]);
    $expiries = array_column(array_slice($outcomes, 0, 2), 'value');
    checkCredit(count(array_filter($expiries)) === 1 && count($expiries) === 2 && $outcomes[2] === ['value' => 'conflict'],
        'At the expiry boundary, release must win once and payment must add no receipt');
    assertStatement($pdo, 41, 0, 0, 0, 60000);
    checkCredit(SellerCredit::journalDocument($pdo, 41, 'capture', $unpaid) === null, 'Expiry emitted a wholesale charge');

    $paid = [];
    foreach ([41, 42] as $seller) {
        $draft = creditQuote($pdo, $seller, 'paid-boundary');
        $invoice = issueCredit($pdo, $seller, $draft);
        checkCredit(is_string($invoice), 'Replacement sale could not reserve credit');
        $payments = compete($pdo, [[$seller, 'pay', $invoice], [$seller, 'pay', $invoice]]);
        checkCredit($payments === [['value' => 'ready_for_delivery'], ['value' => 'ready_for_delivery']], 'Receipt replay changed the payment result');
        $pdo->prepare('UPDATE checkout_draft SET expires_at = ? WHERE id = ?')->execute([time(), $draft]);
        $outcomes = compete($pdo, [[$seller, 'expire', $draft], [$seller, 'pay', $invoice]]);
        checkCredit($outcomes === [['value' => true], ['value' => 'ready_for_delivery']], 'Paid invoice could not replay at the expiry boundary');
        assertStatement($pdo, $seller, 60000, 0, 0, 0);
        checkCredit(CheckoutDelivery::run($pdo, $seller, $invoice, $driver) === 'delivered'
            && CheckoutDelivery::run($pdo, $seller, $invoice, $driver) === 'delivered', 'Paid hold did not capture exactly once');
        assertStatement($pdo, $seller, 0, 60000, 0, 0);
        $paid[$seller] = $invoice;
    }

    $operations = [];
    foreach ($paid as $seller => $invoice) {
        $operations[] = [$seller, 'refund', $invoice . ':same-refund'];
        $operations[] = [$seller, 'refund', $invoice . ':same-refund'];
    }
    $outcomes = compete($pdo, $operations);
    foreach ([41, 42] as $index => $seller) {
        $results = array_column(array_slice($outcomes, $index * 2, 2), 'value');
        sort($results);
        checkCredit($results === ['recorded', 'replayed'], 'Each seller must record the shared refund reference once');
        $statement = SellerCredit::statement($pdo, $seller);
        $refund = SellerCredit::journalDocument($pdo, $seller, 'refund', 'same-refund');
        checkCredit($statement['refundedWholesaleToman'] === 25263 && $statement['outstandingToman'] === 34737
            && $statement['reservedToman'] === 0 && $statement['reconciled'] && $refund['invoiceId'] === $paid[$seller],
            'Concurrent refund replay changed amounts or crossed seller scopes');
    }
    $payments = $pdo->query('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id IN (41,42)')->fetchColumn();
    $refunds = $pdo->query("SELECT COUNT(*) FROM checkout_seller_refund WHERE tenant_id IN (41,42) AND receipt_reference = 'same-refund'")->fetchColumn();
    checkCredit((int) $payments === 2 && (int) $refunds === 2, 'The same reference generated duplicate source rows');
    echo "Seller reservation boundary: one release, no late receipt, two retained paid holds, and one 40000-toman refund per seller after concurrent replay.\n";
}
