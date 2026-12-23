<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

final class ManualReceiptControl
{
    public static function install(PDO $pdo): void
    {
        $pdo->exec('CREATE TABLE IF NOT EXISTS admin_manual_receipt_control (
            id TINYINT UNSIGNED PRIMARY KEY,
            generation CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL
        ) ENGINE=InnoDB');
        $pdo->exec('INSERT INTO admin_manual_receipt_control (id,generation) VALUES (1,NULL) ON DUPLICATE KEY UPDATE id=id');
    }

    /** Null means read-only. The shared lock keeps a pause from overtaking a financial write. */
    public static function generation(PDO $pdo, bool $lock = false): ?string
    {
        if ($lock && !$pdo->inTransaction()) {
            throw new RuntimeException('receipt_control_transaction_required');
        }
        try {
            $value = $pdo->query('SELECT generation FROM admin_manual_receipt_control WHERE id=1'
                . ($lock ? ' LOCK IN SHARE MODE' : ''))->fetchColumn();
        } catch (PDOException $error) {
            if ((string) $error->getCode() === '42S02') {
                return null;
            }
            throw $error;
        }
        return is_string($value) && preg_match('/\A[a-f0-9]{32}\z/', $value) ? $value : null;
    }

    public static function setAccepting(PDO $pdo, bool $accepting): void
    {
        $engine = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='admin_manual_receipt_control'")->fetchColumn();
        if ($engine !== 'InnoDB') {
            throw new RuntimeException('receipt_control_unavailable');
        }
        Store::tx($pdo, static function () use ($pdo, $accepting): void {
            $current = $pdo->query('SELECT generation FROM admin_manual_receipt_control WHERE id=1 FOR UPDATE')->fetchColumn();
            if ($current === false) {
                throw new RuntimeException('receipt_control_unavailable');
            }
            $open = is_string($current) && preg_match('/\A[a-f0-9]{32}\z/', $current);
            if ($accepting && !$open) {
                $pdo->prepare('UPDATE admin_manual_receipt_control SET generation=? WHERE id=1')->execute([bin2hex(random_bytes(16))]);
            } elseif (!$accepting && $current !== null) {
                $pdo->exec('UPDATE admin_manual_receipt_control SET generation=NULL WHERE id=1');
            }
        });
    }

    public static function requireOpen(?string $generation): void
    {
        if ($generation === null) {
            throw new InvalidArgumentException('ثبت و ابطال دریافت موقتاً متوقف است. مانده و سوابق همچنان قابل مشاهده‌اند.');
        }
    }
}
