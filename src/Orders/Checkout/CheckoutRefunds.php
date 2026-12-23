<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;
use PDOException;

final class CheckoutRefunds
{
    public static function schema(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_seller_refund (
            tenant_id BIGINT UNSIGNED NOT NULL,
            receipt_reference VARBINARY(128) NOT NULL,
            invoice_id BINARY(16) NOT NULL,
            payment_id VARBINARY(128) NOT NULL,
            amount_toman BIGINT UNSIGNED NOT NULL,
            wholesale_toman BIGINT UNSIGNED NOT NULL,
            recorded_at BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (tenant_id, receipt_reference),
            KEY idx_checkout_refund_invoice (invoice_id,tenant_id),
            CONSTRAINT fk_checkout_refund_invoice FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id),
            CONSTRAINT fk_checkout_refund_payment FOREIGN KEY (tenant_id,payment_id)
                REFERENCES checkout_seller_payment(tenant_id,payment_id)
        ) ENGINE=InnoDB';
    }

    /** Records a completed refund from the seller's verified payment source. */
    public static function record(PDO $pdo, int $seller, string $invoiceId, string $paymentId, string $reference, int $amount, int $now): string
    {
        if ($seller <= 0 || !preg_match('/\A[0-9a-f]{32}\z/', $invoiceId) || $paymentId === '' || strlen($paymentId) > 128
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $reference) || $amount <= 0 || $now <= 0) {
            throw new InvalidArgumentException('A linked payment, receipt reference and positive toman amount are required');
        }

        return Store::tx($pdo, static function (PDO $pdo) use ($seller, $invoiceId, $paymentId, $reference, $amount, $now): string {
            // Lock the invoice before reading prior refunds to serialize the available amount.
            $read = $pdo->prepare('SELECT d.final_price, d.wholesale_toman, j.state, p.payment_id, p.amount_toman
                FROM checkout_seller_invoice AS i
                JOIN checkout_draft AS d ON d.id = i.draft_id
                JOIN checkout_seller_delivery AS j ON j.invoice_id = i.id
                LEFT JOIN checkout_seller_payment AS p ON p.invoice_id = i.id AND p.tenant_id = d.tenant_id
                WHERE i.id = UNHEX(?) AND d.tenant_id = ? FOR UPDATE');
            $read->execute([$invoiceId, $seller]);
            $invoice = $read->fetch(PDO::FETCH_ASSOC);
            if ($invoice === false) {
                return 'not_found';
            }
            if ($invoice['state'] !== 'delivered' || $invoice['payment_id'] === null) {
                return 'not_refundable';
            }
            $retail = (int) $invoice['final_price'];
            if (!hash_equals($invoice['payment_id'], $paymentId) || $retail !== (int) $invoice['amount_toman']) {
                return 'payment_mismatch';
            }

            $lookup = $pdo->prepare('SELECT LOWER(HEX(invoice_id)) AS invoice_id, amount_toman
                FROM checkout_seller_refund WHERE tenant_id = ? AND receipt_reference = ?');
            $lookup->execute([$seller, $reference]);
            $previous = $lookup->fetch(PDO::FETCH_ASSOC);
            if ($previous !== false) {
                return $previous['invoice_id'] === $invoiceId && (int) $previous['amount_toman'] === $amount
                    ? 'replayed' : 'reference_conflict';
            }

            $sum = $pdo->prepare('SELECT COALESCE(SUM(amount_toman),0), COALESCE(SUM(wholesale_toman),0)
                FROM checkout_seller_refund WHERE invoice_id = UNHEX(?) AND tenant_id = ?');
            $sum->execute([$invoiceId, $seller]);
            [$refunded, $reversed] = $sum->fetch(PDO::FETCH_NUM);
            if ($amount > $retail - (int) $refunded) {
                return 'exceeds_payment';
            }
            $wholesale = (int) $invoice['wholesale_toman'];
            // Use the cumulative ratio so the final refund releases every remaining toman.
            $ratio = $pdo->prepare('SELECT (CAST(? AS DECIMAL(20,0)) * CAST(? AS DECIMAL(20,0))) DIV CAST(? AS DECIMAL(20,0))');
            $ratio->execute([(int) $refunded + $amount, $wholesale, $retail]);
            $reversal = (int) $ratio->fetchColumn() - (int) $reversed;
            try {
                $pdo->prepare('INSERT INTO checkout_seller_refund
                    (tenant_id,receipt_reference,invoice_id,payment_id,amount_toman,wholesale_toman,recorded_at)
                    VALUES (?, ?, UNHEX(?), ?, ?, ?, ?)')->execute([$seller, $reference, $invoiceId, $paymentId, $amount, $reversal, $now]);
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                    return 'reference_conflict';
                }
                throw $error;
            }
            if ($paymentId === 'wallet/' . $invoiceId) {
                CustomerWallet::returnFunds($pdo, $seller, $invoiceId, $reference);
            }
            if ($wholesale > 0) {
                SellerCredit::reverseCapture($pdo, $seller, $invoiceId, $wholesale, (int) $reversed, $reversal);
            }
            SellerLoyalty::reverse($pdo, $seller, $invoiceId, $reference, $retail, (int) $refunded, (int) $refunded + $amount, $now);
            return 'recorded';
        });
    }
}
