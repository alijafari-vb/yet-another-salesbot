<?php

namespace Faoxima\Payments\Fulfillment;

use PDO;
use Throwable;
use RuntimeException;

final class Store
{
    public static function clearCache(array $tables = ['Payment_report']): void
    {
        if (!method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
            return;
        }
        foreach ($tables as $table) {
            try {
                \Faoxima\Core\Database\SelectCache::clearSelectCache($table);
            } catch (Throwable $e) {
            }
        }
    }

    public static function tx($runtimePdo, callable $fn)
    {
        $pdo = $runtimePdo;
        if (!($pdo instanceof PDO)) {
            throw new RuntimeException('pdo_unavailable');
        }
        if ($pdo->inTransaction()) {
            throw new RuntimeException('nested_transaction');
        }
        $pdo->beginTransaction();
        try {
            $out = $fn($pdo);
            $pdo->commit();
            return $out;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            throw $e;
        }
    }

    public static function lockPayment(PDO $pdo, string $orderId): ?array
    {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('payment_transaction_required');
        }
        if (trim($orderId) === '') {
            return null;
        }
        // Use the report column's existing collation to detect all matching identities.
        $stmt = $pdo->prepare("SELECT * FROM Payment_report WHERE id_order = ? LIMIT 2 FOR UPDATE");
        if (!$stmt->execute([$orderId])) {
            throw new RuntimeException('payment_identity_lookup_failed');
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) > 1) {
            throw new RuntimeException('payment_identity_ambiguous');
        }
        return $rows[0] ?? null;
    }

    private static function requirePaymentId(PDO $pdo, string $orderId): string
    {
        // Recheck identity at the write boundary, then target only the locked primary key.
        $payment = self::lockPayment($pdo, $orderId);
        if ($payment === null) {
            throw new RuntimeException('payment_identity_missing');
        }
        return (string) $payment['id'];
    }

    public static function lockRecord(PDO $pdo, string $orderId): ?array
    {
        $stmt = $pdo->prepare("SELECT * FROM payment_fulfillment WHERE id_order = ? LIMIT 1 FOR UPDATE");
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function fetch($runtimePdo, string $orderId): ?array
    {
        $pdo = $runtimePdo;
        if (!($pdo instanceof PDO)) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT * FROM payment_fulfillment WHERE id_order = ? LIMIT 1");
        $stmt->execute([$orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public static function setPaymentStatus(PDO $pdo, string $orderId, string $status, array $fromStatuses, ?string $decNote = null): int
    {
        $paymentId = self::requirePaymentId($pdo, $orderId);
        $placeholders = implode(', ', array_fill(0, count($fromStatuses), '?'));
        $sql = "UPDATE Payment_report SET payment_Status = ?" . ($decNote !== null ? ", dec_not_confirmed = ?" : "")
            . " WHERE id = ? AND payment_Status IN ($placeholders) AND COALESCE(direct_payment_done, 0) = 0";
        $params = [$status];
        if ($decNote !== null) {
            $params[] = $decNote;
        }
        $params[] = $paymentId;
        foreach ($fromStatuses as $from) {
            $params[] = $from;
        }
        $stmt = $pdo->prepare($sql);
        if (!$stmt->execute($params)) {
            throw new RuntimeException('payment_status_update_failed');
        }
        return $stmt->rowCount();
    }

    public static function markPaidDone(PDO $pdo, string $orderId): int
    {
        $paymentId = self::requirePaymentId($pdo, $orderId);
        $stmt = $pdo->prepare(
            "UPDATE Payment_report SET direct_payment_done = 1, payment_Status = CASE WHEN payment_Status IN ('processing', 'reconciling') THEN 'paid' ELSE payment_Status END "
            . "WHERE id = ? AND (COALESCE(direct_payment_done, 0) = 0 OR payment_Status IN ('processing', 'reconciling'))"
        );
        if (!$stmt->execute([$paymentId])) {
            throw new RuntimeException('payment_completion_update_failed');
        }
        return $stmt->rowCount();
    }
}
