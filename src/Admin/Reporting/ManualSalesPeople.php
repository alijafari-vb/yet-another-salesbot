<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DomainException;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/** Isolated installation-local person bindings and read models for the existing manual ledger. */
final class ManualSalesPeople
{
    private const PAGE_LIMIT = 100;
    private const MAX_OFFSET = 100000;
    private const ID_COLUMN = 'CHAR(16) CHARACTER SET ascii COLLATE ascii_bin';
    private const ENGINE = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    private const REFERENCES = 'LEFT JOIN admin_manual_subscription s ON s.id=m.subscription_id
        LEFT JOIN admin_manual_person p ON p.id=d.person_id';
    private const SALES = 'FROM admin_manual_sale m LEFT JOIN admin_manual_order_debtor d ON d.order_id=m.id '
        . self::REFERENCES;
    private const DEBTORS = 'FROM admin_manual_order_debtor d LEFT JOIN admin_manual_sale m ON m.id=d.order_id '
        . self::REFERENCES;
    private const EVIDENCE = "CASE
        WHEN m.id IS NULL THEN 'orphan'
        WHEN m.state='deleted' THEN 'retired'
        WHEN m.state='failed' THEN 'failed'
        WHEN m.state<>'delivered' THEN 'uncertain'
        WHEN d.order_id IS NOT NULL AND NOT (d.subscription_id <=> m.subscription_id) THEN 'conflict'
        WHEN s.id IS NULL OR (d.order_id IS NOT NULL AND p.id IS NULL)
            OR m.id NOT REGEXP '^[0-9a-f]{16}$' OR s.id NOT REGEXP '^[0-9a-f]{16}$' THEN 'orphan'
        WHEN d.order_id IS NULL THEN 'unassigned'
        ELSE 'assigned' END";
    private const ORDER_FIELDS = 'COALESCE(m.id,d.order_id) AS order_id, m.subscription_id AS source_subscription_id,
        s.id IS NOT NULL AS source_subscription_exists, d.subscription_id AS recorded_subscription_id,
        d.person_id AS debtor_id, m.state, CAST(m.amount AS CHAR) AS amount,
        CAST(m.paid_at AS CHAR) AS paid_at, CAST(m.delivery_at AS CHAR) AS delivery_at,'
        . ' (' . self::EVIDENCE . ') AS evidence';

    public static function install(PDO $pdo): void
    {
        if ($pdo->inTransaction()) {
            throw new LogicException('manual_person_schema_requires_no_transaction');
        }

        $id = self::ID_COLUMN;
        foreach ([
            "CREATE TABLE IF NOT EXISTS admin_manual_person (
                id $id PRIMARY KEY,
                display_name VARCHAR(120) NOT NULL,
                created_at BIGINT UNSIGNED NOT NULL
            ) " . self::ENGINE,
            "CREATE TABLE IF NOT EXISTS admin_manual_subscription_person (
                subscription_id $id PRIMARY KEY,
                person_id $id NOT NULL,
                actor_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                linked_at BIGINT UNSIGNED NOT NULL,
                KEY idx_amsp_person (person_id, subscription_id),
                CONSTRAINT fk_amsp_person FOREIGN KEY (person_id) REFERENCES admin_manual_person(id) ON DELETE RESTRICT
            ) " . self::ENGINE,
            "CREATE TABLE IF NOT EXISTS admin_manual_order_debtor (
                order_id $id PRIMARY KEY,
                subscription_id $id NOT NULL,
                person_id $id NOT NULL,
                actor_id VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                linked_at BIGINT UNSIGNED NOT NULL,
                KEY idx_amod_person (person_id, order_id),
                KEY idx_amod_person_subscription (person_id, subscription_id, order_id),
                CONSTRAINT fk_amod_person FOREIGN KEY (person_id) REFERENCES admin_manual_person(id) ON DELETE RESTRICT
            ) " . self::ENGINE,
        ] as $ddl) {
            if ($pdo->exec($ddl) === false) {
                throw new RuntimeException('manual_person_schema_failed');
            }
        }
    }

    /** Create an independent person. Display names never identify or match an existing account. */
    public static function createPerson(PDO $pdo, string $displayName): string
    {
        if (strlen($displayName) > 480 || !mb_check_encoding($displayName, 'UTF-8')
            || preg_match('/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $displayName)) {
            throw new InvalidArgumentException('manual_person_invalid_name');
        }
        $name = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $displayName);
        if (mb_strlen($name, 'UTF-8') > 120 || preg_match('/[^\p{Z}\p{C}]/u', $name) !== 1) {
            throw new InvalidArgumentException('manual_person_invalid_name');
        }

        $id = bin2hex(random_bytes(8));
        return self::transaction($pdo, static function () use ($pdo, $id, $name): string {
            self::statement($pdo, 'INSERT INTO admin_manual_person (id, display_name, created_at) VALUES (?, ?, ?)',
                [$id, $name, time()]);
            return $id;
        });
    }

    /** Returns true on insertion and false on a same-person replay. Never transfers ownership. */
    public static function linkSubscription(PDO $pdo, string $subscriptionId, string $personId, string $actorId): bool
    {
        self::validateBinding($personId, $subscriptionId, $actorId);
        return self::transaction($pdo, static function () use ($pdo, $subscriptionId, $personId, $actorId): bool {
            self::lockSubscription($pdo, $subscriptionId);
            self::lockPerson($pdo, $personId);
            $current = self::statement($pdo, 'SELECT person_id FROM admin_manual_subscription_person
                WHERE subscription_id=? FOR UPDATE', [$subscriptionId])->fetchColumn();
            if ($current !== false) {
                if ($current !== $personId) {
                    throw new DomainException('manual_person_subscription_conflict');
                }
                return false;
            }
            self::statement($pdo, 'INSERT INTO admin_manual_subscription_person
                (subscription_id, person_id, actor_id, linked_at) VALUES (?, ?, ?, ?)',
                [$subscriptionId, $personId, $actorId, time()]);
            return true;
        });
    }

    /** Record an explicit debtor for one delivered order and its exact subscription. */
    public static function linkOrderDebtor(
        PDO $pdo, string $orderId, string $subscriptionId, string $personId, string $actorId
    ): bool {
        self::validateBinding($personId, $subscriptionId, $actorId);
        self::validateId($orderId);
        return self::transaction($pdo, static function () use ($pdo, $orderId, $subscriptionId, $personId, $actorId): bool {
            self::lockSubscription($pdo, $subscriptionId);
            $order = self::statement($pdo, "SELECT id, subscription_id, state='delivered' AS delivered
                FROM admin_manual_sale WHERE id=? FOR UPDATE", [$orderId])->fetch(PDO::FETCH_ASSOC);
            if ($order === false || $order['id'] !== $orderId) {
                throw new DomainException('manual_person_order_missing');
            }
            if ($order['subscription_id'] !== $subscriptionId) {
                throw new DomainException('manual_person_order_subscription_mismatch');
            }
            self::lockPerson($pdo, $personId);
            $current = self::statement($pdo, 'SELECT subscription_id, person_id FROM admin_manual_order_debtor
                WHERE order_id=? FOR UPDATE', [$orderId])->fetch(PDO::FETCH_ASSOC);
            if ($current !== false) {
                if ($current['person_id'] !== $personId || $current['subscription_id'] !== $subscriptionId) {
                    throw new DomainException('manual_person_order_debtor_conflict');
                }
                return false;
            }
            if (!(bool) $order['delivered']) {
                throw new DomainException('manual_person_order_not_delivered');
            }
            self::statement($pdo, 'INSERT INTO admin_manual_order_debtor
                (order_id, subscription_id, person_id, actor_id, linked_at) VALUES (?, ?, ?, ?, ?)',
                [$orderId, $subscriptionId, $personId, $actorId, time()]);
            return true;
        });
    }

    public static function directory(PDO $pdo, int $offset = 0, int $limit = 25): array
    {
        return self::page($pdo, 'SELECT id, display_name, CAST(created_at AS CHAR) AS created_at
            FROM admin_manual_person ORDER BY id', [], $offset, $limit);
    }

    public static function subscriptions(PDO $pdo, string $personId, int $offset = 0, int $limit = 25): array
    {
        self::validateId($personId);
        return self::page($pdo, "SELECT b.subscription_id, CAST(b.linked_at AS CHAR) AS linked_at,
            CASE WHEN s.id IS NULL THEN 'orphan' ELSE 'linked' END AS evidence
            FROM admin_manual_subscription_person b LEFT JOIN admin_manual_subscription s ON s.id=b.subscription_id
            WHERE b.person_id=? ORDER BY b.subscription_id", [$personId], $offset, $limit);
    }

    /** Null denotes an absent person. A present person starts with zero attributed active orders. */
    public static function dossier(PDO $pdo, string $personId, ?string $subscriptionId = null): ?array
    {
        [$filter, $params] = self::debtorFilter($personId, $subscriptionId);
        $row = self::statement($pdo, "SELECT person.id, person.display_name, CAST(person.created_at AS CHAR) AS created_at, ledger.*
            FROM admin_manual_person person CROSS JOIN (
                SELECT COUNT(*) AS active_orders, CAST(COALESCE(SUM(m.amount),0) AS CHAR) AS active_booked,
                    CAST(COALESCE(SUM(CASE WHEN m.paid_at IS NOT NULL THEN m.amount END),0) AS CHAR) AS active_paid,
                    CAST(COALESCE(SUM(CASE WHEN m.paid_at IS NULL THEN m.amount END),0) AS CHAR) AS active_outstanding
                " . self::DEBTORS . " WHERE $filter AND (" . self::EVIDENCE . ")='assigned'
            ) ledger WHERE person.id=?", [...$params, $personId])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return ['id' => $row['id'], 'display_name' => $row['display_name'], 'created_at' => $row['created_at'],
            'active' => self::totals($row, 'active')];
    }

    /** Page through historical debtor records, including retired and unresolved evidence. */
    public static function dossierOrders(
        PDO $pdo, string $personId, ?string $subscriptionId = null, int $offset = 0, int $limit = 25
    ): array {
        [$filter, $params] = self::debtorFilter($personId, $subscriptionId);
        return self::page($pdo, 'SELECT ' . self::ORDER_FIELDS . ' ' . self::DEBTORS . " WHERE $filter ORDER BY d.order_id",
            $params, $offset, $limit);
    }

    /** One snapshot of the delivered ledger. Unassigned totals include all unresolved active orders. */
    public static function reconcile(PDO $pdo): array
    {
        $active = self::totalsSql('is_delivered', 'active');
        $assigned = self::totalsSql("is_delivered AND binding_status='assigned'", 'assigned');
        $unassigned = self::totalsSql("is_delivered AND binding_status<>'assigned'", 'unassigned');
        $statuses = ['assigned', 'unassigned', 'orphan', 'conflict', 'retired', 'uncertain', 'failed'];
        $counts = implode(', ', array_map(
            static fn (string $status): string => "COALESCE(SUM(CASE WHEN binding_status='$status' THEN order_count END),0) AS `$status`",
            $statuses
        ));
        $row = self::statement($pdo, "SELECT $active, $assigned, $unassigned, $counts,
            (SELECT COUNT(*) FROM admin_manual_order_debtor d LEFT JOIN admin_manual_sale m ON m.id=d.order_id
                WHERE m.id IS NULL) AS missing_order_bindings,
            (SELECT COUNT(*) FROM admin_manual_subscription_person b
                LEFT JOIN admin_manual_subscription s ON s.id=b.subscription_id WHERE s.id IS NULL) AS missing_subscription_bindings
            FROM (SELECT m.state='delivered' AS is_delivered, (" . self::EVIDENCE . ") AS binding_status,
                COUNT(*) AS order_count, SUM(m.amount) AS booked,
                SUM(CASE WHEN m.paid_at IS NOT NULL THEN m.amount END) AS paid,
                SUM(CASE WHEN m.paid_at IS NULL THEN m.amount END) AS outstanding
                " . self::SALES . ' GROUP BY is_delivered, binding_status) evidence_groups')
            ->fetch(PDO::FETCH_ASSOC);
        return [
            'active' => self::totals($row, 'active'),
            'assigned' => self::totals($row, 'assigned'),
            'unassigned' => self::totals($row, 'unassigned'),
            'evidence' => array_map('intval', array_intersect_key($row, array_flip($statuses))),
            'missing_order_bindings' => (int) $row['missing_order_bindings'],
            'missing_subscription_bindings' => (int) $row['missing_subscription_bindings'],
        ];
    }

    /** Page through a single review category among source orders. */
    public static function reviewOrders(PDO $pdo, string $evidence, int $offset = 0, int $limit = 25): array
    {
        if (!in_array($evidence, ['unassigned', 'orphan', 'conflict', 'retired', 'uncertain', 'failed'], true)) {
            throw new InvalidArgumentException('manual_person_invalid_evidence');
        }
        return self::page($pdo, 'SELECT ' . self::ORDER_FIELDS . ' ' . self::SALES . ' WHERE (' . self::EVIDENCE
            . ')=? ORDER BY m.id', [$evidence], $offset, $limit);
    }

    /** Bindings can survive physical loss of a source row as review evidence. */
    public static function missingOrderBindings(PDO $pdo, int $offset = 0, int $limit = 25): array
    {
        return self::page($pdo, 'SELECT d.order_id, d.subscription_id, d.person_id, d.actor_id, CAST(d.linked_at AS CHAR) AS linked_at
            FROM admin_manual_order_debtor d LEFT JOIN admin_manual_sale m ON m.id=d.order_id WHERE m.id IS NULL ORDER BY d.order_id',
            [], $offset, $limit);
    }

    private static function debtorFilter(string $personId, ?string $subscriptionId): array
    {
        self::validateId($personId);
        if ($subscriptionId === null) {
            return ['d.person_id=?', [$personId]];
        }
        self::validateId($subscriptionId);
        return ['d.person_id=? AND d.subscription_id=?', [$personId, $subscriptionId]];
    }

    private static function totalsSql(string $condition, string $prefix): string
    {
        return "COALESCE(SUM(CASE WHEN $condition THEN order_count END),0) AS {$prefix}_orders,
            CAST(COALESCE(SUM(CASE WHEN $condition THEN booked END),0) AS CHAR) AS {$prefix}_booked,
            CAST(COALESCE(SUM(CASE WHEN $condition THEN paid END),0) AS CHAR) AS {$prefix}_paid,
            CAST(COALESCE(SUM(CASE WHEN $condition THEN outstanding END),0) AS CHAR) AS {$prefix}_outstanding";
    }

    private static function totals(array $row, string $prefix): array
    {
        return ['orders' => (int) $row[$prefix . '_orders'], 'booked' => $row[$prefix . '_booked'],
            'paid' => $row[$prefix . '_paid'], 'outstanding' => $row[$prefix . '_outstanding']];
    }

    private static function lockSubscription(PDO $pdo, string $id): void
    {
        $found = self::statement($pdo, 'SELECT id FROM admin_manual_subscription WHERE id=? FOR UPDATE', [$id])->fetchColumn();
        if ($found !== $id) {
            throw new DomainException('manual_person_subscription_missing');
        }
    }

    private static function lockPerson(PDO $pdo, string $id): void
    {
        $found = self::statement($pdo, 'SELECT id FROM admin_manual_person WHERE id=? FOR UPDATE', [$id])->fetchColumn();
        if ($found !== $id) {
            throw new DomainException('manual_person_missing');
        }
    }

    private static function validateBinding(string $personId, string $subscriptionId, string $actorId): void
    {
        self::validateId($personId);
        self::validateId($subscriptionId);
        if (preg_match('/\A[A-Za-z0-9][A-Za-z0-9:_.-]{0,31}\z/', $actorId) !== 1) {
            throw new InvalidArgumentException('manual_person_invalid_actor');
        }
    }

    private static function validateId(string $id): void
    {
        if (!ManualSales::validId($id)) {
            throw new InvalidArgumentException('manual_person_invalid_id');
        }
    }

    private static function page(PDO $pdo, string $sql, array $params, int $offset, int $limit): array
    {
        if ($offset < 0 || $offset > self::MAX_OFFSET || $limit < 1 || $limit > self::PAGE_LIMIT) {
            throw new InvalidArgumentException('manual_person_invalid_page');
        }
        return self::statement($pdo, $sql . ' LIMIT ? OFFSET ?', [...$params, $limit, $offset])->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function transaction(PDO $pdo, callable $write): string|bool
    {
        if ($pdo->inTransaction()) {
            throw new LogicException('manual_person_nested_transaction');
        }
        if (!$pdo->beginTransaction()) {
            throw new RuntimeException('manual_person_begin_failed');
        }
        try {
            $result = $write();
            if (!$pdo->commit()) {
                throw new RuntimeException('manual_person_commit_failed');
            }
            return $result;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable) {
                    // Report the original failure to the caller.
                }
            }
            throw $error;
        }
    }

    private static function statement(PDO $pdo, string $sql, array $params = []): PDOStatement
    {
        $stmt = $pdo->prepare($sql);
        if ($stmt === false) {
            throw new RuntimeException('manual_person_statement_failed');
        }
        foreach ($params as $index => $value) {
            if (!$stmt->bindValue($index + 1, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR)) {
                throw new RuntimeException('manual_person_binding_failed');
            }
        }
        if (!$stmt->execute()) {
            throw new RuntimeException('manual_person_statement_failed');
        }
        return $stmt;
    }
}
