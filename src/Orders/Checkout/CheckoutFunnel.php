<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use PDO;
use PDOStatement;
use Throwable;

/** First-touch seller cohorts with transitions backed by the checkout records. */
final class CheckoutFunnel
{
    public const SOURCES = ['web', 'miniapp', 'telegram'];

    private const OBSERVATION = "WITH observation AS (SELECT CAST(? AS UNSIGNED) AS end_at),
        identity_events AS (
            SELECT a.telegram_customer, a.web_customer, a.recorded_at, a.id, a.operation
            FROM checkout_identity_audit a CROSS JOIN observation o
            WHERE a.tenant_id=? AND a.channel=? AND a.bot_id=? AND a.recorded_at < o.end_at
            UNION ALL
            SELECT l.telegram_customer, l.web_customer, l.linked_at, 0, 'link'
            FROM checkout_identity_link l CROSS JOIN observation o
            WHERE l.tenant_id=? AND l.channel=? AND l.bot_id=? AND l.linked_at < o.end_at
        ), ranked_links AS (
            SELECT telegram_customer, web_customer, operation,
                ROW_NUMBER() OVER (PARTITION BY telegram_customer ORDER BY recorded_at DESC, id DESC) AS position_at_cutoff
            FROM identity_events
        ), identities AS (
            SELECT e.tenant_id, e.customer_id AS original_id, COALESCE(l.web_customer,e.customer_id) AS customer_id,
                e.entered_at, e.source, CASE WHEN e.viewed_at < o.end_at THEN e.viewed_at END AS viewed_at
            FROM checkout_funnel_entry e CROSS JOIN observation o
            LEFT JOIN ranked_links l ON l.telegram_customer=e.customer_id
                AND l.position_at_cutoff=1 AND l.operation='link'
            WHERE e.tenant_id=? AND e.entered_at<o.end_at
        ), touches AS (
            SELECT customer_id, entered_at, source, MIN(viewed_at) OVER (PARTITION BY customer_id) AS viewed_at,
                ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY entered_at, original_id) AS first_touch
            FROM identities
        ), cohort AS (
            SELECT customer_id, entered_at, viewed_at FROM touches
            WHERE first_touch=1 AND entered_at >= ? AND entered_at < ? AND (? IS NULL OR source = ?)
        ), attempts AS (
            SELECT e.tenant_id, c.customer_id, d.id, d.created_at, i.id AS invoice,
                p.invoice_id AS paid, p.payment_id, p.amount_toman, p.received_at, delivery.delivered_at
            FROM cohort c CROSS JOIN observation o
            JOIN identities e ON e.customer_id=c.customer_id
            JOIN checkout_draft d ON d.tenant_id=e.tenant_id AND d.customer_id=e.original_id
                AND d.created_at >= e.viewed_at AND d.created_at < o.end_at
            LEFT JOIN checkout_seller_invoice i ON i.draft_id = d.id
                AND i.issued_at >= d.created_at AND i.issued_at < o.end_at
            LEFT JOIN checkout_seller_payment p ON p.tenant_id = e.tenant_id AND p.invoice_id = i.id
                AND p.amount_toman = d.final_price AND p.received_at >= i.issued_at AND p.received_at < o.end_at
            LEFT JOIN checkout_seller_delivery delivery ON delivery.invoice_id = p.invoice_id
                AND delivery.delivered_at >= p.received_at AND delivery.delivered_at < o.end_at
        ), completed AS (
            SELECT customer_id, id, created_at, delivered_at,
                ROW_NUMBER() OVER (PARTITION BY customer_id ORDER BY delivered_at, id) AS delivery_order
            FROM attempts WHERE delivered_at IS NOT NULL
        ), repeated_orders AS (
            SELECT later.customer_id, MIN(later.delivered_at) AS repeated_at
            FROM completed first_delivery
            JOIN completed later ON later.customer_id = first_delivery.customer_id
                AND later.id <> first_delivery.id AND later.created_at >= first_delivery.delivered_at
                AND (later.created_at > first_delivery.delivered_at OR later.id > first_delivery.id)
            WHERE first_delivery.delivery_order = 1 GROUP BY later.customer_id
        )";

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

    public static function report(PDO $pdo, int $seller, int $from, int $until, int $asOf, ?string $source, ?array $linkScope = null): array
    {
        $sql = 'SELECT (SELECT COUNT(*) FROM cohort) AS entered,
                (SELECT COUNT(viewed_at) FROM cohort) AS viewed,
                COUNT(DISTINCT customer_id) AS started,
                COUNT(DISTINCT CASE WHEN paid IS NOT NULL THEN customer_id END) AS verified,
                COUNT(DISTINCT CASE WHEN delivered_at IS NOT NULL THEN customer_id END) AS delivered,
                (SELECT COUNT(*) FROM repeated_orders) AS repeated,
                COUNT(*) AS quotes, COUNT(invoice) AS invoices, COUNT(paid) AS payments,
                COUNT(delivered_at) AS deliveries FROM attempts';
        $counts = self::query($pdo, $seller, $from, $until, $asOf, $source, $sql, $linkScope)->fetch(PDO::FETCH_ASSOC);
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

    public static function cohorts(PDO $pdo, int $seller, int $from, int $until, int $asOf, ?string $source, ?array $linkScope = null): array
    {
        // Reduce refunds to one row per payment before joining them to customer counts.
        $sql = ", paid_invoices AS (
                SELECT a.customer_id, a.paid, CAST(a.amount_toman AS DECIMAL(32,0)) AS collected,
                    COALESCE(SUM(r.amount_toman), 0) AS refunded
                FROM attempts a CROSS JOIN observation o
                LEFT JOIN checkout_seller_refund r ON r.tenant_id = a.tenant_id
                    AND r.invoice_id = a.paid AND r.payment_id = a.payment_id
                    AND r.recorded_at >= a.received_at AND r.recorded_at < o.end_at
                WHERE a.paid IS NOT NULL GROUP BY a.customer_id, a.paid, a.amount_toman
            ), customer_funds AS (
                SELECT customer_id, COUNT(*) AS payments, SUM(collected) AS collected, SUM(refunded) AS refunded
                FROM paid_invoices GROUP BY customer_id
            )
            SELECT DATE_FORMAT(TIMESTAMPADD(SECOND, c.entered_at, '1970-01-01 00:00:00'), '%Y-%m') AS cohort_month,
                COUNT(*) AS customers, COUNT(f.customer_id) AS paying_customers, COALESCE(SUM(f.payments), 0) AS payments,
                COALESCE(SUM(f.collected), 0) AS gross, COALESCE(SUM(f.refunded), 0) AS refunds,
                COALESCE(SUM(f.collected) - SUM(f.refunded), 0) AS net,
                SUM(CASE WHEN c.entered_at + 604800 <= o.end_at THEN 1 ELSE 0 END) AS eligible7,
                SUM(CASE WHEN c.entered_at + 604800 <= o.end_at AND repeat_order.repeated_at < c.entered_at + 604800 THEN 1 ELSE 0 END) AS returned7,
                SUM(CASE WHEN c.entered_at + 2592000 <= o.end_at THEN 1 ELSE 0 END) AS eligible30,
                SUM(CASE WHEN c.entered_at + 2592000 <= o.end_at AND repeat_order.repeated_at < c.entered_at + 2592000 THEN 1 ELSE 0 END) AS returned30
            FROM cohort c CROSS JOIN observation o
            LEFT JOIN customer_funds f ON f.customer_id = c.customer_id
            LEFT JOIN repeated_orders repeat_order ON repeat_order.customer_id = c.customer_id
            GROUP BY cohort_month ORDER BY cohort_month";
        $statement = self::query($pdo, $seller, $from, $until, $asOf, $source, $sql, $linkScope);
        $cohorts = [];
        while ($row = $statement->fetch(PDO::FETCH_ASSOC)) {
            $cohorts[] = ['month' => $row['cohort_month'], 'customers' => (int) $row['customers'],
                'payingCustomers' => (int) $row['paying_customers'], 'verifiedPayments' => (int) $row['payments'],
                'grossToman' => (string) $row['gross'], 'refundsToman' => (string) $row['refunds'], 'netToman' => (string) $row['net'],
                'repeatWithin7Days' => self::repeatRate((int) $row['eligible7'], (int) $row['returned7']),
                'repeatWithin30Days' => self::repeatRate((int) $row['eligible30'], (int) $row['returned30'])];
        }
        return ['from' => $from, 'until' => $until, 'asOf' => $asOf, 'source' => $source, 'unit' => 'whole_toman',
            'cohorts' => $cohorts];
    }

    private static function repeatRate(int $eligible, int $returned): array
    {
        return ['eligibleCustomers' => $eligible, 'repeatCustomers' => $eligible > 0 ? $returned : null,
            'rateBps' => $eligible > 0 ? (int) round($returned / $eligible * 10000) : null];
    }

    private static function query(PDO $pdo, int $seller, int $from, int $until, int $asOf, ?string $source, string $sql, ?array $linkScope): PDOStatement
    {
        // Each report reads eligibility, verified checkout records and its aggregates in one snapshot.
        $statement = $pdo->prepare(self::OBSERVATION . "\n" . $sql);
        // Resolve attribution at the exclusive cutoff, even after disconnect or relink.
        // Active links also cover legacy pairs created before the audit log existed.
        $scope = [$seller, $linkScope['channel'] ?? null, $linkScope['bot'] ?? null];
        $statement->execute([$asOf, ...$scope, ...$scope, $seller, $from, $until, $source, $source]);
        return $statement;
    }
}
