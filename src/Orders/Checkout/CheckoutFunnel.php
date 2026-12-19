<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use PDO;
use Throwable;

/** First-touch seller cohorts with transitions backed by the checkout records. */
final class CheckoutFunnel
{
    public const SOURCES = ['web', 'miniapp', 'telegram'];

    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_funnel_entry (
            tenant_id BIGINT UNSIGNED NOT NULL,
            customer_id VARBINARY(128) NOT NULL,
            source ENUM('web','miniapp','telegram') NOT NULL,
            entered_at BIGINT UNSIGNED NOT NULL,
            viewed_at BIGINT UNSIGNED NULL,
            PRIMARY KEY (tenant_id, customer_id),
            KEY idx_checkout_funnel_window (tenant_id, entered_at)
        ) ENGINE=InnoDB";
    }

    public static function observe(callable $connect, int $seller, string $customer, string $source, bool $viewed): void
    {
        try {
            $now = time();
            $viewedAt = $viewed ? $now : null;
            $connect()->prepare('INSERT INTO checkout_funnel_entry (tenant_id, customer_id, source, entered_at, viewed_at)
                VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE viewed_at = COALESCE(viewed_at, GREATEST(entered_at, ?))')
                ->execute([$seller, $customer, $source, $now, $viewedAt, $viewedAt]);
        } catch (Throwable $error) {
            // A reporting write must not interrupt service to the customer.
            error_log('[checkout-funnel] ' . $error::class . ' ' . $error->getCode());
        }
    }

    public static function report(PDO $pdo, int $seller, int $from, int $until, int $asOf, ?string $source): array
    {
        $bySource = $source === null ? '' : ' AND e.source = ?';
        // The entire result uses one database snapshot, including the cohort size and event counts.
        $statement = $pdo->prepare("WITH observation AS (SELECT CAST(? AS UNSIGNED) AS end_at),
            cohort AS (
                SELECT e.tenant_id, e.customer_id,
                    CASE WHEN e.viewed_at < o.end_at THEN e.viewed_at END AS viewed_at
                FROM checkout_funnel_entry e CROSS JOIN observation o
                WHERE e.tenant_id = ? AND e.entered_at >= ? AND e.entered_at < ?$bySource
            ), attempts AS (
                SELECT c.customer_id, d.id, d.created_at, i.id AS invoice, p.invoice_id AS paid, delivery.delivered_at
                FROM cohort c CROSS JOIN observation o
                JOIN checkout_draft d ON d.tenant_id = c.tenant_id AND d.customer_id = c.customer_id
                    AND d.created_at >= c.viewed_at AND d.created_at < o.end_at
                LEFT JOIN checkout_seller_invoice i ON i.draft_id = d.id
                    AND i.issued_at >= d.created_at AND i.issued_at < o.end_at
                LEFT JOIN checkout_seller_payment p ON p.tenant_id = c.tenant_id AND p.invoice_id = i.id
                    AND p.amount_toman = d.final_price AND p.received_at >= i.issued_at AND p.received_at < o.end_at
                LEFT JOIN checkout_seller_delivery delivery ON delivery.invoice_id = p.invoice_id
                    AND delivery.delivered_at >= p.received_at AND delivery.delivered_at < o.end_at
            ), completed AS (
                SELECT customer_id, id, created_at, delivered_at,
                    ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY delivered_at, id) AS delivery_order
                FROM attempts WHERE delivered_at IS NOT NULL
            )
            SELECT (SELECT COUNT(*) FROM cohort) AS entered,
                (SELECT COUNT(viewed_at) FROM cohort) AS viewed,
                COUNT(DISTINCT customer_id) AS started,
                COUNT(DISTINCT CASE WHEN paid IS NOT NULL THEN customer_id END) AS verified,
                COUNT(DISTINCT CASE WHEN delivered_at IS NOT NULL THEN customer_id END) AS delivered,
                (SELECT COUNT(DISTINCT later.customer_id) FROM completed first_delivery
                    JOIN completed later ON later.customer_id = first_delivery.customer_id
                        AND later.id <> first_delivery.id AND later.created_at >= first_delivery.delivered_at
                        AND (later.created_at > first_delivery.delivered_at OR later.id > first_delivery.id)
                    WHERE first_delivery.delivery_order = 1) AS repeated,
                COUNT(*) AS quotes, COUNT(invoice) AS invoices, COUNT(paid) AS payments,
                COUNT(delivered_at) AS deliveries
            FROM attempts");
        $params = [$asOf, $seller, $from, $until];
        if ($source !== null) {
            $params[] = $source;
        }
        $statement->execute($params);
        $counts = $statement->fetch(PDO::FETCH_ASSOC);
        $cohortSize = (int) $counts['entered'];
        $previous = $cohortSize;
        $stages = [];
        foreach (['entered', 'viewed', 'started', 'verified', 'delivered', 'repeated'] as $name) {
            $count = (int) $counts[$name];
            $stages[$name] = ['count' => $count, 'denominator' => $previous,
                'conversionBps' => $previous > 0 ? (int) round($count / $previous * 10000) : null];
            $previous = $count;
        }
        return ['from' => $from, 'until' => $until, 'asOf' => $asOf, 'source' => $source,
            'cohortSize' => $cohortSize, 'stages' => $stages,
            'events' => ['quotes' => (int) $counts['quotes'], 'invoices' => (int) $counts['invoices'],
                'verifiedPayments' => (int) $counts['payments'], 'deliveries' => (int) $counts['deliveries']]];
    }
}
