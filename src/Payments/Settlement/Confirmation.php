<?php

namespace Faoxima\Payments\Settlement;

use Faoxima\Payments\Fulfillment\Claims;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use Throwable;
use RuntimeException;

final class Confirmation
{
    public static function recordPaid($runtimePdo, PDO $pdo, string $orderId, ?callable $beforePaid = null, array $reportColumns = []): array
    {
        $report = null;
        $transitioned = false;
        $wasDelivered = false;

        $own = !$pdo->inTransaction();
        $savepoint = 'rx_pc_' . bin2hex(random_bytes(4));
        $opened = false;
        try {
            $opened = $own ? $pdo->beginTransaction() : $pdo->exec('SAVEPOINT ' . $savepoint) !== false;
            if (!$opened) {
                throw new RuntimeException('confirmation_transaction_start_failed');
            }

            if (!Schema::verifyInstalled($pdo, false, $reportColumns)) {
                throw new RuntimeException('schema_unavailable');
            }
            $report = Store::lockPayment($pdo, $orderId);
            if (!is_array($report)) {
                throw new RuntimeException('report_missing');
            }
            if (defined('RX_CRON_INIT_LOADED') && (!is_callable([\Faoxima\Payments\Fulfillment\PaymentPolicy::class, 'cronPaymentAllowed']) || !\Faoxima\Payments\Fulfillment\PaymentPolicy::cronPaymentAllowed($report))) {
                throw new RuntimeException('cron_window_elapsed');
            }
            $currentStatus = strtolower(trim((string)($report['payment_Status'] ?? '')));
            if ($currentStatus === 'cancelled') {
                throw new RuntimeException('cancelled');
            }

            $record = Store::lockRecord($pdo, $orderId);
            if (!Store::recordMatchesPayment($record, $report)) {
                throw new RuntimeException('payment_identity_changed');
            }

            $wasDelivered = (int)($report['direct_payment_done'] ?? 0) === 1;
            // Verification evidence can join the same locked report and commit as the claim.
            if ($beforePaid !== null && ($wasDelivered || !$beforePaid($pdo, $report))) {
                throw new RuntimeException('verification_not_recorded');
            }
            if ($wasDelivered && $currentStatus !== 'paid') {
                $pdo->prepare("UPDATE Payment_report SET payment_Status = 'paid' WHERE id = ? AND COALESCE(direct_payment_done, 0) = 1")
                    ->execute([$report['id']]);
            }
            if (!$wasDelivered) {
                if (defined('RX_CRON_INIT_LOADED') && $currentStatus === 'paid' && $record === null) {
                    throw new RuntimeException('legacy_payment_requires_review');
                }
                $now = time();
                // An existing delivery attempt owns its processing and review status.
                $fulfillmentInProgress = in_array($currentStatus, ['processing', 'reconciling', 'manual_review'], true)
                    && in_array($record['state'] ?? '', ['claimed', 'applying', 'reconciling', 'manual_review'], true);
                if (!$fulfillmentInProgress && ($report['payment_Status'] ?? '') !== 'paid') {
                    $atomic = $pdo->prepare(
                        "UPDATE Payment_report SET payment_Status = 'paid' "
                        . "WHERE id = ? AND LOWER(COALESCE(payment_Status, '')) <> 'cancelled' AND COALESCE(direct_payment_done, 0) = 0"
                    );
                    if (!$atomic->execute([$report['id']])) {
                        throw new RuntimeException('paid_status_not_persisted');
                    }
                    $transitioned = $atomic->rowCount() > 0;
                }

                if ($record === null) {
                    $ins = $pdo->prepare(
                        "INSERT INTO payment_fulfillment
                                (id_order, payment_report_id, operation_type, state, processing_token, lease_expires_at, attempt_count, created_at, updated_at)
                             VALUES (?, ?, ?, 'claimed', NULL, NULL, 0, ?, ?)"
                    );
                    if (!$ins->execute([$report['id_order'], $report['id'], Claims::operationType($report['id_invoice']), $now, $now])
                        || $ins->rowCount() !== 1) {
                        throw new RuntimeException('delivery_claim_not_persisted');
                    }
                }
            }

            $saved = $own ? $pdo->commit() : $pdo->exec('RELEASE SAVEPOINT ' . $savepoint) !== false;
            if (!$saved) {
                throw new RuntimeException('confirmation_transaction_commit_failed');
            }
        } catch (Throwable $e) {
            if ($own && $opened) {
                if ($pdo->inTransaction()) {
                    try { $pdo->rollBack(); } catch (Throwable $rollbackError) {
                    }
                }
            } elseif ($opened && $pdo->inTransaction()) {
                try {
                    $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                    $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
                } catch (Throwable $rollbackError) {
                }
            }
            $reason = $e->getMessage();
            if (in_array($reason, ['cancelled', 'report_missing', 'cron_window_elapsed', 'legacy_payment_requires_review', 'schema_unavailable', 'payment_identity_changed', 'verification_not_recorded'], true)) {
                return ['ok' => false, 'reason' => $reason];
            }
            return ['ok' => false, 'reason' => 'db_error'];
        }

        return ['ok' => true, 'report' => $report, 'transitioned' => $transitioned, 'was_delivered' => $wasDelivered];
    }

    public static function attemptDelivery(string $orderId, array $report, bool $wasDelivered): array
    {
        $deliveryStatus = $wasDelivered ? 'already_completed' : 'unknown';
        $delivered = $wasDelivered;
        if (!$wasDelivered && method_exists(\Faoxima\Payments\Gateways\GatewayRuntime::class, 'DirectPayment')) {
            $imagePath = (dirname(__DIR__, 3) . '/lib') . '/../images.jpeg';
            if (!is_file($imagePath)) {
                $imagePath = (dirname(__DIR__, 3) . '/lib') . '/../images.jpg';
            }
            try {
                $delivery = \Faoxima\Payments\Gateways\GatewayRuntime::DirectPayment($report['id_order'], $imagePath);
                if (is_array($delivery)) {
                    $deliveryStatus = (string)($delivery['status'] ?? 'unknown');
                    $delivered = is_callable([\Faoxima\Services\Fulfillment\Delivery::class, 'deliveryCompleted'])
                        ? \Faoxima\Services\Fulfillment\Delivery::deliveryCompleted($deliveryStatus)
                        : ($deliveryStatus === 'completed' || $deliveryStatus === 'already_completed');
                }
            } catch (Throwable $e) {
                $deliveryStatus = 'requires_reconciliation';
                if (function_exists('rx_log_event')) {
                    rx_log_event('PAYMENT_DELIVERY_FAILED', $e->getMessage(), ['id_order' => $orderId]);
                }
            }
        }
        return [$deliveryStatus, $delivered];
    }

    public static function confirmPaid($runtimePdo, $runtimeSetting, string $orderId, string $cashbackKey, array $reportData = []): array
    {
        $pdo = $runtimePdo; $setting = $runtimeSetting;

        if (!($pdo instanceof PDO)) {
            return ['ok' => false, 'reason' => 'pdo unavailable'];
        }

        $recorded = self::recordPaid($runtimePdo, $pdo, $orderId);
        if (!$recorded['ok']) {
            return $recorded;
        }
        $report = $recorded['report'];
        $transitioned = $recorded['transitioned'];
        $wasDelivered = $recorded['was_delivered'];

        if (!is_array($report)) {
            return ['ok' => false, 'reason' => 'report missing'];
        }
        if (is_callable([\Faoxima\Payments\Fulfillment\Store::class, 'clearCache'])) {
            \Faoxima\Payments\Fulfillment\Store::clearCache(['Payment_report']);
        } elseif (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCache('Payment_report');
        }
        if (method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_del') && isset($report['id_user'])) {
            \Faoxima\Core\Cache\RedisCache::rx_redis_del(\Faoxima\Core\Cache\RedisCache::rx_payment_status_cache_key($orderId, $report['id_user']));
        }

        if (method_exists(\Faoxima\Payments\Crypto\ManualCrypto::class, 'crypto_record_verified_hash')) {
            $methodLower = strtolower((string)($report['Payment_Method'] ?? ''));
            if (in_array($methodLower, ['plisio', 'nowpayment', 'digitaltron', 'arze digital offline'], true)) {
                $srcMap = [
                    'plisio' => 'plisio_ipn',
                    'nowpayment' => 'nowpayment_ipn',
                    'digitaltron' => 'nowpayment_ipn',
                    'arze digital offline' => 'manual_admin',
                ];
                try {
                    Store::installedTx($pdo, static function (PDO $pdo) use ($orderId, $report, $srcMap, $methodLower): bool {
                        $current = Store::lockPayment($pdo, $orderId);
                        return $current !== null && Store::sameReport($current, $report)
                            && Store::recordMatchesPayment(Store::lockRecord($pdo, $orderId), $current)
                            && \Faoxima\Payments\Crypto\ManualCrypto::crypto_record_verified_hash($report['id_order'], $srcMap[$methodLower], $pdo, $current);
                    }, false, false, ['price', 'crypto_tx_hash']);
                } catch (Throwable $e) {
                    if (function_exists('rx_log_event')) {
                        rx_log_event('PAYMENT_HASH_RECORD_FAILED', $e->getMessage(), ['id_order' => $orderId]);
                    }
                }
            }
        }

        [$deliveryStatus, $delivered] = self::attemptDelivery($orderId, $report, $wasDelivered);

        $userId = (string)($report['id_user'] ?? '');
        $balanceUser = \Faoxima\Core\Database\Db::select('user', '*', 'id', $userId, 'select');
        if (!is_array($balanceUser)) {
            $balanceUser = ['id' => $userId, 'username' => '—', 'Balance' => 0];
        }

        $cashbackAmount = 0;
        if ($delivered && $cashbackKey !== '') {
            try {
                $cashbackAmount = Store::installedTx($pdo, static function (PDO $pdo) use ($orderId, $report, $balanceUser, $cashbackKey): int {
                    $current = Store::lockPayment($pdo, $orderId);
                    if ($current === null || !Store::sameReport($current, $report)
                        || !Store::recordMatchesPayment(Store::lockRecord($pdo, $orderId), $current)) {
                        return 0;
                    }
                    return Cashback::applyCashback($pdo, $current, $balanceUser, $cashbackKey);
                }, 0, false, ['price']);
            } catch (Throwable $e) {
                if (function_exists('rx_log_event')) {
                    rx_log_event('PAYMENT_CASHBACK_FAILED', $e->getMessage(), ['id_order' => $orderId]);
                }
            }
        }
        if ($cashbackAmount > 0) {
            if (function_exists('sendmessage')) {
                sendmessage(
                    $balanceUser['id'],
                    "🎁 کاربر عزیز مبلغ " . \Faoxima\Core\Support\Formatting::rxFormatToman($cashbackAmount) . " تومان به عنوان هدیه واریز به حساب شما واریز گردید.",
                    null,
                    'HTML'
                );
            }
        }




        $method = (string)($reportData['method'] ?? ($report['Payment_Method'] ?? 'gateway'));
        $extraLines = $reportData['extra_lines'] ?? [];
        $linkLabel  = (string)($reportData['link_label'] ?? '');
        $linkUrl    = (string)($reportData['link_url']   ?? '');
        $rlm = "\xE2\x80\x8F";
        $usernameEsc = htmlspecialchars((string)($balanceUser['username'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $userIdEsc = htmlspecialchars((string)($balanceUser['id'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        $textReport = "💵 پرداخت جدید\n" .
            "<blockquote>- 👤 نام کاربری کاربر : @{$usernameEsc}</blockquote>\n" .
            "<blockquote>- 👤 آیدی عددی کاربر : {$rlm}<code>{$userIdEsc}</code></blockquote>\n" .
            "<blockquote>- 💸 مبلغ تراکنش " . \Faoxima\Core\Support\Formatting::rxFormatToman($report['price'] ?? 0) . "</blockquote>\n";
        if ($linkLabel !== '' && $linkUrl !== '') {
            $textReport .= "<blockquote>- 🔗 <a href=\"{$linkUrl}\">{$linkLabel}</a></blockquote>\n";
        }
        foreach ((array)$extraLines as $line) {
            $textReport .= "<blockquote>- {$line}</blockquote>\n";
        }
        $textReport .= "<blockquote>- 💳 روش پرداخت : {$method}</blockquote>";

        $channelReport = is_array($setting ?? null) ? (string)($setting['Channel_Report'] ?? '') : '';
        if ($transitioned && $channelReport !== '' && function_exists('telegram')) {
            $payload = [
                'chat_id'    => $channelReport,
                'text'       => $textReport,
                'parse_mode' => 'HTML',
            ];
            if (!empty($reportData['thread_id'])) {
                $payload['message_thread_id'] = $reportData['thread_id'];
            }
            telegram('sendmessage', $payload);
        }

        return [
            'ok'              => $delivered,
            'verified'        => true,
            'delivered'       => $delivered,
            'delivery_status' => $deliveryStatus,
            'reason'          => $delivered ? '' : ('delivery_' . $deliveryStatus),
            'order_id'        => $report['id_order'],
            'user_id'         => $balanceUser['id'],
            'amount'          => (int)($report['price'] ?? 0),
            'cashback_amount' => $cashbackAmount,
        ];
    }

    public static function markUnsettledTerminal($pdo, string $orderId, string $target): ?array
    {
        try {
            $report = Store::installedTx($pdo, static function (PDO $pdo) use ($orderId, $target): ?array {
                $report = Store::lockPayment($pdo, $orderId);
                $record = Store::lockRecord($pdo, $orderId);
                if ($report === null || !Store::recordMatchesPayment($record, $report)
                    || ($record !== null && !in_array($record['state'], ['released', 'failed'], true))) {
                    return null;
                }
                $stmt = $pdo->prepare(
                    "UPDATE Payment_report SET payment_Status = ? "
                    . "WHERE id = ? AND COALESCE(direct_payment_done, 0) = 0 "
                    . "AND LOWER(COALESCE(payment_Status, '')) NOT IN ('paid', 'cancelled')"
                );
                return $stmt->execute([$target, $report['id']]) && $stmt->rowCount() === 1 ? $report : null;
            }, null);
        } catch (Throwable $e) {
            return null;
        }
        if ($report === null) {
            return null;
        }
        if (method_exists(\Faoxima\Core\Database\SelectCache::class, 'clearSelectCache')) {
            \Faoxima\Core\Database\SelectCache::clearSelectCache('Payment_report');
        }
        if (method_exists(\Faoxima\Core\Cache\RedisCache::class, 'rx_redis_del') && isset($report['id_user'])) {
            \Faoxima\Core\Cache\RedisCache::rx_redis_del(\Faoxima\Core\Cache\RedisCache::rx_payment_status_cache_key($orderId, $report['id_user']));
        }
        return $report;
    }

    public static function markExpired($runtimePdo, string $orderId, ?string $textExpire = null): bool
    {
        $pdo = $runtimePdo;
        $report = self::markUnsettledTerminal($pdo, $orderId, 'expire');
        if ($report === null) return false;

        if (!function_exists('telegram')) return true;

        $priceFmt = number_format((int)($report['price'] ?? 0));
        $defaultText = "⏰ <b>پرداخت بعد از ۳۰ دقیقه تأیید نشد</b>\n\n"
                     . "🛒 کد فاکتور: <code>" . htmlspecialchars($orderId) . "</code>\n"
                     . "💸 مبلغ: <b>{$priceFmt}</b> تومان\n\n"
                     . "💡 اگر پرداخت کرده‌اید، ممکنه شبکه‌ی کریپتو هنوز confirm نکرده باشه. "
                     . "چند دقیقه دیگر صبر کنید (تا ۲۰ دقیقه برای TRX/TON معمولاً).\n"
                     . "اگر هنوز تأیید نشد، با پشتیبانی تماس بگیرید.";

        $text = ($textExpire !== null && trim($textExpire) !== '') ? $textExpire : $defaultText;
        $kb   = \Faoxima\Payments\Settlement\ConfirmationFunctions::rx_payment_retry_kb();
        telegram('sendmessage', array_filter([
            'chat_id'      => (string)$report['id_user'],
            'text'         => $text,
            'parse_mode'   => 'HTML',
            'reply_markup' => $kb,
        ]));
        return true;
    }
}
