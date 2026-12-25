<?php

declare(strict_types=1);

namespace Faoxima\Payments\Receipts;

use PDO;
use Throwable;

/**
 * Durable claim/recovery state for the legacy card-to-card confirmation path.
 *
 * Payment_report.payment_Status='approving' means a confirmation owns the row.
 * A small idempotent table records the durable stage of that owner:
 * "claimed" (credit has not started), "crediting" (credit may have started and
 * requires manual review if interrupted), or "credited" (wallet credit is
 * durably recorded, safe to mark paid without crediting again).
 */
final class CardPaymentRecovery
{
    public const TABLE = 'payment_receipt_claim';
    public const STAGE_CLAIMED = 'claimed';
    public const STAGE_CREDITING = 'crediting';
    public const STAGE_CREDITED = 'credited';

    public static function ensureSchema(PDO $pdo): bool
    {
        try {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `" . self::TABLE . "` (
                id_order VARCHAR(191) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL PRIMARY KEY,
                stage VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
                previous_status VARCHAR(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
                created_at INT UNSIGNED NOT NULL DEFAULT 0,
                updated_at INT UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
            return true;
        } catch (Throwable $error) {
            error_log('CardPaymentRecovery ensureSchema failed: ' . $error->getMessage());
            return false;
        }
    }

    /** Serialize confirmation and recovery for one order without holding a DB transaction across the wallet lock. */
    public static function acquireOrderLock(string $orderId)
    {
        $path = rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR
            . 'faoxima-card-recovery-' . hash('sha256', $orderId) . '.lock';
        $handle = @fopen($path, 'c+');
        if ($handle === false) {
            return null;
        }
        if (!flock($handle, LOCK_EX)) {
            @fclose($handle);
            return null;
        }
        return $handle;
    }

    public static function releaseOrderLock($handle): void
    {
        if (is_resource($handle)) {
            @flock($handle, LOCK_UN);
            @fclose($handle);
        }
    }

    /** Atomically move a pending receipt to approving and persist the "claimed" stage. */
    public static function claim(PDO $pdo, string $orderId): array
    {
        if (!self::ensureSchema($pdo)) {
            return ['ok' => false, 'reason' => 'db_error', 'message' => 'Recovery schema unavailable'];
        }
        $started = false;
        try {
            if ($pdo->inTransaction()) {
                return ['ok' => false, 'reason' => 'db_error', 'message' => 'Nested transaction'];
            }
            $pdo->beginTransaction();
            $started = true;
            $select = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $select->execute([$orderId]);
            $report = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($report)) {
                $pdo->rollBack();
                $started = false;
                return ['ok' => false, 'reason' => 'not_found', 'message' => 'Transaction not found'];
            }
            $previous = (string) ($report['payment_Status'] ?? '');
            if (in_array($previous, ['paid', 'reject', 'approving'], true)) {
                $pdo->rollBack();
                $started = false;
                return [
                    'ok' => false,
                    'reason' => $previous === 'approving' ? 'in_progress' : 'already_reviewed',
                    'previous_status' => $previous,
                    'report' => $report,
                ];
            }
            $stageSelect = $pdo->prepare('SELECT stage FROM `' . self::TABLE . '` WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $stageSelect->execute([$orderId]);
            $existingStage = $stageSelect->fetchColumn();
            if ($existingStage !== false && $existingStage !== null && $existingStage !== ''
                && $existingStage !== self::STAGE_CLAIMED) {
                $pdo->rollBack();
                $started = false;
                return [
                    'ok' => false,
                    'reason' => 'needs_recovery',
                    'previous_status' => $previous,
                    'report' => $report,
                    'stage' => (string) $existingStage,
                ];
            }
            $claim = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'approving'
                WHERE id_order = ? AND payment_Status = ?
                  AND payment_Status NOT IN ('paid', 'reject', 'approving')");
            $claim->execute([$orderId, $previous]);
            if ($claim->rowCount() !== 1) {
                $pdo->rollBack();
                $started = false;
                return [
                    'ok' => false,
                    'reason' => 'in_progress',
                    'previous_status' => $previous,
                    'report' => $report,
                ];
            }
            $now = time();
            $stage = $pdo->prepare('INSERT INTO `' . self::TABLE . '`
                (id_order, stage, previous_status, created_at, updated_at)
                VALUES (?, ?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE stage = VALUES(stage), previous_status = VALUES(previous_status),
                    updated_at = VALUES(updated_at)');
            $stage->execute([$orderId, self::STAGE_CLAIMED, $previous, $now, $now]);
            $pdo->commit();
            $started = false;
            $report['payment_Status'] = 'approving';
            return ['ok' => true, 'reason' => 'claimed', 'previous_status' => $previous, 'report' => $report];
        } catch (Throwable $error) {
            if ($started && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('CardPaymentRecovery claim failed for ' . $orderId . ': ' . $error->getMessage());
            return ['ok' => false, 'reason' => 'db_error', 'message' => $error->getMessage()];
        }
    }

    /**
     * Conditional claimed -> crediting transition immediately before the wallet write starts.
     * If this fails, the caller must restore the claim and must not credit the wallet.
     */
    public static function markCrediting(PDO $pdo, string $orderId): bool
    {
        if (!self::ensureSchema($pdo)) {
            return false;
        }
        $started = false;
        try {
            if ($pdo->inTransaction()) {
                return false;
            }
            $pdo->beginTransaction();
            $started = true;
            $stage = $pdo->prepare('SELECT stage FROM `' . self::TABLE . '` WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $stage->execute([$orderId]);
            $stageValue = $stage->fetchColumn();
            if ($stageValue !== self::STAGE_CLAIMED) {
                $pdo->rollBack();
                $started = false;
                return false;
            }
            $report = $pdo->prepare('SELECT payment_Status FROM Payment_report WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $report->execute([$orderId]);
            if ((string) $report->fetchColumn() !== 'approving') {
                $pdo->rollBack();
                $started = false;
                return false;
            }
            $update = $pdo->prepare('UPDATE `' . self::TABLE . '` SET stage = ?, updated_at = ?
                WHERE id_order = ? AND stage = ?');
            $update->execute([self::STAGE_CREDITING, time(), $orderId, self::STAGE_CLAIMED]);
            if ($update->rowCount() !== 1) {
                $pdo->rollBack();
                $started = false;
                return false;
            }
            $pdo->commit();
            $started = false;
            return true;
        } catch (Throwable $error) {
            if ($started && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('CardPaymentRecovery markCrediting failed for ' . $orderId . ': ' . $error->getMessage());
            return false;
        }
    }

    /** Conditional crediting -> credited transition immediately after wallet credit succeeds. */
    public static function markCredited(PDO $pdo, string $orderId): bool
    {
        if (!self::ensureSchema($pdo)) {
            return false;
        }
        $started = false;
        try {
            if ($pdo->inTransaction()) {
                return false;
            }
            $pdo->beginTransaction();
            $started = true;
            $stage = $pdo->prepare('SELECT stage FROM `' . self::TABLE . '` WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $stage->execute([$orderId]);
            $stageValue = $stage->fetchColumn();
            if ($stageValue !== self::STAGE_CREDITING) {
                $pdo->rollBack();
                $started = false;
                return false;
            }
            $report = $pdo->prepare('SELECT payment_Status FROM Payment_report WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $report->execute([$orderId]);
            if ((string) $report->fetchColumn() !== 'approving') {
                $pdo->rollBack();
                $started = false;
                return false;
            }
            $update = $pdo->prepare('UPDATE `' . self::TABLE . '` SET stage = ?, updated_at = ?
                WHERE id_order = ? AND stage = ?');
            $update->execute([self::STAGE_CREDITED, time(), $orderId, self::STAGE_CREDITING]);
            if ($update->rowCount() !== 1) {
                $pdo->rollBack();
                $started = false;
                return false;
            }
            $pdo->commit();
            $started = false;
            return true;
        } catch (Throwable $error) {
            if ($started && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('CardPaymentRecovery markCredited failed for ' . $orderId . ': ' . $error->getMessage());
            return false;
        }
    }

    /** Conditional approving -> paid transition; never credits the wallet. */
    public static function markPaid(PDO $pdo, string $orderId): bool
    {
        try {
            $paid = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid'
                WHERE id_order = ? AND payment_Status = 'approving'");
            $paid->execute([$orderId]);
            return $paid->rowCount() === 1;
        } catch (Throwable $error) {
            error_log('CardPaymentRecovery markPaid failed for ' . $orderId . ': ' . $error->getMessage());
            return false;
        }
    }

    /**
     * Restore an approving claim after a failed wallet credit.
     * Both claimed and crediting stages are accepted because the caller only invokes
     * this path when creditUserFile failed and no wallet balance was committed.
     */
    public static function restoreClaim(PDO $pdo, string $orderId, string $previousStatus): bool
    {
        if (!self::ensureSchema($pdo)) {
            return false;
        }
        if (in_array($previousStatus, ['paid', 'reject', 'approving'], true)) {
            return false;
        }
        $started = false;
        try {
            if ($pdo->inTransaction()) {
                return false;
            }
            $pdo->beginTransaction();
            $started = true;
            $stage = $pdo->prepare('SELECT stage FROM `' . self::TABLE . '` WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $stage->execute([$orderId]);
            $stageValue = $stage->fetchColumn();
            $hasStage = $stageValue !== false && $stageValue !== null && $stageValue !== '';
            if ($hasStage && !in_array($stageValue, [self::STAGE_CLAIMED, self::STAGE_CREDITING], true)) {
                $pdo->rollBack();
                $started = false;
                return false;
            }
            $restore = $pdo->prepare("UPDATE Payment_report SET payment_Status = ?
                WHERE id_order = ? AND payment_Status = 'approving'");
            $restore->execute([$previousStatus, $orderId]);
            if ($restore->rowCount() !== 1) {
                $pdo->rollBack();
                $started = false;
                return false;
            }
            if ($hasStage) {
                $delete = $pdo->prepare('DELETE FROM `' . self::TABLE . '` WHERE id_order = ? AND stage = ?');
                $delete->execute([$orderId, (string) $stageValue]);
                if ($delete->rowCount() !== 1) {
                    $pdo->rollBack();
                    $started = false;
                    return false;
                }
            }
            $pdo->commit();
            $started = false;
            return true;
        } catch (Throwable $error) {
            if ($started && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('CardPaymentRecovery restoreClaim failed for ' . $orderId . ': ' . $error->getMessage());
            return false;
        }
    }

    /** Atomically reject a pending receipt; paid/approving/reject rows are untouched. */
    public static function reject(PDO $pdo, string $orderId): array
    {
        $schemaReady = self::ensureSchema($pdo);
        $started = false;
        try {
            if ($pdo->inTransaction()) {
                return ['ok' => false, 'reason' => 'db_error', 'message' => 'Nested transaction'];
            }
            $pdo->beginTransaction();
            $started = true;
            $select = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $select->execute([$orderId]);
            $report = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($report)) {
                $pdo->rollBack();
                $started = false;
                return ['ok' => false, 'reason' => 'not_found', 'message' => 'Transaction not found'];
            }
            $previous = (string) ($report['payment_Status'] ?? '');
            if (in_array($previous, ['paid', 'reject', 'approving'], true)) {
                $pdo->rollBack();
                $started = false;
                return [
                    'ok' => false,
                    'reason' => $previous === 'approving' ? 'in_progress' : 'already_reviewed',
                    'previous_status' => $previous,
                    'report' => $report,
                ];
            }
            $reject = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'reject'
                WHERE id_order = ? AND payment_Status = ?
                  AND payment_Status NOT IN ('paid', 'reject', 'approving')");
            $reject->execute([$orderId, $previous]);
            if ($reject->rowCount() !== 1) {
                $pdo->rollBack();
                $started = false;
                return [
                    'ok' => false,
                    'reason' => 'in_progress',
                    'previous_status' => $previous,
                    'report' => $report,
                ];
            }
            if ($schemaReady) {
                $delete = $pdo->prepare('DELETE FROM `' . self::TABLE . '` WHERE id_order = ? AND stage = ?');
                $delete->execute([$orderId, self::STAGE_CLAIMED]);
            }
            $pdo->commit();
            $started = false;
            $report['payment_Status'] = 'reject';
            return ['ok' => true, 'reason' => 'rejected', 'previous_status' => $previous, 'report' => $report];
        } catch (Throwable $error) {
            if ($started && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('CardPaymentRecovery reject failed for ' . $orderId . ': ' . $error->getMessage());
            return ['ok' => false, 'reason' => 'db_error', 'message' => $error->getMessage()];
        }
    }

    /**
     * Safe admin recovery for an approving receipt.
     * claimed -> restore previous status for a new confirmation.
     * crediting -> do not change anything; wallet credit may have started, so manual review is required.
     * credited -> mark paid without any wallet credit.
     * missing/unknown stage -> report warning and leave the row unchanged.
     */
    public static function recover(PDO $pdo, string $orderId): array
    {
        if (!self::ensureSchema($pdo)) {
            return ['ok' => false, 'reason' => 'db_error', 'message' => 'Recovery schema unavailable'];
        }
        $lock = self::acquireOrderLock($orderId);
        if ($lock === null) {
            return ['ok' => false, 'reason' => 'db_error', 'message' => 'Could not acquire order lock'];
        }
        try {
            return self::recoverLocked($pdo, $orderId);
        } finally {
            self::releaseOrderLock($lock);
        }
    }

    private static function recoverLocked(PDO $pdo, string $orderId): array
    {
        $started = false;
        try {
            if ($pdo->inTransaction()) {
                return ['ok' => false, 'reason' => 'db_error', 'message' => 'Nested transaction'];
            }
            $pdo->beginTransaction();
            $started = true;
            $select = $pdo->prepare('SELECT * FROM Payment_report WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $select->execute([$orderId]);
            $report = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($report)) {
                $pdo->rollBack();
                $started = false;
                return ['ok' => false, 'reason' => 'not_found', 'message' => 'Transaction not found'];
            }
            $status = (string) ($report['payment_Status'] ?? '');
            if ($status !== 'approving') {
                $pdo->rollBack();
                $started = false;
                return ['ok' => false, 'reason' => 'not_needing_recovery', 'status' => $status, 'report' => $report];
            }
            $stageSelect = $pdo->prepare('SELECT * FROM `' . self::TABLE . '` WHERE id_order = ? LIMIT 1 FOR UPDATE');
            $stageSelect->execute([$orderId]);
            $stage = $stageSelect->fetch(PDO::FETCH_ASSOC);
            if (!is_array($stage)) {
                $pdo->rollBack();
                $started = false;
                return ['ok' => false, 'reason' => 'unknown_stage', 'report' => $report];
            }
            $stageValue = (string) ($stage['stage'] ?? '');
            if ($stageValue === self::STAGE_CREDITING) {
                $pdo->rollBack();
                $started = false;
                return [
                    'ok' => false,
                    'reason' => 'manual_review',
                    'message' => 'Wallet credit may already have been applied; manual review is required before any status change',
                    'status' => $status,
                    'report' => $report,
                    'stage' => $stage,
                ];
            }
            if ($stageValue === self::STAGE_CLAIMED) {
                $previous = (string) ($stage['previous_status'] ?? '');
                if (in_array($previous, ['paid', 'reject', 'approving'], true)) {
                    $pdo->rollBack();
                    $started = false;
                    return ['ok' => false, 'reason' => 'invalid_previous_status', 'report' => $report, 'stage' => $stage];
                }
                $restore = $pdo->prepare("UPDATE Payment_report SET payment_Status = ?
                    WHERE id_order = ? AND payment_Status = 'approving'");
                $restore->execute([$previous, $orderId]);
                if ($restore->rowCount() !== 1) {
                    $pdo->rollBack();
                    $started = false;
                    return ['ok' => false, 'reason' => 'race_lost', 'report' => $report, 'stage' => $stage];
                }
                $delete = $pdo->prepare('DELETE FROM `' . self::TABLE . '` WHERE id_order = ? AND stage = ?');
                $delete->execute([$orderId, self::STAGE_CLAIMED]);
                if ($delete->rowCount() !== 1) {
                    $pdo->rollBack();
                    $started = false;
                    return ['ok' => false, 'reason' => 'race_lost', 'report' => $report, 'stage' => $stage];
                }
                $pdo->commit();
                $started = false;
                $report['payment_Status'] = $previous;
                return [
                    'ok' => true,
                    'reason' => 'restored',
                    'status' => $previous,
                    'previous_status' => $previous,
                    'report' => $report,
                ];
            }
            if ($stageValue === self::STAGE_CREDITED) {
                $paid = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid'
                    WHERE id_order = ? AND payment_Status = 'approving'");
                $paid->execute([$orderId]);
                if ($paid->rowCount() !== 1) {
                    $pdo->rollBack();
                    $started = false;
                    return ['ok' => false, 'reason' => 'race_lost', 'report' => $report, 'stage' => $stage];
                }
                $touch = $pdo->prepare('UPDATE `' . self::TABLE . '` SET updated_at = ? WHERE id_order = ? AND stage = ?');
                $touch->execute([time(), $orderId, self::STAGE_CREDITED]);
                $pdo->commit();
                $started = false;
                $report['payment_Status'] = 'paid';
                return [
                    'ok' => true,
                    'reason' => 'marked_paid',
                    'status' => 'paid',
                    'report' => $report,
                    'stage' => $stage,
                ];
            }
            $pdo->rollBack();
            $started = false;
            return ['ok' => false, 'reason' => 'unknown_stage', 'report' => $report, 'stage' => $stage];
        } catch (Throwable $error) {
            if ($started && $pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable $rollbackError) {
                }
            }
            error_log('CardPaymentRecovery recover failed for ' . $orderId . ': ' . $error->getMessage());
            return ['ok' => false, 'reason' => 'db_error', 'message' => $error->getMessage()];
        }
    }

    public static function stageFor(PDO $pdo, string $orderId): ?array
    {
        try {
            if (!self::ensureSchema($pdo)) {
                return null;
            }
            $stmt = $pdo->prepare('SELECT id_order, stage, previous_status, created_at, updated_at
                FROM `' . self::TABLE . '` WHERE id_order = ? LIMIT 1');
            $stmt->execute([$orderId]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $error) {
            error_log('CardPaymentRecovery stageFor failed for ' . $orderId . ': ' . $error->getMessage());
            return null;
        }
    }
}
