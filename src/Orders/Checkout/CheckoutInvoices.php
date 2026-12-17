<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use PDO;
use RuntimeException;

/** Seller invoices and delivery jobs share the immutable scope and terms of their quote. */
final class CheckoutInvoices
{
    private const SELECT_INVOICE = 'SELECT LOWER(HEX(i.id)) AS invoice_id,
        d.final_price, d.operation_key, d.expires_at, d.expired_at, delivery.state
        FROM checkout_seller_invoice AS i
        JOIN checkout_draft AS d ON d.id = i.draft_id
        JOIN checkout_seller_delivery AS delivery ON delivery.invoice_id = i.id
        WHERE d.tenant_id = ? AND d.customer_id = ?';

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_seller_invoice (
                id BINARY(16) PRIMARY KEY,
                draft_id BIGINT UNSIGNED NOT NULL,
                issued_at BIGINT UNSIGNED NOT NULL,
                UNIQUE KEY uniq_seller_invoice_draft (draft_id),
                CONSTRAINT fk_seller_invoice_draft FOREIGN KEY (draft_id) REFERENCES checkout_draft(id)
            ) ENGINE=InnoDB',
            "CREATE TABLE IF NOT EXISTS checkout_seller_delivery (
                invoice_id BINARY(16) PRIMARY KEY,
                state VARCHAR(24) NOT NULL DEFAULT 'awaiting_payment',
                CONSTRAINT fk_seller_delivery_invoice FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    public static function issue(PDO $pdo, int $tenantId, string $customerId, int $draftId, int $now): ?array
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($tenantId, $customerId, $draftId, $now): ?array {
            // Serialize issuance on the draft before starting the invoice read snapshot.
            $draft = CheckoutDrafts::lockActive($pdo, $tenantId, $customerId, $draftId, $now);
            $statement = $pdo->prepare(self::SELECT_INVOICE . ' AND d.id = ?');
            $scope = [$tenantId, $customerId, $draftId];
            $statement->execute($scope);
            $existing = $statement->fetch(PDO::FETCH_ASSOC);
            if ($existing !== false || $draft === null) {
                return $existing ?: null;
            }
            [$operation] = Checkout::keyParts($draft['operation_key']);
            if ($operation !== 'getconfigafterpay') {
                return null;
            }

            $id = bin2hex(random_bytes(16));
            $pdo->prepare('INSERT INTO checkout_seller_invoice (id, draft_id, issued_at) VALUES (UNHEX(?), ?, ?)')
                ->execute([$id, $draftId, $now]);
            $pdo->prepare('INSERT INTO checkout_seller_delivery (invoice_id) VALUES (UNHEX(?))')->execute([$id]);

            $statement->execute($scope);
            $invoice = $statement->fetch(PDO::FETCH_ASSOC);
            if ($invoice === false) {
                throw new RuntimeException('invoice_mapping_unavailable');
            }
            return $invoice;
        });
    }

    public static function find(PDO $pdo, int $tenantId, string $customerId, string $invoiceId): ?array
    {
        $statement = $pdo->prepare(self::SELECT_INVOICE . ' AND i.id = UNHEX(?)');
        $statement->execute([$tenantId, $customerId, $invoiceId]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
