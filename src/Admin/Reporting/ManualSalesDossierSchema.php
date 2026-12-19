<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use PDO;
use RuntimeException;

final class ManualSalesDossierSchema
{
    private const ID = 'CHAR(16) CHARACTER SET ascii COLLATE ascii_bin';
    private const EVENT_ID = 'CHAR(32) CHARACTER SET ascii COLLATE ascii_bin';
    private const TABLES = [
        'admin_manual_person' => [
            ['id' => self::ID, 'display_name' => 'VARCHAR(120)', 'created_at' => 'BIGINT UNSIGNED'],
            'id', '',
        ],
        'admin_manual_subscription_person' => [
            ['subscription_id' => self::ID, 'person_id' => self::ID, 'actor_id' => 'VARCHAR(32)', 'linked_at' => 'BIGINT UNSIGNED'],
            'subscription_id', ', KEY idx_amsp_person (person_id, subscription_id), CONSTRAINT fk_amsp_person FOREIGN KEY (person_id) REFERENCES admin_manual_person(id)',
        ],
        'admin_manual_order_debtor' => [
            ['order_id' => self::ID, 'subscription_id' => self::ID, 'person_id' => self::ID, 'actor_id' => 'VARCHAR(32)', 'linked_at' => 'BIGINT UNSIGNED'],
            'order_id', ', KEY idx_amod_person (person_id, order_id), CONSTRAINT fk_amod_person FOREIGN KEY (person_id) REFERENCES admin_manual_person(id)',
        ],
        'admin_manual_person_event' => [
            ['id' => self::EVENT_ID, 'operation' => 'VARCHAR(12)', 'actor_id' => 'VARCHAR(32)', 'subscription_id' => self::ID,
                'order_id' => self::ID, 'previous_person_id' => self::ID, 'person_id' => self::ID, 'reason' => 'VARCHAR(250)',
                'occurred_at' => 'BIGINT UNSIGNED'],
            'id', ', KEY idx_ampe_person (person_id, occurred_at)',
        ],
    ];
    private const NULLABLE_EVENT_FIELDS = ['subscription_id', 'order_id', 'previous_person_id'];

    public static function inspect(PDO $pdo): array
    {
        $scope = "TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('" . implode("','", array_keys(self::TABLES)) . "')";
        $tables = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE $scope")->fetchAll(PDO::FETCH_KEY_PAIR);
        $columns = [];
        foreach ($pdo->query("SELECT TABLE_NAME,COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLLATION_NAME,EXTRA
            FROM information_schema.COLUMNS WHERE $scope")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $columns[$row['TABLE_NAME']][$row['COLUMN_NAME']] = $row;
        }
        $keys = [];
        foreach ($pdo->query("SELECT TABLE_NAME,COLUMN_NAME FROM information_schema.STATISTICS
            WHERE $scope AND INDEX_NAME='PRIMARY' ORDER BY SEQ_IN_INDEX")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $keys[$row['TABLE_NAME']][] = $row['COLUMN_NAME'];
        }

        $missing = $incompatible = [];
        foreach (self::TABLES as $table => [$expected, $key]) {
            if (!array_key_exists($table, $tables)) {
                $missing[] = $table;
                continue;
            }
            if ($tables[$table] !== 'InnoDB' || ($keys[$table] ?? []) !== [$key]
                || count($columns[$table] ?? []) !== count($expected)) {
                $incompatible[] = $table;
                continue;
            }
            foreach ($expected as $name => $type) {
                $actual = $columns[$table][$name] ?? [];
                $actualType = preg_replace('/^bigint\(\d+\)/', 'bigint', $actual['COLUMN_TYPE'] ?? '');
                $expectedType = strtolower(explode(' CHARACTER SET', $type)[0]);
                $nullable = self::nullable($table, $name) ? 'YES' : 'NO';
                $collation = $actual['COLLATION_NAME'] ?? '';
                if ($actualType !== $expectedType || ($actual['IS_NULLABLE'] ?? null) !== $nullable
                    || ($actual['EXTRA'] ?? null) !== ''
                    || (str_contains($type, 'ascii_bin') && $collation !== 'ascii_bin')
                    || (in_array($name, ['display_name', 'reason'], true) && !str_starts_with($collation, 'utf8mb4_'))) {
                    $incompatible[] = $table . '.' . $name;
                }
            }
        }

        $legacy = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('admin_manual_sale','admin_manual_subscription')")->fetchAll(PDO::FETCH_COLUMN);
        return ['missing' => $missing, 'incompatible' => $incompatible,
            'legacy_ready' => $legacy === ['InnoDB', 'InnoDB'] && ManualSales::available($pdo)];
    }

    public static function writable(PDO $pdo): bool
    {
        $state = self::inspect($pdo);
        return $state['legacy_ready'] && $state['missing'] === [] && $state['incompatible'] === [];
    }

    public static function install(PDO $pdo): void
    {
        $state = self::inspect($pdo);
        if (!$state['legacy_ready'] || $state['incompatible'] !== []) {
            throw new RuntimeException('Run people-check and resolve the reported schema before installing.');
        }
        foreach ($state['missing'] as $table) {
            [$expected, $key, $indexes] = self::TABLES[$table];
            $columns = [];
            foreach ($expected as $name => $type) {
                $columns[] = $name . ' ' . $type . (self::nullable($table, $name) ? ' NULL' : ' NOT NULL');
            }
            $pdo->exec("CREATE TABLE IF NOT EXISTS $table (" . implode(', ', $columns) . ", PRIMARY KEY ($key)$indexes)
                ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
        if (!self::writable($pdo)) {
            throw new RuntimeException('The dossier schema is incomplete.');
        }
    }

    private static function nullable(string $table, string $column): bool
    {
        return $table === 'admin_manual_person_event' && in_array($column, self::NULLABLE_EVENT_FIELDS, true);
    }
}
