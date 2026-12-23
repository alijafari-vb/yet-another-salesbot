<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use DomainException;
use PDO;

final class CheckoutRenewals
{
    public const KEY = 'getextenduser|';

    public static function schema(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_seller_renewal (
            invoice_id BINARY(16) PRIMARY KEY,
            source_invoice_id BINARY(16) NOT NULL,
            before_expire BIGINT UNSIGNED NULL,
            target_expire BIGINT UNSIGNED NULL,
            write_started_at BIGINT UNSIGNED NULL,
            KEY idx_checkout_renewal_source (source_invoice_id),
            CONSTRAINT fk_checkout_renewal_invoice FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id),
            CONSTRAINT fk_checkout_renewal_source FOREIGN KEY (source_invoice_id) REFERENCES checkout_seller_invoice(id)
        ) ENGINE=InnoDB';
    }

    /** Only a delivered purchase with a verified provider account can be renewed. */
    public static function source(PDO $pdo, int $seller, string $customer, string $invoice, bool $lock = false): ?array
    {
        $owner = str_starts_with($customer, 'owner:');
        $name = $owner ? 'o.panel_name' : 'NULL AS panel_name';
        $settlement = $owner ? "JOIN checkout_owner_item o ON o.item_id=i.id AND o.tenant_id=d.tenant_id
                AND o.draft_id=d.id AND o.reserved=1 AND d.customer_id=CONCAT('owner:',o.owner_id)
            JOIN checkout_owner_sale s ON s.invoice_id=i.id AND s.tenant_id=d.tenant_id
                AND s.sale_toman=d.final_price AND s.cost_toman=d.wholesale_toman
                AND s.profit_toman=CAST(s.sale_toman AS SIGNED)-CAST(s.cost_toman AS SIGNED)
            JOIN checkout_seller_credit_hold h ON h.invoice_id=i.id AND h.tenant_id=d.tenant_id
                AND h.state='captured' AND h.amount_toman=s.cost_toman"
            : 'JOIN checkout_seller_payment AS p ON p.invoice_id = i.id AND p.tenant_id = d.tenant_id AND p.amount_toman = d.final_price';
        $read = $pdo->prepare("SELECT $name, d.operation_key, d.delivery_terms, intent.provider_user_id,
            LOWER(HEX(intent.binding)) AS binding
            FROM checkout_seller_invoice AS i
            JOIN checkout_draft AS d ON d.id = i.draft_id
            JOIN checkout_seller_delivery AS j ON j.invoice_id = i.id AND j.state = 'delivered'
            JOIN checkout_seller_delivery_intent AS intent ON intent.invoice_id = i.id AND intent.provider_user_id IS NOT NULL
            $settlement
            WHERE i.id = UNHEX(?) AND d.tenant_id = ? AND d.customer_id = ?
            AND d.operation_key LIKE 'getconfigafterpay|%'" . ($lock ? ' FOR UPDATE' : ''));
        $read->execute([$invoice, $seller, $customer]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Claim the purchase scope in the invoice-issuance transaction. */
    public static function attach(PDO $pdo, int $seller, string $customer, string $invoice, string $source, int $now): void
    {
        if (self::source($pdo, $seller, $customer, $source, true) === null) {
            throw new DomainException('The subscription is not renewable');
        }
        $pending = $pdo->prepare("SELECT r.invoice_id FROM checkout_seller_renewal AS r
            JOIN checkout_seller_invoice AS i ON i.id = r.invoice_id
            JOIN checkout_draft AS d ON d.id = i.draft_id
            JOIN checkout_seller_delivery AS j ON j.invoice_id = i.id
            WHERE r.source_invoice_id = UNHEX(?) AND (j.state IN ('ready_for_delivery','delivering','review_required')
                OR (j.state = 'awaiting_payment' AND d.expired_at IS NULL AND d.expires_at > ?)) LIMIT 1 FOR UPDATE");
        $pending->execute([$source, $now]);
        if ($pending->fetchColumn() !== false) {
            throw new DomainException('A renewal for this subscription is already in progress');
        }
        $pdo->prepare('INSERT INTO checkout_seller_renewal (invoice_id, source_invoice_id) VALUES (UNHEX(?), UNHEX(?))')
            ->execute([$invoice, $source]);
    }

    public static function intent(PDO $pdo, string $invoice, string $source, int $before, int $days): array
    {
        $start = max(time(), $before);
        $duration = $days * 86400;
        if ($duration <= 0 || $start > PHP_INT_MAX - $duration) {
            throw new CheckoutRenewalReview('The provider expiration is outside the renewal range');
        }
        $after = $start + $duration;
        $pdo->prepare('UPDATE checkout_seller_renewal SET before_expire = ?, target_expire = ?
            WHERE invoice_id = UNHEX(?) AND source_invoice_id = UNHEX(?) AND target_expire IS NULL')
            ->execute([$before, $after, $invoice, $source]);
        $read = $pdo->prepare('SELECT before_expire, target_expire, write_started_at FROM checkout_seller_renewal
            WHERE invoice_id = UNHEX(?) AND source_invoice_id = UNHEX(?)');
        $read->execute([$invoice, $source]);
        $intent = $read->fetch(PDO::FETCH_ASSOC);
        if ($intent === false || $intent['target_expire'] === null) {
            throw new CheckoutRenewalReview('Renewal is not bound to the expected subscription');
        }
        return $intent;
    }

    public static function claimWrite(PDO $pdo, string $invoice): bool
    {
        $claim = $pdo->prepare('UPDATE checkout_seller_renewal SET write_started_at = ?
            WHERE invoice_id = UNHEX(?) AND target_expire IS NOT NULL AND write_started_at IS NULL');
        $claim->execute([time(), $invoice]);
        return $claim->rowCount() === 1;
    }
}
