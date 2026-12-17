<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use PDO;
use Throwable;

final class CheckoutDelivery
{
    private const LEASE_SECONDS = 120;

    public static function leaseDdl(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_seller_delivery_lease (
            invoice_id BINARY(16) PRIMARY KEY,
            token BINARY(16) NOT NULL,
            expires_at BIGINT UNSIGNED NOT NULL,
            CONSTRAINT fk_seller_delivery_lease FOREIGN KEY (invoice_id) REFERENCES checkout_seller_delivery(invoice_id)
        ) ENGINE=InnoDB';
    }

    public static function run(PDO $pdo, int $sellerId, string $invoiceId, CheckoutDeliveryDriver $driver): string
    {
        if ($sellerId <= 0 || !preg_match('/\A[0-9a-f]{32}\z/', $invoiceId)) {
            return 'not_found';
        }
        $claim = self::claim($pdo, $sellerId, $invoiceId);
        if ($claim['status'] !== 'claimed') {
            return $claim['status'];
        }

        try {
            // A lease takeover and a retry after a lost response reuse the invoice's key at the provider.
            $driver->deliver($sellerId, $claim['customer'], $claim['target'], 'checkout-' . $invoiceId);
        } catch (Throwable) {
            return self::finish($pdo, $sellerId, $invoiceId, $claim['token'], false);
        }
        return self::finish($pdo, $sellerId, $invoiceId, $claim['token'], true);
    }

    private static function claim(PDO $pdo, int $sellerId, string $invoiceId): array
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($sellerId, $invoiceId): array {
            $job = self::lockJob($pdo, $sellerId, $invoiceId);
            if ($job === null) {
                return ['status' => 'not_found'];
            }
            if ($job['state'] === 'delivered') {
                return ['status' => 'delivered'];
            }
            if ($job['paid'] === null || !in_array($job['state'], ['ready_for_delivery', 'delivering'], true)) {
                return ['status' => 'not_ready'];
            }
            [$operation, $target] = Checkout::keyParts($job['operation_key']);
            if ($operation !== 'getconfigafterpay' || $target === '') {
                return ['status' => 'not_ready'];
            }

            $now = time();
            $read = $pdo->prepare('SELECT expires_at FROM checkout_seller_delivery_lease WHERE invoice_id = UNHEX(?)');
            $read->execute([$invoiceId]);
            if ((int) $read->fetchColumn() > $now) {
                return ['status' => 'busy'];
            }
            $token = bin2hex(random_bytes(16));
            $expires = $now + self::LEASE_SECONDS;
            $pdo->prepare('INSERT INTO checkout_seller_delivery_lease (invoice_id, token, expires_at) VALUES (UNHEX(?), UNHEX(?), ?)
                ON DUPLICATE KEY UPDATE token = UNHEX(?), expires_at = ?')->execute([$invoiceId, $token, $expires, $token, $expires]);
            $pdo->prepare("UPDATE checkout_seller_delivery SET state = 'delivering' WHERE invoice_id = UNHEX(?)")->execute([$invoiceId]);
            return ['status' => 'claimed', 'token' => $token, 'customer' => $job['customer_id'], 'target' => $target];
        });
    }

    private static function finish(PDO $pdo, int $sellerId, string $invoiceId, string $token, bool $delivered): string
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($sellerId, $invoiceId, $token, $delivered): string {
            $job = self::lockJob($pdo, $sellerId, $invoiceId);
            if ($job === null || $job['state'] !== 'delivering') {
                return 'superseded';
            }
            $release = $pdo->prepare('DELETE FROM checkout_seller_delivery_lease WHERE invoice_id = UNHEX(?) AND token = UNHEX(?)');
            $release->execute([$invoiceId, $token]);
            if ($release->rowCount() !== 1) {
                return 'superseded';
            }
            $state = $delivered ? 'delivered' : 'ready_for_delivery';
            $pdo->prepare('UPDATE checkout_seller_delivery SET state = ? WHERE invoice_id = UNHEX(?)')->execute([$state, $invoiceId]);
            return $delivered ? 'delivered' : 'retry';
        });
    }

    private static function lockJob(PDO $pdo, int $sellerId, string $invoiceId): ?array
    {
        $statement = $pdo->prepare('SELECT j.state, d.customer_id, d.operation_key, p.invoice_id AS paid
            FROM checkout_seller_delivery AS j
            JOIN checkout_seller_invoice AS i ON i.id = j.invoice_id
            JOIN checkout_draft AS d ON d.id = i.draft_id
            LEFT JOIN checkout_seller_payment AS p ON p.invoice_id = i.id AND p.tenant_id = d.tenant_id
                AND p.amount_toman = d.final_price
            WHERE j.invoice_id = UNHEX(?) AND d.tenant_id = ? FOR UPDATE');
        $statement->execute([$invoiceId, $sellerId]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
