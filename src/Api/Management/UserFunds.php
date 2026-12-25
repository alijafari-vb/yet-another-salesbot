<?php

namespace Faoxima\Api\Management;

use Faoxima\Api\Runtime\EndpointSupport;
use PDO;

final class UserFunds
{
    public static function addBalance(PDO $pdo, string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);

        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 200);
        }
        if (!isset($data['amount']) || empty($data['amount'])) {
            EndpointSupport::sendJsonResponse(false, "amount empty", [], 200);
        }
        $amount = filter_var($data['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($amount === false) {
            EndpointSupport::sendJsonResponse(false, 'Invalid amount or balance update failed', [], 422);
            return;
        }
        $chatId = (string) $data['chat_id'];
        $ok = false;
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT Balance FROM user WHERE id = ? FOR UPDATE');
            $lock->execute([$chatId]);
            if ($lock->fetchColumn() === false) {
                throw new \RuntimeException('user_missing');
            }
            $update = $pdo->prepare('UPDATE user SET Balance = Balance + ? WHERE id = ?');
            $update->execute([$amount, $chatId]);
            if ($update->rowCount() < 1) {
                throw new \RuntimeException('balance_update_failed');
            }
            if (!\Faoxima\Wallet\Ledger\Ledger::record($pdo, $chatId, 'credit', $amount, 'admin_credit', 'افزایش موجودی توسط ادمین')) {
                throw new \RuntimeException('ledger_failed');
            }
            $pdo->commit();
            $ok = true;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('UserFunds::addBalance failed: ' . $error->getMessage());
        }
        if (!$ok) {
            EndpointSupport::sendJsonResponse(false, 'Invalid amount or balance update failed', [], 422);
            return;
        }
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCacheRow')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('user', 'id', $chatId);
        }
        $text_balance = "💎 کاربر عزیز مبلغ " . \Faoxima\Core\Support\Formatting::rxFormatToman($data['amount']) . " تومان به موجودی کیف پول تان اضافه گردید.";
        sendmessage($data['chat_id'], $text_balance, null, 'html');
        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    public static function withdrawal(PDO $pdo, string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);

        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 200);
        }
        if (!isset($data['amount']) || empty($data['amount'])) {
            EndpointSupport::sendJsonResponse(false, "amount empty", [], 200);
        }
        $amount = filter_var($data['amount'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 2147483647]]);
        if ($amount === false) {
            EndpointSupport::sendJsonResponse(false, 'Invalid amount or insufficient balance', [], 422);
            return;
        }
        $chatId = (string) $data['chat_id'];
        $outcome = 'failed';
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT Balance FROM user WHERE id = ? FOR UPDATE');
            $lock->execute([$chatId]);
            $balance = $lock->fetchColumn();
            if ($balance === false) {
                $outcome = 'failed';
            } elseif ((int) $balance < $amount) {
                $outcome = 'insufficient';
            } else {
                $update = $pdo->prepare('UPDATE user SET Balance = Balance - ? WHERE id = ?');
                $update->execute([$amount, $chatId]);
                if ($update->rowCount() < 1) {
                    throw new \RuntimeException('balance_update_failed');
                }
                if (!\Faoxima\Wallet\Ledger\Ledger::record($pdo, $chatId, 'debit', $amount, 'admin_debit', 'کاهش موجودی توسط ادمین')) {
                    throw new \RuntimeException('ledger_failed');
                }
                $pdo->commit();
                $outcome = 'ok';
            }
            if ($outcome !== 'ok' && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('UserFunds::withdrawal failed: ' . $error->getMessage());
            $outcome = 'failed';
        }
        if ($outcome !== 'ok') {
            EndpointSupport::sendJsonResponse(false, $outcome === 'insufficient'
                ? 'Invalid amount or insufficient balance'
                : 'Invalid amount or balance update failed', [], 422);
            return;
        }
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCacheRow')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('user', 'id', $chatId);
        }
        $text_balance = "❌ کاربر عزیز مبلغ " . \Faoxima\Core\Support\Formatting::rxFormatToman($data['amount']) . " تومان از  موجودی کیف پول تان کسر گردید.";
        sendmessage($data['chat_id'], $text_balance, null, 'html');
        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    public static function zeroBalance(string $method, array $data, ?PDO $pdo = null): void
    {
        EndpointSupport::validateMethod('POST', $method);

        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 500);
        }
        $pdo = $pdo ?: \Faoxima\Core\Database\Db::getDatabaseConnection();
        if (!($pdo instanceof PDO)) {
            EndpointSupport::sendJsonResponse(false, 'Database unavailable', [], 500);
            return;
        }
        $chatId = (string) $data['chat_id'];
        $ok = false;
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT Balance FROM user WHERE id = ? FOR UPDATE');
            $lock->execute([$chatId]);
            $balance = $lock->fetchColumn();
            if ($balance === false) {
                throw new \RuntimeException('user_missing');
            }
            $balance = (int) $balance;
            $update = $pdo->prepare('UPDATE user SET Balance = 0 WHERE id = ?');
            $update->execute([$chatId]);
            if ($balance !== 0) {
                $amount = $balance > 0 ? $balance : -$balance;
                $direction = $balance > 0 ? 'debit' : 'credit';
                $category = $balance > 0 ? 'admin_debit' : 'admin_credit';
                if (!\Faoxima\Wallet\Ledger\Ledger::record($pdo, $chatId, $direction, $amount, $category, 'صفر کردن موجودی توسط ادمین')) {
                    throw new \RuntimeException('ledger_failed');
                }
            }
            $pdo->commit();
            $ok = true;
        } catch (\Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('UserFunds::zeroBalance failed: ' . $error->getMessage());
        }
        if (!$ok) {
            EndpointSupport::sendJsonResponse(false, 'Balance update failed', [], 422);
            return;
        }
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCacheRow')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('user', 'id', $chatId);
        }
        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    public static function setBecomingNegative(string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);


        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 200);
        }
        if (!isset($data['amount'])) {
            EndpointSupport::sendJsonResponse(false, "amount empty", [], 200);
        }
        $amount = $data['amount'];
        if (!is_int($amount) && !is_string($amount)) {
            EndpointSupport::sendJsonResponse(false, 'Invalid credit limit', [], 422);
            return;
        }
        try {
            $amount = (string) $amount;
            $mode = $data['mode'] ?? match ($amount) {
                '0', 'inherit' => 'inherit',
                'unlimited' => 'unlimited',
                default => 'fixed',
            };
            \Faoxima\Wallet\Balance\ResellerCredit::updateUser(
                \Faoxima\Core\Database\Db::getDatabaseConnection(), (string) $data['chat_id'],
                is_string($mode) ? $mode : '', $amount
            );
        } catch (\InvalidArgumentException $exception) {
            EndpointSupport::sendJsonResponse(false, $exception->getMessage(), [], 422);
            return;
        }
        EndpointSupport::sendJsonResponse(true, "Successful");
    }

    public static function setPercentageDiscount(string $method, array $data): void
    {
        EndpointSupport::validateMethod('POST', $method);


        if (!isset($data['chat_id']) || empty($data['chat_id'])) {
            EndpointSupport::sendJsonResponse(false, "user-id empty", [], 200);
        }
        if (!isset($data['percentage'])) {
            EndpointSupport::sendJsonResponse(false, "percentage empty", [], 200);
        }
        \Faoxima\Core\Database\Db::update("user", "pricediscount", $data['percentage'], "id", $data['chat_id']);
        EndpointSupport::sendJsonResponse(true, "Successful");
    }
}
