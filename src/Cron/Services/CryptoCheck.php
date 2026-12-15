<?php

namespace Faoxima\Cron\Services;

use Faoxima\Cashback\Credits;
use Faoxima\Core\Cache\RedisCache;
use Faoxima\Core\Database\Db;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Cron\Runtime\CronRuntime;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Fulfillment\PaymentPolicy;
use Faoxima\Payments\Fulfillment\Schema;
use Faoxima\Payments\Fulfillment\Settlement;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Payments\Settlement\Confirmation;
use Faoxima\Payments\Gateways\CryptoQuotes;
use Faoxima\Payments\Gateways\GatewayRuntime;
use Faoxima\Wallet\Ledger\Ledger;
use PDO;
use RuntimeException;
use Throwable;

final class CryptoCheck
{
    private const BATCH_SIZE = 25;
    private const RECOVERABLE_STATES = ['claimed', 'applying', 'reconciling', 'released', 'manual_review'];
    private const VERIFIED_STATUSES = ['paid', 'processing', 'reconciling'];
    private const TERMINAL_REASONS = [
        'no-currency', 'no-hash', 'no-recipient-on-row', 'no-expected-amount',
        'unsupported-currency', 'bad-hash-format',
        'hash-already-used',
        'wrong-recipient', 'amount-mismatch', 'tx-failed',
        'not-trx-transfer', 'no-matching-trc20-transfer',
        'no-matching-jetton-transfer', 'no-in-msg',
        'sender-mismatch', 'sender-already-bound',
        'memo-mismatch',
        'tx-before-invoice', 'tx-after-invoice', 'ambiguous-transfer', 'no-matching-bep20-transfer',
    ];
    private const REJECT_REASONS_FA = [
        'hash-already-used'    => 'این هش قبلاً برای فاکتور دیگری استفاده شده است.',
        'wrong-recipient'      => 'آدرس مقصد تراکنش با کیف پول ربات یکسان نیست.',
        'tx-failed'            => 'تراکنش روی شبکه با خطا انجام شده است.',
        'unsupported-currency' => 'این ارز توسط ربات پشتیبانی نمی‌شود.',
        'bad-hash-format'      => 'فرمت هش ارسالی نامعتبر است.',
        'amount-mismatch'      => 'مبلغ تراکنش با مبلغ فاکتور یکسان نیست. لطفاً دقیقاً همان مقدار اعلام‌شده را ارسال کنید.',
        'not-trx-transfer'     => 'این تراکنش یک انتقال ساده‌ی TRX نیست.',
        'no-matching-trc20-transfer'  => 'این هش حاوی انتقال USDT-TRC20 منطبق با فاکتور نیست.',
        'no-matching-jetton-transfer' => 'این هش حاوی انتقال USDT-TON منطبق با فاکتور نیست.',
        'no-in-msg'            => 'تراکنش روی شبکه TON معتبر نیست.',
        'sender-mismatch'      => 'آدرس فرستنده با آدرس ثبت‌شده‌ی فاکتور یکسان نیست. باید از همان کیف پول/صرافی قبلی ارسال کنید.',
        'sender-already-bound' => 'این آدرس فرستنده قبلاً برای فاکتور دیگری استفاده شده است. لطفاً از کیف پول/حساب دیگری ارسال کنید.',
        'tx-before-invoice'    => 'این تراکنش قبل از ساخت فاکتور شما روی شبکه ثبت شده است. لطفاً پس از ساخت فاکتور پرداخت کنید و هش همان تراکنش را ارسال کنید.',
        'tx-after-invoice'     => 'این واریز خارج از مهلت پرداخت فاکتور انجام شده است. کد فاکتور و هش را به پشتیبانی بدهید.',
        'no-matching-bep20-transfer' => 'انتقال تتر BEP20 به نشانی فاکتور در این تراکنش پیدا نشد.',
        'ambiguous-transfer'   => 'این تراکنش چند انتقال هم‌مبلغ دارد و نیازمند بررسی پشتیبانی است.',
        'memo-mismatch'        => 'ممو (Memo / Comment) تراکنش با مموی فاکتور یکسان نیست. لطفاً ممو دقیقاً همان‌طور که در فاکتور نشان داده شد را در پرداخت وارد کنید.',
    ];

    private PDO $pdo;
    private array $setting;
    private $reportThread;
    private string $logFile;
    private string $imagePath;
    private string $window;
    private string $aliasedWindow;

    public function __construct(PDO $pdo, $setting, $reportThread, string $root)
    {
        $this->pdo = $pdo;
        $this->setting = is_array($setting) ? $setting : [];
        $this->reportThread = $reportThread;
        $this->logFile = $root . '/cryptocheck_debug.log';
        $this->imagePath = $root . '/images.jpeg';
        $this->window = PaymentPolicy::cronWindowSql();
        $this->aliasedWindow = PaymentPolicy::cronWindowSql('p');
    }

    public static function isAvailable(): bool
    {
        return is_callable([CryptoQuotes::class, 'cryptoCheckPayment']);
    }

    private function hashModeSql(): string
    {
        $legacy = "crypto_currency IN ('TRX','TON','USDT_TRC20','USDT_TON')";
        if (!ManualCrypto::crypto_has_mode_column($this->pdo)) {
            return $legacy;
        }
        return "((crypto_verification_mode IS NULL AND $legacy)
            OR (crypto_verification_mode='automated' AND crypto_currency IN ('TRX','TON','USDT_TRC20','USDT_TON','USDT_BEP20')))";
    }

    public function expireStaleUnpaid(): void
    {
        if (!Schema::verifyInstalled($this->pdo)) {
            return;
        }
        $cutoff = time() - ManualCrypto::INVOICE_TTL;
        $calendar = (new \DateTimeImmutable('@' . $cutoff))->setTimezone(new \DateTimeZone('Asia/Tehran'))->format('Y-m-d H:i:s');
        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, id_user, id_order, message_id, crypto_currency, time
                   FROM Payment_report
                  WHERE payment_Status = 'Unpaid'
                    AND crypto_currency IS NOT NULL AND Payment_Method='arze digital offline'
                    AND (CASE
                            WHEN time REGEXP '^[0-9]{10}$' THEN CAST(time AS UNSIGNED) <= :epoch
                            WHEN REPLACE(time, '/', '-') REGEXP '^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}$'
                                THEN REPLACE(time, '/', '-') <= :calendar
                            ELSE FALSE
                         END)
                  LIMIT 50"
            );
            $stmt->bindValue(':epoch', $cutoff, PDO::PARAM_INT);
            $stmt->bindValue(':calendar', $calendar);
            $stmt->execute();
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (CronRuntime::rx_cron_time_up()) {
                    break;
                }
                if ($this->expireCandidate($row, 'Unpaid', 'time = ?', [$row['time']])) {
                    $this->forgetStatusCache($row);
                    $this->tell(
                        $row['id_user'],
                        "⭕️ کاربر گرامی، فاکتور کریپتویی زیر به دلیل عدم پرداخت در مدت مجاز منقضی شد.\n\n"
                        . "🛒 کد فاکتور: <code>{$row['id_order']}</code>\n"
                        . "💎 ارز: " . htmlspecialchars((string) $row['crypto_currency']) . "\n"
                        . "❗️ لطفاً به هیچ عنوان وجهی بابت این فاکتور پرداخت نکنید."
                    );
                    $this->deleteInvoiceMessage($row);
                }
            }
        } catch (Throwable $e) {
            error_log('[cryptocheck] expire pass: ' . $e->getMessage());
        }
    }

    public function expireStaleAwaitingHash(): void
    {
        if (!Schema::verifyInstalled($this->pdo)) {
            return;
        }
        $cutoff = time() - ManualCrypto::HASH_TTL;
        $mode = $this->hashModeSql();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT id, id_user, id_order, message_id, crypto_currency, crypto_hash_at, crypto_tx_hash
                   FROM Payment_report
                  WHERE payment_Status = 'AwaitingHash'
                    AND crypto_currency IS NOT NULL
                    AND Payment_Method='arze digital offline' AND $mode
                    AND crypto_hash_at IS NOT NULL
                    AND crypto_hash_at > 0
                    AND crypto_hash_at < :cutoff
                  LIMIT 50"
            );
            $stmt->execute([':cutoff' => $cutoff]);
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                if (CronRuntime::rx_cron_time_up()) {
                    break;
                }
                if ($this->expireCandidate($row, 'AwaitingHash', "crypto_hash_at = ? AND BINARY crypto_tx_hash <=> ? AND $mode",
                    [$row['crypto_hash_at'], $row['crypto_tx_hash']])) {
                    $this->forgetStatusCache($row);
                    $this->tell(
                        $row['id_user'],
                        "⭕️ کاربر گرامی، فاکتور کریپتویی زیر به دلیل عدم تایید هش در مدت ۳۰ دقیقه منقضی شد.\n\n"
                        . "🛒 کد فاکتور: <code>{$row['id_order']}</code>\n"
                        . "💎 ارز: " . htmlspecialchars((string) $row['crypto_currency']) . "\n"
                        . "❗️ اگر وجهی پرداخت کرده‌اید، با پشتیبانی تماس بگیرید."
                    );
                    $this->deleteInvoiceMessage($row);
                }
            }
        } catch (Throwable $e) {
            error_log('[cryptocheck] hash-expire pass: ' . $e->getMessage());
        }
    }

    private function expireCandidate(array $row, string $status, string $proof, array $params): bool
    {
        return Store::installedTx($this->pdo, static function (PDO $pdo) use ($row, $status, $proof, $params): bool {
            $payment = Store::lockPayment($pdo, (string) $row['id_order']);
            if ($payment === null || (string) $payment['id'] !== (string) $row['id']
                || $payment['id_order'] !== $row['id_order'] || $payment['id_user'] !== $row['id_user']
                || Store::lockRecord($pdo, (string) $row['id_order']) !== null) {
                return false;
            }
            $stmt = $pdo->prepare("UPDATE Payment_report SET payment_Status = 'expire'
                WHERE id = ? AND payment_Status = ? AND Payment_Method = 'arze digital offline'
                AND COALESCE(direct_payment_done, 0) = 0 AND $proof");
            return $stmt->execute([$payment['id'], $status, ...$params]) && $stmt->rowCount() === 1;
        }, false);
    }

    public function registerFatalLogger(): void
    {
        $logFile = $this->logFile;
        register_shutdown_function(function () use ($logFile) {
            $err = error_get_last();
            if (!$err) {
                return;
            }
            $fatal = [E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR, E_USER_ERROR, E_RECOVERABLE_ERROR];
            if (!in_array($err['type'] ?? 0, $fatal, true)) {
                return;
            }
            $line = '[' . date('Y-m-d H:i:s') . '] [FATAL] PHP fatal at ' . ($err['file'] ?? '?') . ':' . ($err['line'] ?? '?')
                  . ' — ' . ($err['message'] ?? '');
            @file_put_contents($logFile, $line . PHP_EOL, FILE_APPEND);
            error_log('[cryptocheck-fatal] ' . $line);
        });
    }

    public function refundStuckPaid(): void
    {
        if (!Schema::verifyInstalled($this->pdo)) {
            return;
        }
        try {
            $stmt = $this->pdo->prepare("
                SELECT
                    p.id,
                    p.id_order,
                    p.time,
                    p.id_user,
                    p.price,
                    p.crypto_currency,
                    p.id_invoice,
                    p.at_updated,
                    i.id_invoice AS inv_id,
                    i.Status     AS inv_status,
                    i.uuid       AS inv_uuid
                FROM Payment_report p
                LEFT JOIN invoice i
                    ON i.username = SUBSTRING_INDEX(p.id_invoice, '|', -1)
                WHERE {$this->aliasedWindow} AND p.payment_Status = 'paid'
                  AND p.Payment_Method = 'arze digital offline'
                  AND NOT EXISTS (SELECT 1 FROM payment_fulfillment f WHERE f.id_order=p.id_order)
                  AND p.id_invoice LIKE 'getconfigafterpay|%'
                  AND (p.dec_not_confirmed IS NULL OR (p.dec_not_confirmed NOT LIKE '%auto-refund%' AND p.dec_not_confirmed NOT LIKE '%service-created%'))
                  AND (i.id_invoice IS NULL OR LOWER(i.Status) = 'unpaid' OR i.uuid IS NULL OR i.uuid = '')
                  AND p.at_updated < DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                LIMIT 25
            ");
            $stmt->execute();
            $list = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($list)) {
                return;
            }
            $this->log('INFO', 'found stuck paid invoices', ['count' => count($list)]);
            foreach ($list as $row) {
                if (CronRuntime::rx_cron_time_up()) {
                    break;
                }
                if (!PaymentPolicy::cronPaymentAllowed($row)) {
                    continue;
                }
                $this->refundOne($row);
            }
        } catch (Throwable $e) {
            $this->log('ERROR', 'stuck-refund pass failed', ['error' => $e->getMessage()]);
        }
    }

    private function refundOne(array $row): void
    {
        $orderId = (string) $row['id_order'];
        $userId = (string) $row['id_user'];
        $priceIrr = (int) ($row['price'] ?? 0);
        $currency = (string) $row['crypto_currency'];
        if ($priceIrr <= 0 || $userId === '') {
            $this->log('WARN', 'invalid stuck row, skipping', ['order' => $orderId]);
            return;
        }
        $pdo = $this->pdo;
        try {
            $balances = Store::installedTx($pdo, function (PDO $pdo) use ($row, $orderId, $userId, $priceIrr): ?array {
                $current = $this->lockLegacyPaid($pdo, $row);
                if ($current === null) {
                    return null;
                }
                $markNote = '[auto-refund: stuck service creation at ' . date('Y-m-d H:i:s') . ']';
                $mark = $pdo->prepare("
                    UPDATE Payment_report
                    SET dec_not_confirmed = CASE
                            WHEN dec_not_confirmed IS NULL OR dec_not_confirmed = '' THEN :note
                            ELSE CONCAT(dec_not_confirmed, ' | ', :note2)
                        END
                    WHERE id = :id
                      AND {$this->window}
                      AND payment_Status = 'paid'
                      AND NOT EXISTS (SELECT 1 FROM payment_fulfillment f WHERE f.id_order=Payment_report.id_order)
                      AND (dec_not_confirmed IS NULL OR (dec_not_confirmed NOT LIKE '%auto-refund%' AND dec_not_confirmed NOT LIKE '%service-created%'))
                ");
                $mark->execute([':note' => $markNote, ':note2' => $markNote, ':id' => $current['id']]);
                if ($mark->rowCount() !== 1) {
                    return null;
                }

                $balStmt = $pdo->prepare("SELECT Balance FROM user WHERE id = :id LIMIT 1 FOR UPDATE");
                $balStmt->execute([':id' => $userId]);
                $userRow = $balStmt->fetch(PDO::FETCH_ASSOC);
                $oldBalance = $userRow ? (int) $userRow['Balance'] : 0;

                $updBal = $pdo->prepare("UPDATE user SET Balance = Balance + :d WHERE id = :id");
                $updBal->execute([':d' => $priceIrr, ':id' => $userId]);
                if ($updBal->rowCount() < 1) {
                    throw new RuntimeException('stuck refund credit affected no row');
                }

                if (!is_callable([Ledger::class, 'record'])
                    || !Ledger::record($pdo, $userId, 'credit', $priceIrr, 'refund', 'بازگشت خودکار پرداخت گیرکرده', $orderId, 'Payment_report', $orderId)) {
                    throw new RuntimeException('stuck refund ledger failed');
                }

                $balStmt->execute([':id' => $userId]);
                $userRow = $balStmt->fetch(PDO::FETCH_ASSOC);
                $newBalance = $userRow ? (int) $userRow['Balance'] : ($oldBalance + $priceIrr);

                return [$oldBalance, $newBalance];
            }, null, true, ['price', 'time', 'payment_method']);
            if ($balances === null) {
                return;
            }
            [$oldBalance, $newBalance] = $balances;
            SelectCache::clearSelectCacheRow('user', 'id', $userId);
            $this->log('OK', 'stuck invoice refunded', [
                'order' => $orderId,
                'user'  => $userId,
                'amount' => $priceIrr,
                'old_balance' => $oldBalance,
                'new_balance' => $newBalance,
            ]);

            $this->tell(
                $userId,
                "💰 <b>برگشت پول خودکار</b>\n\n"
                . "🛒 کد فاکتور: <code>{$orderId}</code>\n"
                . "💎 ارز: " . htmlspecialchars($currency) . "\n"
                . "💵 مبلغ برگشت‌خورده: " . number_format($priceIrr) . " تومان\n"
                . "💼 موجودی جدید: " . number_format($newBalance) . " تومان\n\n"
                . "⚠️ پرداخت شما تأیید شد ولی به دلیل خطا در ساخت سرویس، مبلغ به کیف پول شما برگشت داده شد.\n"
                . "💡 می‌توانید مجدداً اقدام به خرید اشتراک کنید."
            );
            if (!empty($this->setting['Channel_Report']) && function_exists('telegram')) {
                @telegram('sendmessage', [
                    'chat_id'    => $this->setting['Channel_Report'],
                    'text'       => "💰 <b>برگشت پول خودکار (سرویس گیرکرده)</b>\n\n"
                        . "<blockquote>🛒 کد فاکتور: <code>{$orderId}</code></blockquote>\n"
                        . "<blockquote>👤 کاربر: <code>{$userId}</code></blockquote>\n"
                        . "<blockquote>💎 ارز: " . htmlspecialchars($currency) . "</blockquote>\n"
                        . "<blockquote>💵 مبلغ: " . number_format($priceIrr) . " تومان</blockquote>\n"
                        . "<blockquote>⚠️ علت: فاکتور paid شد ولی سرویس ساخته نشد ({$row['inv_status']}, uuid=" . ($row['inv_uuid'] ?: 'NULL') . ")</blockquote>",
                    'parse_mode' => 'HTML',
                ]);
            }
        } catch (Throwable $e) {
            $this->log('ERROR', 'stuck refund transaction failed', [
                'order' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function retryStuckServiceCreation(): void
    {
        if (!Schema::verifyInstalled($this->pdo)) {
            return;
        }
        $pdo = $this->pdo;
        try {
            $stmt = $pdo->prepare("
                SELECT p.id, p.id_order, p.time, p.id_user, p.id_invoice, p.crypto_currency, p.price,
                       p.at_updated, p.crypto_check_count
                FROM Payment_report p
                WHERE {$this->aliasedWindow} AND p.payment_Status = 'paid'
                  AND p.Payment_Method = 'arze digital offline'
                  AND NOT EXISTS (SELECT 1 FROM payment_fulfillment f WHERE f.id_order=p.id_order)
                  AND p.id_invoice LIKE 'getconfigafterpay|%'
                  AND (p.dec_not_confirmed IS NULL OR (p.dec_not_confirmed NOT LIKE '%auto-refund%' AND p.dec_not_confirmed NOT LIKE '%service-created%'))
                  AND p.at_updated >= DATE_SUB(NOW(), INTERVAL 5 MINUTE)
                  AND COALESCE(p.crypto_check_count, 0) < 5
                ORDER BY p.at_updated ASC
                LIMIT 5
            ");
            $stmt->execute();
            $list = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (empty($list)) {
                return;
            }
            $this->log('INFO', 'retry pass: found stuck service-creation invoices', ['count' => count($list)]);
            foreach ($list as $row) {
                if (CronRuntime::rx_cron_time_up()) {
                    break;
                }
                if (!PaymentPolicy::cronPaymentAllowed($row)) {
                    continue;
                }
                $this->retryOne($row);
            }
        } catch (Throwable $e) {
            $this->log('ERROR', 'retry pass failed', ['error' => $e->getMessage()]);
        }
    }

    private function lockLegacyPaid(PDO $pdo, array $row): ?array
    {
        $order = (string) $row['id_order'];
        $payment = Store::lockPayment($pdo, $order);
        if ($payment === null || !Store::sameReport($payment, $row) || $payment['time'] !== $row['time']
            || $payment['at_updated'] !== $row['at_updated'] || $payment['Payment_Method'] !== 'arze digital offline'
            || $payment['payment_Status'] !== 'paid' || (int) $payment['direct_payment_done'] !== 0
            || !PaymentPolicy::cronPaymentAllowed($payment) || Store::lockRecord($pdo, $order) !== null) {
            return null;
        }
        $note = (string) $payment['dec_not_confirmed'];
        return str_contains($note, 'auto-refund') || str_contains($note, 'service-created') ? null : $payment;
    }

    private function retryOne(array $row): void
    {
        $pdo = $this->pdo;
        $orderId = (string) $row['id_order'];
        $userId = (string) $row['id_user'];
        $before = $this->purchaseInvoice($row);
        if ($before === null || strtolower((string) $before['Status']) !== 'unpaid' || !empty($before['uuid'])) {
            return;
        }
        $tryNow = (int) ($row['crypto_check_count'] ?? 0) + 1;
        $this->log('INFO', 'retry stuck service creation', ['order' => $orderId, 'user' => $userId, 'try' => $tryNow,
            'invoice' => $before['id_invoice']]);

        try {
            $bumped = Store::installedTx($pdo, function (PDO $pdo) use ($row): bool {
                $current = $this->lockLegacyPaid($pdo, $row);
                if ($current === null || (int) $current['crypto_check_count'] >= 5) {
                    return false;
                }
                $bump = $pdo->prepare("UPDATE Payment_report SET crypto_check_count = COALESCE(crypto_check_count,0)+1 WHERE id = ?");
                return $bump->execute([$current['id']]) && $bump->rowCount() === 1;
            }, false, true, ['price', 'time', 'payment_method', 'crypto_check_count']);
            if (!$bumped) {
                return;
            }
        } catch (Throwable $e) {
            return;
        }

        $this->runDirectPayment($orderId, 'retry ');

        try {
            $after = $this->purchaseInvoice($row);
            if ($after && (string) $after['id_invoice'] === (string) $before['id_invoice']
                && strtolower((string) $after['Status']) === 'unpaid' && !empty($after['uuid'])) {
                $this->activateInvoiceFallback($row, $orderId);
            }
        } catch (Throwable $e) {
            $this->log('ERROR', 'retry post-check failed', [
                'order' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function fetchPending(): ?array
    {
        if (!Schema::verifyInstalled($this->pdo, true)) {
            return null;
        }
        $mode = $this->hashModeSql();
        try {
            $stmt = $this->pdo->prepare(
                "SELECT *
                   FROM Payment_report
                  WHERE payment_Status = 'AwaitingHash'
                    AND crypto_currency IS NOT NULL
                    AND Payment_Method='arze digital offline' AND $mode
                    AND crypto_tx_hash IS NOT NULL
                    AND crypto_tx_hash <> ''
                    AND crypto_hash_at BETWEEN :deadline AND :now
                  ORDER BY COALESCE(at_updated, '1970-01-01 00:00:00') ASC, crypto_hash_at ASC
                  LIMIT :limit"
            );
            $now = time();
            $stmt->bindValue(':deadline', $now - ManualCrypto::HASH_TTL, PDO::PARAM_INT);
            $stmt->bindValue(':now', $now, PDO::PARAM_INT);
            $stmt->bindValue(':limit', self::BATCH_SIZE, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            if (!empty($rows)) {
                $this->log('INFO', 'pending rows fetched', ['count' => count($rows)]);
            }
            return $rows;
        } catch (Throwable $e) {
            $this->log('ERROR', 'select pending failed', ['error' => $e->getMessage()]);
            return null;
        }
    }

    public function processPending(array $rows): void
    {
        foreach ($rows as $row) {
            if (CronRuntime::rx_cron_time_up() || !Schema::verifyInstalled($this->pdo, true)) {
                break;
            }
            if (!PaymentPolicy::cronPaymentAllowed($row)) {
                continue;
            }
            $this->verifyAndSettle($row);
        }
        if (!empty($rows)) {
            $this->log('INFO', 'cron run complete', ['processed' => count($rows)]);
        }
    }

    private function verifyAndSettle(array $row): void
    {
        $pdo = $this->pdo;
        $orderId = (string) $row['id_order'];
        $currency = (string) $row['crypto_currency'];
        $this->log('INFO', 'processing invoice', [
            'order'    => $orderId,
            'currency' => $currency,
            'hash'     => substr((string) ($row['crypto_tx_hash'] ?? ''), 0, 16) . '…',
            'amount'   => $row['crypto_amount'] ?? null,
            'try'      => (int) ($row['crypto_check_count'] ?? 0) + 1,
        ]);

        $result = CryptoQuotes::cryptoCheckPayment($row);
        $this->logVerification($orderId, $result);
        $result = $this->rejectIfBeforeInvoice($row, $result, $orderId);

        if (!is_array($result) || empty($result['ok'])) {
            $this->handleFailedVerification($row, $result, $orderId);
            return;
        }

        if (!self::recordVerifiedPayment($this->pdo, $row, $result)) {
            $verified = ManualCrypto::crypto_lookup_verified_hash((string) $row['crypto_tx_hash']);
            if ($verified && $verified['order_id'] !== $orderId) {
                $this->handleFailedVerification($row, ['reason' => 'hash-already-used'], $orderId);
            }
            return;
        }
        $this->log('INFO', 'calling DirectPayment', ['order' => $orderId]);
        $this->deliverVerified($row, $result);
    }

    private function logVerification(string $orderId, $result): void
    {
        $reason = is_array($result) ? (string) ($result['reason'] ?? 'unknown') : 'no-result';
        $verified = is_array($result) && !empty($result['ok']);
        $entry = [
            'order' => $orderId,
            'ok' => $verified,
            'reason' => $reason,
        ];
        if ($verified) {
            $entry['amount'] = $result['detail']['amount'] ?? null;
            $entry['tx_timestamp'] = $result['detail']['tx_timestamp'] ?? null;
        } elseif ($reason === 'amount-mismatch') {
            $entry['observed'] = $result['detail']['observed'] ?? null;
            $entry['expected'] = $result['detail']['want'] ?? null;
        }
        $this->log('INFO', 'verify result', $entry);
    }

    private function rejectIfBeforeInvoice(array $row, $result, string $orderId)
    {
        if (!(is_array($result) && !empty($result['ok']))) {
            return $result;
        }
        $txTimestamp = isset($result['detail']['tx_timestamp']) ? (int) $result['detail']['tx_timestamp'] : 0;
        $createdAt = PaymentPolicy::paymentCreatedAt((string) ($row['time'] ?? '')) ?? 0;
        $strictTiming = in_array($row['crypto_currency'], ['TRX', 'USDT_BEP20'], true);
        if ($strictTiming && ($txTimestamp <= 0 || $createdAt <= 0 || $txTimestamp > time() + 30)) {
            return ['ok' => false, 'reason' => 'api-unreachable'];
        }
        if ($strictTiming && ($row['crypto_verification_mode'] ?? null) === 'automated' && $txTimestamp > $createdAt + 1800) {
            return ['ok' => false, 'reason' => 'tx-after-invoice'];
        }
        if ($txTimestamp > 0 && $createdAt > 0) {
            $earliestAllowed = $createdAt - ($strictTiming ? 0 : 120);
            if ($txTimestamp < $earliestAllowed) {
                $this->log('WARN', 'transaction predates invoice', [
                    'order' => $orderId,
                    'tx_timestamp' => $txTimestamp,
                    'invoice_created_at' => $createdAt,
                    'diff_sec' => $createdAt - $txTimestamp,
                ]);
                return [
                    'ok' => false,
                    'reason' => 'tx-before-invoice',
                    'detail' => [
                        'tx_timestamp' => $txTimestamp,
                        'invoice_created_at' => $createdAt,
                        'diff_sec' => $createdAt - $txTimestamp,
                    ],
                ];
            }
        }
        return $result;
    }

    private function handleFailedVerification(array $row, $result, string $orderId): void
    {
        $pdo = $this->pdo;
        $reason = is_array($result) ? (string) ($result['reason'] ?? 'unknown') : 'no-result';
        $terminal = in_array($reason, self::TERMINAL_REASONS, true);
        try {
            $updated = Store::installedTx($pdo, static function (PDO $pdo) use ($row, $result, $orderId, $reason, $terminal): bool {
                $current = Store::lockPayment($pdo, $orderId);
                if ($current === null || !Store::sameReport($current, $row)
                    || $current['Payment_Method'] !== 'arze digital offline' || ManualCrypto::crypto_invoice_is_manual($current)
                    || (int) $current['direct_payment_done'] !== 0 || !PaymentPolicy::cronPaymentAllowed($current)
                    || Store::lockRecord($pdo, $orderId) !== null) {
                    return false;
                }
                $update = $pdo->prepare("UPDATE Payment_report SET crypto_last_error=?, at_updated=?,
                    crypto_check_count=COALESCE(crypto_check_count,0)+?, payment_Status=?,
                    crypto_tx_hash=CASE WHEN ?=1 THEN NULL ELSE crypto_tx_hash END
                    WHERE id=? AND payment_Status='AwaitingHash' AND BINARY crypto_tx_hash=? AND crypto_hash_at=?");
                $release = $terminal && in_array($reason, ['wrong-recipient','amount-mismatch','no-matching-bep20-transfer',
                    'not-trx-transfer','tx-before-invoice','tx-after-invoice','tx-failed'], true);
                $result = is_array($result) ? $result : ['reason' => $reason];
                if ($release) {
                    $result['submitted_hash'] = (string) $row['crypto_tx_hash'];
                }
                return $update->execute([json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                    date('Y/m/d H:i:s'), $reason === 'api-unreachable' ? 0 : 1, $terminal ? 'reject' : 'AwaitingHash',
                    (int) $release, $current['id'], $row['crypto_tx_hash'], $row['crypto_hash_at']]) && $update->rowCount() === 1;
            }, false, true, ['price', 'time', 'payment_method', 'crypto_last_error', 'crypto_check_count', 'crypto_tx_hash', 'crypto_hash_at']);
            if ($terminal && $updated) {
                $this->forgetStatusCache($row);
                $faReason = self::REJECT_REASONS_FA[$reason] ?? $reason;
                $this->tell(
                    (string) $row['id_user'],
                    "❌ پرداخت کریپتویی شما تایید نشد.\n\n"
                    . "🛒 کد فاکتور: <code>{$orderId}</code>\n"
                    . "📝 دلیل: " . htmlspecialchars($faReason) . "\n\n"
                    . "در صورت اعتراض با پشتیبانی در ارتباط باشید."
                );
                $this->notifyAdminOfRejection($row, $orderId, $faReason);
            }
        } catch (Throwable $e) {
        }
    }

    private function notifyAdminOfRejection(array $row, string $orderId, string $faReason): void
    {
        try {
            $explorerUrl = $this->explorerUrl((string) ($row['crypto_currency'] ?? ''), (string) ($row['crypto_tx_hash'] ?? ''));
            $dupWarn = '';
            $existing = ManualCrypto::crypto_lookup_verified_hash((string) ($row['crypto_tx_hash'] ?? ''));
            if (is_array($existing) && (string) ($existing['order_id'] ?? '') !== $orderId) {
                $dupWarn = "\n\n⚠️ <b>این هش قبلاً تایید شده</b>\n"
                    . "<blockquote>🛒 فاکتور قبلی: <code>" . htmlspecialchars((string) $existing['order_id']) . "</code></blockquote>\n"
                    . "<blockquote>👤 کاربر قبلی: <code>" . htmlspecialchars((string) ($existing['user_id'] ?? '-')) . "</code></blockquote>";
            }
            $caption = "❌ <b>هش کریپتو توسط ربات تایید نشد</b>\n\n"
                . "<blockquote>🛒 کد فاکتور: <code>{$orderId}</code></blockquote>\n"
                . "<blockquote>👤 کاربر: <code>" . htmlspecialchars((string) ($row['id_user'] ?? '-')) . "</code></blockquote>\n"
                . "<blockquote>💎 ارز: " . htmlspecialchars((string) ($row['crypto_currency'] ?? '-')) . "</blockquote>\n"
                . "<blockquote>🪙 مقدار ادعاشده: <code>" . htmlspecialchars((string) ($row['crypto_amount'] ?? '-')) . "</code></blockquote>\n"
                . "<blockquote>💸 معادل تومانی: " . number_format((int) ($row['price'] ?? 0)) . " تومان</blockquote>\n"
                . "<blockquote>🔗 هش: <code>" . htmlspecialchars((string) ($row['crypto_tx_hash'] ?? '-')) . "</code></blockquote>\n"
                . "<blockquote>📝 دلیل عدم تایید: " . htmlspecialchars($faReason) . "</blockquote>\n"
                . "<blockquote>🔍 <a href=\"" . htmlspecialchars($explorerUrl, ENT_QUOTES) . "\">مشاهده در بلاکچین</a></blockquote>"
                . $dupWarn
                . "\n\n💡 اگر کاربر درخواست بررسی دستی بده، اعلان جدید با دکمه‌های اقدام به پی‌وی شما ارسال می‌شود.";

            $settingsRow = Db::select('setting', '*');
            $channelReport = is_array($settingsRow) ? (string) ($settingsRow['Channel_Report'] ?? '') : '';
            $threadRow = Db::select('topicid', 'idreport', 'report', 'paymentreport', 'select');
            $threadId = is_array($threadRow) ? (string) ($threadRow['idreport'] ?? '') : '';
            $GLOBALS['threadId'] = $threadId;
            if ($channelReport !== '' && function_exists('telegram')) {
                $payload = [
                    'chat_id' => $channelReport,
                    'text' => $caption,
                    'parse_mode' => 'HTML',
                ];
                if ($threadId !== '') {
                    $payload['message_thread_id'] = $threadId;
                }
                @telegram('sendmessage', $payload);
            }
        } catch (Throwable $e) {
            $this->log('ERROR', 'admin notify on reject failed', ['order' => $orderId, 'error' => $e->getMessage()]);
        }
    }

    public static function recordVerifiedPayment(PDO $pdo, array $checked, array $result): bool
    {
        if (empty($result['ok'])) {
            return false;
        }
        $order = (string) $checked['id_order'];
        $beforePaid = static function (PDO $pdo, array $current) use ($checked, $result, $order): bool {
            $now = time();
            if (!Store::sameReport($current, $checked) || $current['Payment_Method'] !== 'arze digital offline'
                || $current['payment_Status'] !== 'AwaitingHash' || ManualCrypto::crypto_invoice_is_manual($current)
                || (int) $current['crypto_hash_at'] < $now - ManualCrypto::HASH_TTL || (int) $current['crypto_hash_at'] > $now) {
                return false;
            }
            foreach (['time', 'crypto_currency', 'crypto_wallet_to', 'crypto_amount', 'crypto_tx_hash', 'crypto_hash_at'] as $field) {
                if ((string) $current[$field] !== (string) $checked[$field]) {
                    return false;
                }
            }
            $current['crypto_sender_address'] = trim((string) ($result['detail']['sender'] ?? ''));
            if (!ManualCrypto::crypto_record_verified_hash($order, 'auto_cron', $pdo, $current)) {
                return false;
            }
            $update = $pdo->prepare('UPDATE Payment_report SET at_updated=?,crypto_sender_address=?,crypto_last_error=NULL WHERE id=?');
            return $update->execute([date('Y/m/d H:i:s'), $current['crypto_sender_address'] ?: null, $current['id']]);
        };
        $confirmed = Confirmation::recordPaid($pdo, $pdo, $order, $beforePaid, [
            'at_updated', 'price', 'time', 'payment_method', 'crypto_currency', 'crypto_wallet_to', 'crypto_amount',
            'crypto_tx_hash', 'crypto_hash_at', 'crypto_sender_address', 'crypto_last_error',
        ]);
        if (($confirmed['reason'] ?? '') === 'db_error') {
            error_log('[cryptocheck] Atomic confirmation failed');
        }
        return $confirmed['ok'];
    }

    private function deliverVerified(array $row, array $result): void
    {
        $order = (string) $row['id_order'];
        $this->forgetStatusCache($row);
        [, $delivered] = Confirmation::attemptDelivery($order, $row, (int) ($row['direct_payment_done'] ?? 0) === 1);
        $this->forgetStatusCache($row);
        if ($delivered) {
            $this->creditCashbackAndReport($row, $result, $order, $row['crypto_currency']);
        }
    }

    public function recoverVerified(): void
    {
        if (!Schema::verifyInstalled($this->pdo)) {
            return;
        }
        try {
            $rows = $this->pdo->query("SELECT p.*, f.state AS fulfillment_state, f.attempt_count AS fulfillment_attempts
                FROM Payment_report p
                INNER JOIN payment_fulfillment f ON f.id_order=CONVERT(p.id_order USING utf8mb4) COLLATE utf8mb4_unicode_ci
                    AND BINARY f.id_order=BINARY p.id_order
                WHERE p.Payment_Method='arze digital offline' AND p.payment_Status IN ('paid','processing','reconciling')
                    AND COALESCE(p.direct_payment_done,0)=0
                    AND f.state IN ('claimed','applying','reconciling','released','manual_review')
                    AND COALESCE(f.lease_expires_at,0)<=UNIX_TIMESTAMP() AND f.updated_at<UNIX_TIMESTAMP()-60
                    AND EXISTS (
                        SELECT 1 FROM crypto_verified_hashes h
                        WHERE h.order_id=CONVERT(p.id_order USING utf8mb4) COLLATE utf8mb4_unicode_ci
                            AND BINARY h.order_id=BINARY p.id_order AND h.verification_source='auto_cron'
                            AND (BINARY h.tx_hash=BINARY p.crypto_tx_hash
                                OR (p.crypto_tx_hash REGEXP '^(0x)?[0-9a-fA-F]{64}$'
                                    AND BINARY h.tx_hash=BINARY LOWER(RIGHT(p.crypto_tx_hash,64))))
                    )
                ORDER BY f.updated_at, f.id LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $this->log('ERROR', 'verified recovery select failed', ['error' => $e->getMessage()]);
            return;
        }
        foreach ($rows as $row) {
            if (CronRuntime::rx_cron_time_up()) {
                break;
            }
            if ($row['fulfillment_state'] === 'manual_review' || (int) $row['fulfillment_attempts'] >= RX_PF_MAX_ATTEMPTS) {
                $this->reviewVerifiedDelivery($row);
            } else {
                $this->deliverVerified($row, ['detail' => ['amount' => $row['crypto_amount']]]);
            }
        }
    }

    private function reviewVerifiedDelivery(array $row): void
    {
        $order = (string) $row['id_order'];
        $pdo = $this->pdo;
        try {
            $reason = Store::installedTx($pdo, static function (PDO $pdo) use ($order, $row): ?string {
                $payment = Store::lockPayment($pdo, $order);
                $record = Store::lockRecord($pdo, $order);
                $now = time();
                if (!$payment || !Store::sameReport($payment, $row) || !Store::recordMatchesPayment($record, $payment)
                    || $payment['Payment_Method'] !== 'arze digital offline'
                    || $payment['crypto_tx_hash'] !== $row['crypto_tx_hash'] || (int) $payment['direct_payment_done'] !== 0
                    || !in_array($payment['payment_Status'], self::VERIFIED_STATUSES, true)
                    || !$record || !in_array($record['state'], self::RECOVERABLE_STATES, true)
                    || (int) $record['lease_expires_at'] > $now || (int) $record['updated_at'] >= $now - 60
                    || ($record['state'] !== 'manual_review' && (int) $record['attempt_count'] < RX_PF_MAX_ATTEMPTS)) {
                    return null;
                }
                $reason = trim((string) $record['last_error']) ?: 'crypto_delivery_attempts_exhausted';
                $pdo->prepare("UPDATE payment_fulfillment SET state='manual_review', processing_token=NULL,
                    lease_expires_at=NULL, last_error=?, updated_at=? WHERE id_order=?")->execute([$reason, $now, $order]);
                if (Store::setPaymentStatus($pdo, $order, 'manual_review', self::VERIFIED_STATUSES) !== 1) {
                    throw new RuntimeException('crypto_manual_review_not_saved');
                }
                return $reason;
            }, null, false, ['price', 'payment_method', 'crypto_tx_hash']);
        } catch (Throwable $e) {
            $this->log('ERROR', 'verified recovery review failed', ['order' => $order, 'error' => $e->getMessage()]);
            return;
        }
        if ($reason !== null) {
            Store::clearCache();
            $this->forgetStatusCache($row);
            PaymentPolicy::log('PAYMENT_FULFILLMENT_MANUAL_REVIEW', $reason, ['id_order' => $order]);
            Settlement::alertAdmin($order, $reason);
            $this->tell($row['id_user'], "پرداخت شما روی شبکه تأیید شده است و تکمیل سفارش نیاز به بررسی پشتیبانی دارد.\n\n"
                . 'کد فاکتور: <code>' . htmlspecialchars($order, ENT_QUOTES, 'UTF-8') . '</code>');
        }
    }

    private function runDirectPayment(string $orderId, string $labelPrefix): void
    {
        @set_time_limit(90);
        $started = microtime(true);
        try {
            if (method_exists(GatewayRuntime::class, 'DirectPayment')) {
                GatewayRuntime::DirectPayment($orderId, $this->imagePath);
                $this->log('OK', $labelPrefix . 'DirectPayment finished', ['order' => $orderId, 'ms' => round((microtime(true) - $started) * 1000)]);
            } else {
                $this->log('WARN', $labelPrefix . 'DirectPayment not defined', ['order' => $orderId]);
            }
        } catch (Throwable $e) {
            $context = [
                'order' => $orderId,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ];
            if ($labelPrefix === '') {
                $context['class'] = get_class($e);
            }
            $context['duration_ms'] = round((microtime(true) - $started) * 1000);
            $this->log('ERROR', $labelPrefix . 'DirectPayment threw', $context);
        }
    }

    private function purchaseInvoice(array $payment): ?array
    {
        $operation = (string) ($payment['id_invoice'] ?? '');
        $prefix = 'getconfigafterpay|';
        if (!str_starts_with($operation, $prefix)) {
            return null;
        }
        $username = substr($operation, strlen($prefix));
        $owner = (string) ($payment['id_user'] ?? '');
        if ($owner === '' || $username === '') {
            return null;
        }
        $checkout = $this->pdo->prepare("SELECT meta FROM checkout_order WHERE id_user = ? AND BINARY op_key = ?
            AND (payment_order_id = ? OR settle_order_id = ?) ORDER BY id DESC LIMIT 1");
        $order = (string) ($payment['id_order'] ?? '');
        $checkout->execute([$owner, $operation, $order, $order]);
        $metadata = json_decode((string) $checkout->fetchColumn(), true);
        $invoice = $metadata['invoice_id'] ?? null;
        $sql = 'SELECT id_invoice, username, Status, uuid, time_sell FROM invoice WHERE id_user = ? AND BINARY username = ?';
        $params = [$owner, $username];
        if (is_string($invoice) && $invoice !== '') {
            $sql .= ' AND BINARY id_invoice = ?';
            $params[] = $invoice;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 2');
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            return null;
        }
        if (!$invoice) {
            $time = \Faoxima\Services\Subscriptions\SubscriptionInvoice::paymentTime((string) ($payment['time'] ?? ''));
            if ($time === null || (int) $rows[0]['time_sell'] <= 0 || (int) $rows[0]['time_sell'] > $time) {
                return null;
            }
        }
        return $rows[0];
    }

    private function activateInvoiceFallback(array $row, string $orderId): void
    {
        try {
            $invoice = Store::installedTx($this->pdo, function (PDO $pdo) use ($row, $orderId): ?array {
                $payment = Store::lockPayment($pdo, $orderId);
                $record = Store::lockRecord($pdo, $orderId);
                if ($payment === null || !Store::sameReport($payment, $row) || (int) $payment['direct_payment_done'] !== 1
                    || !Store::recordMatchesPayment($record, $payment) || ($record !== null && $record['state'] !== 'completed')) {
                    return null;
                }
                $invoice = $this->purchaseInvoice($payment);
                if ($invoice === null || empty($invoice['uuid']) || $invoice['Status'] !== 'unpaid') {
                    return null;
                }
                $fix = $pdo->prepare("UPDATE invoice SET Status = 'active' WHERE id_invoice = ? AND id_user = ?
                    AND BINARY username = ? AND Status = 'unpaid' AND COALESCE(uuid, '') <> ''");
                return $fix->execute([$invoice['id_invoice'], $payment['id_user'], $invoice['username']])
                    && $fix->rowCount() === 1 ? $invoice : null;
            }, null, false, ['price', 'time']);
            if ($invoice !== null) {
                $username = $invoice['username'];
                \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoice['id_invoice']);
                $this->log('OK', 'invoice activated by fallback', [
                    'order'   => $orderId,
                    'invoice' => $invoice['id_invoice'],
                ]);
                $this->tell(
                    (string) $row['id_user'],
                    "✅ <b>پرداخت تایید شد و سرویس شما فعال است</b>\n\n"
                    . "🛒 کد فاکتور: <code>{$orderId}</code>\n"
                    . "👤 نام اشتراک: <code>" . htmlspecialchars($username) . "</code>\n\n"
                    . "ℹ️ اگر پیام تحویل کانفیگ را دریافت نکردید، از بخش «🛍 اشتراک‌های من» وارد سرویس شوید و کانفیگ را دریافت کنید.\n"
                    . "در صورت بروز مشکل با پشتیبانی در تماس باشید."
                );
            }
        } catch (Throwable $e) {
            $this->log('ERROR', 'invoice-state fallback failed', [
                'order' => $orderId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function creditCashbackAndReport(array $row, array $result, string $orderId, string $currency): void
    {
        try {
            $cashbackKey = 'cryptocheck_cashback_' . $currency;
            $percent = (float) ManualCrypto::crypto_pay_setting($cashbackKey, '0');
            $userStmt = $this->pdo->prepare("SELECT * FROM user WHERE id = :id LIMIT 1");
            $userStmt->execute([':id' => (string) $row['id_user']]);
            $user = $userStmt->fetch(PDO::FETCH_ASSOC) ?: ['id' => $row['id_user'], 'username' => '—', 'Balance' => 0];

            $bonus = $percent > 0 ? (int) floor(((float) $row['price'] * $percent) / 100.0) : 0;
            $credited = $bonus > 0 && Store::installedTx($this->pdo, static function (PDO $pdo) use ($row, $orderId, $user, $bonus, $cashbackKey): bool {
                $payment = Store::lockPayment($pdo, $orderId);
                return $payment !== null && Store::sameReport($payment, $row)
                    && Store::recordMatchesPayment(Store::lockRecord($pdo, $orderId), $payment)
                    && Credits::creditOnce($pdo, $orderId, $user['id'], $bonus, $cashbackKey, 'هدیه بازگشت وجه کریپتو') === 'credited';
            }, false, false, ['price']);
            if ($credited) {
                $this->tell(
                    (string) $user['id'],
                    "🎁 کاربر عزیز، مبلغ " . number_format($bonus) . " تومان به عنوان هدیه به حساب شما واریز شد."
                );
            }

            $explorerUrl = $this->explorerUrl($currency, (string) $row['crypto_tx_hash']);
            $verifiedAmount = isset($result['detail']['amount']) ? $result['detail']['amount'] : '—';
            $username = isset($user['username']) ? '@' . $user['username'] : '—';
            $GLOBALS['username'] = $username;

            $report = "💵 پرداخت کریپتو جدید (هش‌چکر)\n"
                . "<blockquote>- 👤 نام کاربری: {$username}</blockquote>\n"
                . "<blockquote>- 👤 آیدی عددی: {$user['id']}</blockquote>\n"
                . "<blockquote>- 💸 مبلغ تراکنش (تومان): " . number_format((int) $row['price']) . "</blockquote>\n"
                . "<blockquote>- 💎 ارز: " . htmlspecialchars($currency) . "</blockquote>\n"
                . "<blockquote>- 📥 مبلغ روی شبکه: " . htmlspecialchars((string) $verifiedAmount) . "</blockquote>\n"
                . "<blockquote>- 🔗 <a href=\"" . htmlspecialchars($explorerUrl, ENT_QUOTES) . "\">لینک تراکنش</a></blockquote>\n"
                . "<blockquote>- 🛒 کد فاکتور: <code>{$orderId}</code></blockquote>\n"
                . "<blockquote>- 💳 روش پرداخت: ارز آفلاین (تایید خودکار)</blockquote>";

            if (!empty($this->setting['Channel_Report']) && function_exists('telegram')) {
                $payload = [
                    'chat_id' => $this->setting['Channel_Report'],
                    'text'    => $report,
                    'parse_mode' => 'HTML',
                ];
                if (!empty($this->reportThread)) {
                    $payload['message_thread_id'] = $this->reportThread;
                }
                telegram('sendmessage', $payload);
            }
        } catch (Throwable $e) {
            $this->log('ERROR', 'post-paid handling threw', ['order' => $orderId, 'error' => $e->getMessage(), 'trace' => $e->getTraceAsString()]);
        }
    }

    private function explorerUrl(string $currency, string $hash): string
    {
        return is_callable([CryptoQuotes::class, 'cryptoExplorerUrl'])
            ? CryptoQuotes::cryptoExplorerUrl($currency, $hash)
            : $hash;
    }

    private function forgetStatusCache(array $row): void
    {
        if (isset($row['id_user'])) {
            RedisCache::rx_redis_del(RedisCache::rx_payment_status_cache_key($row['id_order'], $row['id_user']));
        }
    }

    private function deleteInvoiceMessage(array $row): void
    {
        $messageId = isset($row['message_id']) ? (int) $row['message_id'] : 0;
        if ($messageId > 0 && function_exists('deletemessage')) {
            @deletemessage($row['id_user'], $messageId);
        }
    }

    private function tell($userId, string $text): void
    {
        if (function_exists('sendmessage')) {
            @sendmessage($userId, $text, null, 'HTML');
        }
    }

    private function log(string $level, string $message, array $context = []): void
    {
        if ($level !== 'ERROR') {
            return;
        }
        $line = '[' . date('Y-m-d H:i:s') . '] [' . $level . '] ' . $message;
        if (!empty($context)) {
            $line .= ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        @file_put_contents($this->logFile, $line . PHP_EOL, FILE_APPEND);
        error_log('[cryptocheck] ' . $message . (empty($context) ? '' : ' ' . json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)));
    }
}
