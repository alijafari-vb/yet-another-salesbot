<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use LogicException;
use PDO;
use PDOException;

final class ManualSalesPeopleMigration
{
    private const PERSON = 'admin_manual_person';
    private const SUBSCRIPTION = 'admin_manual_subscription_person';
    private const DEBTOR = 'admin_manual_order_debtor';
    public const TABLES = [self::PERSON, self::SUBSCRIPTION, self::DEBTOR];

    private const ID = ['char(16)', 'ascii_bin'];
    private const ACTOR = ['varchar(32)', 'ascii_bin'];
    private const TIME = ['bigint unsigned', null];
    private const COLUMNS = [
        self::PERSON => ['id' => self::ID, 'display_name' => ['varchar(120)', 'utf8mb4_unicode_ci'], 'created_at' => self::TIME],
        self::SUBSCRIPTION => [
            'subscription_id' => self::ID, 'person_id' => self::ID, 'actor_id' => self::ACTOR, 'linked_at' => self::TIME,
        ],
        self::DEBTOR => [
            'order_id' => self::ID, 'subscription_id' => self::ID, 'person_id' => self::ID,
            'actor_id' => self::ACTOR, 'linked_at' => self::TIME,
        ],
    ];
    private const INDEXES = [
        self::PERSON => ['PRIMARY' => ['id']],
        self::SUBSCRIPTION => ['PRIMARY' => ['subscription_id'], 'idx_amsp_person' => ['person_id', 'subscription_id']],
        self::DEBTOR => [
            'PRIMARY' => ['order_id'], 'idx_amod_person' => ['person_id', 'order_id'],
            'idx_amod_person_subscription' => ['person_id', 'subscription_id', 'order_id'],
        ],
    ];
    private const FOREIGN_KEYS = [self::SUBSCRIPTION => 'fk_amsp_person', self::DEBTOR => 'fk_amod_person'];
    private const SAMPLE_SIZE = 16;
    private const LEGACY_KEYS = [
        'admin_manual_sale' => 'id',
        'admin_manual_sale_payment' => 'id',
        'admin_manual_sale_price' => 'sale_id, revision',
        'admin_manual_subscription' => 'id',
    ];

    /** Read-only inspection shared by the installer, readiness check and maintenance command. */
    public static function inspect(PDO $pdo): array
    {
        $filter = "BINARY TABLE_SCHEMA = BINARY DATABASE() AND LOWER(TABLE_NAME) IN ('" . implode("','", self::TABLES) . "')";
        $present = [];
        $problems = [];
        foreach ($pdo->query("SELECT TABLE_NAME, TABLE_TYPE, ENGINE, TABLE_COLLATION
            FROM information_schema.TABLES WHERE $filter ORDER BY TABLE_NAME")->fetchAll(PDO::FETCH_ASSOC) as $table) {
            $name = $table['TABLE_NAME'];
            $present[] = strtolower($name);
            if (!isset(self::COLUMNS[$name]) || $table['TABLE_TYPE'] !== 'BASE TABLE'
                || $table['ENGINE'] !== 'InnoDB' || $table['TABLE_COLLATION'] !== 'utf8mb4_unicode_ci') {
                $problems[] = strtolower($name) . ': invalid name, table type, engine or collation';
            }
        }
        if ($present === [] || $problems !== []) {
            return ['state' => $present === [] ? 'absent' : 'incompatible', 'present' => $present, 'problems' => $problems];
        }
        if (!in_array(self::PERSON, $present, true)) {
            return ['state' => 'incompatible', 'present' => $present, 'problems' => ['Optional binding table has no person table.']];
        }

        $columns = [];
        foreach ($pdo->query("SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLLATION_NAME, IS_NULLABLE, COLUMN_DEFAULT, EXTRA
            FROM information_schema.COLUMNS WHERE $filter")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $type = preg_replace('/^bigint\([0-9]+\)/', 'bigint', $row['COLUMN_TYPE']);
            $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] =
                [$type, $row['COLLATION_NAME'], $row['IS_NULLABLE'], $row['COLUMN_DEFAULT'], $row['EXTRA']];
        }
        $foreign = [];
        foreach ($pdo->query("SELECT k.TABLE_NAME, k.CONSTRAINT_NAME, k.COLUMN_NAME, k.ORDINAL_POSITION,
            BINARY k.REFERENCED_TABLE_SCHEMA = BINARY DATABASE() AS LOCAL_SCHEMA,
            k.REFERENCED_TABLE_NAME, k.REFERENCED_COLUMN_NAME, r.DELETE_RULE, r.UPDATE_RULE
            FROM information_schema.KEY_COLUMN_USAGE k JOIN information_schema.REFERENTIAL_CONSTRAINTS r
                USING (CONSTRAINT_SCHEMA, TABLE_NAME, CONSTRAINT_NAME)
            WHERE BINARY k.TABLE_SCHEMA = BINARY DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
                AND LOWER(k.TABLE_NAME) IN ('" . implode("','", self::TABLES) . "')
            ORDER BY k.ORDINAL_POSITION")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $foreign[$row['TABLE_NAME']][] = [
                $row['CONSTRAINT_NAME'], $row['COLUMN_NAME'], (int) $row['ORDINAL_POSITION'], (int) $row['LOCAL_SCHEMA'],
                $row['REFERENCED_TABLE_NAME'], $row['REFERENCED_COLUMN_NAME'], $row['DELETE_RULE'],
                $row['UPDATE_RULE'] === 'NO ACTION' ? 'RESTRICT' : $row['UPDATE_RULE'],
            ];
        }
        foreach ($pdo->query("SELECT TABLE_NAME FROM information_schema.TABLE_CONSTRAINTS WHERE $filter
            AND CONSTRAINT_TYPE NOT IN ('PRIMARY KEY','FOREIGN KEY')")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $problems[] = $table . ': unexpected constraint';
        }

        foreach ($present as $table) {
            $actual = $columns[$table] ?? [];
            foreach (self::COLUMNS[$table] as $name => $definition) {
                if (($actual[$name] ?? null) !== [...$definition, 'NO', null, '']) {
                    $problems[] = "$table.$name: missing or incompatible column";
                }
            }
            if (array_diff_key($actual, self::COLUMNS[$table]) !== []) {
                $problems[] = "$table: unexpected column";
            }
            if (!self::indexesMatch($pdo, $table)) {
                $problems[] = "$table: incompatible primary or secondary indexes";
            }
            $expected = isset(self::FOREIGN_KEYS[$table])
                ? [[self::FOREIGN_KEYS[$table], 'person_id', 1, 1, self::PERSON, 'id', 'RESTRICT', 'RESTRICT']] : [];
            if (($foreign[$table] ?? []) !== $expected) {
                $problems[] = "$table: incompatible foreign key";
            }
        }
        $state = $problems !== [] ? 'incompatible' : (count($present) === count(self::TABLES) ? 'ready' : 'partial');
        return ['state' => $state, 'present' => $present, 'problems' => $problems];
    }

    private static function indexesMatch(PDO $pdo, string $table): bool
    {
        $parts = [];
        foreach ($pdo->query("SHOW INDEX FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['Index_type'] !== 'BTREE' || $row['Sub_part'] !== null || $row['Collation'] !== 'A'
                || (int) $row['Non_unique'] !== ($row['Key_name'] === 'PRIMARY' ? 0 : 1)
                || ($row['Visible'] ?? 'YES') !== 'YES' || ($row['Ignored'] ?? 'NO') !== 'NO') {
                return false;
            }
            $parts[$row['Key_name']][(int) $row['Seq_in_index']] = $row['Column_name'];
        }
        foreach ($parts as &$index) {
            ksort($index);
            $index = array_values($index);
        }
        unset($index);
        return $parts == self::INDEXES[$table];
    }

    public static function installerProblems(PDO $pdo): array
    {
        $schema = self::inspect($pdo);
        if ($schema['state'] === 'partial') {
            return ['Incomplete optional person ledger. Complete it using the explicit maintenance command.'];
        }
        return $schema['problems'];
    }

    /** Apply requires an autocommit maintenance connection. DDL is never run inside the snapshots. */
    public static function run(PDO $pdo, bool $apply, ?string $expectedPlan = null): array
    {
        if ($pdo->inTransaction() || (int) $pdo->query('SELECT @@autocommit')->fetchColumn() !== 1) {
            throw new LogicException('maintenance_requires_autocommit');
        }
        if ($apply && (int) $pdo->query('SELECT @@foreign_key_checks')->fetchColumn() !== 1) {
            return ['status' => 'foreign_key_checks_disabled'];
        }
        $legacy = array_merge(array_keys(self::LEGACY_KEYS), ['setting', 'invoice']);
        $installed = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES
            WHERE BINARY TABLE_SCHEMA = BINARY DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND ENGINE = 'InnoDB'
                AND TABLE_NAME IN ('" . implode("','", $legacy) . "')")->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($legacy, $installed) !== []) {
            return ['status' => 'legacy_schema_invalid'];
        }
        $lock = null;
        if ($apply) {
            $lock = 'yasb:person-ledger:' . substr(hash('sha256', (string) $pdo->query('SELECT DATABASE()')->fetchColumn()), 0, 40);
            $acquire = $pdo->prepare('SELECT GET_LOCK(?, 5)');
            $acquire->execute([$lock]);
            if ((int) $acquire->fetchColumn() !== 1) {
                return ['status' => 'lock_unavailable'];
            }
        }

        try {
            return self::migrate($pdo, $apply, $expectedPlan);
        } finally {
            if ($lock !== null) {
                $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
                $release->execute([$lock]);
            }
        }
    }

    private static function migrate(PDO $pdo, bool $apply, ?string $expectedPlan): array
    {
        $schema = self::inspect($pdo);
        if ($schema['state'] === 'incompatible') {
            return ['status' => 'incompatible', 'schema' => $schema];
        }
        $report = [
            'schema' => $schema,
            'missing' => array_values(array_diff(self::TABLES, $schema['present'])),
            'before' => self::snapshot($pdo, $schema),
        ];
        $report['plan_sha256'] = hash('sha256', serialize([$pdo->query('SELECT DATABASE()')->fetchColumn(), $report]));
        if ($expectedPlan !== null && (!$apply || !hash_equals($expectedPlan, $report['plan_sha256']))) {
            return ['status' => 'plan_drift'] + $report;
        }
        if (!$apply || $schema['state'] === 'ready') {
            return ['status' => $apply ? 'unchanged' : 'plan'] + $report;
        }

        $ddlError = null;
        try {
            ManualSalesPeople::install($pdo);
        } catch (PDOException $error) {
            $ddlError = (string) $error->getCode();
        }

        // Even when DDL fails, MySQL can retain earlier CREATEs. Inspect actual state before suggesting a retry.
        try {
            $after = self::inspect($pdo);
            $report['schema_after'] = $after;
            if ($after['state'] !== 'incompatible') {
                $report['after'] = self::snapshot($pdo, $after);
            }
        } catch (PDOException | LogicException) {
            return ['status' => 'verification_failed', 'ddl_may_have_committed' => true] + $report;
        }
        if ($after['state'] === 'incompatible' || !self::evidencePreserved($report['before'], $report['after'])) {
            return ['status' => 'verification_failed', 'ddl_may_have_committed' => true] + $report;
        }
        if ($ddlError !== null || $after['state'] !== 'ready') {
            return ['status' => 'ddl_incomplete', 'ddl_may_have_committed' => true, 'sqlstate' => $ddlError,
                'retry_after_fix' => true] + $report;
        }
        return ['status' => 'applied'] + $report;
    }

    private static function evidencePreserved(array $before, array $after): bool
    {
        return $before['active'] === $after['active']
            && $before['database_collation'] === $after['database_collation']
            && array_intersect_key($after['tables'], $before['tables']) === $before['tables']
            && array_filter(array_diff_key($after['tables'], $before['tables']),
                static fn (array $table): bool => $table['rows'] !== 0) === [];
    }

    private static function snapshot(PDO $pdo, array $schema): array
    {
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
        try {
            $active = $pdo->query("SELECT COUNT(*) AS orders, CAST(COALESCE(SUM(amount),0) AS CHAR) AS booked,
                CAST(COALESCE(SUM(CASE WHEN paid_at IS NOT NULL THEN amount END),0) AS CHAR) AS paid,
                CAST(COALESCE(SUM(CASE WHEN paid_at IS NULL THEN amount END),0) AS CHAR) AS outstanding
                FROM admin_manual_sale WHERE state='delivered'")->fetch(PDO::FETCH_ASSOC);
            $active['orders'] = (int) $active['orders'];
            $legacy = $tables = [];
            foreach (self::LEGACY_KEYS as $table => $key) {
                $legacy[$table] = self::sample($pdo, $table, $key);
                $tables[$table] = self::fingerprint($pdo, $table, $key);
            }
            $bindings = [];
            foreach ($schema['present'] as $table) {
                $key = self::INDEXES[$table]['PRIMARY'][0];
                $bindings[$table] = self::sample($pdo, $table, $key);
                $tables[$table] = self::fingerprint($pdo, $table, $key);
            }
            $reconciliation = $schema['state'] === 'ready' ? ManualSalesPeople::reconcile($pdo) : null;
            if ($reconciliation !== null && $reconciliation['active'] !== $active) {
                throw new LogicException('active_totals_disagree');
            }
            return ['active' => $active, 'legacy_samples' => $legacy, 'binding_samples' => $bindings,
                'reconciliation' => $reconciliation, 'database_collation' => $pdo->query('SELECT @@collation_database')->fetchColumn(),
                'tables' => $tables];
        } finally {
            $pdo->exec('ROLLBACK');
        }
    }

    /** Stream exact ordered rows with bounded client memory. The consistent snapshot spans all tables. */
    private static function fingerprint(PDO $pdo, string $table, string $key): array
    {
        $metadata = $pdo->query("SHOW CREATE TABLE `$table`");
        $schema = hash('sha256', $metadata->fetch(PDO::FETCH_NUM)[1]);
        $metadata->closeCursor();
        $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        $query = null;
        $rows = 0;
        $digest = hash_init('sha256');
        try {
            $query = $pdo->query("SELECT * FROM `$table` ORDER BY $key");
            while (($row = $query->fetch(PDO::FETCH_ASSOC)) !== false) {
                hash_update($digest, serialize($row));
                $rows++;
            }
        } finally {
            $query?->closeCursor();
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
        }
        return ['rows' => $rows, 'sha256' => hash_final($digest), 'schema_sha256' => $schema];
    }

    private static function sample(PDO $pdo, string $table, string $key): array
    {
        $rows = $pdo->query("SELECT * FROM `$table` ORDER BY $key LIMIT " . self::SAMPLE_SIZE)->fetchAll(PDO::FETCH_ASSOC);
        return ['rows' => count($rows), 'sha256' => hash('sha256', serialize($rows))];
    }
}
