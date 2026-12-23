<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use PDO;
use RuntimeException;

final class CheckoutDeliveryIntent
{
    public static function schema(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_seller_delivery_intent (
            invoice_id BINARY(16) PRIMARY KEY,
            binding BINARY(32) NOT NULL,
            service_expires_at BIGINT UNSIGNED NOT NULL,
            provider_user_id BIGINT UNSIGNED NULL,
            CONSTRAINT fk_seller_delivery_intent FOREIGN KEY (invoice_id) REFERENCES checkout_seller_delivery(invoice_id)
        ) ENGINE=InnoDB';
    }

    public static function bindProvider(PDO $pdo, string $invoice, int $providerId): void
    {
        $pdo->prepare('UPDATE checkout_seller_delivery_intent SET provider_user_id = ?
            WHERE invoice_id = UNHEX(?) AND provider_user_id IS NULL')->execute([$providerId, $invoice]);
        $read = $pdo->prepare('SELECT provider_user_id FROM checkout_seller_delivery_intent WHERE invoice_id = UNHEX(?)');
        $read->execute([$invoice]);
        if ((int) $read->fetchColumn() !== $providerId) {
            throw new RuntimeException('The checkout provider account changed after delivery began');
        }
    }

    public static function bind(PDO $pdo, string $invoice, string $binding, int $days): int
    {
        $expires = time() + $days * 86400;
        $pdo->prepare('INSERT INTO checkout_seller_delivery_intent (invoice_id, binding, service_expires_at)
            VALUES (UNHEX(?), UNHEX(?), ?) ON DUPLICATE KEY UPDATE invoice_id = invoice_id')->execute([$invoice, $binding, $expires]);
        $read = $pdo->prepare('SELECT LOWER(HEX(binding)) AS binding, service_expires_at
            FROM checkout_seller_delivery_intent WHERE invoice_id = UNHEX(?)');
        $read->execute([$invoice]);
        $intent = $read->fetch(PDO::FETCH_ASSOC);
        if ($intent === false || $intent['binding'] !== $binding) {
            throw new RuntimeException('The delivery destination or terms changed after the first attempt');
        }
        return (int) $intent['service_expires_at'];
    }
}
