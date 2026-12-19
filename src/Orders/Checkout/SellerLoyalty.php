<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use LogicException;
use PDO;
use RuntimeException;

/** Durable point entries tied to the seller's checkout invoice or refund receipt. */
final class SellerLoyalty
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_loyalty_entry (
            tenant_id BIGINT UNSIGNED NOT NULL,
            customer_id VARBINARY(128) NOT NULL,
            kind ENUM('earn','refund') NOT NULL,
            source_reference VARBINARY(128) NOT NULL,
            invoice_id BINARY(16) NOT NULL,
            points BIGINT UNSIGNED NOT NULL,
            recorded_at BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY (tenant_id, kind, source_reference),
            KEY idx_checkout_loyalty_customer (tenant_id, customer_id),
            KEY idx_checkout_loyalty_invoice (tenant_id, invoice_id),
            CONSTRAINT fk_checkout_loyalty_invoice FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
        ) ENGINE=InnoDB";
    }

    public static function award(PDO $pdo, int $seller, string $customer, string $invoice, int $points, int $now): void
    {
        if ($points > 0) {
            self::record($pdo, $seller, $customer, $invoice, 'earn', $invoice, $points, $now);
        }
    }

    public static function reverse(PDO $pdo, int $seller, string $invoice, string $reference, int $retail,
        int $previousRefunded, int $totalRefunded, int $now): void
    {
        // The invoice lock held by CheckoutRefunds serializes these cumulative rounding deltas.
        $read = $pdo->prepare("SELECT customer_id,
            ((CAST(? AS DECIMAL(20,0)) * CAST(points AS DECIMAL(20,0))) DIV CAST(? AS DECIMAL(20,0)))
            - ((CAST(? AS DECIMAL(20,0)) * CAST(points AS DECIMAL(20,0))) DIV CAST(? AS DECIMAL(20,0))) AS reversed_points
            FROM checkout_loyalty_entry WHERE tenant_id=? AND kind='earn' AND source_reference=? AND invoice_id=UNHEX(?)");
        $read->execute([$totalRefunded, $retail, $previousRefunded, $retail, $seller, $invoice, $invoice]);
        $award = $read->fetch(PDO::FETCH_ASSOC);
        if ($award !== false) {
            self::record($pdo, $seller, $award['customer_id'], $invoice, 'refund', $reference, (int) $award['reversed_points'], $now);
        }
    }

    public static function summary(PDO $pdo, int $seller, ?string $customer = null, ?string $invoice = null): array
    {
        $where = ' WHERE tenant_id=?';
        $params = [$seller];
        if ($customer !== null) {
            $where .= ' AND customer_id=?';
            $params[] = $customer;
        }
        if ($invoice !== null) {
            $where .= ' AND invoice_id=UNHEX(?)';
            $params[] = $invoice;
        }
        $read = $pdo->prepare("SELECT totals.*, earned - reversed AS balance FROM (
            SELECT COALESCE(SUM(CASE WHEN kind='earn' THEN CAST(points AS DECIMAL(32,0)) ELSE 0 END), 0) AS earned,
                COALESCE(SUM(CASE WHEN kind='refund' THEN CAST(points AS DECIMAL(32,0)) ELSE 0 END), 0) AS reversed,
                COUNT(CASE WHEN kind='earn' THEN 1 END) AS earn_events,
                COUNT(CASE WHEN kind='refund' THEN 1 END) AS refund_events
            FROM checkout_loyalty_entry" . $where . ') AS totals');
        $read->execute($params);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        return ['unit' => 'points', 'earnedPoints' => (string) $row['earned'], 'reversedPoints' => (string) $row['reversed'],
            'balancePoints' => (string) $row['balance'], 'earnEvents' => (int) $row['earn_events'],
            'refundEvents' => (int) $row['refund_events']];
    }

    private static function record(PDO $pdo, int $seller, string $customer, string $invoice, string $kind,
        string $reference, int $points, int $now): void
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('A loyalty entry must commit with its checkout event');
        }
        $pdo->prepare('INSERT INTO checkout_loyalty_entry
            (tenant_id,customer_id,kind,source_reference,invoice_id,points,recorded_at)
            VALUES (?,?,?,?,UNHEX(?),?,?) ON DUPLICATE KEY UPDATE source_reference=source_reference')
            ->execute([$seller, $customer, $kind, $reference, $invoice, $points, $now]);
        $read = $pdo->prepare('SELECT customer_id,LOWER(HEX(invoice_id)) AS invoice,points FROM checkout_loyalty_entry
            WHERE tenant_id=? AND kind=? AND source_reference=? FOR UPDATE');
        $read->execute([$seller, $kind, $reference]);
        $saved = $read->fetch(PDO::FETCH_ASSOC);
        if ($saved === false || $saved['customer_id'] !== $customer || $saved['invoice'] !== $invoice || (int) $saved['points'] !== $points) {
            throw new RuntimeException('loyalty_source_conflict');
        }
    }
}
