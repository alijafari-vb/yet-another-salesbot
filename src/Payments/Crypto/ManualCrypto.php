<?php

namespace Faoxima\Payments\Crypto;

use Faoxima\Core\Database\PdoQueries;
use Faoxima\Payments\Fulfillment\PaymentPolicy;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use Throwable;

final class ManualCrypto
{
    public const METHOD = 'arze digital offline';
    public const INVOICE_TTL = 14400;
    public const HASH_TTL = 1800;
    public static function crypto_supported_currencies(): array
    {
        return [
            'TRX'        => ['network' => 'TRON', 'decimals' => 6, 'label' => 'ترون (TRX)',           'fa_short' => 'ترون'],
            'TON'        => ['network' => 'TON',  'decimals' => 9, 'label' => 'تون (TON)',            'fa_short' => 'تون'],
            'USDT_TRC20' => ['network' => 'TRON', 'decimals' => 6, 'label' => 'تتر روی شبکه ترون',     'fa_short' => 'تتر-ترون'],
            'USDT_TON'   => ['network' => 'TON',  'decimals' => 6, 'label' => 'تتر روی شبکه تون',      'fa_short' => 'تتر-تون'],
            Bep20Hash::CURRENCY => ['network' => 'BEP20', 'decimals' => 6, 'label' => 'تتر روی BNB Smart Chain (BEP20)', 'fa_short' => 'تتر BEP20'],
        ];
    }

    public static function crypto_invoice_is_manual(array $invoice): bool
    {
        $mode = $invoice['crypto_verification_mode'] ?? null;
        if (in_array($mode, ['manual', 'automated'], true)) {
            return $mode === 'manual';
        }
        $currency = $invoice['crypto_currency'] ?? '';
        return $currency === Bep20Hash::CURRENCY || !isset(self::crypto_supported_currencies()[$currency]);
    }

    public static function crypto_has_mode_column(PDO $pdo): bool
    {
        return \Faoxima\Core\Database\Db::rxTableColumnPresent($pdo, 'Payment_report', 'crypto_verification_mode');
    }

    public static function crypto_pay_setting(string $name, string $default = ''): string
    {
        $row = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::select('PaySetting', 'ValuePay', 'NamePay', $name, 'select') : null;
        if (is_array($row) && isset($row['ValuePay'])) {
            $v = trim((string) $row['ValuePay']);
            if ($v !== '') return $v;
        }
        return $default;
    }

    public static function crypto_extract_hash($input): ?string
    {
        if (!is_string($input)) return null;
        $input = trim($input);
        if ($input === '') return null;

        $input = preg_replace('/\s+/u', ' ', $input);
        $input = str_replace(["\xE2\x80\x8B", "\xE2\x80\x8C", "\xE2\x80\x8D", "\xEF\xBB\xBF"], '', (string) $input);
        $input = trim((string) $input);


        if (preg_match('~[a-z0-9.-]+\.[a-z]{2,}[^\s]*?/(?:tx|transaction|transactions|events)/(0x[0-9a-fA-F]{64}|[0-9a-fA-F]{64})~i', $input, $m)) {
            return strtolower($m[1]);
        }


        if (preg_match('/\b0x[0-9a-f]{64}\b/i', $input, $m)) {
            return strtolower($m[0]);
        }


        if (preg_match('/\b[0-9a-fA-F]{64}\b/', $input, $m)) {
            return strtolower($m[0]);
        }


        if (preg_match('~[a-z0-9.-]+\.[a-z]{2,}[^\s]*?/(?:tx|transaction|transactions|events)/([A-Za-z0-9_\-+/=]{40,44}=?)~i', $input, $m)) {
            return $m[1];
        }
        if (preg_match('~/(?:tx|transaction|transactions|events)/([A-Za-z0-9_\-+/=]{40,44}=?)(?:[/?#]|$)~', $input, $m)) {
            return $m[1];
        }


        if (preg_match('/^[A-Za-z0-9_\-+\/]{40,44}=?$/', $input) && !preg_match('/^0x[0-9a-fA-F]{40}$/i', $input)) {
            return $input;
        }

        return null;
    }

    public static function crypto_active_wallet(string $currency): ?array
    {
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return null;
        try {
            $stmt = $pdo->prepare("SELECT * FROM crypto_wallets WHERE currency = :c AND enabled = 1 LIMIT 1");
            $stmt->execute([':c' => $currency]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) return null;
            $row['wallet_address'] = trim((string) ($row['wallet_address'] ?? ''));
            return self::crypto_wallet_usable($row) ? $row : null;
        } catch (Throwable $e) {
            error_log('[crypto] active_wallet: ' . $e->getMessage());
            return null;
        }
    }

    public static function crypto_active_wallets(?PDO $pdo = null): array
    {
        $pdo ??= \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return [];
        try {
            $stmt = $pdo->query("SELECT currency, network, wallet_address, label, verification_mode
                                   FROM crypto_wallets
                                  WHERE enabled = 1 AND TRIM(wallet_address) <> ''
                                  ORDER BY id ASC");
            return array_values(array_filter($stmt->fetchAll(PDO::FETCH_ASSOC), [self::class, 'crypto_wallet_usable']));
        } catch (Throwable $e) {
            error_log('[crypto] active wallet list: ' . $e::class . ' ' . $e->getCode());
            return [];
        }
    }

    public static function crypto_wallet_usable(array $wallet): bool
    {
        $address = trim($wallet['wallet_address']);
        if ($address === '') {
            return false;
        }
        $code = $wallet['currency'];
        $network = self::crypto_supported_currencies()[$code]['network'] ?? null;
        if ($network !== null) {
            return self::crypto_validate_address($address, $network);
        }
        return $wallet['verification_mode'] === 'manual'
            && ($code !== 'USDT_BEP20' || self::crypto_validate_address($address, 'BEP20'));
    }

    public static function crypto_payment_enabled(?string $setting = null): bool
    {
        return trim($setting ?? self::crypto_pay_setting('digistatus')) === 'ondigi';
    }

    public static function crypto_payment_label(?string $custom): string
    {
        $custom = trim((string) $custom);
        return in_array($custom, ['', '💵 واریز رمزارز ترون', 'پرداخت با ترون'], true) ? '🪙 واریز مستقیم رمزارز' : $custom;
    }

    public static function crypto_payment_limits(?array $wallet = null): array
    {
        $minimum = max(0, (int) self::crypto_pay_setting('minbalancedigitaltron'), (int) ($wallet['min_irt'] ?? 0));
        $ceiling = max(0, (int) self::crypto_pay_setting('maxbalancedigitaltron'));
        $walletCeiling = max(0, (int) ($wallet['max_irt'] ?? 0));
        return [$minimum, $ceiling > 0 && $walletCeiling > 0 ? min($ceiling, $walletCeiling) : max($ceiling, $walletCeiling)];
    }

    public static function crypto_recipient_memo(string $currency, string $address): string
    {
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!$pdo instanceof PDO) {
            return '';
        }
        $stmt = $pdo->prepare('SELECT wallet_address, wallet_memo FROM crypto_wallets WHERE currency = ? LIMIT 1');
        $stmt->execute([$currency]);
        $wallet = $stmt->fetch(PDO::FETCH_ASSOC);
        return $wallet && trim($wallet['wallet_address']) === $address ? trim((string) $wallet['wallet_memo']) : '';
    }

    public static function crypto_validate_address(string $address, string $network): bool
    {
        $address = trim($address);
        if ($network === 'TRON') {
            // Checksum-verified: a mistyped TRC20 address passes a shape regex but can never receive funds.
            return is_callable([\Faoxima\Payments\Gateways\Tronado\Client::class, 'isValidTronAddress']) && \Faoxima\Payments\Gateways\Tronado\Client::isValidTronAddress($address);
        }
        if ($network === 'TON') {
            if (preg_match('/\A(?:0|-1):[0-9a-fA-F]{64}\z/', $address) === 1) {
                return true;
            }
            if (preg_match('~\A[A-Za-z0-9+/_-]{48}\z~', $address) !== 1) {
                return false;
            }
            $decoded = base64_decode(strtr($address, '-_', '+/'), true);
            if (!is_string($decoded) || !in_array(ord($decoded[0]), [0x11, 0x51], true) || !in_array(ord($decoded[1]), [0, 255], true)) {
                return false;
            }
            // TON user-friendly addresses end with a CRC16-XMODEM of the first 34 bytes.
            $checksum = 0;
            foreach (unpack('C*', substr($decoded, 0, 34)) as $byte) {
                $checksum ^= $byte << 8;
                for ($bit = 0; $bit < 8; $bit++) {
                    $checksum = (($checksum << 1) ^ ($checksum & 0x8000 ? 0x1021 : 0)) & 0xffff;
                }
            }
            return hash_equals(pack('n', $checksum), substr($decoded, 34));
        }
        if ($network === 'BEP20') {
            return preg_match('/\A0x[0-9a-fA-F]{40}\z/', $address) === 1 && $address !== '0x' . str_repeat('0', 40);
        }
        return mb_strlen($address) >= 20 && mb_strlen($address) <= 200;
    }

    public static function crypto_save_wallet(string $currency, string $address): bool
    {
        $supported = self::crypto_supported_currencies();
        if (!isset($supported[$currency])) return false;
        $network = $supported[$currency]['network'];
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return false;
        try {
            $up = $pdo->prepare("INSERT INTO crypto_wallets (currency, network, wallet_address, label, enabled)
                                  VALUES (:c, :n, :a, :l, 1)
                                  ON DUPLICATE KEY UPDATE wallet_address = VALUES(wallet_address),
                                                          network        = VALUES(network),
                                                          enabled        = 1");
            $up->execute([
                ':c' => $currency,
                ':n' => $network,
                ':a' => $address,
                ':l' => $supported[$currency]['label'],
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] save_wallet: ' . $e->getMessage());
            return false;
        }
    }

    public static function crypto_manual_currencies(bool $includeDisabled = false): array
    {
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return [];
        try {
            $active = $includeDisabled ? '' : ' AND enabled = 1';
            $stmt = $pdo->query("SELECT currency, network, label FROM crypto_wallets
                                 WHERE verification_mode = 'manual'$active ORDER BY id ASC");
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            $out = [];
            foreach ($rows as $row) {
                $out[$row['currency']] = [
                    'network'   => $row['network'],
                    'decimals'  => 6,
                    'label'     => $row['label'] ?: $row['currency'],
                    'fa_short'  => $row['label'] ?: $row['currency'],
                ];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }

    public static function crypto_create_manual_wallet(string $currency, string $network, string $label, string $address): bool
    {
        $currency = strtoupper(trim($currency));
        $network  = trim($network);
        $label    = trim($label);
        if ($currency === '' || $network === '') return false;
        if (strpos($currency, 'USDT_') !== 0) return false;
        if (isset(self::crypto_supported_currencies()[$currency])) return false;
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return false;
        try {
            $up = $pdo->prepare("INSERT INTO crypto_wallets (currency, network, wallet_address, label, enabled, verification_mode)
                                  VALUES (:c, :n, :a, :l, 1, 'manual')
                                  ON DUPLICATE KEY UPDATE wallet_address = VALUES(wallet_address),
                                                          network        = VALUES(network),
                                                          label          = VALUES(label),
                                                          enabled        = 1,
                                                          verification_mode = 'manual'");
            $up->execute([
                ':c' => $currency,
                ':n' => $network,
                ':a' => $address,
                ':l' => $label !== '' ? $label : $currency,
            ]);
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] create_manual_wallet: ' . $e->getMessage());
            return false;
        }
    }

    public static function crypto_delete_wallet(string $currency): bool
    {
        $supported = self::crypto_supported_currencies();
        $manual = method_exists(\Faoxima\Payments\Crypto\ManualCrypto::class, 'crypto_manual_currencies') ? self::crypto_manual_currencies() : [];
        if (!isset($supported[$currency]) && !isset($manual[$currency])) return false;
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return false;
        try {
            $up = $pdo->prepare("UPDATE crypto_wallets
                                    SET wallet_address = '', wallet_memo = '', enabled = 0
                                  WHERE currency = :c");
            $up->execute([':c' => $currency]);
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] delete_wallet: ' . $e->getMessage());
            return false;
        }
    }

    public static function crypto_invoice_button_style(string $key): ?string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
            if ($pdo instanceof PDO) {
                try {
                    $stmt = $pdo->query("SELECT keyboard_styles_all FROM setting LIMIT 1");
                    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
                    if (is_array($row) && !empty($row['keyboard_styles_all'])) {
                        $all = json_decode((string) $row['keyboard_styles_all'], true);
                        if (is_array($all) && !empty($all['invoice_copy_buttons']) && is_array($all['invoice_copy_buttons'])) {
                            $cache = $all['invoice_copy_buttons'];
                        }
                    }
                } catch (Throwable $e) {  }
            }
        }
        $defaultsEnabled = !function_exists('rx_kb_use_defaults') || rx_kb_use_defaults();
        $style = $cache[$key] ?? null;
        if (($style === null || $style === '' || $style === 'default')
            && $defaultsEnabled
            && strpos($key, 'currency_pick_') === 0
            && isset($cache['currency_pick'])) {
            $style = $cache['currency_pick'];
        }
        if ($style === null || $style === '' || $style === 'default') return $defaultsEnabled ? null : 'none';
        return (string) $style;
    }

    public static function crypto_manual_action_style(string $key): ?string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
            if ($pdo instanceof PDO) {
                try {
                    $stmt = $pdo->query("SELECT keyboard_styles_all FROM setting LIMIT 1");
                    $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
                    if (is_array($row) && !empty($row['keyboard_styles_all'])) {
                        $all = json_decode((string) $row['keyboard_styles_all'], true);
                        if (is_array($all) && !empty($all['user_dynamic_lists']) && is_array($all['user_dynamic_lists'])) {
                            $cache = array_filter($all['user_dynamic_lists'], static function ($v) {
                                return $v !== 'default';
                            });
                        }
                    }
                } catch (Throwable $e) {  }
            }
            if (function_exists('rx_getKeyboardDefaultStyles') && (!function_exists('rx_kb_use_defaults') || rx_kb_use_defaults())) {
                $cache = $cache + rx_getKeyboardDefaultStyles('user_dynamic_lists');
            }
        }
        foreach ([$key, 'crypto_manual_actions'] as $candidate) {
            if (!empty($cache[$candidate]) && $cache[$candidate] !== 'default') {
                return (string) $cache[$candidate];
            }
        }
        return null;
    }

    public static function receiptVersion(array $payment): string
    {
        $fields = ['id', 'id_order', 'id_user', 'Payment_Method', 'source', 'payment_Status', 'price', 'time', 'id_invoice',
            'crypto_currency', 'crypto_amount', 'crypto_wallet_to', 'crypto_verification_mode', 'crypto_tx_hash',
            'crypto_hash_at', 'crypto_last_error', 'card_photo_file_id', 'dec_not_confirmed', 'direct_payment_done'];
        return hash('sha256', serialize(array_map(static fn ($key) => isset($payment[$key]) ? (string) $payment[$key] : null, $fields)));
    }

    public static function canReviewReceipt(array $payment, bool $reject = false): bool
    {
        $method = $payment['Payment_Method'] ?? '';
        if ((int) ($payment['direct_payment_done'] ?? 0) !== 0 || trim((string) ($payment['id_user'] ?? '')) === '') {
            return false;
        }
        if ($method === 'manual crypto recheck') {
            return $reject && ($payment['payment_Status'] ?? '') === 'ManualPending'
                && self::crypto_extract_hash((string) ($payment['crypto_tx_hash'] ?? '')) !== null;
        }
        if ($method !== self::METHOD || !self::crypto_invoice_is_manual($payment)) {
            return false;
        }
        if (($payment['source'] ?? '') === 'miniapp') {
            return self::miniAppContinuation($payment)['receipt_received'];
        }
        return in_array($payment['payment_Status'] ?? '', ['AwaitingHash', 'ManualPending', 'waiting', 'pending'], true)
            && self::crypto_extract_hash((string) ($payment['crypto_tx_hash'] ?? '')) !== null;
    }

    public static function receiptReviewer(PDO $pdo, string $actor, bool $lock = false): bool
    {
        $admin = (new PdoQueries($pdo))->fetchOne('SELECT id_admin, rule FROM admin WHERE id_admin = ? LIMIT 1' . ($lock ? ' FOR UPDATE' : ''), [$actor]);
        return $admin !== null && (string) $admin['id_admin'] === $actor && in_array($admin['rule'], ['administrator', 'Seller'], true);
    }

    private static function matchesReceiptReview(PDO $pdo, array $payment, string $actor, array $review, string $action): bool
    {
        if (($review['action'] ?? '') !== $action || !self::canReviewReceipt($payment, $action === 'reject')
            || !hash_equals(self::receiptVersion($payment), $review['version'])
            || !self::receiptReviewer($pdo, $actor, true) || Store::lockRecord($pdo, (string) $payment['id_order']) !== null
            || self::hasReceiptCredit($pdo, (string) $payment['id_order'])) {
            return false;
        }
        $draft = (new PdoQueries($pdo))->fetchOne('SELECT step, Processing_value_four FROM user WHERE id = ? FOR UPDATE', [$actor]);
        return $draft !== null && $draft['Processing_value_four'] === $review['draft']
            && ($review['step'] === null || $draft['step'] === $review['step']);
    }

    private static function hasReceiptCredit(PDO $pdo, string $order): bool
    {
        return (new PdoQueries($pdo))->fetchOne("SELECT 1 FROM wallet_ledger
            WHERE id_order = ? AND direction = 'credit' LIMIT 1 FOR UPDATE", [$order]) !== null;
    }

    private static function applyReceiptCredit(PDO $pdo, array $payment, int $amount): void
    {
        $user = (string) $payment['id_user'];
        $before = (new PdoQueries($pdo))->fetchOne('SELECT Balance FROM user WHERE id = ? FOR UPDATE', [$user]);
        $expected = $before === null ? null : (int) $before['Balance'] + $amount;
        if (!is_int($expected) || (int) (float) $amount !== $amount
            || \Faoxima\Wallet\Balance\Balances::incrementLocked($pdo, $user, $amount)->rowCount() !== 1
            || (int) \Faoxima\Wallet\Balance\Balances::read($pdo, $user) !== $expected
            || !\Faoxima\Wallet\Ledger\Ledger::record($pdo, $user, 'credit', $amount, 'topup_crypto', self::METHOD, (string) $payment['id_order'])) {
            throw new \RuntimeException('manual_receipt_wallet_settlement_failed');
        }
    }

    public static function rejectReceipt(PDO $pdo, string $order, string $actor, string $reason, array $review): ?array
    {
        try {
            $payment = Store::tx($pdo, static function () use ($pdo, $order, $actor, $reason, $review): ?array {
                $current = Store::lockPayment($pdo, $order);
                if ($current === null || (string) $current['id_order'] !== $order || !self::matchesReceiptReview($pdo, $current, $actor, $review, 'reject')) {
                    return null;
                }
                $stmt = $pdo->prepare("UPDATE Payment_report SET payment_Status='reject', dec_not_confirmed=?, at_updated=? WHERE id=?");
                $stmt->execute([$reason, date('Y/m/d H:i:s'), $current['id']]);
                return $stmt->rowCount() === 1 ? $current : null;
            });
            if ($payment !== null) {
                self::clearReceiptStatus($payment);
            }
            return $payment;
        } catch (Throwable $e) {
            error_log('[crypto] manual rejection: ' . $e->getMessage());
            return null;
        }
    }

    private static function clearReceiptStatus(array $payment): void
    {
        Store::clearCache(['Payment_report', 'user']);
        \Faoxima\Core\Cache\RedisCache::rx_redis_del(\Faoxima\Core\Cache\RedisCache::rx_payment_status_cache_key($payment['id_order'], $payment['id_user']));
    }

    public static function cm_apply_payment(string $orderId, int $finalIrr, $adminId, $adminUsername, array $setting, $paymentreports, $messageId, $callbackQueryId, string $textInline = '', ?array $review = null): bool
    {
        global $pdo;
        if (!($pdo instanceof PDO) || $finalIrr <= 0) {
            return false;
        }
        try {
            $payment = Store::tx($pdo, static function () use ($pdo, $orderId, $finalIrr, $adminId, $review): ?array {
                $current = Store::lockPayment($pdo, $orderId);
                if (!$current || (string) $current['id_order'] !== $orderId || $current['Payment_Method'] !== self::METHOD
                    || (int) $current['direct_payment_done'] !== 0
                    || ($review === null ? !in_array($current['payment_Status'], ['Unpaid', 'AwaitingHash', 'ManualPending', 'waiting', 'pending', 'reject', 'expire'], true)
                        : !self::matchesReceiptReview($pdo, $current, (string) $adminId, $review, 'approve'))) {
                    return null;
                }
                [$operation, $target] = \Faoxima\Orders\Checkout\Checkout::keyParts((string) ($current['id_invoice'] ?? ''));
                $isService = in_array($operation, \Faoxima\Orders\Checkout\Checkout::operations(), true);
                if ($isService && trim($target) === '') {
                    return null;
                }
                if (!$isService) {
                    // Pin the wallet and hash evidence tables before checking transaction support.
                    $pdo->query('SELECT 1 FROM user CROSS JOIN wallet_ledger CROSS JOIN crypto_verified_hashes LIMIT 0')->closeCursor();
                    $engines = $pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
                        AND TABLE_NAME IN ('Payment_report','user','wallet_ledger','crypto_verified_hashes')")->fetchAll(PDO::FETCH_COLUMN);
                    if (count($engines) !== 4 || array_diff($engines, ['InnoDB']) !== []
                        || ($review === null && self::hasReceiptCredit($pdo, $orderId))) {
                        return null;
                    }
                }
                $audit = json_decode((string) $current['crypto_last_error'], true);
                $proof = $current;
                $proof['crypto_tx_hash'] ??= $audit['submitted_hash'] ?? null;
                $proof['price'] = $finalIrr;
                if (!empty($proof['crypto_tx_hash']) && !self::crypto_record_verified_hash($orderId, 'manual_admin', $pdo, $proof)) {
                    return null;
                }
                if (!$isService) {
                    self::applyReceiptCredit($pdo, $current, $finalIrr);
                }
                $pdo->prepare("UPDATE Payment_report SET payment_Status='paid', price=? WHERE id=?")
                    ->execute([$finalIrr, $current['id']]);
                return $current;
            });
        } catch (Throwable $e) {
            error_log('[crypto] manual approval: ' . $e->getMessage());
            $payment = null;
        }
        if ($payment === null) {
            if ($callbackQueryId && function_exists('telegram')) {
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callbackQueryId, 'show_alert' => true,
                    'text' => 'تأیید انجام نشد. وضعیت فاکتور و سابقهٔ استفاده از هش را بررسی کنید.',
                ]);
            }
            return false;
        }
        self::clearReceiptStatus($payment);

        [$operation] = \Faoxima\Orders\Checkout\Checkout::keyParts((string) ($payment['id_invoice'] ?? ''));
        if (in_array($operation, \Faoxima\Orders\Checkout\Checkout::operations(), true)) {
            // پرداخت برای تکمیل یک عملیات معلق (خرید/تمدید/افزودن حجم-زمان) است — مثل مسیر خودکار
            // cronbot/cryptocheck.php، مبلغ به کیف پول اضافه نمی‌شود؛ DirectPayment() خودش عملیات را انجام می‌دهد.
            if (method_exists(\Faoxima\Payments\Gateways\GatewayRuntime::class, 'DirectPayment')) {
                \Faoxima\Payments\Gateways\GatewayRuntime::DirectPayment($orderId);
            }
            if (\Faoxima\Core\Database\Db::runtimeReady()) {
                \Faoxima\Core\Database\Db::update('Payment_report', 'at_updated', date('Y/m/d H:i:s'), 'id_order', $orderId);
            }
            if ($callbackQueryId && function_exists('telegram')) {
                telegram('answerCallbackQuery', [
                    'callback_query_id' => $callbackQueryId,
                    'text' => '✅ تایید شد.',
                    'cache_time' => 0,
                ]);
            }
            if ($messageId && function_exists('Editmessagetext')) {
                $doneNote = "\n\n━━━━━━━━━━━━\n✅ <b>تایید شده</b> (مبلغ: " . number_format($finalIrr) . " تومان)\n👨‍💼 توسط ادمین: <code>{$adminId}</code>\n⏰ " . date('Y/m/d H:i:s');
                @Editmessagetext($adminId, $messageId, $textInline . $doneNote, null);
            }
            if (!empty($setting['Channel_Report']) && function_exists('telegram')) {
                $payload = [
                    'chat_id' => $setting['Channel_Report'],
                    'text'    => "✅ بررسی دستی پرداخت کریپتو تایید شد\n\n"
                        . "🛒 کد پیگیری: <code>{$orderId}</code>\n"
                        . "👤 کاربر: <code>{$payment['id_user']}</code>\n"
                        . "💎 ارز: " . htmlspecialchars((string) ($payment['crypto_currency'] ?? '')) . "\n"
                        . "💵 مبلغ: " . number_format($finalIrr) . " تومان\n"
                        . "👨‍💼 ادمین تاییدکننده: <code>{$adminId}</code> (@{$adminUsername})",
                    'parse_mode' => 'HTML',
                ];
                if (!empty($paymentreports)) {
                    $payload['message_thread_id'] = $paymentreports;
                }
                telegram('sendmessage', $payload);
            }
            return true;
        }

        $userRow = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::select('user', '*', 'id', $payment['id_user'], 'select', ['cache' => false]) : null;
        $balanceRow = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::select('user', 'Balance', 'id', $payment['id_user'], 'select', ['cache' => false]) : null;
        $newBalance = is_array($balanceRow) ? (int) ($balanceRow['Balance'] ?? 0) : (int) ($userRow['Balance'] ?? 0);
        if (\Faoxima\Core\Database\Db::runtimeReady()) {
            \Faoxima\Core\Database\Db::update('Payment_report', 'at_updated', date('Y/m/d H:i:s'), 'id_order', $orderId);
        }

        $__cmDiscountCode = trim((string) ($payment['discount_code'] ?? ''));
        $__cmDiscountAlreadyConsumed = (string) ($payment['discount_consumed'] ?? '') === '1';
        if ($__cmDiscountCode !== '' && !$__cmDiscountAlreadyConsumed && class_exists('Faoxima\Orders\Discounts\DiscountRules') && is_array($userRow)) {
            \Faoxima\Core\Database\Db::update('Payment_report', 'discount_consumed', '1', 'id_order', $orderId);
            \Faoxima\Orders\Discounts\DiscountRules::markSellUsed(\Faoxima\Api\Runtime\Db::pdo(), $__cmDiscountCode, $userRow);
            \Faoxima\Orders\Discounts\DiscountRules::logOrderDiscount(\Faoxima\Api\Runtime\Db::pdo(), [
                'id_user' => $payment['id_user'],
                'code' => $__cmDiscountCode,
                'kind' => 'sell',
                'value_type' => null,
                'value_raw' => null,
                'price_before' => (float) ($payment['price_before_discount'] ?? 0),
                'discount_amount' => (float) ($payment['discount_amount'] ?? 0),
                'price_after' => $finalIrr,
                'section' => 'charge',
            ]);
        }
        $coinAmt = rtrim(rtrim(number_format((float) ($payment['crypto_amount'] ?? 0), 9, '.', ''), '0'), '.');
        $explorerUrl = is_callable([\Faoxima\Payments\Gateways\CryptoQuotes::class, 'cryptoExplorerUrl'])
            ? \Faoxima\Payments\Gateways\CryptoQuotes::cryptoExplorerUrl((string) ($payment['crypto_currency'] ?? ''), (string) ($payment['crypto_tx_hash'] ?? ''))
            : '';
        $explorerLine = $explorerUrl !== '' ? "🔗 <a href=\"" . htmlspecialchars($explorerUrl, ENT_QUOTES) . "\">مشاهده تراکنش</a>" : '';
        if (function_exists('sendmessage')) {
            sendmessage(
                (string) $payment['id_user'],
                "✅ <b>درخواست بررسی دستی شما تایید شد و کیف پول‌تان شارژ گردید.</b>\n\n"
                . "🛒 کد پیگیری: <code>{$orderId}</code>\n"
                . "💎 ارز: <b>" . htmlspecialchars((string) ($payment['crypto_currency'] ?? '')) . "</b>\n"
                . "🪙 مقدار: <code>{$coinAmt}</code>\n"
                . "💵 مبلغ شارژ شده: " . number_format($finalIrr) . " تومان\n"
                . "💰 موجودی جدید: " . number_format($newBalance) . " تومان"
                . ($explorerLine !== '' ? "\n{$explorerLine}" : ''),
                null,
                'HTML'
            );
        }
        if ($callbackQueryId && function_exists('telegram')) {
            telegram('answerCallbackQuery', [
                'callback_query_id' => $callbackQueryId,
                'text' => '✅ تایید شد و کیف پول شارژ شد.',
                'cache_time' => 0,
            ]);
        }
        if ($messageId && function_exists('Editmessagetext')) {
            $doneNote = "\n\n━━━━━━━━━━━━\n✅ <b>تایید شده</b> (مبلغ: " . number_format($finalIrr) . " تومان)\n👨‍💼 توسط ادمین: <code>{$adminId}</code>\n⏰ " . date('Y/m/d H:i:s');
            @Editmessagetext($adminId, $messageId, $textInline . $doneNote, null);
        }
        if (!empty($setting['Channel_Report']) && function_exists('telegram')) {
            $payload = [
                'chat_id' => $setting['Channel_Report'],
                'text'    => "✅ بررسی دستی پرداخت کریپتو تایید شد\n\n"
                    . "🛒 کد پیگیری: <code>{$orderId}</code>\n"
                    . "👤 کاربر: <code>{$payment['id_user']}</code>\n"
                    . "💎 ارز: " . htmlspecialchars((string) ($payment['crypto_currency'] ?? '')) . "\n"
                    . "🪙 مقدار: <code>{$coinAmt}</code>\n"
                    . "💵 مبلغ شارژ: " . number_format($finalIrr) . " تومان\n"
                    . "👨‍💼 ادمین تاییدکننده: <code>{$adminId}</code> (@{$adminUsername})",
                'parse_mode' => 'HTML',
            ];
            if (!empty($paymentreports)) {
                $payload['message_thread_id'] = $paymentreports;
            }
            telegram('sendmessage', $payload);
        }
        return true;
    }

    public static function crypto_save_wallet_memo(string $currency, string $memo): bool
    {
        $supported = self::crypto_supported_currencies();
        $manual = method_exists(\Faoxima\Payments\Crypto\ManualCrypto::class, 'crypto_manual_currencies') ? self::crypto_manual_currencies() : [];
        if (!isset($supported[$currency]) && !isset($manual[$currency])) return false;
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return false;
        try {
            $up = $pdo->prepare("UPDATE crypto_wallets SET wallet_memo = :m WHERE currency = :c");
            $up->execute([':m' => $memo, ':c' => $currency]);
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] save_wallet_memo: ' . $e->getMessage());
            return false;
        }
    }

    public static function crypto_get_irt_rates(array $wantKeys = []): array
    {
        $providerSet = [];
        foreach ($wantKeys ?: ['TRX', 'TON', 'USDT'] as $k) {
            $u = strtoupper(trim((string) $k));
            if ($u === '') continue;
            if ($u === 'USDT')      $providerSet['USD'] = true;
            else                    $providerSet[$u] = true;
        }
        $providerKeys = array_keys($providerSet);

        $rates = [];
        if (!empty($providerKeys) && method_exists(\Faoxima\Payments\Gateways\Tronado\Runtime::class, 'requireTronRates')) {


            foreach ($providerKeys as $pk) {
                $r = \Faoxima\Payments\Gateways\Tronado\Runtime::requireTronRates([$pk]);
                if (!is_array($r)) continue;
                if ($pk === 'TRX' && isset($r['TRX']) && is_numeric($r['TRX']) && (float) $r['TRX'] > 0) {
                    $rates['TRX'] = (float) $r['TRX'];
                } elseif ($pk === 'TON' && isset($r['Ton']) && is_numeric($r['Ton']) && (float) $r['Ton'] > 0) {
                    $rates['TON'] = (float) $r['Ton'];
                } elseif ($pk === 'USD' && isset($r['USD']) && is_numeric($r['USD']) && (float) $r['USD'] > 0) {
                    $rates['USDT'] = (float) $r['USD'];
                }
            }
        }


        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->query("SELECT currency, rate_irt_override FROM crypto_wallets WHERE rate_irt_override IS NOT NULL AND rate_irt_override > 0");
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $cur = strtoupper((string) $row['currency']);
                    $key = ($cur === 'USDT_TRC20' || $cur === 'USDT_TON') ? 'USDT' : $cur;
                    if (!isset($rates[$key])) {
                        $rates[$key] = (float) $row['rate_irt_override'];
                    }
                }
            } catch (Throwable $e) {  }
        }
        return $rates;
    }

    public static function crypto_irt_rate_for(string $currency): ?float
    {


        if ($currency === 'TRX') {
            $rates = self::crypto_get_irt_rates(['TRX']);
            return $rates['TRX'] ?? null;
        }
        if ($currency === 'TON') {
            $rates = self::crypto_get_irt_rates(['TON']);
            return $rates['TON'] ?? null;
        }
        if ($currency === 'USDT_TRC20' || $currency === 'USDT_TON' || strpos($currency, 'USDT_') === 0) {
            $rates = self::crypto_get_irt_rates(['USDT']);
            return $rates['USDT'] ?? null;
        }
        return null;
    }

    public static function crypto_display_decimals(string $currency): int
    {
        $defaults = [
            'TRX'        => 2,
            'USDT_TRC20' => 2,
            'USDT_TON'   => 2,
            'TON'        => 2,
            Bep20Hash::CURRENCY => 6,
        ];
        if ($currency === Bep20Hash::CURRENCY) {
            return 6;
        }
        $cfg = self::crypto_pay_setting('cryptocheck_display_decimals_' . $currency, '');
        if ($cfg !== '' && ctype_digit($cfg)) {
            return max(2, min(6, (int) $cfg));
        }
        return $defaults[$currency] ?? 2;
    }

    public static function crypto_unique_amount(float $baseCoinAmount, string $currency, ?int $extraDecimalsOverride = null, bool $iranianMode = false): ?float
    {
        $displayDecimals = self::crypto_display_decimals($currency);
        $scale = (int) pow(10, $displayDecimals);
        $maxNoiseCfg = self::crypto_pay_setting('cryptocheck_max_cent_noise', '');
        $maxNoise = ($maxNoiseCfg !== '' && ctype_digit($maxNoiseCfg)) ? (int) $maxNoiseCfg : 24;
        $maxNoise = $currency === Bep20Hash::CURRENCY ? 9999 : max(1, min($maxNoise, $scale - 1));

        $scaled = ceil($baseCoinAmount * $scale - 1e-9);
        if (!is_finite($scaled) || $scaled > 9000000000000000) {
            return null;
        }
        $baseUnits = max(1, (int) $scaled);

        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        $existing = [];
        if ($pdo instanceof PDO) {
            try {
                $stmt = $pdo->prepare(
                    "SELECT crypto_amount FROM Payment_report
                      WHERE crypto_currency = :c
                        AND crypto_amount BETWEEN :lo AND :hi
                        AND (payment_Status IN ('Unpaid','AwaitingHash','ManualPending') OR time >= :recent)"
                );
                $stmt->execute([':c' => $currency, ':lo' => number_format($baseUnits / $scale, $displayDecimals, '.', ''),
                    ':hi' => number_format(($baseUnits + $maxNoise) / $scale, $displayDecimals, '.', ''), ':recent' => date('Y/m/d H:i:s', time() - 18000)]);
                while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                    $units = (int) round((float) $row['crypto_amount'] * $scale);
                    $existing[$units] = true;
                }
            } catch (Throwable $e) {
                return null;
            }
        }

        $start = random_int(0, $maxNoise - 1);
        for ($attempt = 0; $attempt < $maxNoise; $attempt++) {
            $candidate = $baseUnits + 1 + (($start + $attempt) % $maxNoise);
            if (!isset($existing[$candidate])) {
                return $candidate / $scale;
            }
        }

        return null;
    }

    public static function crypto_create_invoice($userId, int $amountIrt, string $currency, string $invoiceMeta = '', bool $iranianMode = false, ?string $source = null): array
    {
        if (!self::crypto_payment_enabled()) {
            return ['ok' => false, 'error' => 'payment-disabled'];
        }
        $currencies = self::crypto_supported_currencies() + (method_exists(\Faoxima\Payments\Crypto\ManualCrypto::class, 'crypto_manual_currencies') ? self::crypto_manual_currencies() : []);
        if (!isset($currencies[$currency])) {
            return ['ok' => false, 'error' => 'currency-not-supported'];
        }
        $wallet = self::crypto_active_wallet($currency);
        if (!$wallet) {
            return ['ok' => false, 'error' => 'wallet-not-configured'];
        }
        [$minIrt, $maxIrt] = self::crypto_payment_limits($wallet);
        if ($minIrt > 0 && $amountIrt < $minIrt) {
            return ['ok' => false, 'error' => 'below-min', 'min' => $minIrt];
        }
        if ($maxIrt > 0 && $amountIrt > $maxIrt) {
            return ['ok' => false, 'error' => 'above-max', 'max' => $maxIrt];
        }

        $rate = self::crypto_irt_rate_for($currency);
        if ($rate === null || $rate <= 0) {
            return ['ok' => false, 'error' => 'rate-unavailable'];
        }
        global $pdo;
        if (!$pdo instanceof PDO) {
            return ['ok' => false, 'error' => 'db-write-failed'];
        }
        $hasMode = self::crypto_has_mode_column($pdo);
        $mode = ($wallet['verification_mode'] ?? '') === 'manual' ? 'manual' : 'automated';
        if ($currency === Bep20Hash::CURRENCY && $mode === 'automated' && !$hasMode) {
            return ['ok' => false, 'error' => 'db-write-failed'];
        }
        $userIdStr = (string) $userId;
        $lockName = 'faoxima_crypto_amount_' . substr(hash('sha256', $currency), 0, 40);
        $methodLabel = 'arze digital offline';
        $network = $currencies[$currency]['network'];
        $locked = false;

        try {
            $locked = \Faoxima\Payments\Settlement\PendingInvoices::acquireCreationLock($pdo, $lockName);
            if (!$locked) {
                return ['ok' => false, 'error' => 'invoice-busy'];
            }
            $active = \Faoxima\Payments\Settlement\PendingInvoices::findRecentInvoice($pdo, $userIdStr, $methodLabel, null, 30, $invoiceMeta, $amountIrt, $currency);
            if ($active !== null) {
                return ['ok' => false, 'error' => 'invoice-pending', 'order_id' => $active];
            }

            $rawCoin = $amountIrt / $rate;
            $finalCoin = self::crypto_unique_amount($rawCoin, $currency, null, $iranianMode);
            if ($finalCoin === null) {
                return ['ok' => false, 'error' => 'amount-unavailable'];
            }
            $finalAmountIrt = (int) round($finalCoin * $rate);
            $orderId = bin2hex(random_bytes(6));
            $now = date('Y/m/d H:i:s');
            $statusUnpaid = 'Unpaid';
            $modeColumn = $hasMode ? ', crypto_verification_mode' : '';
            $modePlaceholder = $hasMode ? ', ?' : '';
            $stmt = $pdo->prepare(
                "INSERT INTO Payment_report
                    (id_user, id_order, time, price, payment_Status, Payment_Method,
                     id_invoice, crypto_currency, crypto_network, crypto_amount, crypto_wallet_to, crypto_iranian_mode, crypto_rate_irt, source$modeColumn)
                 VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?$modePlaceholder)"
            );
            $amountIrtStr = (string) $amountIrt;
            $coinStr = number_format($finalCoin, $currencies[$currency]['decimals'], '.', '');
            $iranianModeStr = '0';
            $rateStr = (string) $rate;
            $sourceStr = ($source !== null && $source !== '') ? $source : null;
            $values = [
                $userIdStr, $orderId, $now, $amountIrtStr, $statusUnpaid, $methodLabel,
                $invoiceMeta, $currency, $network, $coinStr, $wallet['wallet_address'], $iranianModeStr, $rateStr, $sourceStr
            ];
            if ($hasMode) {
                $values[] = $mode;
            }
            $saved = $stmt->execute($values) && $stmt->rowCount() === 1;
            if (!$saved) {
                return ['ok' => false, 'error' => 'db-write-failed'];
            }
        } catch (Throwable $e) {
            error_log('[crypto] create_invoice: ' . $e->getMessage());
            return ['ok' => false, 'error' => 'db-write-failed'];
        } finally {
            if ($locked) {
                \Faoxima\Payments\Settlement\PendingInvoices::releaseCreationLock($pdo, $lockName);
            }
        }

        $ttl = 1800;
        return [
            'ok'                => true,
            'order_id'          => $orderId,
            'amount_coin'       => $finalCoin,
            'base_amount_coin'  => $rawCoin,
            'base_amount_irt'   => $amountIrt,
            'final_amount_irt'  => $finalAmountIrt,
            'wallet'            => $wallet['wallet_address'],
            'wallet_memo'       => trim((string) ($wallet['wallet_memo'] ?? '')),
            'currency'          => $currency,
            'verification_mode' => $mode,
            'network'           => $network,
            'rate'              => $rate,
            'expires_at'        => time() + $ttl,
        ];
    }

    public static function crypto_check_tx_timestamp_after_invoice(int $txTimestamp, int $invoiceCreatedAt, int $toleranceSec = 120): bool
    {
        if ($txTimestamp <= 0 || $invoiceCreatedAt <= 0) return true;
        return $txTimestamp >= ($invoiceCreatedAt - $toleranceSec);
    }

    public static function crypto_check_sender_lock(string $senderAddress, string $currency, string $telegramUserId): array
    {
        $senderAddress = trim($senderAddress);
        $currency = trim($currency);
        $telegramUserId = trim($telegramUserId);
        if ($senderAddress === '' || $currency === '' || $telegramUserId === '') {
            return ['ok' => true, 'first_use' => false, 'locked_to' => null];
        }
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) {
            return ['ok' => true, 'first_use' => false, 'locked_to' => null];
        }
        try {
            $q = $pdo->prepare(
                "SELECT telegram_user_id FROM crypto_sender_locks
                  WHERE sender_address = :s AND currency = :c
                  LIMIT 1"
            );
            $q->execute([':s' => $senderAddress, ':c' => $currency]);
            $row = $q->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                return ['ok' => true, 'first_use' => true, 'locked_to' => null];
            }
            $lockedTo = (string) ($row['telegram_user_id'] ?? '');
            if ($lockedTo === $telegramUserId) {
                return ['ok' => true, 'first_use' => false, 'locked_to' => $lockedTo];
            }
            return ['ok' => false, 'first_use' => false, 'locked_to' => $lockedTo];
        } catch (Throwable $e) {
            error_log('[crypto] check_sender_lock: ' . $e->getMessage());
            return ['ok' => true, 'first_use' => false, 'locked_to' => null];
        }
    }

    public static function crypto_record_sender_lock(string $senderAddress, string $currency, string $telegramUserId): bool
    {
        $senderAddress = trim($senderAddress);
        $currency = trim($currency);
        $telegramUserId = trim($telegramUserId);
        if ($senderAddress === '' || $currency === '' || $telegramUserId === '') return false;
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return false;
        try {
            $ins = $pdo->prepare(
                "INSERT INTO crypto_sender_locks (sender_address, currency, telegram_user_id, last_used_at, use_count)
                 VALUES (:s, :c, :u, CURRENT_TIMESTAMP, 1)
                 ON DUPLICATE KEY UPDATE
                    last_used_at = CURRENT_TIMESTAMP,
                    use_count = use_count + 1"
            );
            $ins->execute([':s' => $senderAddress, ':c' => $currency, ':u' => $telegramUserId]);
            return true;
        } catch (Throwable $e) {
            error_log('[crypto] record_sender_lock: ' . $e->getMessage());
            return false;
        }
    }

    public static function crypto_record_verified_hash(string $orderId, string $source = 'auto_cron', ?PDO $pdo = null, ?array $row = null): bool
    {
        $pdo ??= \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) return false;
        try {
            $row ??= \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::select('Payment_report', '*', 'id_order', $orderId, 'select') : null;
            if (!is_array($row)) return false;
            $hash = trim((string)($row['crypto_tx_hash'] ?? ''));
            if ($hash === '') return false;
            [$hash, $alias] = self::hashVariants($hash);
            $used = $pdo->prepare('SELECT order_id, verification_source FROM crypto_verified_hashes WHERE tx_hash IN (?, ?)');
            $used->execute([$hash, $alias]);
            $previous = $used->fetchAll(PDO::FETCH_ASSOC);
            if ($previous !== []) {
                return count($previous) === 1 && $source === 'manual_admin'
                    && $previous[0]['verification_source'] === $source && $previous[0]['order_id'] === $orderId;
            }
            // Older installations may have purged evidence while retaining the paid invoice.
            $paid = $pdo->prepare("SELECT 1 FROM Payment_report WHERE crypto_tx_hash IN (?, ?) AND id_order<>?
                AND (COALESCE(direct_payment_done,0)=1 OR payment_Status IN ('paid','processing','reconciling','manual_review')) LIMIT 1");
            $paid->execute([$hash, $alias, $orderId]);
            if ($paid->fetchColumn() !== false) {
                return false;
            }
            $ins = $pdo->prepare(
                "INSERT INTO crypto_verified_hashes
                 (tx_hash, currency, network, wallet_to, sender_address, amount_coin, amount_irr, order_id, user_id, verification_source)
                 VALUES (:h, :c, :n, :w, :s, :ac, :ai, :o, :u, :src)"
            );
            $walletTo = (string)($row['crypto_wallet_to'] ?? '');
            $senderAddr = (string)($row['crypto_sender_address'] ?? '');
            $userIdStr = (string)($row['id_user'] ?? '');
            $ins->execute([
                ':h' => $hash,
                ':c' => (string)($row['crypto_currency'] ?? ''),
                ':n' => (string)($row['crypto_network'] ?? ''),
                ':w' => $walletTo !== '' ? $walletTo : null,
                ':s' => $senderAddr !== '' ? $senderAddr : null,
                ':ac' => $row['crypto_amount'] ?? null,
                ':ai' => (int)($row['price'] ?? 0),
                ':o' => $orderId,
                ':u' => $userIdStr !== '' ? $userIdStr : null,
                ':src' => $source,
            ]);
            return $ins->rowCount() > 0;
        } catch (Throwable $e) {
            if (!($e instanceof \PDOException) || (int) ($e->errorInfo[1] ?? 0) !== 1062) {
                error_log('[crypto] record_verified_hash: ' . $e->getMessage());
            }
            return false;
        }
    }

    public static function crypto_lookup_verified_hash(string $hash): ?array
    {
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO) || trim($hash) === '') return null;
        try {
            $q = $pdo->prepare('SELECT * FROM crypto_verified_hashes WHERE tx_hash IN (?, ?) LIMIT 1');
            $q->execute(self::hashVariants(trim($hash)));
            $row = $q->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $row : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    private static function hashVariants(string $hash): array
    {
        if (preg_match('/\A(?:0x)?([0-9a-f]{64})\z/i', $hash, $parts)) {
            $canonical = strtolower($parts[1]);
            return [$canonical, '0x' . $canonical];
        }
        return [$hash, $hash];
    }

    public static function crypto_attach_hash(string $orderId, string $hashOrUrl, string $userId, bool $miniApp = false, ?string $expectedVersion = null): array
    {
        $input = self::crypto_extract_hash($hashOrUrl);
        if ($input === null) {
            return ['ok' => false, 'error' => 'invalid-hash'];
        }
        $pdo = \Faoxima\Core\Database\Db::runtimeReady() ? \Faoxima\Core\Database\Db::getDatabaseConnection() : null;
        if (!($pdo instanceof PDO)) {
            return ['ok' => false, 'error' => 'no-db'];
        }

        // A concurrent replacement or confirmation can take the row locks in a different order.
        for ($attempt = 0; $attempt < 3; $attempt++) {
            try {
                return Store::tx($pdo, static function () use ($pdo, $orderId, $input, $userId, $miniApp, $expectedVersion): array {
                    $report = Store::lockPayment($pdo, $orderId);
                    if (!$report || (string) $report['id_order'] !== $orderId || (string) $report['id_user'] !== $userId
                        || $report['Payment_Method'] !== self::METHOD || trim((string) ($report['card_photo_file_id'] ?? '')) !== ''
                        || ($expectedVersion !== null && !hash_equals($expectedVersion, self::receiptVersion($report)))
                        || ($miniApp ? (!self::miniAppContinuation($report)['can_submit_hash'] || Store::lockRecord($pdo, $orderId) !== null)
                            : !self::crypto_hash_can_submit($report))) {
                        return ['ok' => false, 'error' => 'order-not-pending'];
                    }
                    [$hash, $alias] = self::hashVariants($input);
                    $currency = $report['crypto_currency'] ?? '';
                    $bep20 = in_array($currency, [Bep20Hash::CURRENCY, 'USDT_BSC'], true);
                    if (($bep20 || in_array($currency, ['TRX', 'USDT_TRC20'], true)) && $hash === $alias) {
                        return ['ok' => false, 'error' => 'invalid-hash'];
                    }

                    $reservations = $pdo->prepare('SELECT * FROM Payment_report WHERE crypto_tx_hash IN (?, ?) AND id <> ? FOR UPDATE');
                    $reservations->execute([$hash, $alias, $report['id']]);
                    $others = $reservations->fetchAll(PDO::FETCH_ASSOC);
                    $verified = $pdo->prepare('SELECT 1 FROM crypto_verified_hashes WHERE tx_hash IN (?, ?) LIMIT 1 FOR UPDATE');
                    $verified->execute([$hash, $alias]);
                    if ($verified->fetchColumn() !== false) {
                        return ['ok' => false, 'error' => 'hash-already-used'];
                    }
                    foreach ($others as $other) {
                        if ($other['Payment_Method'] !== 'arze digital offline' || (int) $other['direct_payment_done'] !== 0
                            || trim((string) ($other['card_photo_file_id'] ?? '')) !== ''
                            || !in_array($other['payment_Status'], ['cancelled', 'expire'], true)) {
                            return ['ok' => false, 'error' => 'hash-already-used'];
                        }
                    }

                    if ($others !== []) {
                        $release = $pdo->prepare('UPDATE Payment_report SET crypto_tx_hash=NULL, crypto_last_error=? WHERE id=?');
                        foreach ($others as $other) {
                            $audit = json_decode((string) $other['crypto_last_error'], true);
                            $audit = is_array($audit) ? $audit : [];
                            $audit['reason'] ??= $other['payment_Status'] === 'expire' ? 'invoice-expired' : 'invoice-cancelled';
                            $audit['submitted_hash'] = $other['crypto_tx_hash'];
                            $release->execute([json_encode($audit, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $other['id']]);
                        }
                    }

                    if ($report['payment_Status'] !== 'AwaitingHash'
                        || !in_array($report['crypto_tx_hash'] ?? '', [$hash, $alias], true)) {
                        $stmt = $pdo->prepare("UPDATE Payment_report SET crypto_tx_hash=?, crypto_hash_at=?, payment_Status='AwaitingHash',
                            crypto_check_count=0, crypto_last_error=NULL WHERE id=?");
                        $stmt->execute([$hash, time(), $report['id']]);
                    }
                    $result = ['ok' => true, 'hash' => $bep20 ? $alias : $hash];
                    if ($miniApp) {
                        $result['receipt_required'] = self::crypto_invoice_is_manual($report);
                    }
                    return $result;
                });
            } catch (\PDOException $e) {
                $driverCode = (int) ($e->errorInfo[1] ?? 0);
                if ($driverCode === 1062) {
                    return ['ok' => false, 'error' => 'hash-already-used'];
                }
                if ($driverCode === 1213 && $attempt < 2) {
                    continue;
                }
                error_log('[crypto] attach_hash: ' . $e->getMessage());
                break;
            } catch (Throwable $e) {
                error_log('[crypto] attach_hash: ' . $e->getMessage());
                break;
            }
        }
        return ['ok' => false, 'error' => 'db-update-failed'];
    }

    public static function crypto_hash_can_submit(array $report, ?int $now = null): bool
    {
        $now ??= time();
        $created = PaymentPolicy::paymentCreatedAt((string) ($report['time'] ?? ''));
        if ($created === null || $created > $now || $created <= $now - self::INVOICE_TTL
            || (int) ($report['direct_payment_done'] ?? 0) !== 0) {
            return false;
        }
        $status = $report['payment_Status'] ?? '';
        if ($status === 'Unpaid') {
            return true;
        }
        if (self::crypto_invoice_is_manual($report)) {
            return $status === 'AwaitingHash';
        }
        $hashAt = (int) ($report['crypto_hash_at'] ?? 0);
        return in_array($status, ['AwaitingHash', 'reject'], true) && $hashAt >= $now - self::HASH_TTL && $hashAt <= $now;
    }

    public static function findMiniAppInvoice(PDO $pdo, string $orderId, string $owner): ?array
    {
        $report = (new PdoQueries($pdo))->fetchOne(
            "SELECT p.* FROM Payment_report p
             WHERE p.id_order = :o AND p.id_user = :u AND p.source = 'miniapp'
               AND NOT EXISTS (SELECT 1 FROM Payment_report d WHERE d.id_order = p.id_order AND d.id <> p.id)
             LIMIT 1",
            [':o' => $orderId, ':u' => $owner]
        );
        return $report !== null && (string) $report['id_order'] === $orderId && (string) $report['id_user'] === $owner
            ? $report : null;
    }

    public static function cancelMiniAppInvoice(PDO $pdo, string $order, string $owner): array
    {
        return Store::tx($pdo, static function () use ($pdo, $order, $owner): array {
            $current = Store::lockPayment($pdo, $order);
            if ($current === null || (string) $current['id_order'] !== $order || (string) $current['id_user'] !== $owner
                || ($current['source'] ?? '') !== 'miniapp' || $current['Payment_Method'] !== self::METHOD) {
                return ['kind' => 'conflict'];
            }
            $status = $current['payment_Status'];
            if (in_array($status, ['cancelled', 'paid', 'reject'], true)) {
                return ['kind' => 'already_finalized', 'status' => $status];
            }
            if (!self::canCancelMiniAppInvoice($current) || Store::lockRecord($pdo, $order) !== null) {
                return ['kind' => 'conflict'];
            }
            $stmt = $pdo->prepare("UPDATE Payment_report SET payment_Status='cancelled' WHERE id=?");
            $stmt->execute([$current['id']]);
            return $stmt->rowCount() === 1 ? ['kind' => 'cancelled', 'time' => $current['time']] : ['kind' => 'conflict'];
        });
    }

    private static function canCancelMiniAppInvoice(array $payment): bool
    {
        $audit = json_decode((string) ($payment['crypto_last_error'] ?? ''), true);
        return array_key_exists('card_photo_file_id', $payment) && array_key_exists('crypto_tx_hash', $payment)
            && array_key_exists('crypto_hash_at', $payment) && array_key_exists('direct_payment_done', $payment)
            && in_array($payment['payment_Status'] ?? '', ['Unpaid', 'expire'], true)
            && (int) ($payment['direct_payment_done'] ?? 0) === 0 && (int) ($payment['crypto_hash_at'] ?? 0) === 0
            && trim((string) ($payment['crypto_tx_hash'] ?? '')) === '' && trim((string) ($audit['submitted_hash'] ?? '')) === ''
            && trim((string) ($payment['card_photo_file_id'] ?? '')) === '';
    }

    /** Eligibility for the owned Mini App row. This does not reserve a command or expose proof. */
    public static function miniAppContinuation(array $report): array
    {
        $view = ['verification_mode' => null, 'can_submit_hash' => false, 'can_upload_receipt' => false, 'receipt_received' => false,
            'can_cancel' => false];
        $currency = trim((string) ($report['crypto_currency'] ?? ''));
        $amount = (string) ($report['crypto_amount'] ?? '');
        $mode = $report['crypto_verification_mode'] ?? '';
        if (($report['Payment_Method'] ?? '') !== self::METHOD || ($report['source'] ?? '') !== 'miniapp'
            || $currency === '' || trim((string) ($report['crypto_wallet_to'] ?? '')) === ''
            || !preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/', $amount) || strspn($amount, '0.') === strlen($amount)
            || !in_array($mode, ['', 'manual', 'automated'], true)
            || !array_key_exists('direct_payment_done', $report) || !in_array($report['direct_payment_done'], [null, 0, '0'], true)
            || !array_key_exists('card_photo_file_id', $report)) {
            return $view;
        }

        $now = time();
        $created = PaymentPolicy::paymentCreatedAt((string) ($report['time'] ?? ''));
        $status = $report['payment_Status'] ?? '';
        $hash = (string) ($report['crypto_tx_hash'] ?? '');
        $hashAt = (int) ($report['crypto_hash_at'] ?? 0);
        $hasReceipt = trim((string) ($report['card_photo_file_id'] ?? '')) !== '';
        $isManual = self::crypto_invoice_is_manual($report);
        if ($created === null || $created <= 0 || $created > $now
            || (!$isManual && !isset(self::crypto_supported_currencies()[$currency]))
            || ($status === 'Unpaid' && ($hash !== '' || $hashAt !== 0 || $hasReceipt))
            || (in_array($status, ['AwaitingHash', 'reject'], true)
                && (!in_array(self::crypto_extract_hash($hash), [$hash, strtolower($hash)], true)
                    || $hashAt < $created || $hashAt > $now))) {
            return $view;
        }

        $view['verification_mode'] = $isManual ? 'manual' : 'automated';
        $view['can_submit_hash'] = !$hasReceipt && self::crypto_hash_can_submit($report, $now);
        $awaitsReceipt = $isManual && $status === 'AwaitingHash';
        $view['can_upload_receipt'] = $awaitsReceipt && !$hasReceipt;
        $view['receipt_received'] = $awaitsReceipt && $hasReceipt;
        $view['can_cancel'] = self::canCancelMiniAppInvoice($report);
        return $view;
    }

    public static function crypto_http_get_json(string $url, array $headers = [], int $timeoutMs = 7000): ?array
    {
        return ChainHttp::json($url, $headers, null, $timeoutMs);
    }

    public static function crypto_amount_within_tolerance(float $expected, float $observed, bool $iranianMode = false): bool
    {
        if ($expected <= 0) return false;

        $shortPct = (float) self::crypto_pay_setting('cryptocheck_amount_tolerance', '0');
        $shortPct = max(0.0, min($shortPct, 5.0));

        $overPct = (float) self::crypto_pay_setting('cryptocheck_overpay_tolerance', '0');
        $overPct = max(0.0, min($overPct, 100.0));

        $shortTol = $expected * ($shortPct / 100.0);
        $overTol  = $expected * ($overPct / 100.0);


        $eps = max(abs($expected), abs($observed)) * 1e-9;

        $diff = $observed - $expected;
        if ($diff >= -($shortTol + $eps) && $diff <= ($overTol + $eps)) {
            return true;
        }
        return false;
    }

    public static function crypto_check_tron_tx(string $hash, string $expectedTo, string|float $expectedAmount, ?string $tokenContract = null, bool $iranianMode = false): array
    {
        $hash = strtolower(trim($hash));
        if (!preg_match('/^[0-9a-f]{64}$/', $hash)) {
            return ['ok' => false, 'reason' => 'bad-hash-format'];
        }
        $expectedTo = trim($expectedTo);
        if ($expectedTo === '') {
            return ['ok' => false, 'reason' => 'no-expected-recipient'];
        }

        $url = 'https://apilist.tronscanapi.com/api/transaction-info?hash=' . urlencode($hash);
        $key = self::crypto_pay_setting('cryptocheck_trongrid_key', '');
        $headers = [];
        if ($key !== '') $headers[] = 'TRON-PRO-API-KEY: ' . $key;

        $tx = self::crypto_http_get_json($url, $headers);
        return self::crypto_verify_tron_response($tx, $hash, $expectedTo, $expectedAmount, $tokenContract, $iranianMode);
    }

    public static function crypto_verify_tron_response(?array $tx, string $hash, string $expectedTo, string|float $expectedAmount, ?string $tokenContract = null, bool $iranianMode = false): array
    {
        if ($tx === null) {
            return ['ok' => false, 'reason' => 'api-unreachable'];
        }
        if (empty($tx['hash'])) {
            return ['ok' => false, 'reason' => 'tx-not-found'];
        }
        if (!is_string($tx['hash']) || strtolower($tx['hash']) !== $hash) {
            return ['ok' => false, 'reason' => 'api-unreachable'];
        }
        $confirmed = (int) ($tx['confirmed'] ?? 0) === 1;
        if (!$confirmed && ($tokenContract === null || empty($tx['confirmations']))) {
            return ['ok' => false, 'reason' => 'tx-not-confirmed'];
        }
        if ($tokenContract === null && !isset($tx['contractRet'])) {
            return ['ok' => false, 'reason' => 'api-unreachable'];
        }
        if (isset($tx['contractRet']) && $tx['contractRet'] !== 'SUCCESS') {
            return ['ok' => false, 'reason' => 'tx-failed'];
        }

        $txTimestampMs = (int) ($tx['timestamp'] ?? 0);
        $txTimestampSec = $txTimestampMs > 0 ? (int) floor($txTimestampMs / 1000) : 0;

        if ($tokenContract === null) {
            if ($txTimestampSec <= 0 || !isset($tx['contractType'])) {
                return ['ok' => false, 'reason' => 'api-unreachable'];
            }
            $contractType = (int) $tx['contractType'];
            if ($contractType !== 1) {
                return ['ok' => false, 'reason' => 'not-trx-transfer'];
            }
            $to = trim((string) ($tx['toAddress'] ?? ''));
            if ($to !== $expectedTo) {
                return ['ok' => false, 'reason' => 'wrong-recipient', 'detail' => ['to' => $to, 'want' => $expectedTo]];
            }
            $rawSun = $tx['contractData']['amount'] ?? null;
            $expectedSun = ChainAmount::units(is_float($expectedAmount) ? number_format($expectedAmount, 6, '.', '') : $expectedAmount, 6);
            if ((!is_string($rawSun) && !is_int($rawSun)) || !ctype_digit((string) $rawSun) || $expectedSun === null) {
                return ['ok' => false, 'reason' => 'api-unreachable'];
            }
            $amountTrx = (float) $rawSun / 1000000;
            if ($expectedSun === '0' || ltrim((string) $rawSun, '0') !== $expectedSun) {
                return ['ok' => false, 'reason' => 'amount-mismatch', 'detail' => ['observed' => $amountTrx, 'want' => $expectedAmount]];
            }
            $sender = trim((string) ($tx['ownerAddress'] ?? $tx['contractData']['owner_address'] ?? ''));
            return ['ok' => true, 'reason' => 'verified', 'detail' => ['amount' => $amountTrx, 'to' => $to, 'sender' => $sender, 'tx_timestamp' => $txTimestampSec]];
        }


        $transfers = $tx['tokenTransferInfo'] ?? null;
        if (!is_array($transfers)) {
            $transfers = $tx['trc20TransferInfo'] ?? [];
            if (!is_array($transfers)) $transfers = [];
            if (isset($transfers['contract_address'])) {
                $transfers = [$transfers];
            }
        } else {
            $transfers = [$transfers];
        }
        foreach ($transfers as $t) {
            if (!is_array($t)) continue;
            $contract = trim((string) ($t['contract_address'] ?? $t['contractAddress'] ?? ''));
            if ($contract === '' || strcasecmp($contract, $tokenContract) !== 0) continue;
            $to = trim((string) ($t['to_address'] ?? $t['toAddress'] ?? ''));
            if (strcasecmp($to, $expectedTo) !== 0) {
                return ['ok' => false, 'reason' => 'wrong-recipient', 'detail' => ['to' => $to, 'want' => $expectedTo]];
            }
            $decimals = (int) ($t['decimals'] ?? 6);
            $raw = (string) ($t['amount_str'] ?? $t['amount'] ?? '0');
            $amount = (float) $raw / pow(10, $decimals);
            if (!self::crypto_amount_within_tolerance((float) $expectedAmount, $amount, $iranianMode)) {
                return ['ok' => false, 'reason' => 'amount-mismatch', 'detail' => ['observed' => $amount, 'want' => $expectedAmount]];
            }
            $sender = trim((string) ($t['from_address'] ?? $t['fromAddress'] ?? $tx['ownerAddress'] ?? ''));
            return ['ok' => true, 'reason' => 'verified', 'detail' => ['amount' => $amount, 'to' => $to, 'sender' => $sender, 'tx_timestamp' => $txTimestampSec]];
        }
        return ['ok' => false, 'reason' => 'no-matching-trc20-transfer'];
    }
}
