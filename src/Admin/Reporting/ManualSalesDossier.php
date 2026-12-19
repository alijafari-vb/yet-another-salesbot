<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Payments\Fulfillment\Store;
use PDO;
use PDOException;
use PDOStatement;

final class ManualSalesDossier
{
    private const PAGE_SIZE = 8;
    private const BOOKED_ORDERS = "admin_manual_order_debtor d
        JOIN admin_manual_sale m ON m.id=d.order_id AND m.subscription_id=d.subscription_id AND m.state='delivered'
        JOIN admin_manual_subscription s ON s.id=m.subscription_id";

    public static function available(PDO $pdo): bool
    {
        try {
            // An older installation may not have the explicitly reviewed person bindings.
            $pdo->query('SELECT p.id,p.display_name,b.subscription_id,b.person_id,d.order_id,d.subscription_id,d.person_id,
                    s.id,s.username,s.panel_name,m.id,m.subscription_id,m.amount,m.paid_at,m.state,m.order_kind,m.created_at
                FROM admin_manual_person p
                CROSS JOIN admin_manual_subscription_person b CROSS JOIN admin_manual_order_debtor d
                CROSS JOIN admin_manual_subscription s CROSS JOIN admin_manual_sale m WHERE 1=0')->closeCursor();

            $keys = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.STATISTICS
                WHERE TABLE_SCHEMA=DATABASE() AND INDEX_NAME='PRIMARY'
                AND TABLE_NAME IN ('admin_manual_person','admin_manual_subscription_person','admin_manual_order_debtor')")->fetchAll(PDO::FETCH_ASSOC);
            $primaryKeys = array_column($keys, 'COLUMN_NAME', 'TABLE_NAME');
            return count($keys) === 3 && ($primaryKeys['admin_manual_person'] ?? null) === 'id'
                && ($primaryKeys['admin_manual_subscription_person'] ?? null) === 'subscription_id'
                && ($primaryKeys['admin_manual_order_debtor'] ?? null) === 'order_id';
        } catch (PDOException $error) {
            if (in_array((string) $error->getCode(), ['42S02', '42S22'], true)) {
                return false;
            }
            throw $error;
        }
    }

    public static function people(PDO $pdo, string $search = '', int $page = 1, string $balance = ''): array
    {
        $filter = '';
        $params = [];
        if ($search !== '') {
            $filter = "WHERE p.display_name LIKE ? ESCAPE '!'";
            $params[] = '%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%';
            if (ManualSales::validId($search)) {
                $filter .= ' OR p.id=?';
                $params[] = $search;
            }
        }
        $outstanding = self::outstandingSql(ManualSales::collectedSql($pdo));
        $having = match ($balance) {
            'outstanding' => "HAVING $outstanding > 0",
            'settled' => "HAVING COUNT(m.id) > 0 AND $outstanding = 0",
            default => '',
        };
        $sort = $balance === 'outstanding' ? "$outstanding DESC, " : '';
        return self::page($pdo, "SELECT p.id,p.display_name,COUNT(m.id) AS orders,CAST($outstanding AS CHAR) AS outstanding
            FROM admin_manual_person p LEFT JOIN (" . self::BOOKED_ORDERS . ") ON d.person_id=p.id
            $filter GROUP BY p.id,p.display_name $having ORDER BY {$sort}p.display_name,p.id", $params, $page);
    }

    public static function person(PDO $pdo, string $id, int $orderPage = 1, int $subscriptionPage = 1): ?array
    {
        if (!ManualSales::validId($id)) {
            return null;
        }

        $received = ManualSales::collectedSql($pdo);
        $outstanding = self::outstandingSql($received);
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
        return Store::tx($pdo, static function () use ($pdo, $id, $orderPage, $subscriptionPage, $received, $outstanding): ?array {
            $person = self::query($pdo, 'SELECT id,display_name FROM admin_manual_person WHERE id=?', [$id])->fetch(PDO::FETCH_ASSOC);
            if ($person === false) {
                return null;
            }

            $totals = self::query($pdo, "SELECT COUNT(*) AS orders, CAST(COALESCE(SUM(m.amount),0) AS CHAR) AS booked,
                CAST($outstanding AS CHAR) AS outstanding,
                CAST(COALESCE(SUM($received),0) AS CHAR) AS collected FROM "
                . self::BOOKED_ORDERS . ' WHERE d.person_id=?', [$id])->fetch(PDO::FETCH_ASSOC);

            $orders = self::page($pdo, "SELECT m.id,m.order_kind,m.state,m.created_at,m.paid_at,
                CAST($received AS CHAR) AS collected, CAST(m.amount AS CHAR) AS amount,
                s.id AS subscription_id,s.username,owner.display_name AS owner_name,owner.id AS owner_id FROM " . self::BOOKED_ORDERS . '
                LEFT JOIN admin_manual_subscription_person b ON b.subscription_id=s.id
                LEFT JOIN admin_manual_person owner ON owner.id=b.person_id
                WHERE d.person_id=? ORDER BY m.created_at DESC,m.id DESC', [$id], $orderPage);

            $subscriptions = self::page($pdo, 'SELECT s.id,s.username,s.panel_name FROM admin_manual_subscription_person b
                JOIN admin_manual_subscription s ON s.id=b.subscription_id WHERE b.person_id=? ORDER BY s.id', [$id], $subscriptionPage);

            return ['person' => $person, 'totals' => $totals, 'orders' => $orders, 'subscriptions' => $subscriptions];
        });
    }

    private static function outstandingSql(string $received): string
    {
        return "COALESCE(SUM(CAST(m.amount AS DECIMAL(20,0)) - $received),0)";
    }

    private static function page(PDO $pdo, string $sql, array $params, int $page): array
    {
        $page = max(1, min(9999, $page));
        $offset = ($page - 1) * self::PAGE_SIZE;
        $limit = self::PAGE_SIZE + 1;
        $rows = self::query($pdo, "$sql LIMIT $limit OFFSET $offset", $params)->fetchAll(PDO::FETCH_ASSOC);
        return ['items' => array_slice($rows, 0, self::PAGE_SIZE), 'page' => $page, 'more' => count($rows) > self::PAGE_SIZE];
    }

    private static function query(PDO $pdo, string $sql, array $params): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
}
