<?php

namespace Faoxima\Orders\Checkout;

use PDO;
use Throwable;

final class Schema
{
    private const REQUIRED_COLUMNS = [
        'id', 'checkout_id', 'id_user', 'operation', 'op_key', 'target', 'final_price', 'wallet_choice',
        'wallet_amount', 'external_amount', 'status', 'reservation_state', 'reservation_expires_at',
        'wallet_state', 'resolution', 'settle_order_id', 'payment_order_id', 'payment_method',
        'fulfillment_state', 'source', 'meta', 'expires_at', 'created_at', 'updated_at',
    ];

    private const ADDITIVE_COLUMNS = [
        'wallet_state' => "VARCHAR(10) NOT NULL DEFAULT 'none'",
        'resolution' => 'VARCHAR(20) NULL',
        'settle_order_id' => 'VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL',
    ];

    public static function tableDdl(): string
    {
        return "CREATE TABLE IF NOT EXISTS checkout_order (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            checkout_id VARCHAR(32) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
            id_user VARCHAR(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
            operation VARCHAR(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
            op_key VARCHAR(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
            target VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
            final_price BIGINT NOT NULL DEFAULT 0,
            wallet_choice VARCHAR(10) NOT NULL DEFAULT 'pending',
            wallet_amount BIGINT NOT NULL DEFAULT 0,
            external_amount BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'awaiting_choice',
            reservation_state VARCHAR(10) NOT NULL DEFAULT 'none',
            reservation_expires_at INT UNSIGNED NULL,
            wallet_state VARCHAR(10) NOT NULL DEFAULT 'none',
            resolution VARCHAR(20) NULL,
            settle_order_id VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
            payment_order_id VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
            payment_method VARCHAR(60) NULL,
            fulfillment_state VARCHAR(20) NULL,
            source VARCHAR(10) NOT NULL DEFAULT 'bot',
            meta MEDIUMTEXT NULL,
            expires_at INT UNSIGNED NOT NULL DEFAULT 0,
            created_at INT UNSIGNED NOT NULL,
            updated_at INT UNSIGNED NOT NULL,
            UNIQUE KEY uniq_ck_checkout_id (checkout_id),
            KEY idx_ck_user_res (id_user, reservation_state),
            KEY idx_ck_user_key (id_user, op_key(191)),
            KEY idx_ck_payment_order (payment_order_id),
            KEY idx_ck_status_exp (status, expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";
    }

    private static function columns(PDO $pdo): array
    {
        return $pdo->query("SELECT COLUMN_NAME, DATA_TYPE, COLUMN_TYPE, CHARACTER_MAXIMUM_LENGTH,
                IS_NULLABLE, COLUMN_DEFAULT,
                (SELECT ENGINE FROM information_schema.TABLES
                    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checkout_order') AS ENGINE
            FROM information_schema.COLUMNS
            WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'checkout_order'")
            ->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
    }

    private static function hasReservationIndex(array $index): bool
    {
        $columns = [];
        foreach ($index as $part) {
            if ((int) $part['Non_unique'] === 1 && $part['Index_type'] === 'BTREE' && $part['Sub_part'] === null
                && ($part['Visible'] ?? 'YES') === 'YES' && ($part['Ignored'] ?? 'NO') === 'NO') {
                $columns[(int) $part['Seq_in_index']] = $part['Column_name'];
            }
        }
        return count($index) === 2 && ($columns[1] ?? null) === 'id_user'
            && ($columns[2] ?? null) === 'reservation_state';
    }

    public static function ensureSchema($runtimePdo): bool
    {
        $pdo = $runtimePdo;
        if (!($pdo instanceof PDO)) {
            return false;
        }
        try {
            // Read the current database's metadata even when the caller already has an open transaction.
            $canAlter = !$pdo->inTransaction();
            $columns = self::columns($pdo);
            if ($columns === [] && $canAlter) {
                $pdo->exec(self::tableDdl());
                $columns = self::columns($pdo);
            }
            $missing = array_diff(self::REQUIRED_COLUMNS, array_keys($columns));
            if ($missing !== [] && (!$canAlter || array_diff($missing, array_keys(self::ADDITIVE_COLUMNS)) !== [])) {
                return false;
            }

            $state = $columns['reservation_state'];
            $expiry = $columns['reservation_expires_at'];
            if ($state['ENGINE'] !== 'InnoDB' || $state['DATA_TYPE'] !== 'varchar' || (int) $state['CHARACTER_MAXIMUM_LENGTH'] < 10
                || $state['IS_NULLABLE'] !== 'NO' || trim((string) $state['COLUMN_DEFAULT'], "'") !== 'none'
                || $expiry['DATA_TYPE'] !== 'int' || !str_contains($expiry['COLUMN_TYPE'], 'unsigned') || $expiry['IS_NULLABLE'] !== 'YES') {
                return false;
            }

            $indexSql = "SHOW INDEX FROM checkout_order WHERE Key_name = 'idx_ck_user_res'";
            $index = $pdo->query($indexSql)->fetchAll(PDO::FETCH_ASSOC);
            if ($index === [] && $canAlter) {
                $pdo->exec('ALTER TABLE checkout_order ADD INDEX idx_ck_user_res (id_user, reservation_state)');
                $index = $pdo->query($indexSql)->fetchAll(PDO::FETCH_ASSOC);
            }
            if (!self::hasReservationIndex($index)) {
                return false;
            }

            if ($missing !== []) {
                $additions = [];
                foreach ($missing as $column) {
                    $additions[] = 'ADD COLUMN ' . $column . ' ' . self::ADDITIVE_COLUMNS[$column];
                }
                $pdo->exec('ALTER TABLE checkout_order ' . implode(', ', $additions));
                if (array_diff($missing, array_keys(self::columns($pdo))) !== []) {
                    return false;
                }
            }

            if ($canAlter && method_exists(\Faoxima\Payments\Fulfillment\FulfillmentRuntime::class, 'rx_pf_wallet_ready')) {
                \Faoxima\Payments\Fulfillment\WalletSchema::walletReady($pdo);
            }
            return true;
        } catch (Throwable $e) {
            \Faoxima\Orders\Checkout\Checkout::log('CHECKOUT_SCHEMA_FAILED', $e->getMessage());
            return false;
        }
    }
}
