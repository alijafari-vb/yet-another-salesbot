<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\Db;
use PDO;
use RuntimeException;

/**
 * Installs the append-only manual sales ledger without touching table.php.
 * Safe to call repeatedly; never alters existing ledger rows or legacy journals.
 */
final class ManualLedgerSchema
{
    private const LEDGER = 'admin_manual_ledger';
    private const ALLOCATION = 'admin_manual_ledger_allocation';
    private const META = 'admin_manual_ledger_meta';

    public static function ready(PDO $pdo): bool
    {
        try {
            $tables = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES
                WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('" . self::LEDGER . "','" . self::ALLOCATION . "','" . self::META . "')")
                ->fetchAll(PDO::FETCH_KEY_PAIR);
            if (count($tables) !== 3 || array_values($tables) !== ['InnoDB', 'InnoDB', 'InnoDB']) {
                return false;
            }
            $triggers = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TRIGGERS
                WHERE TRIGGER_SCHEMA=DATABASE() AND EVENT_OBJECT_TABLE IN ('" . self::LEDGER . "','" . self::ALLOCATION . "')
                AND EVENT_MANIPULATION IN ('UPDATE','DELETE')")->fetchColumn();
            if ($triggers >= 4) {
                return true;
            }
            // Restricted application users cannot see triggers in information_schema
            // without TRIGGER privilege; fall back to the marker written by install().
            $marker = $pdo->query("SELECT meta_value FROM admin_manual_ledger_meta WHERE meta_key='schema'")->fetchColumn();
            return $marker === '1';
        } catch (\Throwable $error) {
            return false;
        }
    }

    public static function install(PDO $pdo): void
    {
        if (!ManualSales::available($pdo)) {
            throw new RuntimeException('manual_sales_unavailable');
        }
        $engines = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('admin_manual_sale','admin_manual_subscription')")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($engines) !== 2 || array_values($engines) !== ['InnoDB', 'InnoDB']) {
            throw new RuntimeException('manual_ledger_legacy_not_transactional');
        }

        self::installPerson($pdo);
        $pdo->exec("CREATE TABLE IF NOT EXISTS " . self::LEDGER . " (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            kind VARCHAR(24) NOT NULL,
            amount BIGINT NOT NULL,
            order_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
            subscription_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
            reverses_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
            reason VARCHAR(250) NOT NULL,
            actor_id VARCHAR(32) NOT NULL,
            occurred_at BIGINT UNSIGNED NOT NULL,
            idem_key VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            charge_order CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
            UNIQUE KEY uniq_aml_idem (idem_key),
            UNIQUE KEY uniq_aml_charge (charge_order),
            UNIQUE KEY uniq_aml_reverses (reverses_id, kind),
            KEY idx_aml_person (person_id, occurred_at, id),
            KEY idx_aml_order (order_id, kind)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS " . self::ALLOCATION . " (
            id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            ledger_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            order_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
            amount BIGINT NOT NULL,
            reverses_allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
            idem_key VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_amla_idem (idem_key),
            UNIQUE KEY uniq_amla_reverse (reverses_allocation_id),
            KEY idx_amla_ledger (ledger_id),
            KEY idx_amla_order (order_id),
            KEY idx_amla_person (person_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS " . self::META . " (
            meta_key VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            meta_value VARCHAR(250) NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

        self::installTriggers($pdo);
        $pdo->prepare("INSERT INTO admin_manual_ledger_meta (meta_key, meta_value) VALUES ('schema', '1')
            ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value)")->execute();

        if (!Db::rxTableColumnPresent($pdo, 'admin_manual_subscription', 'person_id')) {
            $pdo->exec("ALTER TABLE admin_manual_subscription
                ADD COLUMN person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ADD KEY idx_ams_person (person_id)");
        }
        if (!Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'person_id')) {
            $pdo->exec("ALTER TABLE admin_manual_sale
                ADD COLUMN person_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NULL,
                ADD KEY idx_ms_person (person_id)");
        }
        if (!self::hasForeignKey($pdo, 'admin_manual_subscription', 'fk_ams_person')) {
            $orphans = (int) $pdo->query("SELECT COUNT(*) FROM admin_manual_subscription s
                LEFT JOIN admin_manual_person p ON p.id=s.person_id WHERE s.person_id IS NOT NULL AND p.id IS NULL")->fetchColumn();
            if ($orphans === 0) {
                $pdo->exec("ALTER TABLE admin_manual_subscription
                    ADD CONSTRAINT fk_ams_person FOREIGN KEY (person_id) REFERENCES admin_manual_person(id)");
            }
        }
        self::installControl($pdo);
        if (!self::ready($pdo)) {
            throw new RuntimeException('manual_ledger_schema_incomplete');
        }
    }

    private static function installPerson(PDO $pdo): void
    {
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_person (
            id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            display_name VARCHAR(120) NOT NULL,
            normalized_name VARCHAR(160) NOT NULL DEFAULT '',
            note VARCHAR(250) NOT NULL DEFAULT '',
            needs_naming TINYINT NOT NULL DEFAULT 0,
            create_key VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL,
            created_at BIGINT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_amp_create (create_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $columns = [
            'normalized_name' => "VARCHAR(160) NOT NULL DEFAULT ''",
            'note' => "VARCHAR(250) NOT NULL DEFAULT ''",
            'needs_naming' => 'TINYINT NOT NULL DEFAULT 0',
            'create_key' => 'VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NULL',
        ];
        foreach ($columns as $name => $definition) {
            if (!Db::rxTableColumnPresent($pdo, 'admin_manual_person', $name)) {
                $pdo->exec("ALTER TABLE admin_manual_person ADD COLUMN $name $definition");
            }
        }
        $index = $pdo->query("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='admin_manual_person' AND INDEX_NAME='uniq_amp_create'")->fetchColumn();
        if ((int) $index === 0) {
            $pdo->exec('ALTER TABLE admin_manual_person ADD UNIQUE KEY uniq_amp_create (create_key)');
        }
    }

    private static function installTriggers(PDO $pdo): void
    {
        $names = [
            'trg_aml_no_update' => ['UPDATE', self::LEDGER],
            'trg_aml_no_delete' => ['DELETE', self::LEDGER],
            'trg_amla_no_update' => ['UPDATE', self::ALLOCATION],
            'trg_amla_no_delete' => ['DELETE', self::ALLOCATION],
        ];
        $existing = $pdo->query("SELECT TRIGGER_NAME FROM information_schema.TRIGGERS
            WHERE TRIGGER_SCHEMA=DATABASE() AND TRIGGER_NAME IN ('" . implode("','", array_keys($names)) . "')")
            ->fetchAll(PDO::FETCH_COLUMN);
        foreach ($names as $name => [$event, $table]) {
            if (in_array($name, $existing, true)) {
                continue;
            }
            $pdo->exec("CREATE TRIGGER $name BEFORE $event ON $table FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'manual ledger is append-only'");
        }
    }

    private static function installControl(PDO $pdo): void
    {
        $exists = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='admin_manual_receipt_control'")->fetchColumn() > 0;
        if ($exists) {
            return;
        }
        ManualReceiptControl::install($pdo);
        ManualReceiptControl::setAccepting($pdo, true);
    }

    private static function hasForeignKey(PDO $pdo, string $table, string $name): bool
    {
        $statement = $pdo->prepare('SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME=? AND CONSTRAINT_NAME=? AND CONSTRAINT_TYPE=\'FOREIGN KEY\'');
        $statement->execute([$table, $name]);
        return (int) $statement->fetchColumn() > 0;
    }

    public static function status(PDO $pdo): array
    {
        return [
            'ready' => self::ready($pdo),
            'active' => ManualLedger::active($pdo),
            'person_columns' => Db::rxTableColumnPresent($pdo, 'admin_manual_person', 'normalized_name'),
            'subscription_person' => Db::rxTableColumnPresent($pdo, 'admin_manual_subscription', 'person_id'),
            'order_person' => Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'person_id'),
        ];
    }
}
