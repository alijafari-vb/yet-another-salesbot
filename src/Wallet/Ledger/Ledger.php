<?php

namespace Faoxima\Wallet\Ledger;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Wallet\Balance\Balances;
use PDO;
use PDOException;
use Throwable;
use RuntimeException;

final class Ledger
{
    public static function record($runtimePdo, $userId, string $direction, $amount, string $category, ?string $description = null, ?string $idOrder = null, ?string $refTable = null, ?string $refId = null): bool {
        $pdo = $runtimePdo;
        $amount = self::positiveInteger($amount);
        if ($amount === null || !in_array($direction, ['credit', 'debit'], true)) return false;
        try {
            $balanceAfter = null;
            $bal = \Faoxima\Wallet\Balance\Balances::read($pdo, $userId);
            if ($bal !== false) {
                $rawBalance = trim((string) $bal);
                if (preg_match('/^-?[0-9]+$/D', $rawBalance)) {
                    $balanceAfter = $rawBalance;
                }
            }
            $stmt = $pdo->prepare(
                "INSERT INTO wallet_ledger (id_user, direction, amount, balance_after, category, description, id_order, ref_table, ref_id) "
                . "VALUES (:id_user, :direction, :amount, :balance_after, :category, :description, :id_order, :ref_table, :ref_id)"
            );
            return $stmt->execute([
                ':id_user' => $userId,
                ':direction' => $direction,
                ':amount' => $amount,
                ':balance_after' => $balanceAfter,
                ':category' => $category,
                ':description' => $description,
                ':id_order' => $idOrder,
                ':ref_table' => $refTable,
                ':ref_id' => $refId,
            ]);
        } catch (Throwable $e) {
            error_log('wallet_ledger_record failed: ' . $e->getMessage());
            return false;
        }
    }

    private static function positiveInteger($amount): ?int
    {
        if (is_int($amount)) {
            return $amount > 0 ? $amount : null;
        }
        if (is_string($amount)) {
            $value = trim($amount);
            if (preg_match('/^\\+?([0-9]+)(?:\\.0+)?$/D', $value, $match) !== 1) {
                return null;
            }
            $digits = ltrim($match[1], '0');
            if ($digits === '') {
                return null;
            }
            $max = (string) PHP_INT_MAX;
            if (strlen($digits) > strlen($max)
                || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
                return null;
            }
            $value = (int) $digits;
            return $value > 0 ? $value : null;
        }
        if (is_float($amount)) {
            // Legacy callers sometimes pass integral floats from pricing code.
            // Reject fractional, non-finite and imprecise large float values.
            if (!is_finite($amount) || $amount <= 0 || floor($amount) != $amount
                || $amount > 9007199254740991) {
                return null;
            }
            return (int) $amount;
        }
        return null;
    }

    public static function adjustByAdmin(PDO $pdo, string $userId, string $adminId, string $direction, int $amount, string $reason, string $operation): bool
    {
        if ($amount <= 0 || !in_array($direction, ['credit', 'debit'], true)
            || !preg_match('/^[a-f0-9]{32}$/D', $operation) || $reason === '' || mb_strlen($reason) > 300) {
            throw new RuntimeException('invalid_adjustment');
        }
        $applied = Store::tx($pdo, static function (PDO $pdo) use ($userId, $adminId, $direction, $amount, $reason, $operation): bool {
            $lock = $pdo->prepare('SELECT Balance FROM user WHERE id = ? FOR UPDATE');
            $lock->execute([$userId]);
            $balance = $lock->fetchColumn();
            if ($balance === false) {
                throw new RuntimeException('missing_user');
            }
            $entry = $pdo->prepare("SELECT direction, amount, description, ref_id FROM wallet_ledger
                WHERE id_user = ? AND id_order = ? AND ref_table = 'admin' LIMIT 1");
            $entry->execute([$userId, $operation]);
            $previous = $entry->fetch(PDO::FETCH_ASSOC);
            if ($previous !== false) {
                if ($previous['direction'] !== $direction || (int) $previous['amount'] !== $amount
                    || $previous['description'] !== $reason || (string) $previous['ref_id'] !== $adminId) {
                    throw new RuntimeException('adjustment_conflict');
                }
                return false;
            }
            if (!\Faoxima\Orders\Checkout\PrimaryPolicy::allows($pdo,'changes')) throw new RuntimeException('adjustment_disabled');
            $next = (int) $balance + ($direction === 'debit' ? -$amount : $amount);
            if (!is_int($next)) {
                throw new RuntimeException('balance_out_of_range');
            }
            $update = $pdo->prepare('UPDATE user SET Balance = ? WHERE id = ?');
            $update->bindValue(1, $next, PDO::PARAM_INT);
            $update->bindValue(2, $userId, PDO::PARAM_STR);
            try {
                $updated = $update->execute();
            } catch (PDOException $error) {
                if ($error->getCode() === '22003') {
                    throw new RuntimeException('balance_out_of_range', 0, $error);
                }
                throw $error;
            }
            if (!$updated) {
                throw new RuntimeException('adjustment_failed');
            }
            // Some installations use SQL modes that clamp out-of-range values.
            $stored = Balances::read($pdo, $userId);
            if ($stored === false || (int) $stored !== $next) {
                throw new RuntimeException('balance_out_of_range');
            }
            $category = $direction === 'credit' ? 'admin_credit' : 'admin_debit';
            if (!self::record($pdo, $userId, $direction, $amount, $category, $reason, $operation, 'admin', $adminId)) {
                throw new RuntimeException('adjustment_failed');
            }
            return true;
        });
        if ($applied) {
            SelectCache::clearSelectCacheRow('user', 'id', $userId);
        }
        return $applied;
    }

    public static function creditAndRecord($runtimePdo, $userId, $amount, string $category, callable $description, ?string $orderId, string $refTable, string $refId): string
    {
        if (!\Faoxima\Wallet\Balance\Balances::credit($runtimePdo, $userId, $amount)) {
            return 'credit_failed';
        }
        if (!self::record($runtimePdo, $userId, 'credit', $amount, $category, $description(), $orderId, $refTable, $refId)) {
            return 'ledger_failed';
        }
        return 'credited';
        }

    public static function creditWithLedger($runtimePdo, string $userId, int $amount, string $category, string $description, ?string $orderId, string $refTable, string $refId): void
    {
        $outcome = self::creditAndRecord($runtimePdo, $userId, $amount, $category, static fn () => $description, $orderId, $refTable, $refId);
        if ($outcome === 'credit_failed') {
            throw new RuntimeException('balance_atomic_credit returned false');
        }
        if ($outcome === 'ledger_failed') {
            throw new RuntimeException('wallet_ledger_record failed');
        }
        }
}
