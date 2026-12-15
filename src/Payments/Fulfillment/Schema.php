<?php

namespace Faoxima\Payments\Fulfillment;

use PDO;
use Throwable;

final class Schema
{
    private const JOURNAL_COLUMNS = [
        'id' => ['bigint unsigned', 'NO'],
        'id_order' => ['varchar(191)', 'NO'],
        'payment_report_id' => ['int unsigned', 'YES'],
        'operation_type' => ['varchar(40)', 'NO'],
        'state' => ['varchar(20)', 'NO'],
        'processing_token' => ['char(32)', 'YES'],
        'lease_expires_at' => ['int unsigned', 'YES'],
        'attempt_count' => ['int unsigned', 'NO'],
        'before_state' => ['mediumtext', 'YES'],
        'target_state' => ['mediumtext', 'YES'],
        'result_state' => ['mediumtext', 'YES'],
        'last_error' => ['text', 'YES'],
        'created_at' => ['int unsigned', 'NO'],
        'updated_at' => ['int unsigned', 'NO'],
        'completed_at' => ['int unsigned', 'YES'],
    ];

    public static function tableDdl(): string
    {
        return "CREATE TABLE IF NOT EXISTS payment_fulfillment (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            id_order VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
            payment_report_id INT UNSIGNED NULL,
            operation_type VARCHAR(40) NOT NULL,
            state VARCHAR(20) NOT NULL,
            processing_token CHAR(32) NULL,
            lease_expires_at INT UNSIGNED NULL,
            attempt_count INT UNSIGNED NOT NULL DEFAULT 0,
            before_state MEDIUMTEXT NULL,
            target_state MEDIUMTEXT NULL,
            result_state MEDIUMTEXT NULL,
            last_error TEXT NULL,
            created_at INT UNSIGNED NOT NULL,
            updated_at INT UNSIGNED NOT NULL,
            completed_at INT UNSIGNED NULL,
            UNIQUE KEY uniq_pf_id_order (id_order),
            KEY idx_pf_state_lease (state, lease_expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    /** Readiness belongs to the current connection and transaction. No schema repair happens here. */
    public static function verifyInstalled(PDO $pdo, bool $writesReportStatus = false, array $reportColumns = []): bool
    {
        try {
            // Inside the writer transaction this read pins both tables until commit or rollback.
            $pdo->query('SELECT 1 FROM Payment_report CROSS JOIN payment_fulfillment LIMIT 0')->closeCursor();
            $engines = self::installedEngines($pdo);
            if (($engines['Payment_report'] ?? null) !== 'InnoDB' || ($engines['payment_fulfillment'] ?? null) !== 'InnoDB'
                || !self::hasJournalDefinition($pdo) || !self::hasReportDefinition($pdo, $writesReportStatus, $reportColumns)) {
                PaymentPolicy::log('PAYMENT_FULFILLMENT_SCHEMA_UNAVAILABLE', 'Installed fulfillment definition is incomplete or incompatible.');
                return false;
            }
            return true;
        } catch (Throwable $e) {
            PaymentPolicy::log('PAYMENT_FULFILLMENT_SCHEMA_UNAVAILABLE', $e->getMessage());
            return false;
        }
    }

    private static function installedEngines(PDO $pdo): array
    {
        return $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
            WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND TABLE_NAME IN ('Payment_report','payment_fulfillment')")
            ->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    private static function hasJournalDefinition(PDO $pdo): bool
    {
        $columns = $pdo->query('SHOW FULL COLUMNS FROM payment_fulfillment')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
        foreach (self::JOURNAL_COLUMNS as $name => [$type, $nullable]) {
            if (self::columnType($columns[$name] ?? []) !== $type || $columns[$name]['Null'] !== $nullable) {
                return false;
            }
        }
        if ($columns['id_order']['Collation'] !== 'utf8mb4_unicode_ci'
            || (string) $columns['attempt_count']['Default'] !== '0'
            || !str_contains($columns['id']['Extra'], 'auto_increment')) {
            return false;
        }
        $indexes = self::indexes($pdo, 'payment_fulfillment');
        return self::usableIndex($indexes['PRIMARY'] ?? [], ['id'], true)
            && self::usableIndex($indexes['uniq_pf_id_order'] ?? [], ['id_order'], true)
            && self::usableIndex($indexes['idx_pf_state_lease'] ?? [], ['state', 'lease_expires_at'], false);
    }

    private static function hasReportDefinition(PDO $pdo, bool $writesTimestamp, array $reportColumns): bool
    {
        $columns = array_change_key_case($pdo->query('SHOW FULL COLUMNS FROM Payment_report')->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC));
        $required = [
            'id' => '/\Aint(?: unsigned)?\z/',
            'id_order' => '/\Avarchar\(([0-9]+)\)\z/',
            'id_user' => '/\Avarchar\([0-9]+\)\z/',
            'id_invoice' => '/\A(?:varchar\([0-9]+\)|text|mediumtext|longtext)\z/',
            'payment_status' => '/\Avarchar\(([0-9]+)\)\z/',
            'direct_payment_done' => '/\A(?:tinyint|smallint|mediumint|int)(?: unsigned)?\z/',
            'dec_not_confirmed' => '/\A(?:varchar\([0-9]+\)|text|mediumtext|longtext)\z/',
        ];
        if (array_diff($reportColumns, array_keys($columns)) !== []) {
            return false;
        }
        if ($writesTimestamp || in_array('at_updated', $reportColumns, true)) {
            $required['at_updated'] = '/\A(?:varchar\(([0-9]+)\)|datetime(?:\([0-9]+\))?|timestamp(?:\([0-9]+\))?)\z/';
        }
        $minimum = ['id_order' => 191, 'payment_status' => 13];
        foreach ($required as $name => $pattern) {
            if (!preg_match($pattern, self::columnType($columns[$name] ?? []), $matches)
                || (isset($minimum[$name]) && (int) $matches[1] < $minimum[$name])
                || ($name === 'at_updated' && isset($matches[1]) && (int) $matches[1] < 19)) {
                return false;
            }
        }
        $indexes = self::indexes($pdo, 'Payment_report');
        return self::usableIndex($indexes['PRIMARY'] ?? [], ['id'], true)
            && self::usableIndex($indexes['idx_pr_id_order'] ?? [], ['id_order'], null, 191);
    }

    private static function columnType(array $column): string
    {
        // MariaDB includes legacy display widths for integers and MySQL omits most of them.
        return preg_replace('/\A((?:tiny|small|medium|big)?int)\([0-9]+\)/', '$1', strtolower($column['Type'] ?? ''));
    }

    private static function indexes(PDO $pdo, string $table): array
    {
        $indexes = [];
        foreach ($pdo->query("SHOW INDEX FROM $table")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $indexes[$row['Key_name']][(int) $row['Seq_in_index'] - 1] = $row;
        }
        return $indexes;
    }

    private static function usableIndex(array $index, array $columns, ?bool $unique, ?int $minimumPrefix = null): bool
    {
        if (count($index) !== count($columns)) {
            return false;
        }
        foreach ($columns as $position => $column) {
            $part = $index[$position] ?? [];
            $prefix = $part['Sub_part'] ?? null;
            if (($part['Column_name'] ?? null) !== $column || ($part['Index_type'] ?? null) !== 'BTREE'
                || ($unique !== null && (string) $part['Non_unique'] !== ($unique ? '0' : '1'))
                || ($part['Visible'] ?? 'YES') !== 'YES' || ($part['Ignored'] ?? 'NO') !== 'NO'
                || ($prefix !== null && ($minimumPrefix === null || (int) $prefix < $minimumPrefix))) {
                return false;
            }
        }
        return true;
    }

    /** Compatibility entry for explicit setup. Installed tables and the existing index need no DDL. */
    public static function ensureSchema($runtimePdo): bool
    {
        $pdo = $runtimePdo;
        if (!($pdo instanceof PDO)) {
            return false;
        }
        try {
            $engines = self::installedEngines($pdo);
            if (!isset($engines['payment_fulfillment'])) {
                if ($pdo->inTransaction() || $pdo->exec(self::tableDdl()) === false) {
                    return false;
                }
            }
            $index = $pdo->query("SHOW INDEX FROM Payment_report WHERE Key_name = 'idx_pr_id_order'");
            if ($index === false) {
                return false;
            }
            if ($index->fetch(PDO::FETCH_ASSOC) === false) {
                if ($pdo->inTransaction() || $pdo->exec("ALTER TABLE Payment_report ADD INDEX idx_pr_id_order (id_order(191))") === false) {
                    return false;
                }
            }
            return true;
        } catch (Throwable $e) {
            PaymentPolicy::log('PAYMENT_FULFILLMENT_SCHEMA_FAILED', $e->getMessage());
            return false;
        }
    }
}
