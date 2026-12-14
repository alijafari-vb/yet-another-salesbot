<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Core\Database\Db;
use Faoxima\Services\Delivery\ServiceDelivery;
use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use PDO;
use PDOException;
use Throwable;

final class SubscriptionsPage
{
    public const SORTS = [
        'recent:d' => 'جدیدترین',
        'username:a' => 'نام اشتراک',
        'days_remaining:a' => 'روز کمتر',
        'days_remaining:d' => 'روز بیشتر',
        'remaining_bytes:a' => 'حجم کمتر',
        'remaining_bytes:d' => 'حجم بیشتر',
        'expires_at:a' => 'نزدیک‌ترین انقضا',
        'panel_user_id:a' => 'شناسهٔ اشتراک',
    ];

    private const STATUS_ALIASES = ['expired' => 'end_of_time', 'limited' => 'end_of_volume', 'on_hold' => 'send_on_hold'];

    public static function find(PDO $pdo, string $id, bool $lock = false): ?array
    {
        $select = $pdo->prepare('SELECT * FROM invoice WHERE id_invoice = ? AND BINARY id_invoice = ? AND '
            . ServiceSearch::ADMIN_STATUS . ' LIMIT 2' . ($lock ? ' FOR UPDATE' : ''));
        $select->execute([$id, $id]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        return count($rows) === 1 ? $rows[0] : null;
    }

    public static function listing(PDO $pdo, string $owner, string $search, string $status, string $location, int $page,
        int $perPage = 20, string $sort = 'recent:d', bool $online = false, string $product = '', array $maximums = [],
        bool $missing = false, bool $followupOnly = false, bool $showFollowup = false): array
    {
        $where = ServiceSearch::ADMIN_STATUS;
        $params = [];
        if ($owner !== '') {
            $where .= ' AND id_user = :owner';
            $params[':owner'] = $owner;
        }
        if ($status !== '') {
            $params[':status'] = self::normalizeStatus($status);
            $alias = array_search($params[':status'], self::STATUS_ALIASES, true);
            if ($alias === false) {
                $where .= ' AND Status = :status';
            } else {
                $where .= ' AND Status IN (:status, :status_alias)';
                $params[':status_alias'] = $alias;
            }
        }
        if ($location !== '') {
            $where .= ' AND Service_location = :location';
            $params[':location'] = $location;
        }
        if ($missing) $where .= ' AND ' . self::observedMissingScope();
        if ($followupOnly) {
            $where .= ' AND ' . SubscriptionFollowups::STATE_SQL . ' = 1';
        }
        if ($product !== '') {
            $where .= ' AND name_product = :product AND BINARY name_product = :product_exact';
            $params[':product'] = $params[':product_exact'] = $product;
        }
        foreach ($maximums as $metric => $maximum) {
            $where .= ' AND (' . ServiceSearch::cachedMaximumCondition($metric) . ')';
            $params[':maximum_' . $metric] = $maximum;
        }
        if ($search !== '') {
            if ((str_starts_with($search, '@') || preg_match('~^https?://(?:www\.)?(?:t\.me|telegram\.me)/~i', $search))
                && ($telegram = ServiceSearch::telegramUsername($search)) !== null) {
                $condition = 'BINARY id_user IN (SELECT BINARY id FROM user WHERE username = :tg_name)';
                $searchParams = [':tg_name' => $telegram];
            } elseif (str_starts_with(strtolower($search), 'tg:')) {
                $condition = 'id_user = :tg_id';
                $searchParams = [':tg_id' => ServiceSearch::numericId(substr($search, 3))];
            } else {
                [$condition, $searchParams] = ServiceSearch::condition($pdo, $search, $where, $params);
                if (($telegramId = ServiceSearch::numericId($search)) !== null) {
                    $exact = $pdo->prepare("SELECT 1 FROM invoice WHERE $where AND ($condition) LIMIT 1");
                    $exact->execute($params + $searchParams);
                    if ($exact->fetchColumn() === false) {
                        $condition = 'id_user = :tg_id';
                        $searchParams = [':tg_id' => $telegramId];
                    }
                }
            }
            $where .= " AND ($condition)";
            $params += $searchParams;
        }
        $unavailable = 0;
        $unsupported = 0;
        if ($online) {
            [$onlineWhere, $onlineParams, $unavailable, $unsupported] = ServiceSearch::onlineScope($pdo, $where, $params);
            $where .= " AND ($onlineWhere)";
            $params += $onlineParams;
        }
        $count = $pdo->prepare("SELECT COUNT(*) FROM invoice WHERE $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $pages = max(1, (int) ceil($total / $perPage));
        $page = min(max(1, $page), $pages);
        [$metric, $direction] = explode(':', isset(self::SORTS[$sort]) ? $sort : 'recent:d');
        $rows = ServiceSearch::invoicePage($pdo, $where, $params, $perPage, ($page - 1) * $perPage, $metric, $direction === 'a',
            'id_invoice, id_user, username, Service_location, Status, user_info,
             (SELECT u.username FROM user u WHERE u.id = CONVERT(invoice.id_user USING utf8mb4) COLLATE utf8mb4_unicode_ci LIMIT 1) AS owner_username'
                . ($showFollowup ? ', ' . SubscriptionFollowups::STATE_SQL . ' AS needs_followup' : ''),
            liveUsage: false, enrichPage: $search !== '');
        return ['rows' => $rows, 'page' => $page, 'pages' => $pages, 'total' => $total, 'unavailable' => $unavailable, 'unsupported' => $unsupported];
    }

    public static function observedMissingScope(): string
    {
        return "CAST(JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(user_info), user_info, '{}'), '$.admin_missing_at')) AS UNSIGNED) >= UNIX_TIMESTAMP() - 86400";
    }

    public static function panel(array $invoice): array
    {
        $panel = Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
        return is_array($panel) ? $panel : [];
    }

    public static function snapshot(PDO $pdo, object $provider, array $invoice, array $panel): array
    {
        if ($panel === []) {
            return ['state' => 'unavailable'];
        }
        if (($panel['type'] ?? '') === 'Manualsale'
            || ($panel['national_net_status'] ?? '') === 'on_national_net') {
            return ['state' => 'unsupported'];
        }
        if (SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)) {
            return ['state' => 'ambiguous'];
        }
        try {
            $staged = SubscriptionInvoice::stagedPresentation($pdo, $invoice, $panel, usageOnly: true);
            if ($staged !== null && $staged['live'] === null) {
                return ['state' => 'unavailable', 'invoice_status' => $staged['invoice_status']];
            }
            $live = $staged === null ? $provider->DataUser($invoice['Service_location'], $invoice['username'], 'links', (string) $invoice['id_invoice'])
                : $staged['live'];
            $snapshot = ProviderState::snapshotFromDatauser($live, (string) $panel['type']);
        } catch (Throwable $error) {
            return ['state' => 'unavailable'];
        }
        if (empty($snapshot['exists'])) {
            $httpCode = (int) ($live['http_code'] ?? 0);
            $missing = $httpCode === 404 || ($httpCode < 400 && !empty($snapshot['ok']));
            if ($missing && $staged === null) {
                try {
                    SubscriptionInvoice::recordObservedMissing($pdo, $invoice, time());
                } catch (Throwable $error) {
                    error_log('[admin subscription] missing observation could not be saved (' . $error::class . ')');
                }
            }
            return ['state' => $missing ? 'missing' : 'unavailable'];
        }
        if ($snapshot['username'] !== $invoice['username']) {
            return ['state' => 'unavailable'];
        }
        $invoiceStatus = $staged['invoice_status'] ?? $invoice['Status'];
        $cached = json_decode((string) ($invoice['user_info'] ?? ''), true);
        $cachedId = ServiceSearch::cachedPanelUserId($invoice);
        $panelId = ServiceSearch::numericId($live['panel_user_id'] ?? null);
        $oldSample = (int) ($cached['traffic_sample']['checked_at'] ?? 0);
        $started = in_array($invoiceStatus, ['send_on_hold', 'on_hold'], true) && !$snapshot['pending'];
        if ($staged === null && ($cachedId === null || $panelId === $cachedId)
            && ($started || !empty($cached['admin_missing_at']) || $oldSample < time() - 60)) {
            try {
                $invoiceStatus = SubscriptionInvoice::savePanelSnapshot($pdo, $invoice, $live, usageOnly: true, preserveStatus: !$started);
            } catch (Throwable $error) {
                error_log('[admin subscription] provider snapshot persistence failed (' . $error::class . ')');
            }
        }
        $link = $live['subscription_url'] ?? null;
        $snapshot['raw'] = array_intersect_key($snapshot['raw'], ['paused_by' => true]);
        return ['state' => 'live', 'checked_at' => time(), 'invoice_status' => $invoiceStatus,
            'panel_user_id' => ServiceSearch::numericId($live['panel_user_id'] ?? null),
            'online_at' => is_scalar($live['online_at'] ?? null) ? (string) $live['online_at'] : '',
            'link' => ServiceDelivery::rxValidSubscriptionUrl($link) ? ServiceDelivery::rxNormalizeSubscriptionUrl($link) : ''] + $snapshot;
    }

    public static function reservations(PDO $pdo, string $id): array
    {
        return self::optionalRows($pdo, 'SELECT id, status, new_limit_gb, time_day, trigger_type, conditions, trigger_at, policy,
            fulfillment, before_state, result_state, updated_at, last_error, attempt_count, stage FROM queued_renewal
            WHERE id_invoice = ? AND BINARY id_invoice = ? AND (status IN (' . ReservationStore::unresolvedSql() . ")
            OR payment_ref LIKE 'web-admin:%') ORDER BY id DESC LIMIT 10", [$id, $id]);
    }

    public static function detailsHistory(PDO $pdo, string $id): array
    {
        $history = self::optionalRows($pdo, "SELECT op_id, state, before_state, target_state, result_state, finalize_context, finalize_state, updated_at
            FROM renewal_operation WHERE service_key = ? AND BINARY id_invoice = ? AND source = 'admin' ORDER BY id DESC LIMIT 20",
            [ReservationStore::serviceKey($id, '', ''), $id]);
        $status = self::optionalRows($pdo, "SELECT time, status, output FROM service_other
            WHERE type = 'admin_subscription_status' AND BINARY value = ? ORDER BY id DESC LIMIT 20", [$id]);
        return ['reservations' => self::reservations($pdo, $id), 'renewals' => $history, 'status' => $status];
    }

    private static function optionalRows(PDO $pdo, string $sql, array $params): array
    {
        try {
            $query = $pdo->prepare($sql);
            $query->execute($params);
            return $query->fetchAll(PDO::FETCH_ASSOC);
        } catch (PDOException $error) {
            if (!in_array($error->getCode(), ['42S02', '42S22'], true)) {
                throw $error;
            }
            return [];
        }
    }

    public static function statuses(): array
    {
        return [
            'active' => 'فعال', 'sendedwarn' => 'هشدار پایانی', 'disabled' => 'غیرفعال',
            'disablebyadmin' => 'غیرفعال توسط مدیر', 'end_of_time' => 'اتمام زمان', 'expired' => 'اتمام زمان',
            'end_of_volume' => 'اتمام حجم', 'limited' => 'اتمام حجم', 'send_on_hold' => 'در انتظار اولین اتصال',
            'on_hold' => 'در انتظار اولین اتصال', 'disabledn' => 'ناموجود در پنل',
        ];
    }

    public static function statusTone(string $state): string
    {
        return match ($state) {
            'active' => 'good',
            'sendedwarn', 'send_on_hold', 'on_hold' => 'warn',
            'expired', 'end_of_time', 'limited', 'end_of_volume', 'disabledn', 'missing', 'unavailable' => 'danger',
            default => 'neutral',
        };
    }

    public static function normalizeStatus(string $status): string
    {
        return self::STATUS_ALIASES[$status] ?? (isset(self::statuses()[$status]) ? $status : '');
    }

    public static function statusOptions(): array
    {
        return array_diff_key(self::statuses(), self::STATUS_ALIASES);
    }
}
