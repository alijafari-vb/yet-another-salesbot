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
    private const ATTRIBUTION = "CASE
        WHEN m.id IS NULL THEN 'orphan'
        WHEN d.order_id IS NOT NULL AND NOT (d.subscription_id <=> m.subscription_id) THEN 'conflict'
        WHEN (s.id IS NULL AND NOT (" . ManualSales::ARCHIVED_DELIVERY . ")) OR (d.order_id IS NOT NULL AND p.id IS NULL)
            OR m.id NOT REGEXP '^[0-9a-f]{16}$' OR COALESCE(m.subscription_id,'') NOT REGEXP '^[0-9a-f]{16}$' THEN 'orphan'
        WHEN d.order_id IS NULL THEN 'unassigned'
        ELSE 'assigned' END";
    private const EVIDENCE = "CASE
        WHEN m.id IS NULL THEN 'orphan'
        WHEN m.state='deleted' THEN 'retired'
        WHEN m.state='failed' THEN 'failed'
        WHEN m.state<>'delivered' THEN 'uncertain'
        ELSE (" . self::ATTRIBUTION . ') END';
    private const CURRENT_OWNER = ' LEFT JOIN admin_manual_subscription_person b ON b.subscription_id=s.id
        LEFT JOIN admin_manual_person c ON c.id=b.person_id';
    private const ORDER_FIELDS = 'COALESCE(m.id,d.order_id) AS order_id, m.subscription_id AS source_subscription_id,
        s.id IS NOT NULL AS source_subscription_exists, d.subscription_id AS recorded_subscription_id,
        CASE WHEN d.order_id IS NULL OR d.subscription_id=m.subscription_id THEN c.id END AS current_owner_id,
        d.person_id AS debtor_id, m.state, m.order_kind, CAST(m.amount AS CHAR) AS amount,
        CAST(m.paid_at AS CHAR) AS paid_at, CAST(m.delivery_at AS CHAR) AS delivery_at,'
        . ' (' . self::EVIDENCE . ') AS evidence, (' . self::ATTRIBUTION . ') AS attribution';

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
        $name = self::normalizeDisplayName($displayName);
        $id = bin2hex(random_bytes(8));
        return self::transaction($pdo, static function () use ($pdo, $id, $name): string {
            self::statement($pdo, 'INSERT INTO admin_manual_person (id, display_name, created_at) VALUES (?, ?, ?)',
                [$id, $name, time()]);
            return $id;
        });
    }

    public static function normalizeDisplayName(string $displayName): string
    {
        if (strlen($displayName) > 480 || !mb_check_encoding($displayName, 'UTF-8')
            || preg_match('/[\p{Cc}\p{Zl}\p{Zp}\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $displayName)) {
            throw new InvalidArgumentException('manual_person_invalid_name');
        }
        $name = preg_replace('/\A\p{Z}+|\p{Z}+\z/u', '', $displayName);
        if (mb_strlen($name, 'UTF-8') > 120 || preg_match('/[^\p{Z}\p{C}]/u', $name) !== 1) {
            throw new InvalidArgumentException('manual_person_invalid_name');
        }

        return $name;
    }

    /** Returns true on insertion and false on a same-person replay. Never transfers ownership. */
    public static function linkSubscription(PDO $pdo, string $subscriptionId, string $personId, string $actorId, ?array $preview = null): bool
    {
        self::validateBinding($personId, $subscriptionId, $actorId);
        return self::transaction($pdo, static function () use ($pdo, $subscriptionId, $personId, $actorId, $preview): bool {
            self::lockSubscription($pdo, $subscriptionId, $preview);
            if ($preview !== null && self::statement($pdo, "SELECT id FROM admin_manual_sale
                WHERE subscription_id=? AND state='delivered' LIMIT 1 FOR UPDATE", [$subscriptionId])->fetchColumn() === false) {
                throw new DomainException('manual_person_subscription_not_delivered');
            }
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
        PDO $pdo, string $orderId, string $subscriptionId, string $personId, string $actorId, ?array $preview = null
    ): bool {
        self::validateBinding($personId, $subscriptionId, $actorId);
        self::validateId($orderId);
        return self::transaction($pdo, static function () use ($pdo, $orderId, $subscriptionId, $personId, $actorId, $preview): bool {
            self::lockSubscription($pdo, $subscriptionId, $preview);
            $order = self::statement($pdo, "SELECT id, subscription_id, state='delivered' AS delivered
                FROM admin_manual_sale WHERE id=? FOR UPDATE", [$orderId])->fetch(PDO::FETCH_ASSOC);
            if ($order === false || $order['id'] !== $orderId) {
                throw new DomainException('manual_person_order_missing');
            }
            if ($order['subscription_id'] !== $subscriptionId) {
                throw new DomainException('manual_person_order_subscription_mismatch');
            }
            self::lockPerson($pdo, $personId);
            if ($preview !== null && !(bool) $order['delivered']) {
                throw new DomainException('manual_person_order_not_delivered');
            }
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

    public static function directory(PDO $pdo, int $offset = 0, int $limit = 25, string $search = ''): array
    {
        [$where, $params] = self::personSearch($search);
        return self::page($pdo, 'SELECT id, display_name, CAST(created_at AS CHAR) AS created_at
            FROM admin_manual_person ' . $where . ' ORDER BY id', $params, $offset, $limit);
    }

    public static function personSummary(PDO $pdo, string $id): ?array
    {
        self::validateId($id);
        return self::statement($pdo, 'SELECT id, display_name FROM admin_manual_person WHERE id=?', [$id])
            ->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** Readiness probe only. Explicit maintenance owns installation. */
    public static function checkWorkspace(PDO $pdo): void
    {
        self::statement($pdo, 'SELECT p.id, p.display_name, p.created_at,
            b.subscription_id, b.person_id, b.actor_id, b.linked_at,
            d.order_id, d.subscription_id, d.person_id, d.actor_id, d.linked_at,
            s.id, s.username, s.panel_name, s.provider_id, m.id, m.subscription_id, m.state, m.amount, m.paid_at, m.delivery_at
            FROM admin_manual_person p CROSS JOIN admin_manual_subscription_person b CROSS JOIN admin_manual_order_debtor d
            CROSS JOIN admin_manual_subscription s CROSS JOIN admin_manual_sale m WHERE 1=0')->closeCursor();
    }

    /** Existing filters default to the active balance. The retained ledger can also drive the filter. */
    public static function directoryLedger(PDO $pdo, string $search = '', string $status = 'all', int $offset = 0,
        int $limit = 25, bool $includeArchived = false): array
    {
        self::validatePage($offset, $limit);
        if (!in_array($status, ['all', 'debtor', 'settled'], true)) {
            throw new InvalidArgumentException('manual_person_invalid_filter');
        }
        [$where, $params] = self::personSearch($search);
        $people = "SELECT id, display_name FROM admin_manual_person $where";
        $balanceFilter = '';
        if ($status === 'all') {
            // Bound the aggregation to the requested page when there is no ledger filter.
            $people .= ' ORDER BY id LIMIT ? OFFSET ?';
            array_push($params, $limit, $offset);
        } else {
            $balance = $includeArchived ? 'ledger_outstanding' : 'active_outstanding';
            $balanceFilter = $status === 'debtor' ? "WHERE balances.$balance <> '0'" : "WHERE COALESCE(balances.$balance,'0') = '0'";
        }
        $active = self::orderTotalsSql("m.state='delivered'", 'active');
        $ledger = self::orderTotalsSql('1=1', 'ledger');
        $sql = "WITH people AS ($people), balances AS (
                SELECT d.person_id, $active, $ledger
                FROM people p JOIN admin_manual_order_debtor d ON d.person_id=p.id
                LEFT JOIN admin_manual_sale m ON m.id=d.order_id
                LEFT JOIN admin_manual_subscription s ON s.id=m.subscription_id
                WHERE " . ManualSales::BOOKED_DELIVERY . " AND (" . self::ATTRIBUTION . ")='assigned' GROUP BY d.person_id
            )
            SELECT people.id, people.display_name, balances.*
            FROM people LEFT JOIN balances ON balances.person_id=people.id $balanceFilter ORDER BY people.id";
        $rows = $status === 'all' ? self::statement($pdo, $sql, $params)->fetchAll(PDO::FETCH_ASSOC)
            : self::page($pdo, $sql, $params, $offset, $limit);
        return array_map(static fn (array $row): array => ['id' => $row['id'], 'display_name' => $row['display_name'],
            'active' => self::totals($row, 'active'), 'ledger' => self::totals($row, 'ledger')], $rows);
    }

    public static function subscriptions(PDO $pdo, string $personId, int $offset = 0, int $limit = 25, bool $includeDetails = false): array
    {
        self::validateId($personId);
        $details = $includeDetails ? ', s.username, s.panel_name, s.provider_id' : '';
        return self::page($pdo, "SELECT b.subscription_id, CAST(b.linked_at AS CHAR) AS linked_at,
            CASE WHEN s.id IS NULL THEN 'orphan' ELSE 'linked' END AS evidence $details
            FROM admin_manual_subscription_person b LEFT JOIN admin_manual_subscription s ON s.id=b.subscription_id
            WHERE b.person_id=? ORDER BY b.subscription_id", [$personId], $offset, $limit);
    }

    /** Page current subscriptions and historical debt references together without transferring attribution. */
    public static function dossierSubscriptions(PDO $pdo, string $personId, int $offset = 0, int $limit = 25): array
    {
        self::validateId($personId);
        self::validatePage($offset, $limit);
        $ledger = self::orderTotalsSql(ManualSales::BOOKED_DELIVERY, 'ledger');
        $attributed = self::orderTotalsSql(ManualSales::BOOKED_DELIVERY . " AND d.order_id IS NOT NULL
            AND m.id REGEXP '^[0-9a-f]{16}$' AND (s.id IS NOT NULL OR (" . ManualSales::ARCHIVED_DELIVERY . '))', 'attributed');
        $rows = self::statement($pdo, "WITH references_for_person AS (
            SELECT subscription_id FROM admin_manual_subscription_person WHERE person_id=?
            UNION SELECT subscription_id FROM admin_manual_order_debtor WHERE person_id=?
        ), selected AS (SELECT subscription_id FROM references_for_person ORDER BY subscription_id LIMIT ? OFFSET ?)
        SELECT selected.subscription_id, s.username, s.panel_name, s.provider_id, c.id AS current_owner_id,
            s.id IS NOT NULL AS source_exists, $ledger, $attributed
        FROM selected LEFT JOIN admin_manual_subscription s ON s.id=selected.subscription_id " . self::CURRENT_OWNER . "
        LEFT JOIN admin_manual_sale m ON m.subscription_id=selected.subscription_id
        LEFT JOIN admin_manual_order_debtor d ON d.order_id=m.id AND d.subscription_id=m.subscription_id AND d.person_id=?
        GROUP BY selected.subscription_id, s.id, s.username, s.panel_name, s.provider_id, c.id ORDER BY selected.subscription_id",
            [$personId, $personId, $limit, $offset, $personId])->fetchAll(PDO::FETCH_ASSOC);
        return array_map(static fn (array $row): array => [
            'subscription_id' => $row['subscription_id'], 'username' => $row['username'], 'panel_name' => $row['panel_name'],
            'provider_id' => $row['provider_id'], 'current_owner_id' => $row['current_owner_id'],
            'source_exists' => (bool) $row['source_exists'], 'is_current_owner' => $row['current_owner_id'] === $personId,
            'ledger' => self::totals($row, 'ledger'), 'attributed' => self::totals($row, 'attributed'),
        ], $rows);
    }

    /** Null denotes an absent person. A present person starts with zero attributed active orders. */
    public static function dossier(PDO $pdo, string $personId, ?string $subscriptionId = null): ?array
    {
        [$filter, $params] = self::debtorFilter($personId, $subscriptionId);
        $limit = PHP_INT_MAX;
        $active = self::orderTotalsSql("m.state='delivered'", 'active');
        $ledger = self::orderTotalsSql('1=1', 'ledger');
        $row = self::statement($pdo, "SELECT person.id, person.display_name, CAST(person.created_at AS CHAR) AS created_at, ledger.*
            FROM admin_manual_person person CROSS JOIN (
                SELECT $active, $ledger, COUNT(CASE WHEN m.state='delivered' AND m.amount>$limit THEN 1 END) AS settlement_review_orders
                " . self::DEBTORS . " WHERE $filter AND " . ManualSales::BOOKED_DELIVERY . " AND (" . self::ATTRIBUTION . ")='assigned'
            ) ledger WHERE person.id=?", [...$params, $personId])->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return ['id' => $row['id'], 'display_name' => $row['display_name'], 'created_at' => $row['created_at'],
            'settlement_review_orders' => (int) $row['settlement_review_orders'],
            'active' => self::totals($row, 'active'), 'ledger' => self::totals($row, 'ledger')];
    }

    /** Page through historical debtor records, including retired and unresolved evidence. */
    public static function dossierOrders(
        PDO $pdo, string $personId, ?string $subscriptionId = null, int $offset = 0, int $limit = 25
    ): array {
        [$filter, $params] = self::debtorFilter($personId, $subscriptionId);
        $rows = self::page($pdo, 'SELECT ' . self::ORDER_FIELDS . ' ' . self::DEBTORS . self::CURRENT_OWNER . " WHERE $filter ORDER BY d.order_id",
            $params, $offset, $limit);
        return array_map(static fn (array $row): array => $row + ['ledger' => ManualSales::orderLedger($row)], $rows);
    }

    public static function dossierOrder(PDO $pdo, string $personId, string $orderId): ?array
    {
        self::validateId($personId);
        self::validateId($orderId);
        $row = self::statement($pdo, 'SELECT ' . self::ORDER_FIELDS . ' ' . self::DEBTORS . self::CURRENT_OWNER
            . ' WHERE d.person_id=? AND d.order_id=?', [$personId, $orderId])->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row + ['ledger' => ManualSales::orderLedger($row)];
    }

    /** Read the debtor order and its bounded journal in the same statement snapshot. */
    public static function dossierOrderHistory(PDO $pdo, string $personId, string $orderId, int $page = 0): ?array
    {
        self::validateId($personId);
        self::validateId($orderId);
        $history = ManualSales::historyPageSql($page);
        $rows = self::statement($pdo, 'SELECT ' . self::ORDER_FIELDS . ', h.revision AS event_revision,
            h.actor_id AS event_actor_id, h.occurred_at AS event_occurred_at, h.action AS event_action,
            CAST(h.amount AS CHAR) AS event_amount, h.reason AS event_reason,
            CAST(h.old_amount AS CHAR) AS event_old_amount, CAST(h.new_amount AS CHAR) AS event_new_amount '
            . self::DEBTORS . self::CURRENT_OWNER . " LEFT JOIN ($history) h ON 1=1
            WHERE d.person_id=? AND d.order_id=? ORDER BY h.revision DESC, h.action ASC",
            [$orderId, $orderId, $personId, $orderId])->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return null;
        }
        $order = $rows[0];
        $fields = ['revision', 'actor_id', 'occurred_at', 'action', 'amount', 'reason', 'old_amount', 'new_amount'];
        foreach ($fields as $field) {
            unset($order['event_' . $field]);
        }
        $events = [];
        if ($rows[0]['event_revision'] !== null) {
            foreach (array_slice($rows, 0, 8) as $row) {
                $event = [];
                foreach ($fields as $field) {
                    $event[$field] = $row['event_' . $field];
                }
                $events[] = $event;
            }
        }
        return ['order' => $order + ['ledger' => ManualSales::orderLedger($order)], 'events' => $events, 'more' => count($rows) > 8];
    }

    /** Display evidence for an exact proposed assignment. The writer rechecks identity under lock. */
    public static function assignmentTarget(PDO $pdo, string $subscriptionId, ?string $orderId = null): ?array
    {
        self::validateId($subscriptionId);
        if ($orderId === null) {
            return self::statement($pdo, 'SELECT s.id AS subscription_id, s.username, s.panel_name, s.provider_id, b.person_id
                FROM admin_manual_subscription s LEFT JOIN admin_manual_subscription_person b ON b.subscription_id=s.id
                WHERE s.id=?', [$subscriptionId])->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        self::validateId($orderId);
        return self::statement($pdo, "SELECT s.id AS subscription_id, s.username, s.panel_name, s.provider_id, m.id AS order_id,
            d.person_id, d.subscription_id AS recorded_subscription_id
            FROM admin_manual_subscription s JOIN admin_manual_sale m ON m.subscription_id=s.id
            LEFT JOIN admin_manual_order_debtor d ON d.order_id=m.id
            WHERE s.id=? AND m.id=? AND m.state='delivered'", [$subscriptionId, $orderId])->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /** One exact read for ordinary detail pages. The order can only belong to the selected subscription. */
    public static function workflowEvidence(PDO $pdo, string $subscriptionId, ?string $orderId = null): ?array
    {
        self::validateId($subscriptionId);
        if ($orderId !== null) self::validateId($orderId);
        $rows = self::statement($pdo, "SELECT s.id AS subscription_id, s.username, s.panel_code, s.panel_name, s.provider_id,
            c.id AS current_id, c.display_name AS current_name, b.person_id IS NOT NULL AS has_current,
            EXISTS (SELECT 1 FROM admin_manual_sale active WHERE active.subscription_id=s.id AND active.state='delivered') AS has_delivered,
            m.id AS order_id, m.state, CAST(m.amount AS CHAR) AS amount, CAST(m.paid_at AS CHAR) AS paid_at,
            CAST(m.delivery_at AS CHAR) AS delivery_at,
            CASE WHEN m.id IS NULL THEN NULL
                WHEN m.state='deleted' THEN 'retired'
                WHEN m.state<>'delivered' THEN 'unresolved'
                WHEN d.order_id IS NULL THEN 'unassigned'
                WHEN NOT (d.subscription_id <=> s.id) OR debtor.id IS NULL THEN 'conflict'
                ELSE 'assigned' END AS debtor_state,
            debtor.id AS debtor_id, debtor.display_name AS debtor_name
            FROM admin_manual_subscription s
            LEFT JOIN admin_manual_subscription_person b ON b.subscription_id=s.id
            LEFT JOIN admin_manual_person c ON c.id=b.person_id
            LEFT JOIN admin_manual_sale m ON m.id=? AND m.subscription_id=s.id
            LEFT JOIN admin_manual_order_debtor d ON d.order_id=m.id
            LEFT JOIN admin_manual_person debtor ON debtor.id=d.person_id
            WHERE s.id=? LIMIT 2", [$orderId, $subscriptionId])->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 1) throw new RuntimeException('manual_person_ambiguous_evidence');
        $record = $rows[0] ?? null;
        if (($record['order_id'] ?? null) !== null) {
            $record['ledger'] = ManualSales::orderLedger($record);
        }
        return $record;
    }

    /** Use the installed schema contract before granting the integrated binding actions. */
    public static function requireWorkflowSchema(PDO $pdo): void
    {
        if (ManualSalesPeopleMigration::inspect($pdo)['state'] !== 'ready') {
            throw new RuntimeException('manual_person_workflow_schema_unavailable');
        }
    }

    private static function personSearch(string $search): array
    {
        if ($search === '') return ['', []];
        $search = self::normalizeDisplayName($search);
        $where = "WHERE display_name LIKE ? ESCAPE '!'";
        $params = ['%' . strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%'];
        if (ManualSales::validId($search)) {
            $where .= ' OR id=?';
            $params[] = $search;
        }
        return [$where, $params];
    }

    /** One snapshot of the delivered ledger. Unassigned totals include all unresolved active orders. */
    public static function reconcile(PDO $pdo): array
    {
        $active = self::totalsSql('is_delivered', 'active');
        $assigned = self::totalsSql("is_delivered AND binding_status='assigned'", 'assigned');
        $unassigned = self::totalsSql("is_delivered AND binding_status<>'assigned'", 'unassigned');
        $ledger = self::totalsSql('is_delivered OR is_archived', 'ledger');
        $archived = self::totalsSql('is_archived', 'archived');
        $attributed = self::totalsSql("(is_delivered OR is_archived) AND attribution='assigned'", 'ledger_assigned');
        $unresolved = self::totalsSql("(is_delivered OR is_archived) AND attribution<>'assigned'", 'ledger_unassigned');
        $statuses = ['assigned', 'unassigned', 'orphan', 'conflict', 'retired', 'uncertain', 'failed'];
        $counts = implode(', ', array_map(
            static fn (string $status): string => "COALESCE(SUM(CASE WHEN binding_status='$status' THEN order_count END),0) AS `$status`",
            $statuses
        ));
        $row = self::statement($pdo, "SELECT $active, $assigned, $unassigned, $ledger, $archived, $attributed, $unresolved, $counts,
            (SELECT COUNT(*) FROM admin_manual_order_debtor d LEFT JOIN admin_manual_sale m ON m.id=d.order_id
                WHERE m.id IS NULL) AS missing_order_bindings,
            (SELECT COUNT(*) FROM admin_manual_subscription_person b
                LEFT JOIN admin_manual_subscription s ON s.id=b.subscription_id WHERE s.id IS NULL) AS missing_subscription_bindings
            FROM (SELECT m.state='delivered' AS is_delivered, (" . ManualSales::ARCHIVED_DELIVERY . ") AS is_archived,
                (" . self::EVIDENCE . ") AS binding_status, (" . self::ATTRIBUTION . ") AS attribution,
                COUNT(*) AS order_count, SUM(m.amount) AS booked,
                SUM(CASE WHEN m.paid_at IS NOT NULL THEN m.amount END) AS paid,
                SUM(CASE WHEN m.paid_at IS NULL THEN m.amount END) AS outstanding
                " . self::SALES . ' GROUP BY is_delivered, is_archived, binding_status, attribution) evidence_groups')
            ->fetch(PDO::FETCH_ASSOC);
        return [
            'active' => self::totals($row, 'active'),
            'assigned' => self::totals($row, 'assigned'),
            'unassigned' => self::totals($row, 'unassigned'),
            'ledger' => self::totals($row, 'ledger'),
            'archived' => self::totals($row, 'archived'),
            'ledger_assigned' => self::totals($row, 'ledger_assigned'),
            'ledger_unassigned' => self::totals($row, 'ledger_unassigned'),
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
        $rows = self::page($pdo, 'SELECT ' . self::ORDER_FIELDS . ' ' . self::SALES . self::CURRENT_OWNER . ' WHERE (' . self::EVIDENCE
            . ')=? ORDER BY m.id', [$evidence], $offset, $limit);
        return array_map(static fn (array $row): array => $row + ['ledger' => ManualSales::orderLedger($row)], $rows);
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
        return ['orders' => (int) ($row[$prefix . '_orders'] ?? 0), 'booked' => $row[$prefix . '_booked'] ?? '0',
            'paid' => $row[$prefix . '_paid'] ?? '0', 'outstanding' => $row[$prefix . '_outstanding'] ?? '0'];
    }

    private static function orderTotalsSql(string $condition, string $prefix): string
    {
        return "COUNT(CASE WHEN $condition THEN m.id END) AS {$prefix}_orders,
            CAST(COALESCE(SUM(CASE WHEN $condition THEN m.amount END),0) AS CHAR) AS {$prefix}_booked,
            CAST(COALESCE(SUM(CASE WHEN ($condition) AND m.paid_at IS NOT NULL THEN m.amount END),0) AS CHAR) AS {$prefix}_paid,
            CAST(COALESCE(SUM(CASE WHEN ($condition) AND m.paid_at IS NULL THEN m.amount END),0) AS CHAR) AS {$prefix}_outstanding";
    }

    private static function lockSubscription(PDO $pdo, string $id, ?array $preview): void
    {
        $identity = self::statement($pdo, 'SELECT id, username, panel_code, panel_name, provider_id
            FROM admin_manual_subscription WHERE id=? FOR UPDATE', [$id])->fetch(PDO::FETCH_ASSOC);
        if (($identity['id'] ?? null) !== $id) {
            throw new DomainException('manual_person_subscription_missing');
        }
        if ($preview !== null) {
            foreach (['username', 'panel_code', 'panel_name', 'provider_id'] as $field) {
                if (!array_key_exists($field, $preview) || $identity[$field] !== $preview[$field]) {
                    throw new DomainException('manual_person_subscription_changed');
                }
            }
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
        self::validatePage($offset, $limit);
        return self::statement($pdo, $sql . ' LIMIT ? OFFSET ?', [...$params, $limit, $offset])->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function validatePage(int $offset, int $limit): void
    {
        if ($offset < 0 || $offset > self::MAX_OFFSET || $limit < 1 || $limit > self::PAGE_LIMIT) {
            throw new InvalidArgumentException('manual_person_invalid_page');
        }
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
