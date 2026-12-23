<?php

declare(strict_types=1);

namespace Faoxima\Payments\Fulfillment;

use PDO;

final class PaymentBinding
{
    public static function fingerprint(array $payment): string
    {
        return hash('sha256', 'rialit-payment-v1:' . serialize([
            (string) ($payment['id'] ?? ''),
            (string) ($payment['id_order'] ?? ''),
            (string) ($payment['id_user'] ?? ''),
            (string) ($payment['id_invoice'] ?? ''),
            (string) ($payment['Payment_Method'] ?? ''),
            (int) ($payment['price'] ?? 0),
            (int) ($payment['charge_bonus'] ?? 0),
            (int) ($payment['rialit_payer_id'] ?? 0),
            trim((string) ($payment['rialit_token'] ?? '')),
            (int) ($payment['rialit_abandoned_at'] ?? 0),
        ]));
    }

    // Call with the payment and fulfillment rows locked in that order.
    public static function matches(PDO $pdo, array $payment, ?array $record): bool
    {
        $binding = $record['payment_binding'] ?? null;
        if ($binding === null) {
            return true;
        }
        if ($record['id_order'] !== $payment['id_order'] || (string) $record['payment_report_id'] !== (string) $payment['id']
            || !hash_equals($binding, self::fingerprint($payment))) {
            return false;
        }
        $duplicates = $pdo->prepare('SELECT id FROM Payment_report WHERE id_order = ? AND id <> ? LIMIT 1 FOR UPDATE');
        $duplicates->execute([$payment['id_order'], $payment['id']]);
        return $duplicates->fetchColumn() === false;
    }
}
