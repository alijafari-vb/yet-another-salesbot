<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use PDO;

/** Gate new card payments only. Existing orders and receipt review must stay accessible. */
final class SellerCheckoutReadiness
{
    public static function issue(PDO $db, array $channel, string $customer, int $draftId, int $now, ?string $gateway, bool $web = false): ?array
    {
        $seller = $channel['sellerId'];
        if (CheckoutChannels::directSupport($channel)) {
            $read = $db->prepare('SELECT d.*,i.id AS issued FROM checkout_draft d
                LEFT JOIN checkout_seller_invoice i ON i.draft_id=d.id
                WHERE d.tenant_id=? AND d.customer_id=? AND d.id=?');
            $read->execute([$seller, $customer, $draftId]);
            $draft = $read->fetch(PDO::FETCH_ASSOC);
            if ($draft && $draft['issued'] === null && $draft['expired_at'] === null && $draft['expires_at'] > $now) {
                if (!self::destination($db, $seller) || !self::delivery($db, $draft)) {
                    throw new SellerPaymentUnavailable();
                }
                // The panel check must not hold a database lock. Issuance rechecks expiry
                // and reserves the actual wholesale amount under the credit account lock.
                $checked = true;
                $now = time();
            }
        }
        $invoice = CheckoutInvoices::issue($db, $seller, $customer, $draftId, $now, $gateway,
            CheckoutChannels::directSupport($channel), !empty($channel['manualCardOnly']), $web, !empty($channel['customerWallet']));
        // Request-local only. A replay or a later GET must probe the panel again.
        if ($invoice && isset($checked)) $invoice['delivery_checked'] = true;
        return $invoice;
    }

    public static function payable(PDO $db, int $seller, array $invoice): bool
    {
        $read = $db->prepare("SELECT d.* FROM checkout_seller_invoice i
            JOIN checkout_draft d ON d.id=i.draft_id
            JOIN checkout_seller_delivery j ON j.invoice_id=i.id AND j.state='awaiting_payment'
            JOIN checkout_seller_credit_hold h ON h.invoice_id=i.id AND h.tenant_id=d.tenant_id
                AND h.state='reserved' AND h.amount_toman=d.wholesale_toman
            JOIN checkout_seller_credit c ON c.tenant_id=d.tenant_id AND c.suspended=0
            WHERE i.id=UNHEX(?) AND d.tenant_id=? AND d.expired_at IS NULL AND d.expires_at>?
                AND NOT EXISTS (SELECT 1 FROM checkout_card_receipt r WHERE r.invoice_id=i.id AND r.tenant_id=d.tenant_id)");
        $read->execute([$invoice['invoice_id'], $seller, time()]);
        $draft = $read->fetch(PDO::FETCH_ASSOC);
        if (!$draft || !self::destination($db, $seller)) return false;
        if (empty($invoice['delivery_checked'])) {
            if (!self::delivery($db, $draft)) return false;
            // Payment, receipt upload, expiry or suspension can race the remote read.
            $read->execute([$invoice['invoice_id'], $seller, time()]);
            if (!$read->fetch(PDO::FETCH_ASSOC)) return false;
        }
        $member = SellerMembership::tenant($db, $seller);
        return !$member || $member['status'] === 'active';
    }

    private static function destination(PDO $db, int $seller): bool
    {
        return SellerTransfer::card($db, $seller) !== null && SellerTransfer::holder($db, $seller) !== null;
    }

    private static function delivery(PDO $db, array $draft): bool
    {
        $config = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true);
        if (!$config || !$draft['delivery_terms'] || (int) $draft['wholesale_toman'] <= 0) return false;
        try {
            $router = new CheckoutDeliveryRouter($db, $config);
            return $router->ready($draft);
        } catch (\InvalidArgumentException | \JsonException | \RuntimeException) {
            return false;
        }
    }
}
