<?php

declare(strict_types=1);

namespace Yasb\RecoverySpike;

use DomainException;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use PDOStatement;

final class LegacyDossier
{
    public function __construct(private readonly PDO $database)
    {
    }

    /**
     * Bind only approved order-subscription-debtor triples from the single legacy source.
     * Unknown ownership and other orders remain in the source.
     *
     * @param array<string, array{subscription: string, debtor: int}> $bindings
     */
    public function import(int $tenant, array $bindings): int
    {
        ksort($bindings, SORT_STRING);

        return Store::tx($this->database, function () use ($tenant, $bindings): int {
            $imported = 0;
            foreach ($bindings as $id => $binding) {
                $id = (string) $id;
                $order = ManualSales::validId($id) ? ManualSales::find($this->database, $id, true) : null;
                if ($order === null || $order['state'] !== 'delivered'
                    || $order['subscription_id'] !== $binding['subscription'] || $binding['debtor'] <= 0) {
                    throw new DomainException('legacy_order_requires_review');
                }

                $billed = filter_var((string) $order['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($billed === false) {
                    throw new DomainException('legacy_amount_requires_review');
                }

                $events = $this->query("SELECT revision, actor_id, occurred_at, action, amount, reason,
                        NULL AS old_amount, NULL AS new_amount
                    FROM admin_manual_sale_payment WHERE sale_id=?
                    UNION ALL
                    SELECT revision, actor_id, occurred_at, 'price', NULL, reason, old_amount, new_amount
                    FROM admin_manual_sale_price WHERE sale_id=?
                    ORDER BY revision", [$id, $id])->fetchAll(PDO::FETCH_ASSOC);
                $receipts = $this->reconstructReceipts($id, $billed, $order['paid_at'] !== null, (int) $order['payment_revision'], $events);
                $digest = hash('sha256', json_encode([$binding['subscription'], $binding['debtor'], $billed, $order['paid_at'], $events], JSON_THROW_ON_ERROR));
                $previous = $this->query('SELECT tenant_id, source_digest FROM recovery_legacy_order WHERE order_id=?', [$id])
                    ->fetch(PDO::FETCH_ASSOC);
                if ($previous !== false) {
                    if ((int) $previous['tenant_id'] !== $tenant || $previous['source_digest'] !== $digest) {
                        throw new DomainException('legacy_source_changed');
                    }
                    continue;
                }

                $this->query('INSERT INTO manual_orders (tenant_id, id, debtor_id, billed) VALUES (?, ?, ?, ?)',
                    [$tenant, $id, $binding['debtor'], $billed]);
                $this->query('INSERT INTO recovery_legacy_order (tenant_id, order_id, subscription_id, source_digest) VALUES (?, ?, ?, ?)',
                    [$tenant, $id, $binding['subscription'], $digest]);
                foreach ($receipts as $receipt) {
                    $this->query("INSERT INTO receipt_events
                        (tenant_id, order_id, command_key, amount, reverses, actor_id, method, reason, occurred_at)
                        VALUES (?, ?, ?, ?, ?, ?, 'legacy_unknown', ?, ?)", [$tenant, $id, ...$receipt]);
                }
                $imported++;
            }

            return $imported;
        });
    }

    public function orders(int $tenant, int $debtor): array
    {
        return $this->query('SELECT o.id, s.subscription_id, s.owner_id, o.debtor_id, o.billed,
                COALESCE(SUM(CASE WHEN r.reverses IS NULL THEN r.amount ELSE -r.amount END), 0) AS received,
                o.billed - COALESCE(SUM(CASE WHEN r.reverses IS NULL THEN r.amount ELSE -r.amount END), 0) AS balance
            FROM manual_orders o
            JOIN recovery_legacy_order l ON l.tenant_id=o.tenant_id AND l.order_id=o.id
            JOIN recovery_subscription_owner s ON s.tenant_id=l.tenant_id AND s.subscription_id=l.subscription_id
            LEFT JOIN receipt_events r ON r.tenant_id=o.tenant_id AND r.order_id=o.id
            WHERE o.tenant_id=? AND o.debtor_id=?
            GROUP BY o.id, s.subscription_id, s.owner_id, o.debtor_id, o.billed ORDER BY o.id',
            [$tenant, $debtor])->fetchAll(PDO::FETCH_ASSOC);
    }

    private function reconstructReceipts(string $id, int $billed, bool $paid, int $revision, array $events): array
    {
        $price = $billed;
        foreach ($events as $event) {
            if ($event['action'] === 'price') {
                $price = filter_var((string) $event['old_amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                break;
            }
        }

        $open = null;
        $receipts = [];
        foreach ($events as $index => $event) {
            if ((int) $event['revision'] !== $index + 1) {
                throw new DomainException('legacy_journal_requires_review');
            }
            $key = "legacy:$id:{$event['revision']}";
            $amount = filter_var((string) $event['amount'], FILTER_VALIDATE_INT);
            $actor = (string) $event['actor_id'];
            if ($event['action'] === 'received' && $open === null && $amount === $price && $amount > 0) {
                $open = $key;
                $receipts[] = [$key, $amount, null, $actor, $event['reason'], $event['occurred_at']];
            } elseif ($event['action'] === 'reversed' && $open !== null && $amount === -$price) {
                $receipts[] = [$key, $price, $open, $actor, $event['reason'], $event['occurred_at']];
                $open = null;
            } elseif ($event['action'] === 'price' && $open === null && $price !== false && (string) $price === (string) $event['old_amount']) {
                $price = filter_var((string) $event['new_amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            } else {
                throw new DomainException('legacy_journal_requires_review');
            }
        }
        // Zero-price legacy orders can have a settlement marker without a receipt.
        if (count($events) !== $revision || $price !== $billed || ($billed > 0 && ($open !== null) !== $paid)) {
            throw new DomainException('legacy_journal_requires_review');
        }

        return $receipts;
    }

    private function query(string $sql, array $parameters): PDOStatement
    {
        $statement = $this->database->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}
