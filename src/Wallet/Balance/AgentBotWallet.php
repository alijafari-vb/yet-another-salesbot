<?php

namespace Faoxima\Wallet\Balance;

use Faoxima\Core\Database\SelectCache;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Atomic balance movements for the legacy reseller bot template.
 *
 * The reseller balance lives in user.Balance (Transactional DB row), while the
 * legacy customer wallet lives in data/<id>/<id>.json. Both sides are charged
 * under one per-customer file lock plus a row lock on the reseller account, so
 * two simultaneous purchases can never overwrite each other or lose a debit.
 */
final class AgentBotWallet
{
    public static function ensureUserFile(string $path, int $initialBalance = 0): int
    {
        return self::withLock($path, static function () use ($path, $initialBalance): int {
            if (!is_file($path)) {
                self::writeJson($path, ['Balance' => $initialBalance]);
                return $initialBalance;
            }
            $data = self::readJson($path);
            return (int) ($data['Balance'] ?? 0);
        });
    }

    public static function readUserFile(string $path): int
    {
        return self::withLock($path, static function () use ($path): int {
            $data = self::readJson($path);
            return (int) ($data['Balance'] ?? 0);
        }, false);
    }

    public static function adjustUserFile(string $path, int $delta, bool $allowNegative = true): array
    {
        if ($delta === 0) {
            return ['ok' => true, 'reason' => 'unchanged', 'balance' => self::ensureUserFile($path)];
        }
        return self::withLock($path, static function () use ($path, $delta, $allowNegative): array {
            $data = self::readJson($path, true);
            $current = (int) ($data['Balance'] ?? 0);
            if (($delta > 0 && $current > PHP_INT_MAX - $delta)
                || ($delta < 0 && $current < PHP_INT_MIN - $delta)) {
                return ['ok' => false, 'reason' => 'balance_out_of_range', 'balance' => $current];
            }
            $next = $current + $delta;
            if (!$allowNegative && $next < 0) {
                return ['ok' => false, 'reason' => 'insufficient_user', 'balance' => $current];
            }
            $data['Balance'] = $next;
            self::writeJson($path, $data);
            return ['ok' => true, 'reason' => 'adjusted', 'balance' => $next];
        });
    }

    public static function creditUserFile(string $path, int $amount): array
    {
        if ($amount < 0) {
            return ['ok' => false, 'reason' => 'invalid_amount', 'balance' => null];
        }
        return self::adjustUserFile($path, $amount, true);
    }

    /**
     * Debit the reseller's DB balance and/or the customer's JSON wallet together.
     * A zero amount leaves that side untouched; a missing/insufficient balance
     * rejects the whole operation without writing either side.
     *
     * @return array{ok:bool,reason:string,agent_balance:?int,user_balance:?int,message?:string}
     */
    public static function charge(PDO $pdo, string $agentId, string $userFile, int $agentAmount, int $customerAmount): array
    {
        if ($agentAmount < 0 || $customerAmount < 0 || $agentAmount > PHP_INT_MAX || $customerAmount > PHP_INT_MAX) {
            return ['ok' => false, 'reason' => 'invalid_amount', 'agent_balance' => null, 'user_balance' => null];
        }
        if ($agentAmount > 0 && trim($agentId) === '') {
            return ['ok' => false, 'reason' => 'agent_missing', 'agent_balance' => null, 'user_balance' => null];
        }
        return self::withLock($userFile, static function () use ($pdo, $agentId, $userFile, $agentAmount, $customerAmount): array {
            $original = null;
            $userBalance = null;
            $agentBalance = null;
            $jsonWritten = false;
            $started = false;
            $result = null;
            try {
                $data = self::readJson($userFile, true);
                $original = $data;
                $userBalance = (int) ($data['Balance'] ?? 0);
                if ($customerAmount > 0 && $userBalance < $customerAmount) {
                    return ['ok' => false, 'reason' => 'insufficient_user', 'agent_balance' => null, 'user_balance' => $userBalance];
                }
                $nextUser = $userBalance - $customerAmount;

                if ($agentAmount > 0) {
                    if ($pdo->inTransaction()) {
                        throw new RuntimeException('nested_transaction');
                    }
                    $pdo->beginTransaction();
                    $started = true;
                    $lock = $pdo->prepare('SELECT Balance, agent FROM user WHERE id = ? FOR UPDATE');
                    $lock->execute([$agentId]);
                    $row = $lock->fetch(PDO::FETCH_ASSOC);
                    if ($row === false) {
                        throw new RuntimeException('agent_missing');
                    }
                    $agentBalance = (int) $row['Balance'];
                    $allowNegative = ($row['agent'] ?? '') === 'n2';
                    if (!$allowNegative && $agentBalance < $agentAmount) {
                        $pdo->rollBack();
                        $started = false;
                        return ['ok' => false, 'reason' => 'insufficient_agent', 'agent_balance' => $agentBalance, 'user_balance' => $userBalance];
                    }
                    $nextAgent = $agentBalance - $agentAmount;
                    $update = $pdo->prepare('UPDATE user SET Balance = ? WHERE id = ?');
                    $update->execute([$nextAgent, $agentId]);
                    if ($update->rowCount() < 1) {
                        throw new RuntimeException('agent_update_failed');
                    }
                    $agentBalance = $nextAgent;
                } else {
                    $read = $pdo->prepare('SELECT Balance FROM user WHERE id = ?');
                    $read->execute([$agentId]);
                    $value = $read->fetchColumn();
                    $agentBalance = $value === false ? null : (int) $value;
                }

                if ($customerAmount > 0) {
                    $data['Balance'] = $nextUser;
                    self::writeJson($userFile, $data);
                    $jsonWritten = true;
                }
                if ($started) {
                    $pdo->commit();
                    $started = false;
                }
                $result = ['ok' => true, 'reason' => 'charged', 'agent_balance' => $agentBalance, 'user_balance' => $nextUser];
            } catch (Throwable $error) {
                if ($started && $pdo->inTransaction()) {
                    try {
                        $pdo->rollBack();
                    } catch (Throwable $rollbackError) {
                    }
                }
                if ($jsonWritten && is_array($original)) {
                    try {
                        self::writeJson($userFile, $original);
                    } catch (Throwable $restoreError) {
                        error_log('agent_bot_wallet_json_restore_failed: ' . $restoreError->getMessage());
                    }
                }
                error_log('agent_bot_wallet_charge_failed: ' . $error->getMessage());
                return ['ok' => false, 'reason' => 'db_error', 'agent_balance' => $agentBalance,
                    'user_balance' => $userBalance, 'message' => $error->getMessage()];
            }
            if ($agentAmount > 0 && class_exists(SelectCache::class)) {
                try {
                    SelectCache::clearSelectCacheRow('user', 'id', $agentId);
                } catch (Throwable $cacheError) {
                    error_log('agent_bot_wallet_cache_clear_failed: ' . $cacheError->getMessage());
                }
            }
            return $result;
        });
    }

    /**
     * Compensating credit for a failed service creation/renewal after charge().
     */
    public static function credit(PDO $pdo, string $agentId, ?string $userFile, int $agentAmount, int $customerAmount): array
    {
        if ($agentAmount < 0 || $customerAmount < 0) {
            return ['ok' => false, 'reason' => 'invalid_amount', 'agent_balance' => null, 'user_balance' => null];
        }
        if ($agentAmount === 0 && $customerAmount === 0) {
            return ['ok' => true, 'reason' => 'unchanged', 'agent_balance' => null, 'user_balance' => null];
        }
        $apply = static function () use ($pdo, $agentId, $userFile, $agentAmount, $customerAmount): array {
            $started = false;
            $jsonWritten = false;
            $original = null;
            $agentBalance = null;
            $userBalance = null;
            $result = null;
            try {
                if ($userFile !== null && $customerAmount > 0) {
                    $data = self::readJson($userFile, true);
                    $original = $data;
                    $userBalance = (int) ($data['Balance'] ?? 0);
                }
                if ($agentAmount > 0) {
                    if ($pdo->inTransaction()) {
                        throw new RuntimeException('nested_transaction');
                    }
                    $pdo->beginTransaction();
                    $started = true;
                    $lock = $pdo->prepare('SELECT Balance FROM user WHERE id = ? FOR UPDATE');
                    $lock->execute([$agentId]);
                    $value = $lock->fetchColumn();
                    if ($value === false) {
                        throw new RuntimeException('agent_missing');
                    }
                    $agentBalance = (int) $value + $agentAmount;
                    $update = $pdo->prepare('UPDATE user SET Balance = ? WHERE id = ?');
                    $update->execute([$agentBalance, $agentId]);
                }
                if ($userFile !== null && $customerAmount > 0) {
                    $data['Balance'] = (int) ($userBalance ?? 0) + $customerAmount;
                    self::writeJson($userFile, $data);
                    $userBalance = (int) $data['Balance'];
                    $jsonWritten = true;
                }
                if ($started) {
                    $pdo->commit();
                    $started = false;
                }
                $result = ['ok' => true, 'reason' => 'credited', 'agent_balance' => $agentBalance, 'user_balance' => $userBalance];
            } catch (Throwable $error) {
                if ($started && $pdo->inTransaction()) {
                    try {
                        $pdo->rollBack();
                    } catch (Throwable $rollbackError) {
                    }
                }
                if ($jsonWritten && is_array($original) && $userFile !== null) {
                    try {
                        self::writeJson($userFile, $original);
                    } catch (Throwable $restoreError) {
                        error_log('agent_bot_wallet_json_restore_failed: ' . $restoreError->getMessage());
                    }
                }
                error_log('agent_bot_wallet_credit_failed: ' . $error->getMessage());
                return ['ok' => false, 'reason' => 'db_error', 'agent_balance' => $agentBalance,
                    'user_balance' => $userBalance, 'message' => $error->getMessage()];
            }
            if ($agentAmount > 0 && class_exists(SelectCache::class)) {
                try {
                    SelectCache::clearSelectCacheRow('user', 'id', $agentId);
                } catch (Throwable $cacheError) {
                    error_log('agent_bot_wallet_cache_clear_failed: ' . $cacheError->getMessage());
                }
            }
            return $result;
        };
        if ($userFile !== null && $customerAmount > 0) {
            return self::withLock($userFile, $apply);
        }
        return $apply();
    }

    private static function withLock(string $path, callable $callback, bool $exclusive = true)
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new RuntimeException('wallet_directory_unavailable');
        }
        $lockPath = $path . '.lock';
        $lock = @fopen($lockPath, 'c+');
        if ($lock === false) {
            throw new RuntimeException('wallet_lock_unavailable');
        }
        try {
            if (!flock($lock, $exclusive ? LOCK_EX : LOCK_SH)) {
                throw new RuntimeException('wallet_lock_failed');
            }
            return $callback();
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private static function readJson(string $path, bool $createMissing = false): array
    {
        if (!is_file($path)) {
            if ($createMissing) {
                return ['Balance' => 0];
            }
            throw new RuntimeException('wallet_file_missing');
        }
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || !array_key_exists('Balance', $data) || !is_numeric($data['Balance'])) {
            throw new RuntimeException('wallet_file_invalid');
        }
        return $data;
    }

    private static function writeJson(string $path, array $data): void
    {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json)) {
            throw new RuntimeException('wallet_encode_failed');
        }
        $tmp = @tempnam(dirname($path), '.agent-wallet-');
        if ($tmp !== false) {
            $written = @file_put_contents($tmp, $json, LOCK_EX);
            if ($written === strlen($json) && @rename($tmp, $path)) {
                return;
            }
            @unlink($tmp);
        }
        $written = @file_put_contents($path, $json, LOCK_EX);
        if ($written !== strlen($json)) {
            throw new RuntimeException('wallet_write_failed');
        }
    }
}
