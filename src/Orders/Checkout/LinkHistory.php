<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use PDO;

/** Keep the original customer keys. Only counts and totals leave the server. */
final class LinkHistory
{
    public static function read(PDO $db, int $seller, string $customer, bool $lock): array
    {
        $digest = hash_init('sha256');
        $totals = ['invoices' => 0, 'paid' => 0, 'refunded' => 0, 'services' => 0, 'tickets' => 0];
        $orders = ' FROM checkout_draft d JOIN checkout_seller_invoice i ON i.draft_id=d.id ';
        $filter = ' WHERE d.tenant_id=? AND d.customer_id=? ';
        $queries = [
            'orders' => 'SELECT d.*,i.id AS invoice,f.state,p.payment_id,p.amount_toman,r.target_expire,r.before_expire,
                r.write_started_at,r.source_invoice_id' . $orders . 'LEFT JOIN checkout_seller_delivery f ON f.invoice_id=i.id
                LEFT JOIN checkout_seller_payment p ON p.invoice_id=i.id AND p.tenant_id=d.tenant_id
                LEFT JOIN checkout_seller_renewal r ON r.invoice_id=i.id' . $filter . 'ORDER BY d.id',
            'refunds' => 'SELECT r.*' . $orders . 'JOIN checkout_seller_refund r ON r.invoice_id=i.id
                AND r.tenant_id=d.tenant_id' . $filter . 'ORDER BY r.receipt_reference',
            'usage' => 'SELECT * FROM checkout_subscription_snapshot WHERE tenant_id=? AND customer_id=? ORDER BY source,service_id',
            'points' => 'SELECT * FROM checkout_loyalty_entry WHERE tenant_id=? AND customer_id=? ORDER BY kind,source_reference',
            'tickets' => 'SELECT id,closed FROM storefront_ticket WHERE tenant_id=? AND customer_id=? ORDER BY id',
        ];
        foreach ($queries as $name => $sql) {
            $query = $db->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
            $query->execute([$seller, $customer]);
            while ($row = $query->fetch(PDO::FETCH_ASSOC)) {
                hash_update($digest, serialize([$name, $row]));
                if ($name === 'orders') {
                    ++$totals['invoices'];
                    $totals['paid'] += (int) $row['amount_toman'];
                    if ($row['state'] === 'delivered' && $row['source_invoice_id'] === null) {
                        ++$totals['services'];
                    }
                } elseif ($name === 'refunds') {
                    $totals['refunded'] += (int) $row['amount_toman'];
                } elseif ($name === 'usage' && $row['source'] === 'import') {
                    ++$totals['services'];
                } elseif ($name === 'tickets') {
                    ++$totals['tickets'];
                }
            }
        }
        return ['digest' => hash_final($digest), 'totals' => $totals];
    }
}
