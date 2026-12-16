<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Core\Database\Db;
use InvalidArgumentException;
use PDO;

final class ManualReceiptReadiness
{
    /** Audit one bounded page from a consistent snapshot. Amounts are whole toman. */
    public static function inspect(PDO $pdo, string $after = '', int $limit = 200): array
    {
        if (($after !== '' && !ManualSales::validId($after)) || $limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Use a valid order ID and a limit between 1 and 500.');
        }

        return self::snapshot($pdo, fn (bool $receiptColumn, bool $withReceipts): array =>
            self::page($pdo, $after, $limit, $receiptColumn, $withReceipts));
    }

    /** Sweep a fixed database view with bounded pages and keep customer IDs out of the summary. */
    public static function inspectAll(PDO $pdo, int $limit = 200): array
    {
        if ($limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Use a limit between 1 and 500.');
        }

        return self::snapshot($pdo, static function (bool $receiptColumn, bool $withReceipts) use ($pdo, $limit): array {
            $counts = ['checked' => 0, 'eligible' => 0, 'managed' => 0, 'managed_verified' => 0];
            $amounts = [
                'managed_totals' => ['booked' => 0, 'collected' => 0, 'outstanding' => 0],
                'eligible_totals' => ['booked' => 0, 'legacy_collected' => 0, 'journal_collected' => 0, 'outstanding' => 0],
            ];
            $blocked = [];
            $pages = 0;
            $after = '';
            do {
                $page = self::page($pdo, $after, $limit, $receiptColumn, $withReceipts);
                $pages++;
                foreach ($counts as $field => $count) {
                    $counts[$field] = $count + $page[$field];
                }
                foreach ($amounts as $group => $totals) {
                    foreach ($totals as $field => $total) {
                        $amount = (int) $page[$group][$field];
                        if ($amount > PHP_INT_MAX - $total) {
                            throw new \OverflowException('receipt_audit_total_out_of_range');
                        }
                        $amounts[$group][$field] = $total + $amount;
                    }
                }
                foreach ($page['blocked'] as $row) {
                    $reason = $row['reason'];
                    $blocked[$reason] = ($blocked[$reason] ?? 0) + 1;
                }
                $after = $page['next'];
            } while ($after !== null);

            ksort($blocked);
            return ['unit' => 'whole_toman', 'pages' => $pages] + $counts + [
                'blocked_total' => array_sum($blocked),
                'blocked_reasons' => (object) $blocked,
                'managed_totals' => array_map('strval', $amounts['managed_totals']),
                'eligible_totals' => array_map('strval', $amounts['eligible_totals']),
            ];
        });
    }

    private static function snapshot(PDO $pdo, callable $audit): array
    {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        return Store::tx($pdo, static function () use ($pdo, $audit): array {
            $receiptColumn = Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'received_amount');
            $withReceipts = Db::rxTableColumnPresent($pdo, 'admin_manual_sale_receipt', 'command_key');
            return $audit($receiptColumn, $withReceipts);
        });
    }

    private static function page(PDO $pdo, string $after, int $limit, bool $receiptColumn, bool $withReceipts): array
    {
        $received = $receiptColumn ? 'received_amount' : 'NULL AS received_amount';
        $fetch = $limit + 1;
        $orders = $pdo->prepare("SELECT id, amount, paid_at, payment_revision, $received FROM admin_manual_sale
            WHERE state='delivered' AND id>? ORDER BY id LIMIT $fetch");
        $orders->execute([$after]);
        $orders = $orders->fetchAll(PDO::FETCH_ASSOC);
        $more = count($orders) > $limit;
        $orders = array_slice($orders, 0, $limit);
        $journal = self::journal($pdo, array_column($orders, 'id'), $withReceipts);
        $blocked = [];
        $total = $collected = $replayed = $eligible = $managed = $managedVerified = $managedBooked = $managedReceived = 0;

        foreach ($orders as $order) {
            $active = ManualSales::usesReceipts($order);
            $managed += (int) $active;
            try {
                $amount = filter_var($order['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => ManualSales::MAX_PRICE]]);
                if ($amount === false) {
                    throw new DomainException($active ? 'managed_amount_requires_review' : 'legacy_amount_requires_review');
                }
                $events = $journal[$order['id']] ?? [];
                if ($active) {
                    if (!$withReceipts) {
                        throw new DomainException('managed_receipt_schema_missing');
                    }
                    $managedReceived += self::managedNet($order, $amount, $events);
                    $managedBooked += $amount;
                    $managedVerified++;
                    continue;
                }
                if (array_filter($events, static fn (array $event): bool => isset($event['command_key'])) !== []) {
                    throw new DomainException('managed_receipt_mode_missing');
                }
                $paid = $order['paid_at'] !== null;
                $receipts = LegacyManualReceiptHistory::receipts($order['id'], $amount, $paid,
                    (int) $order['payment_revision'], $events);
                $net = array_sum(array_map(static fn (array $row): int => $row[2] === null ? $row[1] : -$row[1], $receipts));
                $expected = $paid ? $amount : 0;
                if ($net !== $expected) {
                    throw new DomainException('legacy_totals_mismatch');
                }
                $eligible++;
                $total += $amount;
                $collected += $expected;
                $replayed += $net;
            } catch (DomainException $error) {
                $blocked[] = ['order' => $order['id'], 'reason' => $error->getMessage()];
            }
        }

        return [
            'unit' => 'whole_toman',
            'checked' => count($orders),
            'eligible' => $eligible,
            'managed' => $managed,
            'managed_verified' => $managedVerified,
            'blocked' => $blocked,
            'managed_totals' => ['booked' => (string) $managedBooked, 'collected' => (string) $managedReceived,
                'outstanding' => (string) ($managedBooked - $managedReceived)],
            'eligible_totals' => ['booked' => (string) $total, 'legacy_collected' => (string) $collected,
                'journal_collected' => (string) $replayed, 'outstanding' => (string) ($total - $replayed)],
            'next' => $more ? $orders[array_key_last($orders)]['id'] : null,
        ];
    }

    private static function managedNet(array $order, int $total, array $events): int
    {
        if ($total === 0) {
            throw new DomainException('managed_receipt_amount_invalid');
        }
        $legacy = $open = [];
        $net = 0;
        $started = false;
        foreach ($events as $index => $event) {
            $revision = (int) $event['revision'];
            if ($revision !== $index + 1) {
                throw new DomainException('managed_receipt_revision_gap');
            }
            if (!$started && $event['command_key'] === null) {
                $legacy[] = $event;
                continue;
            }
            $started = true;
            if ($event['command_key'] === null || !isset(ManualSaleReceipts::METHODS[$event['method']])) {
                throw new DomainException('managed_receipt_metadata_missing');
            }
            $amount = (int) $event['amount'];
            if ($event['reverses_revision'] === null) {
                if ($event['action'] !== 'received' || $amount <= 0 || $amount > $total - $net) {
                    throw new DomainException('managed_receipt_amount_invalid');
                }
                $open[$revision] = [$amount, $event['method']];
            } else {
                $reverses = (int) $event['reverses_revision'];
                if ($event['action'] !== 'reversed' || ($open[$reverses] ?? null) !== [-$amount, $event['method']]) {
                    throw new DomainException('managed_receipt_reversal_invalid');
                }
                unset($open[$reverses]);
            }
            $net += $amount;
        }

        // Opt-in was limited to a legacy order with zero net collection.
        try {
            LegacyManualReceiptHistory::receipts($order['id'], $total, false, count($legacy), $legacy);
        } catch (DomainException $error) {
            throw new DomainException('managed_legacy_history_invalid', previous: $error);
        }
        if (count($events) !== (int) $order['payment_revision'] || $net !== (int) $order['received_amount']
            || ($order['paid_at'] !== null) !== ($net === $total)) {
            throw new DomainException('managed_receipt_projection_mismatch');
        }
        return $net;
    }

    public static function journal(PDO $pdo, array $ids, bool $withReceipts = false): array
    {
        if ($ids === []) {
            return [];
        }
        $args = implode(',', array_fill(0, count($ids), '?'));
        $columns = $withReceipts ? ',r.command_key,r.method,r.reverses_revision' : '';
        $join = $withReceipts ? ' LEFT JOIN admin_manual_sale_receipt r USING(sale_id,revision)' : '';
        $empty = $withReceipts ? ',NULL,NULL,NULL' : '';
        $statement = $pdo->prepare("SELECT p.sale_id,p.revision,p.actor_id,p.occurred_at,p.action,p.amount,p.reason,
                NULL AS old_amount,NULL AS new_amount $columns
            FROM admin_manual_sale_payment p $join WHERE p.sale_id IN ($args)
            UNION ALL
            SELECT sale_id,revision,actor_id,occurred_at,'price',NULL,reason,old_amount,new_amount $empty
            FROM admin_manual_sale_price WHERE sale_id IN ($args)
            ORDER BY sale_id,revision");
        $statement->execute([...$ids, ...$ids]);
        return $statement->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
    }
}
