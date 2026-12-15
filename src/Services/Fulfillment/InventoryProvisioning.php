<?php

namespace Faoxima\Services\Fulfillment;

use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Payments\Fulfillment\Store;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class InventoryProvisioning
{
    public const REVIEW_REQUIRED = 'wallet_stock_review_required';
    public const PURCHASE_UNAVAILABLE = 'خرید از انبار برای این موقعیت در دسترس نیست. سفارش‌های قبلی را از سوابق خرید پیگیری کنید.';

    /** Resolve the configured location again before acting on a caller's panel snapshot. */
    public static function currentPanel(PDO $pdo, string $location, ?array $expected = null): ?array
    {
        if ($location === '') {
            return null;
        }
        $code = $expected['code_panel'] ?? null;
        $sql = 'SELECT * FROM marzban_panel WHERE name_panel=?' . ($code === null ? '' : ' OR code_panel=?');
        $query = $pdo->prepare($sql . ' LIMIT 2');
        $query->execute($code === null ? [$location] : [$location, $code]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        if (count($rows) !== 1) {
            return null;
        }
        $current = $rows[0];
        if ($pdo->inTransaction()) {
            $lock = $pdo->prepare('SELECT * FROM marzban_panel WHERE id=? FOR UPDATE');
            $lock->execute([$current['id']]);
            $current = $lock->fetch(PDO::FETCH_ASSOC);
        }
        if (!$current || $current['name_panel'] !== $location || ($current['code_panel'] ?? '') === '' || empty($current['type'])
            || ($expected !== null && ($expected['name_panel'] !== $location || $code !== $current['code_panel']
                || ($expected['type'] ?? null) !== $current['type']
                || (string) ($expected['id'] ?? '') !== (string) $current['id']))) {
            return null;
        }
        return $current;
    }

    /** The caller supplies the persisted panel and, for an existing order, its exact invoice. */
    public static function permitsStock(PDO $pdo, array $panel, ?array $invoice = null): bool
    {
        return !(($panel['type'] ?? '') === 'rebecca' && RebeccaAccountClaims::available($pdo))
            && ($invoice === null || RebeccaAccountClaims::forInvoice($pdo, $invoice) === null);
    }

    public static function stockPurchaseBlocked(PDO $pdo, array $panel): bool
    {
        if (!Inventory::nmPanelNationalEnabled($panel)) {
            return false;
        }
        try {
            $current = self::currentPanel($pdo, (string) $panel['name_panel'], $panel);
            return $current === null || !Inventory::nmPanelNationalEnabled($current) || !self::permitsStock($pdo, $current)
                || !Inventory::verifyInstalled($pdo);
        } catch (Throwable) {
            return true;
        }
    }

    public static function invoiceForOwner(PDO $pdo, string $id, string $owner): ?array
    {
        if ($id === '' || $owner === '') {
            return null;
        }
        $query = $pdo->prepare('SELECT * FROM invoice WHERE id_invoice=? AND BINARY id_invoice=? AND BINARY id_user=? LIMIT 2'
            . ($pdo->inTransaction() ? ' FOR UPDATE' : ''));
        $query->execute([$id, $id, $owner]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : null;
    }

    public static function hasStockAssignment(PDO $pdo, string $invoice): bool
    {
        $query = $pdo->prepare('SELECT 1 FROM nm_config_stock WHERE assigned_invoice=? LIMIT 1'
            . ($pdo->inTransaction() ? ' FOR UPDATE' : ''));
        $query->execute([$invoice]);
        return $query->fetchColumn() !== false;
    }

    public static function canRecoverProviderPurchase(PDO $pdo, string $invoice): bool
    {
        try {
            return !self::existingStockAssignment($pdo, $invoice);
        } catch (Throwable) {
            return false;
        }
    }

    public static function existingStockAssignment(PDO $pdo, string $invoice): bool
    {
        try {
            return self::hasStockAssignment($pdo, $invoice);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1146) {
                return false;
            }
            throw $error;
        }
    }

    public static function nmStockConvertInvoiceToPanelService($runtimeManagePanel, $runtimeErrorreport, $runtimeKeyboard, $runtimePdo, $runtimeSetting, $chatId, array $userRow, array $invoice, array $panel, array $product)
    {
        try {
            $saved = self::invoiceForOwner($runtimePdo, (string) ($invoice['id_invoice'] ?? ''), (string) $chatId);
            $current = self::currentPanel($runtimePdo, (string) ($panel['name_panel'] ?? ''), $panel);
            $blocked = $saved === null || $current === null || $saved['username'] !== ($invoice['username'] ?? null)
                || $saved['Service_location'] !== $current['name_panel'] || !self::permitsStock($runtimePdo, $current, $saved)
                || !Inventory::verifyInstalled($runtimePdo);
        } catch (Throwable) {
            $blocked = true;
        }
        if ($blocked) {
            sendmessage($chatId, 'تبدیل اشتراک انباری به حساب این پنل در دسترس نیست.', null, 'HTML');
            return false;
        }
        $invoice = $saved;
        $panel = $current;
        $ManagePanel = $runtimeManagePanel; $setting = $runtimeSetting; $errorreport = $runtimeErrorreport; $keyboard = $runtimeKeyboard;
        $price = (float)($product['price_product'] ?? 0);
        if ((float)($userRow['Balance'] ?? 0) < $price && ($userRow['agent'] ?? '') !== 'n2') { sendmessage($chatId, '❌ موجودی کیف پول برای تمدید کافی نیست.', null, 'HTML'); return false; }
        $username = \Faoxima\Services\Fulfillment\Inventory::nmStockSafeUsername($chatId, $invoice['username'] ?? '');
        try { $check = $ManagePanel->DataUser($panel['name_panel'], $username); if (is_array($check) && isset($check['username'])) $username = \Faoxima\Services\Fulfillment\Inventory::nmStockSafeUsername($chatId, $chatId . '-' . substr(bin2hex(random_bytes(4)), 0, 8)); } catch (Throwable $e) { }
        $days = (int)($product['Service_time'] ?? 0);
        $expire = $days > 0 ? strtotime('+' . $days . ' days') : 0;
        $datac = ['expire' => $expire, 'data_limit' => (float)($product['Volume_constraint'] ?? 0) * pow(1024, 3), 'from_id' => $chatId, 'username' => '', 'type' => 'buy'];
        if ($price > 0) {
            $charge = \Faoxima\Wallet\Balance\Balances::charge($runtimePdo, $chatId, $price, useResellerPurchaseCredit: true);
            if (empty($charge['ok'])) {
                sendmessage($chatId, 'موجودی یا اعتبار نمایندگی برای تمدید کافی نیست.', null, 'HTML');
                return false;
            }
            \Faoxima\Wallet\Ledger\Ledger::record($runtimePdo, $chatId, 'debit', $price, 'service_action', 'تمدید اشتراک (تبدیل انبار)', null, 'invoice', (string) $invoice['id_invoice']);
        }
        $dataoutput = $ManagePanel->createUser($panel['name_panel'], $product['code_product'], $username, $datac);
        if (!is_array($dataoutput) || empty($dataoutput['username'])) {
            if ($price > 0 && \Faoxima\Wallet\Balance\Balances::credit($runtimePdo, $chatId, $price)) {
                \Faoxima\Wallet\Ledger\Ledger::record($runtimePdo, $chatId, 'credit', $price, 'refund', 'بازگشت وجه تمدید ناموفق', null, 'invoice', (string) $invoice['id_invoice']);
            }
            $msg = \Faoxima\Services\Panels\PanelMessages::rx_panel_error_text(is_array($dataoutput) ? ($dataoutput['msg'] ?? null) : null, is_array($dataoutput) ? ($dataoutput['detail'] ?? null) : null);
            error_log('nmStockConvertInvoiceToPanelService createUser failed: ' . $msg);
            sendmessage($chatId, '❌ تمدید از پنل اصلی انجام نشد. لطفاً گزارش خطا را بررسی کنید.', null, 'HTML');
            if (!empty($setting['Channel_Report'])) telegram('sendmessage', ['chat_id' => $setting['Channel_Report'], 'message_thread_id' => $errorreport ?? null, 'text' => "خطا در تبدیل سرویس انبار به پنل اصلی
پنل: {$panel['name_panel']}
کاربر: {$chatId}
خطا: {$msg}", 'parse_mode' => 'HTML']);
            return false;
        }
        \Faoxima\Core\Database\Db::update('invoice', 'username', $dataoutput['username'], 'id_invoice', $invoice['id_invoice']);
        \Faoxima\Core\Database\Db::update('invoice', 'Service_location', $panel['name_panel'], 'id_invoice', $invoice['id_invoice']);
        \Faoxima\Core\Database\Db::update('invoice', 'name_product', $product['name_product'], 'id_invoice', $invoice['id_invoice']);
        \Faoxima\Core\Database\Db::update('invoice', 'price_product', $product['price_product'], 'id_invoice', $invoice['id_invoice']);
        \Faoxima\Core\Database\Db::update('invoice', 'Volume', $product['Volume_constraint'], 'id_invoice', $invoice['id_invoice']);
        \Faoxima\Core\Database\Db::update('invoice', 'Service_time', $product['Service_time'], 'id_invoice', $invoice['id_invoice']);
        \Faoxima\Core\Database\Db::update('invoice', 'Status', 'active', 'id_invoice', $invoice['id_invoice']);
        \Faoxima\Core\Database\Db::update('invoice', 'time_sell', time(), 'id_invoice', $invoice['id_invoice']);
        try { \Faoxima\Core\Database\Db::update('invoice', 'user_info', '', 'id_invoice', $invoice['id_invoice']); } catch (Throwable $e) {}
        try { \Faoxima\Core\Database\Db::update('invoice', 'source_panel_code', '', 'id_invoice', $invoice['id_invoice']); } catch (Throwable $e) {}
        \Faoxima\Services\Fulfillment\DeliveryState::notificationCycleReset($invoice['id_invoice'], array('volume_cycle', 'time_cycle'), array('volume', 'volume_report', 'time', 'time_report'));
        $subLink = $dataoutput['subscription_url'] ?? '';
        $configs = $dataoutput['configs'] ?? [];

        $volumeLabel = intval($product['Volume_constraint'] ?? 0) === 0 ? 'نامحدود' : ($product['Volume_constraint'] . ' گیگ');
        $caption = "✅ وضعیت نت ملی خاموش است؛ سرویس شما از پنل اصلی تمدید و جایگزین شد.

👤 نام سرویس: <code>{$dataoutput['username']}</code>
🛍 محصول: {$product['name_product']}
⏳ مدت: {$product['Service_time']} روز
🗜 حجم: {$volumeLabel}";
        if (trim((string)$subLink) !== '') {
            $caption .= "\n\n🔗 لینک اشتراک:\n<code>" . htmlspecialchars((string)$subLink, ENT_QUOTES, 'UTF-8') . "</code>";
        }
        if (is_array($configs) && count($configs) > 0) {
            $cfgClean = array_values(array_filter($configs, static function ($v) { return is_string($v) && trim($v) !== ''; }));
            if (!empty($cfgClean)) {
                $caption .= "\n\n⚙️ کانفیگ‌ها:";
                foreach ($cfgClean as $idx => $cfg) {
                    $caption .= "\n\n<b>" . ($idx + 1) . ".</b>\n<code>" . htmlspecialchars($cfg, ENT_QUOTES, 'UTF-8') . "</code>";
                }
            }
        }
        if (method_exists(\Faoxima\Services\Delivery\ServiceDelivery::class, 'sendMessageService')) \Faoxima\Services\Delivery\ServiceDelivery::sendMessageService($panel, $configs, $subLink, $dataoutput['username'], null, $caption, $invoice['id_invoice'], $chatId); else sendmessage($chatId, $caption, $keyboard ?? null, 'HTML');

        \Faoxima\Services\Fulfillment\StockPresentation::nmStockNotifyExtend($chatId, $userRow, $invoice, $product, $panel, 'panel', $dataoutput['username'] ?? '', $price);
        return true;
        }

    public static function nmStockFallbackForInvoice($runtimePdo, array $invoice, ?array $product = null, $mode = 'panel_fallback')
    {
        try {
            $saved = self::invoiceForOwner($runtimePdo, (string) ($invoice['id_invoice'] ?? ''), (string) ($invoice['id_user'] ?? ''));
            if ($saved === null || $saved['Service_location'] !== $invoice['Service_location']
                || $saved['username'] !== ($invoice['username'] ?? null)) {
                return false;
            }
            $panel = self::currentPanel($runtimePdo, (string) $saved['Service_location']);
            if ($panel === null || !self::permitsStock($runtimePdo, $panel, $saved) || !Inventory::verifyInstalled($runtimePdo)) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        $invoice = $saved;
        if (!$product) $product = Inventory::nmStockProductForInvoice($runtimePdo, $invoice);
        $stock = Inventory::nmStockReserveForProduct($runtimePdo, $panel, $product, $invoice['id_user'], $invoice['id_invoice'], $mode);
        if (!$stock) return false;
        if (!StockPresentation::nmStockDeliverConfig($stock, $invoice, $mode === 'config_button' ? '✅ کانفیگ مطابق حجم اشتراک از انبار شبکه‌ملی تحویل شد' : '✅ تمدید از پنل انجام نشد؛ کانفیگ جایگزین از انبار شبکه‌ملی تحویل شد')) {
            return false;
        }
        try { \Faoxima\Core\Database\Db::update('invoice', 'Status', 'active', 'id_invoice', $invoice['id_invoice']); \Faoxima\Core\Database\Db::update('invoice', 'user_info', $stock['content'], 'id_invoice', $invoice['id_invoice']); } catch (Throwable $e) { error_log('nmStockFallbackForInvoice invoice update failed: ' . $e->getMessage()); }
        return $stock;
        }

    public static function nmStockCompleteExtendFallback($runtimePdo, $userId, array $userRow, array $invoice, array $product, $priceToCharge = 0, $mode = 'extend_fallback')
    {
        $pdo = $runtimePdo;
        $stock = self::nmStockFallbackForInvoice($runtimePdo, $invoice, $product, $mode);
        if (!$stock) return false;
        try {
            $priceToCharge = (float)$priceToCharge;
            if ($priceToCharge > 0 && isset($userRow['Balance'])) {
                $charge = \Faoxima\Wallet\Balance\Balances::charge($runtimePdo, $userId, $priceToCharge, useResellerPurchaseCredit: true);
                if (empty($charge['ok'])) {
                    Inventory::nmStockReleaseReservation($runtimePdo, $stock);
                    return false;
                }
                \Faoxima\Wallet\Ledger\Ledger::record($runtimePdo, $userId, 'debit', $priceToCharge, 'service_action', 'تمدید اشتراک (انبار ملی)', null, 'invoice', (string) $invoice['id_invoice']);
            }
            $value = json_encode([
                'volumebuy' => $product['Volume_constraint'] ?? ($invoice['Volume'] ?? 0),
                'Service_time' => $product['Service_time'] ?? ($invoice['Service_time'] ?? 0),
                'code_product' => $product['code_product'] ?? 'auto',
                'source' => 'nm_stock',
                'stock_id' => $stock['id'],
                'tier' => $stock['tier']
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $output = json_encode(['status' => true, 'source' => 'nm_stock', 'stock_id' => $stock['id'], 'tier' => $stock['tier']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $stmt = $pdo->prepare("INSERT IGNORE INTO service_other (id_user, username, value, type, time, price, output, status) VALUES (:id_user,:username,:value,'extend_user',:time,:price,:output,'paid')");
            $stmt->execute([
                ':id_user' => $userId,
                ':username' => $invoice['username'] ?? '',
                ':value' => $value,
                ':time' => date('Y/m/d H:i:s'),
                ':price' => $priceToCharge,
                ':output' => $output,
            ]);
            \Faoxima\Core\Database\Db::update('invoice', 'Status', 'active', 'id_invoice', $invoice['id_invoice']);
        } catch (Throwable $e) {
            error_log('nmStockCompleteExtendFallback failed: ' . $e->getMessage());
        }
        sendmessage($userId, "✅ پنل در دسترس نبود؛ تمدید با کانفیگ جایگزین انبار شبکه‌ملی تکمیل شد.", null, 'HTML');
        return $stock;
        }

    public static function nmStockCompleteBuyFromInventory($runtimePdo, $userId, array $userRow, array $panel, array $product,
        $invoiceId, $usernameAc = '', $chargeBalance = true, $mode = 'national_buy', bool $holdUnverified = false)
    {
        $owner = (string) $userId;
        $id = (string) $invoiceId;
        try {
            $delivery = Store::tx($runtimePdo, static function (PDO $pdo) use ($owner, $id, $panel, $product, $usernameAc, $chargeBalance, $mode) {
                $invoice = self::invoiceForOwner($pdo, $id, $owner);
                $current = $invoice === null ? null : self::currentPanel($pdo, (string) $invoice['Service_location'], $panel);
                if ($current === null || !in_array($invoice['Status'], ['unpaid', 'Unpaid'], true)
                    || !empty($invoice['source_panel_code']) || ($usernameAc !== '' && $invoice['username'] !== $usernameAc)
                    || !Inventory::nmPanelNationalEnabled($current) || !self::permitsStock($pdo, $current, $invoice)
                    || self::existingStockAssignment($pdo, $id)) {
                    throw new RuntimeException(self::REVIEW_REQUIRED);
                }
                $stock = Inventory::nmStockReserveForProduct($pdo, $current, $product, $owner, $id, $mode, holdUnverified: true);
                if (!$stock) {
                    return false;
                }
                if (trim((string) $stock['content']) === '') {
                    if (!Inventory::nmStockReleaseReservation($pdo, $stock)) {
                        throw new RuntimeException(self::REVIEW_REQUIRED);
                    }
                    return false;
                }
                $price = (float) ($product['price_product'] ?? 0);
                if ($chargeBalance && $price > 0) {
                    $charge = \Faoxima\Wallet\Balance\Balances::charge($pdo, $owner, $price, useResellerPurchaseCredit: true);
                    if (empty($charge['ok'])) {
                        if (($charge['reason'] ?? '') !== 'insufficient-or-stale' || !Inventory::nmStockReleaseReservation($pdo, $stock)) {
                            throw new RuntimeException(self::REVIEW_REQUIRED);
                        }
                        return false;
                    }
                    if (!\Faoxima\Wallet\Ledger\Ledger::record($pdo, $owner, 'debit', $price, 'purchase',
                        'خرید اشتراک (انبار ملی)', $id, 'invoice', $id)) {
                        throw new RuntimeException(self::REVIEW_REQUIRED);
                    }
                }
                $update = $pdo->prepare("UPDATE invoice SET Status='active', user_info=?, source_panel_code=?
                    WHERE id_invoice=? AND BINARY id_invoice=? AND BINARY id_user=? AND Status IN ('unpaid','Unpaid')");
                if (!$update->execute([$stock['content'], $current['code_panel'], $id, $id, $owner]) || $update->rowCount() !== 1) {
                    throw new RuntimeException(self::REVIEW_REQUIRED);
                }
                return [$stock, $invoice, $current];
            });
            if ($delivery === false) {
                return false;
            }
            [$stock, $invoice, $current] = $delivery;
            if (!StockPresentation::nmStockDeliverConfig($stock, $invoice, '✅ وضعیت نت ملی فعال است؛ اشتراک از انبار پشتیبان تحویل شد')) {
                throw new RuntimeException(self::REVIEW_REQUIRED);
            }
        } catch (Throwable $error) {
            if ($holdUnverified) {
                throw new RuntimeException(self::REVIEW_REQUIRED, previous: $error);
            }
            return false;
        }
        $notifyMode = str_contains((string) $mode, 'emergency') ? 'emergency' : 'stock';
        StockPresentation::nmStockNotifyExtend($owner, $userRow, $invoice, $product, $current, $notifyMode,
            (string) $invoice['username'], (float) ($product['price_product'] ?? 0), 'buy');
        return $stock;
    }
}
