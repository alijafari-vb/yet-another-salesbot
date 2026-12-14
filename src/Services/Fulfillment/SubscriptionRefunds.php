<?php

namespace Faoxima\Services\Fulfillment;

use Faoxima\Core\Database\SelectCache;
use Faoxima\Core\Support\Formatting;
use Faoxima\Payments\Settlement\Refunds;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Panels\PanelFeatures;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class SubscriptionRefunds
{
    private const OPEN_STATUS = ['active', 'sendedwarn', 'send_on_hold', 'end_of_time', 'end_of_volume', 'disabled', 'disablebyadmin', 'limited', 'expired', 'on_hold'];
    public const EXACT_APPROVAL = 'rebecca_by_id:';

    public static function ensureSchema(PDO $pdo): void
    {
        $columns = $pdo->query('SHOW COLUMNS FROM cancel_service')->fetchAll(PDO::FETCH_COLUMN);
        foreach ([
            'id_invoice' => 'VARCHAR(200) NULL',
            'resolved_at' => 'VARCHAR(20) NULL',
            'refund_amount' => 'BIGINT UNSIGNED NULL',
            'panel_user_id' => 'VARCHAR(20) NULL',
            'notified_at' => 'BIGINT UNSIGNED NULL',
            'requested_at' => 'BIGINT UNSIGNED NULL',
            'request_kind' => "VARCHAR(12) NOT NULL DEFAULT 'refund'",
            'decided_by' => 'VARCHAR(200) NULL',
            'decision_reason' => 'VARCHAR(500) NULL',
        ] as $name => $definition) {
            if (!in_array($name, $columns, true)) {
                try {
                    $pdo->exec("ALTER TABLE cancel_service ADD COLUMN $name $definition");
                } catch (PDOException $error) {
                    if ((int) ($error->errorInfo[1] ?? 0) !== 1060) {
                        throw $error;
                    }
                }
            }
        }
        if ($pdo->query("SHOW INDEX FROM cancel_service WHERE Key_name = 'idx_cancel_invoice'")->fetchColumn() === false) {
            try {
                $pdo->exec('ALTER TABLE cancel_service ADD INDEX idx_cancel_invoice (id_invoice, id)');
            } catch (PDOException $error) {
                if ((int) ($error->errorInfo[1] ?? 0) !== 1061) {
                    throw $error;
                }
            }
        }
    }

    public static function invoice(PDO $pdo, string $order, ?string $owner = null, bool $lock = false): ?array
    {
        $sql = 'SELECT * FROM invoice WHERE id_invoice = ? AND BINARY id_invoice = ?';
        $params = [$order, $order];
        if ($owner !== null) {
            $sql .= ' AND id_user = ?';
            $params[] = $owner;
        }
        $stmt = $pdo->prepare($sql . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function eligible(array $invoice): bool
    {
        return in_array($invoice['Status'] ?? null, ['active', 'sendedwarn', 'send_on_hold', 'on_hold'], true)
            && ($invoice['bottype'] ?? '') !== \Faoxima\Admin\Reporting\ManualSales::INVOICE_TYPE
            && ($invoice['name_product'] ?? '') !== 'سرویس تست';
    }

    public static function register(PDO $pdo, string $order, string $owner, string $reason, ?string $panelUserId): array
    {
        self::ensureSchema($pdo);
        return self::registerExisting($pdo, $order, $owner, $reason, $panelUserId);
    }

    private static function registerExisting(PDO $pdo, string $order, string $owner, string $reason, ?string $panelUserId): array
    {
        $pdo->beginTransaction();
        try {
            $invoice = self::invoice($pdo, $order, $owner, true);
            if ($invoice === null || !self::eligible($invoice)) {
                $pdo->rollBack();
                return ['status' => 'unavailable'];
            }
            $stmt = $pdo->prepare("SELECT id, notified_at FROM cancel_service WHERE id_invoice = ? AND id_user = ?
                AND status IN ('waiting', 'processing') ORDER BY id DESC LIMIT 1");
            $stmt->execute([$order, $owner]);
            $existing = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($existing) {
                $pdo->commit();
                return ['status' => $existing['notified_at'] ? 'duplicate' : 'notify', 'id' => (int) $existing['id']];
            }

            $stmt = $pdo->prepare("INSERT INTO cancel_service (id_user, username, description, status, id_invoice, panel_user_id, requested_at)
                VALUES (?, ?, ?, 'waiting', ?, ?, ?)");
            $stmt->execute([$owner, $invoice['username'], mb_substr(trim($reason), 0, 500), $order, $panelUserId, time()]);
            $id = (int) $pdo->lastInsertId();
            $pdo->commit();
            return ['status' => 'notify', 'id' => $id];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public static function registerNational(PDO $pdo, string $order): ?int
    {
        self::ensureSchema($pdo);
        $pdo->beginTransaction();
        try {
            $invoice = self::invoice($pdo, $order, lock: true);
            if (($invoice['Status'] ?? null) !== 'nm_refund_pending') {
                $pdo->rollBack();
                return null;
            }
            $existing = $pdo->prepare("SELECT id FROM cancel_service WHERE id_invoice = ? AND BINARY id_invoice = ?
                AND request_kind = 'national' AND status IN ('waiting','processing') ORDER BY id DESC LIMIT 1");
            $existing->execute([$order, $order]);
            $id = $existing->fetchColumn();
            if ($id === false) {
                $insert = $pdo->prepare("INSERT INTO cancel_service (id_user, username, description, status, id_invoice, request_kind)
                    VALUES (?, ?, '', 'waiting', ?, 'national')");
                $insert->execute([$invoice['id_user'], $invoice['username'], $order]);
                $id = $pdo->lastInsertId();
            }
            $pdo->commit();
            return (int) $id;
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
    }

    public static function panelState(PDO $pdo, $provider, array $invoice): array
    {
        if (self::isStock($pdo, $invoice)) {
            return ['status' => 'on_hold'];
        }
        if ($provider instanceof ManagePanel) {
            try {
                $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
                if ($claim !== null) {
                    return $claim->invoiceUser($invoice, true);
                }
            } catch (Throwable) {
                return ['status' => 'Unsuccessful', 'msg' => 'staged_rebecca_identity_unverified'];
            }
        }
        $live = $provider->DataUser($invoice['Service_location'], $invoice['username'], 'links', (string) $invoice['id_invoice']);
        if (!empty($live['status']) && $live['status'] !== 'Unsuccessful') {
            $live['panel_user_id'] = ServiceSearch::livePanelUserId($pdo, $invoice, $live['panel_user_id'] ?? null);
        }
        return $live;
    }

    private static function isStock(PDO $pdo, array $invoice): bool
    {
        if (!empty($invoice['source_panel_code']) && !empty($invoice['user_info'])) {
            return true;
        }
        if (empty($invoice['user_info']) && empty($invoice['source_panel_code'])) {
            return false;
        }
        try {
            $stmt = $pdo->prepare('SELECT 1 FROM nm_config_stock WHERE assigned_invoice = ? LIMIT 1');
            $stmt->execute([$invoice['id_invoice']]);
            return $stmt->fetchColumn() !== false;
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? null) !== '42S02') {
                throw $error;
            }
            return false;
        }
    }

    public static function submit(PDO $pdo, $provider, array $invoice, string $owner, string $reason, ?string $token = null): array
    {
        if ((string) ($invoice['id_user'] ?? '') !== $owner || !self::eligible($invoice)
            || !PanelFeatures::panel_feature_enabled($invoice['Service_location'], 'refund')) {
            return ['status' => 'unavailable'];
        }
        try {
            $claim = $provider instanceof ManagePanel ? RebeccaAccountClaims::forInvoice($pdo, $invoice) : null;
            $registered = $claim === null ? self::submitObserved($pdo, $provider, $invoice, $owner, $reason)
                : $claim->withInvoiceWriter($invoice, static function (array $current) use ($pdo, $claim, $owner, $reason): array {
                    if (!self::eligible($current) || self::isStock($pdo, $current)) {
                        return ['status' => 'unavailable'];
                    }
                    $existing = $pdo->prepare("SELECT id FROM cancel_service WHERE BINARY id_invoice=? AND BINARY id_user=?
                        AND BINARY username=? AND status IN ('waiting','processing') LIMIT 2");
                    $existing->execute([$current['id_invoice'], $owner, $current['username']]);
                    $requests = $existing->fetchAll(PDO::FETCH_COLUMN);
                    if (count($requests) > 1 || SubscriptionInvoice::stagedPending($pdo, $current, ['refund' => $requests[0] ?? 0]) !== null) {
                        return ['status' => 'review_required'];
                    }
                    $live = $claim->invoiceUser($current);
                    if (!in_array($live['status'], ['active','on_hold'], true)) {
                        return ['status' => 'unavailable'];
                    }
                    return self::registerExisting($pdo, $current['id_invoice'], $owner, $reason, $live['panel_user_id']);
                });
        } catch (Throwable) {
            return ['status' => 'review_required'];
        }
        if ($registered['status'] !== 'notify') {
            return $registered;
        }
        return self::notifySubmitted($pdo, $invoice, $registered['id'], $token);
    }

    private static function submitObserved(PDO $pdo, object $provider, array $invoice, string $owner, string $reason): array
    {
        $live = self::panelState($pdo, $provider, $invoice);
        if (!in_array($live['status'] ?? '', ['active', 'on_hold'], true)) {
            return ['status' => ($live['status'] ?? '') === 'Unsuccessful' ? 'panel_unavailable' : 'unavailable'];
        }
        $liveId = ServiceSearch::numericId($live['panel_user_id'] ?? null);
        $savedId = ServiceSearch::cachedPanelUserId($invoice);
        if ($savedId !== null && $liveId !== null && $liveId !== $savedId) {
            return ['status' => 'review_required'];
        }
        return self::register($pdo, $invoice['id_invoice'], $owner, $reason, $liveId);
    }

    private static function notifySubmitted(PDO $pdo, array $invoice, int $id, ?string $token): array
    {
        $request = self::request($pdo, $id);
        $sent = false;
        foreach ($pdo->query("SELECT DISTINCT id_admin FROM admin WHERE rule = 'administrator'")->fetchAll(PDO::FETCH_COLUMN) as $admin) {
            try {
                $message = telegram('sendMessage', [
                    'chat_id' => $admin, 'parse_mode' => 'HTML', '_rx_curl_timeout' => 8,
                    'text' => self::summary($request, $invoice), 'reply_markup' => self::keyboard($id),
                ], $token);
                $sent = !empty($message['ok']) || $sent;
            } catch (Throwable $error) {
                error_log('Subscription refund notification failed for ' . $registered['id'] . ': ' . $error->getMessage());
            }
        }
        if ($sent) {
            $pdo->prepare('UPDATE cancel_service SET notified_at = ? WHERE id = ?')->execute([time(), $id]);
        }
        return ['status' => $sent ? 'submitted' : 'delivery_failed', 'id' => $id];
    }

    public static function message(string $status): string
    {
        return match ($status) {
            'submitted' => '✅ درخواست بازگشت وجه برای بررسی مدیر ثبت شد.',
            'duplicate' => 'برای این اشتراک یک درخواست بازگشت وجه در حال بررسی است.',
            'panel_unavailable' => 'وضعیت اشتراک از پنل دریافت نشد. دوباره تلاش کنید.',
            'delivery_failed' => 'درخواست ثبت شد؛ ارسال اعلان به مدیر انجام نشد. دوباره تلاش کنید.',
            'busy' => 'عملیات دیگری روی این اشتراک در حال انجام است. چند لحظه بعد دوباره بررسی کنید.',
            'queued_renewal' => 'ابتدا وضعیت تمدید رزرو‌شدهٔ این اشتراک را مشخص کنید.',
            'manual_amount_required' => 'با توجه به روش تمدید یا اطلاعات موجود، مبلغ را پس از بررسی دستی تعیین کنید.',
            'review_required' => 'تطابق سفارش با اشتراک پنل نیاز به بررسی دارد. مبلغی به کیف پول اضافه نشد.',
            'processing' => 'انجام عملیات در پنل تأیید نشد. برای ادامه، همین درخواست را دوباره تأیید کنید.',
            'closed' => 'این درخواست قبلاً بررسی شده یا سفارش مرتبط در دسترس نیست.',
            default => 'درخواست بازگشت وجه برای این اشتراک در حال حاضر قابل انجام نیست.',
        };
    }

    public static function request(PDO $pdo, int $id, bool $lock = false): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM cancel_service WHERE id = ?' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute([$id]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function summary(array $request, array $invoice): string
    {
        $esc = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        return "💎 <b>درخواست بازگشت وجه</b>\n\n"
            . 'نام اشتراک: <code>' . $esc($request['username']) . "</code>\n"
            . 'شماره سفارش: <code>' . $esc($request['id_invoice']) . "</code>\n"
            . 'شناسهٔ تلگرام کاربر: <code>' . $esc($request['id_user']) . "</code>\n"
            . 'پنل: ' . $esc($invoice['Service_location']) . "\n"
            . 'مبلغ ثبت‌شدهٔ سفارش: ' . Formatting::rxFormatToman($invoice['price_product']) . " تومان\n"
            . (trim((string) $request['description']) !== '' ? "\nتوضیحات کاربر: " . $esc($request['description']) : '');
    }

    public static function keyboard(int $id, bool $processing = false): string
    {
        $rows = [
            [['text' => $processing ? 'ادامهٔ بازگشت وجه' : 'محاسبهٔ مبلغ از باقیمانده', 'callback_data' => "subrf:auto:$id"]],
        ];
        if (!$processing) {
            $rows[] = [
                ['text' => 'تعیین مبلغ', 'callback_data' => "subrf:manual:$id"],
                ['text' => 'رد درخواست', 'callback_data' => "subrf:reject:$id"],
            ];
        }
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }

    public static function legacyRequest(PDO $pdo, string $order): ?array
    {
        self::ensureSchema($pdo);
        $pdo->beginTransaction();
        try {
            $invoice = self::invoice($pdo, $order, null, true);
            if ($invoice === null || !self::eligible($invoice)) {
                $pdo->rollBack();
                return null;
            }
            $stmt = $pdo->prepare("SELECT * FROM cancel_service WHERE id_user = ? AND BINARY username = ?
                AND (id_invoice = ? OR id_invoice IS NULL) AND status IN ('waiting', 'processing') ORDER BY id_invoice DESC, id DESC LIMIT 2 FOR UPDATE");
            $stmt->execute([$invoice['id_user'], $invoice['username'], $order]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $request = $rows[0] ?? null;
            if ($request && $request['id_invoice'] === null) {
                $other = $pdo->prepare('SELECT COUNT(*) FROM invoice WHERE id_user = ? AND BINARY username = ?');
                $other->execute([$invoice['id_user'], $invoice['username']]);
                if (count($rows) !== 1 || (int) $other->fetchColumn() !== 1) {
                    $pdo->rollBack();
                    return null;
                }
                $pdo->prepare('UPDATE cancel_service SET id_invoice = ?, notified_at = ? WHERE id = ?')
                    ->execute([$order, time(), $request['id']]);
                $request['id_invoice'] = $order;
            }
            $pdo->commit();
            return $request;
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $error;
        }
    }

    public static function automaticQuote(PDO $pdo, array $invoice, array $live): ?int
    {
        $now = time();
        // Avoid making a proposal obsolete every second while the administrator reads it.
        return self::calculateAutomaticAmount($pdo, $invoice, $live, intdiv($now, 60) * 60, $now);
    }

    public static function automaticAmount(PDO $pdo, array $invoice, array $live, int $now): ?int
    {
        return self::calculateAutomaticAmount($pdo, $invoice, $live, $now);
    }

    private static function isRebeccaPanel(array $invoice, array $live): bool
    {
        if (array_key_exists('rebecca_refund_evidence', $live)) {
            return true;
        }
        if (empty($invoice['Service_location'])) {
            return false;
        }
        $panel = \Faoxima\Core\Database\Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
        return ($panel['type'] ?? '') === 'rebecca';
    }

    private static function rebeccaRefundState(array $invoice, array $live): ?array
    {
        // Legacy server-side providers can supply explicit typed values. The native driver always supplies evidence.
        $evidence = array_key_exists('rebecca_refund_evidence', $live) ? $live['rebecca_refund_evidence'] : [
            'username' => $live['username'] ?? $invoice['username'],
            'status' => $live['status'] ?? null,
            'usage_bytes' => $live['used_traffic'] ?? null,
            'data_limit' => $live['data_limit'] ?? null,
            'expire' => $live['expire'] ?? null,
        ];
        $id = ServiceSearch::numericId($live['panel_user_id'] ?? null);
        $cached = ServiceSearch::cachedPanelUserId($invoice);
        if (($evidence['username'] ?? null) !== $invoice['username'] || $id === null || ($cached !== null && $id !== $cached)
            || !in_array($evidence['status'] ?? null, ['active', 'expired', 'limited', 'disabled'], true)
            || !is_int($evidence['usage_bytes'] ?? null) || $evidence['usage_bytes'] <= 0
            || !is_int($evidence['data_limit'] ?? null) || $evidence['data_limit'] < 0
            || !is_int($evidence['expire'] ?? null) || $evidence['expire'] < 0) {
            return null;
        }
        return [
            'status' => $evidence['status'],
            'used_traffic' => $evidence['usage_bytes'],
            'data_limit' => $evidence['data_limit'],
            'expire' => $evidence['expire'],
        ];
    }

    private static function calculateAutomaticAmount(PDO $pdo, array $invoice, array $live, int $now, ?int $quoteTime = null): ?int
    {
        $rebecca = self::isRebeccaPanel($invoice, $live)
            && !(($live['status'] ?? '') === 'on_hold' && self::isStock($pdo, $invoice));
        if ($rebecca) {
            $live = self::rebeccaRefundState($invoice, $live);
            if ($live === null) {
                return null;
            }
        } elseif ($quoteTime !== null && ($live['expire'] ?? 0) > 0 && (int) $live['expire'] <= $quoteTime) {
            return 0;
        }
        if (($invoice['bottype'] ?? '') === \Faoxima\Admin\Reporting\ManualSales::INVOICE_TYPE
            || !in_array($live['status'] ?? '', ['active', 'on_hold', 'expired', 'limited', 'disabled'], true)) {
            return null;
        }
        $stmt = $pdo->prepare("SELECT type, time, price, value, output FROM service_other
            WHERE id_user = ? AND BINARY username = ? AND status IN ('paid','done')
            AND type IN ('extend_user', 'extra_user', 'extra_time_user')
            AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value), value, NULL), '$.invoice_id')) = ?
            ORDER BY id DESC");
        $stmt->execute([$invoice['id_user'], $invoice['username'], $invoice['id_invoice']]);
        $events = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $price = max(0, (int) $invoice['price_product']);
        $term = $invoice['Service_time'] ?? 0;
        $renewedAt = null;
        foreach ($events as $event) {
            if ($event['type'] !== 'extend_user') {
                continue;
            }
            $outcome = json_decode((string) $event['output'], true);
            $terms = json_decode((string) $event['value'], true);
            $settledAt = SubscriptionInvoice::paymentTime((string) $event['time']);
            if ($renewedAt !== null && $settledAt !== null && $settledAt <= $renewedAt) {
                continue;
            }
            if (!is_array($outcome) || empty($outcome['status']) || !empty($outcome['queued'])
                || !empty($outcome['pending_verification']) || $settledAt === null
                || !is_numeric($terms['Service_time'] ?? null) || !is_numeric($event['price'])) {
                return null;
            }
            // The provider's remaining quota cannot be attributed to individual purchases
            // after a renewal that kept, added to, or reserved any previous quota.
            $policy = $outcome['renewal_plan']['policy'] ?? $outcome['plan']['policy'] ?? $terms['renewal_policy'] ?? null;
            if ($policy !== 'reset_all') {
                return null;
            }
            $price = max(0, (int) $event['price']);
            $term = $terms['Service_time'];
            $renewedAt = $settledAt;
        }
        foreach ($events as $event) {
            if ($event['type'] === 'extend_user') {
                continue;
            }
            $paidAt = SubscriptionInvoice::paymentTime((string) $event['time']);
            if ($renewedAt !== null && $paidAt === null) {
                return null;
            }
            if ($renewedAt === null || $paidAt >= $renewedAt) {
                $price += max(0, (int) $event['price']);
            }
        }
        if ($live['status'] === 'on_hold') {
            return $price;
        }
        $limit = (int) ($live['data_limit'] ?? 0);
        $expire = (int) ($live['expire'] ?? 0);
        $days = (float) $term;
        if ($rebecca && $expire > 0) {
            if (!is_numeric($term) || !is_finite($days) || $days <= 0) {
                return null;
            }
            if ($quoteTime !== null && $expire <= $quoteTime) {
                return 0;
            }
        }
        if ($limit <= 0 && $expire <= 0) {
            return null;
        }
        return RefundAmountCalculation::legacyRemaining($price, $limit, $expire, $days, $live['used_traffic'] ?? 0, $now);
    }

    public static function reject(PDO $pdo, int $id, ?string $actor = null, ?string $reason = null): bool
    {
        self::ensureSchema($pdo);
        $request = self::request($pdo, $id);
        $national = ($request['request_kind'] ?? '') === 'national';
        if (!$request || $request['status'] !== 'waiting') {
            return false;
        }
        $pdo->beginTransaction();
        try {
            if ($national) {
                $invoice = self::invoice($pdo, $request['id_invoice'], $request['id_user'], true);
                if (($invoice['Status'] ?? '') !== 'nm_refund_pending') {
                    $pdo->rollBack();
                    return false;
                }
            }
            $stmt = $pdo->prepare("UPDATE cancel_service SET status = 'reject', resolved_at = ?, decided_by = ?, decision_reason = ?
                WHERE id = ? AND status = 'waiting' AND id_invoice IS NOT NULL");
            $stmt->execute([time(), $actor, $reason === null ? null : mb_substr(trim($reason), 0, 500), $id]);
            if ($stmt->rowCount() !== 1) {
                $pdo->rollBack();
                return false;
            }
            if ($national) {
                $pdo->prepare("UPDATE invoice SET Status = 'active' WHERE id_invoice = ? AND BINARY id_invoice = ? AND id_user = ?")
                    ->execute([$request['id_invoice'], $request['id_invoice'], $request['id_user']]);
            }
            $pdo->commit();
        } catch (Throwable $error) {
            $pdo->rollBack();
            throw $error;
        }
        if ($national) {
            SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $request['id_invoice']);
        }
        return true;
    }

    public static function approve(PDO $pdo, $provider, int $id, int $amount, bool $automatic = false, ?string $actor = null): array
    {
        // Provider adapters keep the original settlement contract. The first-party
        // facade supplies the staged capability on its configured database.
        try {
            $stagedRuntime = $provider instanceof ManagePanel && RebeccaAccountClaims::available($pdo);
        } catch (Throwable) {
            return ['status' => 'review_required'];
        }
        if (!$stagedRuntime && $provider instanceof ManagePanel) {
            try {
                $withdrawnRequest = self::request($pdo, $id);
                if (!empty($withdrawnRequest['id_invoice']) && (self::exactApproval($withdrawnRequest)
                    || SubscriptionInvoice::hasStagedAttempt($pdo, $withdrawnRequest))) {
                    return ['status' => 'review_required'];
                }
            } catch (PDOException $error) {
                if ($error->getCode() !== '42S02') {
                    return ['status' => 'review_required'];
                }
            }
        }
        if (!$stagedRuntime) {
            self::ensureSchema($pdo);
        }
        if ($amount < 0 || $amount > 2147483647) {
            return ['status' => 'manual_amount_required'];
        }
        if (!$stagedRuntime) {
            \Faoxima\Admin\Reporting\Statistics::rx_stats_ensure_sales_history($pdo);
        }
        $request = self::request($pdo, $id);
        if (empty($request['id_invoice']) || !in_array($request['status'], ['waiting', 'processing'], true)) {
            return ['status' => 'closed'];
        }
        $invoiceId = $request['id_invoice'];
        if (!SubscriptionInvoice::holdChange($pdo, $invoiceId)) {
            return ['status' => 'busy'];
        }
        try {
            if ($stagedRuntime) {
                try {
                    $invoice = self::invoice($pdo, $invoiceId, $request['id_user']);
                    $claim = $invoice === null ? null : RebeccaAccountClaims::forInvoice($pdo, $invoice);
                    if ($claim !== null) {
                        if (array_diff(['refund_amount','decided_by','panel_user_id','resolved_at','request_kind','decision_reason'], array_keys($request))
                            || self::isStock($pdo, $invoice) || $request['username'] !== $invoice['username']) {
                            return ['status' => 'review_required'];
                        }
                        return $claim->withInvoiceWriter($invoice,
                            static fn (array $current): array => SubscriptionInvoice::stagedPending($pdo, $current, ['refund' => $id]) !== null
                                ? ['status' => 'review_required']
                                : self::settle($pdo, $provider, $request, $amount, $automatic, $actor, $claim));
                    }
                    if (self::exactApproval($request)) {
                        return ['status' => 'review_required'];
                    }
                } catch (Throwable) {
                    return ['status' => 'review_required'];
                }
                self::ensureSchema($pdo);
                \Faoxima\Admin\Reporting\Statistics::rx_stats_ensure_sales_history($pdo);
            }
            return self::settle($pdo, $provider, $request, $amount, $automatic, $actor);
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $invoiceId);
        }
    }

    private static function exactApproval(array $request): bool
    {
        return str_starts_with((string) ($request['decision_reason'] ?? ''), self::EXACT_APPROVAL);
    }

    private static function settle(PDO $pdo, object $provider, array $request, int $amount, bool $automatic, ?string $actor, ?RebeccaAccountClaims $stagedClaim = null): array
    {
        $id = (int) $request['id'];
        $invoiceId = $request['id_invoice'];
        $national = ($request['request_kind'] ?? '') === 'national';
        $resuming = $request['status'] === 'processing';
        $freshRebeccaAutomatic = false;
        $approvedPanel = null;
        $claimPanelUserId = null;
        $approval = null;
        $open = $national ? ['nm_refund_pending'] : self::OPEN_STATUS;
        if (SubscriptionInvoice::hasOpenTransfer($pdo, $invoiceId)) {
            return ['status' => 'busy'];
        }
        if (\Faoxima\Core\Database\Db::rxTableColumnPresent($pdo, 'queued_renewal', 'id_invoice')) {
            $queued = $pdo->prepare("SELECT 1 FROM queued_renewal WHERE id_invoice = ? AND status IN ("
                . \Faoxima\Services\Renewal\ReservationStore::unresolvedSql() . ') LIMIT 1');
            $queued->execute([$invoiceId]);
            if ($queued->fetchColumn() !== false) {
                return ['status' => 'queued_renewal'];
            }
        }
        if ($request['status'] === 'waiting') {
            $invoice = self::invoice($pdo, $invoiceId, $request['id_user']);
            if ($invoice === null || $invoice['username'] !== $request['username'] || !in_array($invoice['Status'], $open, true)) {
                return ['status' => 'closed'];
            }
            if (!self::isStock($pdo, $invoice)) {
                $live = self::panelState($pdo, $provider, $invoice);
                $liveId = ServiceSearch::numericId($live['panel_user_id'] ?? null);
                $expected = ServiceSearch::numericId($request['panel_user_id'] ?? null) ?? ServiceSearch::cachedPanelUserId($invoice);
                $rebecca = self::isRebeccaPanel($invoice, $live);
                $freshRebeccaAutomatic = $automatic && !$national && $rebecca;
                $approvedPanel = $invoice['Service_location'];
                if (($live['status'] ?? 'Unsuccessful') === 'Unsuccessful' || ($rebecca && $liveId === null)) {
                    return ['status' => $freshRebeccaAutomatic ? 'review_required' : 'panel_unavailable'];
                }
                if (($freshRebeccaAutomatic && $expected === null) || ($expected !== null && $liveId !== $expected)
                    || SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)) {
                    return ['status' => 'review_required'];
                }
                if ($expected === null && $liveId !== null) {
                    $claimPanelUserId = $liveId;
                }
            } else {
                $live = ['status' => 'on_hold'];
            }
            if ($automatic) {
                $currentAmount = $national ? (int) $invoice['price_product'] : self::automaticQuote($pdo, $invoice, $live);
                if ($currentAmount === null) {
                    return ['status' => 'manual_amount_required'];
                }
                if ($amount !== $currentAmount) {
                    return ['status' => 'quote_changed', 'amount' => $currentAmount];
                }
            }
        }
        if ($stagedClaim !== null) {
            $exact = $invoice ?? self::invoice($pdo, $invoiceId, $request['id_user']);
            if ($exact === null) {
                return ['status' => 'review_required'];
            }
            $identity = $stagedClaim->invoiceEvidence($exact, removal: $resuming);
            $approval = self::EXACT_APPROVAL . hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR));
            if ($resuming && self::exactApproval($request) && !hash_equals($approval, $request['decision_reason'])) {
                return ['status' => 'review_required'];
            }
            $claimPanelUserId = $identity['id'];
            $claim = $pdo->prepare("UPDATE cancel_service SET status='processing', refund_amount=?, decided_by=?,
                panel_user_id=COALESCE(panel_user_id,?), decision_reason=? WHERE id=? AND status='waiting'");
            $claim->execute([$amount, $actor, $claimPanelUserId, $approval, $id]);
        } else {
            $claim = $pdo->prepare("UPDATE cancel_service SET status = 'processing', refund_amount = ?, decided_by = ?,"
                . "\n            panel_user_id = COALESCE(panel_user_id, ?)"
                . "\n            WHERE id = ? AND status = 'waiting'");
            $claim->execute([$amount, $actor, $claimPanelUserId, $id]);
        }
        if ($request['status'] === 'waiting' && $claim->rowCount() !== 1) return ['status' => 'closed'];

        if ($stagedClaim !== null) {
            if ($resuming && filter_var($request['refund_amount'], FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 0, 'max_range' => 2147483647]]) === false) {
                return ['status' => 'review_required'];
            }
            // Verify that the existing sales snapshot is writable without bootstrap DDL.
            $history = $pdo->query("SHOW COLUMNS FROM invoice_sales_history LIKE 'settled_at'");
            if ($history === false || $history->fetchColumn() === false) {
                return ['status' => 'review_required'];
            }
            $stagedInvoice = self::invoice($pdo, $invoiceId, $request['id_user']);
            if ($stagedInvoice === null || $stagedInvoice['username'] !== $request['username']
                || !in_array($stagedInvoice['Status'], $open, true) || self::isStock($pdo, $stagedInvoice)) {
                return ['status' => 'review_required'];
            }
            $live = $stagedClaim->invoiceUser($stagedInvoice, true);
            $expected = $resuming ? ServiceSearch::numericId($request['panel_user_id'] ?? null)
                : ServiceSearch::cachedPanelUserId($stagedInvoice);
            if ($expected === null || ($live['panel_user_id'] ?? '') !== $expected) {
                return ['status' => 'review_required'];
            }
            if (!$stagedClaim->removeInvoice($stagedInvoice, ['refund' => $id])) {
                return ['status' => 'processing'];
            }
        }

        $previousRequest = $request;
        $pdo->beginTransaction();
        try {
            $invoice = self::invoice($pdo, $invoiceId, $request['id_user'], true);
            $request = self::request($pdo, $id, true);
            if ($invoice === null || !$request || $request['status'] !== 'processing' || $invoice['username'] !== $request['username']
                || !in_array($invoice['Status'], $open, true)) {
                $pdo->rollBack();
                return ['status' => 'closed'];
            }
            $panel = $invoice['Service_location'];
            $name = $invoice['username'];
            $openInvoice = "Status IN ('" . implode("','", $open) . "')";
            $stock = self::isStock($pdo, $invoice);
            if ($freshRebeccaAutomatic && ($stock || $panel !== $approvedPanel)) {
                self::restoreUnstartedRequest($pdo, $previousRequest);
                return ['status' => 'review_required'];
            }
            if (!$stock && $stagedClaim === null) {
                $other = $pdo->prepare('SELECT 1 FROM invoice WHERE Service_location = ? AND BINARY username = ?
                    AND id_invoice <> ? AND Status IN (' . implode(',', array_map($pdo->quote(...), [...self::OPEN_STATUS, 'nm_refund_pending'])) . ') LIMIT 1');
                $other->execute([$panel, $name, $invoiceId]);
                if ($other->fetchColumn() !== false) {
                    if ($freshRebeccaAutomatic) {
                        self::restoreUnstartedRequest($pdo, $previousRequest);
                    } else {
                        $pdo->rollBack();
                    }
                    return ['status' => 'review_required'];
                }
                $live = self::panelState($pdo, $provider, $invoice);
                $expected = ServiceSearch::numericId($request['panel_user_id'] ?? null) ?? ServiceSearch::cachedPanelUserId($invoice);
                $actual = ServiceSearch::numericId($live['panel_user_id'] ?? null);
                $rebecca = self::isRebeccaPanel($invoice, $live);
                $missing = ($live['status'] ?? '') === 'Unsuccessful' && ((int) ($live['http_code'] ?? 0) === 404
                    || (!$rebecca && strcasecmp((string) ($live['msg'] ?? ''), 'User not found') === 0));
                if ($resuming && !$national && $rebecca) {
                    $storedAmount = filter_var($request['refund_amount'], FILTER_VALIDATE_INT,
                        ['options' => ['min_range' => 0, 'max_range' => 2147483647]]);
                    if (!$missing || $expected === null || $storedAmount === false) {
                        $pdo->rollBack();
                        return ['status' => 'review_required'];
                    }
                }
                if ($freshRebeccaAutomatic) {
                    $currentAmount = self::automaticQuote($pdo, $invoice, $live);
                    $sameAccount = $rebecca && $expected !== null && $actual === $expected;
                    if (!$sameAccount || $currentAmount !== $amount) {
                        self::restoreUnstartedRequest($pdo, $previousRequest);
                        if (!$sameAccount) {
                            return ['status' => 'review_required'];
                        }
                        return $currentAmount === null ? ['status' => 'manual_amount_required']
                            : ['status' => 'quote_changed', 'amount' => $currentAmount];
                    }
                }
                if (!$missing && $expected !== null && $actual !== $expected) {
                    $pdo->rollBack();
                    return ['status' => ($live['status'] ?? '') === 'Unsuccessful' ? 'processing' : 'review_required'];
                }
                if (!$missing && ($live['status'] ?? 'Unsuccessful') === 'Unsuccessful') {
                    $pdo->rollBack();
                    return ['status' => 'processing'];
                }
                if (!$missing && ($provider->RemoveUser($panel, $name)['status'] ?? '') !== 'successful') {
                    $pdo->rollBack();
                    return ['status' => 'processing'];
                }
            }

            if ($stagedClaim === null) {
                \Faoxima\Admin\Reporting\Statistics::snapshotPurchase($pdo, (string) $invoiceId);
            } else {
                [$sql, $params] = \Faoxima\Admin\Reporting\Statistics::snapshotStatement((string) $invoiceId);
                $pdo->prepare($sql)->execute($params);
            }
            $amount = (int) $request['refund_amount'];
            if (Refunds::invoiceOnce($pdo, $invoiceId,
                "UPDATE invoice SET Status = 'removedbyadmin' WHERE id_invoice = ? AND id_user = ? AND " . $openInvoice,
                [$invoiceId, $invoice['id_user']], $invoice['id_user'], $amount, 'بازگشت وجه اشتراک با تأیید مدیر'
            ) !== 'refunded') {
                throw new RuntimeException('subscription refund could not be settled');
            }
            if ($approval !== null && self::exactApproval($request)) {
                $pdo->prepare("UPDATE cancel_service SET status='accept', resolved_at=?, decision_reason=NULL WHERE id=?")
                    ->execute([time(), $id]);
            } else {
                $pdo->prepare("UPDATE cancel_service SET status = 'accept', resolved_at = ? WHERE id = ?")->execute([time(), $id]);
            }
            $pdo->commit();
            SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $invoiceId);
            try {
                ServiceReversal::refundHardDeleteService($pdo, $panel, $name, $invoiceId);
            } catch (Throwable $error) {
                error_log('Subscription refund cleanup for ' . $id . ': ' . $error->getMessage());
            }
            return ['status' => 'refunded', 'amount' => $amount, 'invoice' => $invoice];
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Subscription refund ' . $id . ': ' . $error->getMessage());
            return ['status' => 'processing'];
        }
    }

    private static function restoreUnstartedRequest(PDO $pdo, array $request): void
    {
        // Only a new claim which has not called the provider can return to waiting here.
        $pdo->prepare("UPDATE cancel_service SET status = 'waiting', refund_amount = ?, decided_by = ?, panel_user_id = ?
            WHERE id = ? AND status = 'processing'")->execute([
                $request['refund_amount'], $request['decided_by'], $request['panel_user_id'], $request['id'],
            ]);
        $pdo->commit();
    }
}
