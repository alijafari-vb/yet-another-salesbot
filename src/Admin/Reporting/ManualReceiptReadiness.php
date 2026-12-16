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
    /** Report one bounded page from a consistent legacy snapshot. Amounts are whole toman. */
    public static function inspect(PDO $pdo, string $after = '', int $limit = 200): array
    {
        if (($after !== '' && !ManualSales::validId($after)) || $limit < 1 || $limit > 500) {
            throw new InvalidArgumentException('Use a valid order ID and a limit between 1 and 500.');
        }

        $receiptColumn = Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'received_amount') ? 'received_amount' : 'NULL AS received_amount';
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        return Store::tx($pdo, static function () use ($pdo, $after, $limit, $receiptColumn): array {
            $fetch = $limit + 1;
            $orders = $pdo->prepare("SELECT id, amount, paid_at, payment_revision, $receiptColumn FROM admin_manual_sale
                WHERE state='delivered' AND id>? ORDER BY id LIMIT $fetch");
            $orders->execute([$after]);
            $orders = $orders->fetchAll(PDO::FETCH_ASSOC);
            $more = count($orders) > $limit;
            $orders = array_slice($orders, 0, $limit);
            $journal = self::journal($pdo, array_column($orders, 'id'));
            $blocked = [];
            $total = $collected = $replayed = $managed = 0;

            foreach ($orders as $order) {
                if (ManualSales::usesReceipts($order)) {
                    $managed++;
                    continue;
                }
                try {
                    $amount = filter_var($order['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => ManualSales::MAX_PRICE]]);
                    if ($amount === false) {
                        throw new DomainException('legacy_amount_requires_review');
                    }
                    $paid = $order['paid_at'] !== null;
                    $receipts = LegacyManualReceiptHistory::receipts($order['id'], $amount, $paid,
                        (int) $order['payment_revision'], $journal[$order['id']] ?? []);
                    $net = array_sum(array_map(static fn (array $row): int => $row[2] === null ? $row[1] : -$row[1], $receipts));
                    $expected = $paid ? $amount : 0;
                    if ($net !== $expected) {
                        throw new DomainException('legacy_totals_mismatch');
                    }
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
                'eligible' => count($orders) - count($blocked) - $managed,
                'managed' => $managed,
                'blocked' => $blocked,
                'eligible_totals' => ['booked' => (string) $total, 'legacy_collected' => (string) $collected,
                    'journal_collected' => (string) $replayed, 'outstanding' => (string) ($total - $replayed)],
                'next' => $more ? $orders[array_key_last($orders)]['id'] : null,
            ];
        });
    }

    public static function journal(PDO $pdo, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $args = implode(',', array_fill(0, count($ids), '?'));
        $statement = $pdo->prepare("SELECT sale_id,revision,actor_id,occurred_at,action,amount,reason,
                NULL AS old_amount,NULL AS new_amount
            FROM admin_manual_sale_payment WHERE sale_id IN ($args)
            UNION ALL
            SELECT sale_id,revision,actor_id,occurred_at,'price',NULL,reason,old_amount,new_amount
            FROM admin_manual_sale_price WHERE sale_id IN ($args)
            ORDER BY sale_id,revision");
        $statement->execute([...$ids, ...$ids]);
        return $statement->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_ASSOC);
    }
}
