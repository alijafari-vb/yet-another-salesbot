<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\Db;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Renewal\ReservationStore;
use InvalidArgumentException;
use PDO;
use PDOStatement;
use RuntimeException;

final class ManualSaleReceipts
{
    public const METHODS = ['transfer' => 'واریز بانکی', 'card' => 'کارت', 'cash' => 'نقدی'];

    public static function install(PDO $pdo): void
    {
        if (!ManualSales::available($pdo)) {
            throw new RuntimeException('manual_sales_unavailable');
        }
        self::assertTransactional($pdo, ['admin_manual_sale', 'admin_manual_sale_payment', 'admin_manual_sale_price']);
        $parentCollation = $pdo->query("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='admin_manual_sale_payment' AND COLUMN_NAME='sale_id' AND DATA_TYPE='char'
            AND CHARACTER_MAXIMUM_LENGTH=16")->fetchColumn();
        // Earlier installers converted existing tables to utf8mb4, including the financial journal.
        $saleKey = match ($parentCollation) {
            'ascii_bin' => 'CHARACTER SET ascii COLLATE ascii_bin',
            'utf8mb4_unicode_ci' => 'CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
            default => throw new RuntimeException('receipt_payment_key_incompatible'),
        };
        if (!Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'received_amount')) {
            $pdo->exec('ALTER TABLE admin_manual_sale ADD COLUMN received_amount BIGINT UNSIGNED NULL');
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale_receipt (
            sale_id CHAR(16) $saleKey NOT NULL,
            revision INT UNSIGNED NOT NULL,
            command_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            method VARCHAR(16) NOT NULL,
            reverses_revision INT UNSIGNED NULL,
            PRIMARY KEY (sale_id, revision),
            UNIQUE KEY uniq_amsr_command (command_key),
            UNIQUE KEY uniq_amsr_reversal (sale_id, reverses_revision),
            CONSTRAINT fk_amsr_payment FOREIGN KEY (sale_id, revision) REFERENCES admin_manual_sale_payment (sale_id, revision),
            CONSTRAINT fk_amsr_receipt FOREIGN KEY (sale_id, reverses_revision) REFERENCES admin_manual_sale_receipt (sale_id, revision)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        self::assertSchema($pdo);
        ManualReceiptControl::install($pdo);
    }

    /** Explicitly opt a reconciled, unpaid order into the partial-receipt workflow. */
    public static function enable(PDO $pdo, string $id): void
    {
        if (ManualLedger::active($pdo)) {
            throw new InvalidArgumentException('پس از مهاجرت به دفتر کل، دریافت جزئی و فعال‌سازی قدیمی غیرفعال است؛ پرداخت را از پروندهٔ مشتری ثبت کنید.');
        }
        $order = ManualSales::validId($id) ? ManualSales::find($pdo, $id) : null;
        $sub = $order === null ? null : ManualSales::subscription($pdo, (string) $order['subscription_id']);
        if ($sub === null || !ManualSalesDossier::available($pdo)) {
            throw new RuntimeException('receipt_order_or_schema_unavailable');
        }
        self::assertSchema($pdo);

        // Match the subscription removal lock. No provider removal may start during activation.
        $gate = ReservationStore::serviceKey($sub['source_invoice'] ?? $sub['id'], '', '');
        $owner = bin2hex(random_bytes(16));
        if (!ReservationStore::lockAcquire($pdo, $gate, $owner)) {
            throw new RuntimeException('subscription_busy');
        }
        try {
            Store::tx($pdo, static function () use ($pdo, $id, $sub): void {
                ManualReceiptControl::requireOpen(ManualReceiptControl::generation($pdo, true));
                $order = ManualSales::find($pdo, $id, true);
                if ($order === null || $order['state'] !== 'delivered' || $order['subscription_id'] !== $sub['id']
                    || (int) $order['amount'] <= 0) {
                    throw new RuntimeException('receipt_order_unavailable');
                }
                if ($order['received_amount'] !== null) {
                    return;
                }
                $debtor = self::query($pdo, "SELECT d.person_id FROM admin_manual_order_debtor d
                    JOIN admin_manual_person p ON p.id=d.person_id WHERE d.order_id=? AND d.subscription_id=? FOR UPDATE",
                    [$id, $sub['id']])->fetchColumn();
                if ($debtor === false) {
                    throw new RuntimeException('explicit_debtor_required');
                }
                $events = ManualReceiptReadiness::journal($pdo, [$id]);
                LegacyManualReceiptHistory::receipts($id, (int) $order['amount'], $order['paid_at'] !== null,
                    (int) $order['payment_revision'], $events[$id] ?? []);
                if ($order['paid_at'] !== null) {
                    throw new RuntimeException('unpaid_order_required');
                }
                self::query($pdo, 'UPDATE admin_manual_sale SET received_amount=0 WHERE id=?', [$id]);
            });
        } finally {
            ReservationStore::lockRelease($pdo, $gate, $owner);
        }
    }

    public static function receive(PDO $pdo, string $id, string $actor, string $key, int $revision, int $amount, string $method, string $reason, string $generation): bool
    {
        if ($amount < 1 || $amount > ManualSales::MAX_PRICE || !isset(self::METHODS[$method])) {
            throw new InvalidArgumentException('مبلغ صحیح به تومان و روش دریافت را وارد کنید.');
        }
        return self::post($pdo, $id, $actor, $key, $revision, $amount, $method, null, $reason, $generation);
    }

    public static function reverse(PDO $pdo, string $id, string $actor, string $key, int $revision, int $receipt, string $reason, string $generation): bool
    {
        return self::post($pdo, $id, $actor, $key, $revision, null, null, $receipt, $reason, $generation);
    }

    /** Returns false for an exact retry. The journal and order projection commit atomically. */
    private static function post(PDO $pdo, string $id, string $actor, string $key, int $revision,
        ?int $amount, ?string $method, ?int $reverses, string $reason, string $generation): bool
    {
        if (ManualLedger::active($pdo)) {
            throw new InvalidArgumentException('پس از مهاجرت به دفتر کل، دریافت جزئی قدیمی غیرفعال است؛ پرداخت را از پروندهٔ مشتری ثبت کنید.');
        }
        $reason = trim($reason);
        if (!preg_match('/\A[a-f0-9]{32}\z/', $key) || !preg_match('/\A[0-9]{1,32}\z/', $actor)) {
            throw new InvalidArgumentException('شناسهٔ ثبت دریافت معتبر نیست.');
        }
        if ($reason === '' || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason) > 250
            || str_contains($reason, '://') || preg_match('/[\x00-\x1F\x7F]/', $reason)) {
            throw new InvalidArgumentException('توضیح را تا ۲۵۰ نویسه و بدون لینک وارد کنید.');
        }
        return Store::tx($pdo, static function () use ($pdo, $id, $actor, $key, $revision, $amount, $method, $reverses, $reason, $generation): bool {
            $currentGeneration = ManualReceiptControl::generation($pdo, true);
            $order = ManualSales::find($pdo, $id, true);
            if ($order === null || $order['state'] !== 'delivered' || !ManualSales::usesReceipts($order)) {
                throw new InvalidArgumentException('ثبت جزئی برای این سفارش فعال نیست.');
            }
            $existing = self::query($pdo, 'SELECT r.sale_id,r.method,r.reverses_revision,p.actor_id,p.amount,p.reason
                FROM admin_manual_sale_receipt r JOIN admin_manual_sale_payment p USING(sale_id,revision)
                WHERE r.command_key=?', [$key])->fetch(PDO::FETCH_ASSOC);
            if ($existing !== false) {
                if ($existing['sale_id'] !== $id || $existing['actor_id'] !== $actor || $existing['reason'] !== $reason
                    || ($existing['reverses_revision'] === null ? null : (int) $existing['reverses_revision']) !== $reverses
                    || ($reverses === null && ((int) $existing['amount'] !== $amount || $existing['method'] !== $method))) {
                    throw new InvalidArgumentException('شناسهٔ ثبت قبلاً برای درخواست دیگری استفاده شده است.');
                }
                return false;
            }
            ManualReceiptControl::requireOpen($currentGeneration);
            if (!hash_equals($currentGeneration, $generation)) {
                throw new InvalidArgumentException('این فرم پیش از آخرین بازگشایی دفتر صادر شده است. صفحه را دوباره باز کنید.');
            }
            if ($revision !== (int) $order['payment_revision'] || $revision >= 4294967295) {
                throw new InvalidArgumentException('ماندهٔ سفارش تغییر کرده است. مبلغ و سوابق تازه را بررسی کنید.');
            }
            $collected = ManualSales::collected($order);
            $total = (int) $order['amount'];
            if ($reverses === null) {
                if ($amount > $total - $collected) {
                    throw new InvalidArgumentException('مبلغ دریافت بیشتر از ماندهٔ سفارش است.');
                }
                $collected += $amount;
            } else {
                $receipt = self::query($pdo, 'SELECT p.amount,r.method
                    FROM admin_manual_sale_receipt r JOIN admin_manual_sale_payment p USING(sale_id,revision)
                    WHERE r.sale_id=? AND r.revision=? AND r.reverses_revision IS NULL AND p.amount>0
                    AND NOT EXISTS (SELECT 1 FROM admin_manual_sale_receipt x WHERE x.sale_id=r.sale_id AND x.reverses_revision=r.revision)',
                    [$id, $reverses])->fetch(PDO::FETCH_ASSOC);
                if ($receipt === false || (int) $receipt['amount'] > $collected) {
                    throw new InvalidArgumentException('این دریافت برای ابطال در دسترس نیست.');
                }
                $amount = (int) $receipt['amount'];
                $method = $receipt['method'];
                $collected -= $amount;
            }
            ManualSales::writePayment($pdo, $id, $actor, ++$revision, $amount, time(), $reverses === null,
                $reason, $collected, $collected === $total);
            self::query($pdo, 'INSERT INTO admin_manual_sale_receipt (sale_id,revision,command_key,method,reverses_revision)
                VALUES (?,?,?,?,?)', [$id, $revision, $key, $method, $reverses]);
            return true;
        });
    }

    private static function assertSchema(PDO $pdo): void
    {
        self::assertTransactional($pdo, ['admin_manual_sale', 'admin_manual_sale_payment', 'admin_manual_sale_price', 'admin_manual_sale_receipt']);
        $column = $pdo->query("SELECT COLUMN_TYPE,IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='admin_manual_sale' AND COLUMN_NAME='received_amount'")->fetch(PDO::FETCH_ASSOC);
        $indexes = $pdo->query("SELECT INDEX_NAME,COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='admin_manual_sale_receipt' AND NON_UNIQUE=0
            AND INDEX_NAME IN ('PRIMARY','uniq_amsr_command','uniq_amsr_reversal') ORDER BY SEQ_IN_INDEX")
            ->fetchAll(PDO::FETCH_GROUP | PDO::FETCH_COLUMN);
        if (preg_replace('/^bigint\(\d+\)/', 'bigint', $column['COLUMN_TYPE'] ?? '') !== 'bigint unsigned'
            || ($column['IS_NULLABLE'] ?? '') !== 'YES'
            || ($indexes['PRIMARY'] ?? []) !== ['sale_id', 'revision']
            || ($indexes['uniq_amsr_command'] ?? []) !== ['command_key']
            || ($indexes['uniq_amsr_reversal'] ?? []) !== ['sale_id', 'reverses_revision']) {
            throw new RuntimeException('receipt_schema_incompatible');
        }
    }

    private static function assertTransactional(PDO $pdo, array $tables): void
    {
        $parameters = implode(',', array_fill(0, count($tables), '?'));
        $count = self::query($pdo, "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ($parameters) AND ENGINE='InnoDB'", $tables)->fetchColumn();
        if ((int) $count !== count($tables)) {
            throw new RuntimeException('receipt_schema_not_transactional');
        }
    }

    private static function query(PDO $pdo, string $sql, array $params): PDOStatement
    {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        return $statement;
    }
}
