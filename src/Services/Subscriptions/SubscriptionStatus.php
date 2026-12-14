<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Core\Cache\RedisCache;
use Faoxima\Core\Database\Db;
use Faoxima\Services\Panels\PanelFeatures;
use PDO;
use Throwable;
use Faoxima\Payments\Fulfillment\Store;

final class SubscriptionStatus
{
    public static function change(PDO $pdo, object $provider, array $invoice, string $desired, bool $asAdmin = false): array
    {
        $id = (string) $invoice['id_invoice'];
        if (!in_array($desired, ['active', 'disabled'], true)) {
            return ['code' => 409, 'message' => 'وضعیت موردنظر معتبر نیست.'];
        }
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return ['code' => 409, 'message' => 'تغییر دیگری برای این اشتراک در حال انجام است. چند لحظه بعد دوباره تلاش کنید.'];
        }
        try {
            return self::changeLocked($pdo, $provider, $invoice, $id, $desired, $asAdmin);
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    private static function changeLocked(PDO $pdo, object $provider, array $invoice, string $id, string $desired, bool $asAdmin): array
    {
        if (SubscriptionInvoice::hasOpenTransfer($pdo, $id)) {
            return ['code' => 409, 'message' => 'تغییر دیگری برای این اشتراک در حال انجام است. چند لحظه بعد دوباره تلاش کنید.'];
        }
        $previousPanel = $invoice['Service_location'];
        $invoice = SubscriptionInvoice::find($pdo, (string) $invoice['id_user'], (string) $invoice['username'], $id);
        if ($invoice === null || $invoice['Service_location'] !== $previousPanel || SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)) {
            return ['code' => 409, 'message' => 'هویت اشتراک قابل تأیید نیست.'];
        }
        $panel = Db::select('marzban_panel', '*', 'name_panel', $invoice['Service_location'], 'select');
        if (!is_array($panel) || (!$asAdmin && (($invoice['Status'] ?? '') === 'disablebyadmin'
            || !PanelFeatures::panel_feature_enabled($panel, 'changeservice')))) {
            return ['code' => 409, 'message' => 'تغییر وضعیت این اشتراک در دسترس نیست.'];
        }

        try {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
            if ($claim !== null) {
                $status = $asAdmin && $desired === 'disabled' ? 'disablebyadmin' : $desired;
                return self::changeStaged($pdo, $provider, $claim, $invoice, $desired, $status);
            }
        } catch (Throwable) {
            return ['code' => 409, 'message' => 'هویت اشتراک در ربکا تأیید نشد.'];
        }
        $location = (string) $invoice['Service_location'];
        $name = (string) $invoice['username'];
        $live = $provider->DataUser($location, $name, 'links', $id);
        if (($live['username'] ?? $name) !== $name) {
            return ['code' => 502, 'message' => 'هویت اشتراک در پاسخ پنل تأیید نشد.'];
        }
        $current = $live['status'] ?? '';
        if ($current === 'on_hold' || (!$asAdmin && $desired === 'disabled' && $current === 'active'
            && !$provider->HasLiveConnectionHistory($panel, $live))) {
            return ['code' => 409, 'message' => 'ابتدا یک‌بار به اشتراک متصل شوید و سپس دوباره تلاش کنید.'];
        }
        if (!in_array($current, ['active', 'disabled', 'limited', 'expired'], true)) {
            return ['code' => 502, 'message' => 'دریافت وضعیت اشتراک از پنل ممکن نشد.'];
        }
        if ($current !== $desired) {
            $change = $provider->Change_status($name, $location, $desired === 'active');
            if (($change['code'] ?? '') === 'not_connected') {
                return ['code' => 409, 'message' => 'ابتدا یک‌بار به اشتراک متصل شوید و سپس دوباره تلاش کنید.'];
            }
            self::invalidate($location, $name, $id);
            $after = $provider->DataUser($location, $name, 'links', $id);
            if (($after['status'] ?? '') !== $desired || ($after['username'] ?? $name) !== $name) {
                return ['code' => 502, 'message' => 'وضعیت جدید اشتراک تأیید نشد. جزئیات اشتراک را دوباره باز کنید.'];
            }
        }

        $localStatus = $asAdmin && $desired === 'disabled' ? 'disablebyadmin' : $desired;
        if ($invoice['Status'] !== $localStatus) {
            Db::update('invoice', 'Status', $localStatus, 'id_invoice', $id);
        }
        return ['code' => 200, 'message' => $desired === 'active' ? '✅ اشتراک فعال شد' : '✅ اشتراک غیرفعال شد'];
    }

    /** Caller holds the invoice change lock. This method also owns the shared provider lease. */
    public static function changeStaged(PDO $pdo, object $provider, RebeccaAccountClaims $claim, array $invoice,
        string $desired, ?string $localStatus, ?string $expectedBefore = null, ?string $bulkRequest = null, bool $management = false): array
    {
        $failure = ['code' => 409, 'message' => $management
            ? 'Rebecca account status could not be verified' : 'وضعیت اشتراک در ربکا تأیید نشد.'];
        if (!in_array($desired, ['active','disabled'], true)) {
            return $failure;
        }
        return $claim->withInvoiceWriter($invoice, static function (array $current, string $lease) use ($pdo, $provider, $claim,
            $invoice, $desired, $localStatus, $expectedBefore, $bulkRequest, $management, $failure): array {
            $id = (string) $current['id_invoice'];
            $disabledStates = $management ? ['disabled', 'disablebyadmin'] : ['disabled', 'disablebyadmin', 'disablebyuser'];
            if ($current['Status'] !== $invoice['Status']
                || (!SubscriptionInvoice::canExtend($current) && !in_array($current['Status'], $disabledStates, true))) {
                return $failure;
            }
            if ($bulkRequest !== null) {
                $read = $pdo->prepare('SELECT checkstatus FROM user WHERE BINARY id=?');
                $read->execute([$current['id_user']]);
                if ((string) $read->fetchColumn() !== $bulkRequest || $invoice['Status'] !== $current['Status']) {
                    return $failure;
                }
            }
            $pending = $claim->pendingControl($current, 'subscription_status');
            $operation = (int) ($pending['id'] ?? 0);
            $context = ['local_status' => $localStatus, 'before_status' => $current['Status'], 'bulk_request' => $bulkRequest];
            if (SubscriptionInvoice::stagedPending($pdo, $current, ['service' => $operation]) !== null) {
                return $failure;
            }
            if ($pending !== null && (($pending['meta']['target'] ?? '') !== $desired
                || (array_key_exists('local_status', $pending['meta'])
                    ? array_intersect_key($pending['meta'], $context) !== $context : $management))) {
                return $failure;
            }
            $proof = $claim->invoiceEvidence($current);
            $live = $claim->invoiceUser($current);
            $state = $live['status'];
            if ($pending !== null && $state !== $desired) {
                return $failure;
            }
            if ($state !== $desired) {
                if (!in_array($state, ['active','disabled','expired','limited'], true)
                    || ($expectedBefore !== null && $state !== $expectedBefore)
                    || ($desired === 'disabled' && $state === 'active' && !$provider->HasLiveConnectionHistory(['type' => 'rebecca'], $live))) {
                    return $failure;
                }
                $operation = $claim->startControl($current, $lease, 'subscription_status', $desired, $context);
                $write = $claim->updateOwner($claim->renewalOwner($current), $lease, ['status' => $desired]);
                if (($write['state'] ?? '') !== 'confirmed') {
                    $claim->finishControl($operation, ($write['state'] ?? '') === 'rejected' ? 'failed' : 'review');
                    return $failure;
                }
            }
            $claim->requireInvoiceWriter($current, $lease, $proof);
            Store::tx($pdo, static function () use ($pdo, $claim, $operation, $current, $localStatus, $id, $management): void {
                if ($localStatus !== null && $localStatus !== $current['Status']) {
                    $invalidation = !$management && $localStatus === 'active' && array_key_exists('invalidated_at', $current)
                        ? ', invalidated_at=NULL' : '';
                    $mark = $pdo->prepare('UPDATE invoice SET Status=?' . $invalidation . ' WHERE BINARY id_invoice=? AND BINARY id_user=?
                        AND BINARY Service_location=? AND BINARY username=? AND Status=?');
                    $mark->execute([$localStatus, $id, $current['id_user'], $current['Service_location'], $current['username'], $current['Status']]);
                    if ($mark->rowCount() !== 1) {
                        throw new \RuntimeException('rebecca_status_projection_changed');
                    }
                }
                if ($operation > 0) {
                    $claim->finishControl($operation, 'done');
                }
            });
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
            self::invalidate($current['Service_location'], $current['username'], $id);
            return ['code' => 200, 'message' => $desired === 'active' ? '✅ اشتراک فعال شد' : '✅ اشتراک غیرفعال شد'];
        });
    }

    public static function providerState(array $data, int $now): string
    {
        $status = (string) ($data['status'] ?? '');
        $normalized = strtolower($status);
        // A new pending cycle may still have traffic from an earlier one.
        if ($normalized === 'active') {
            $expire = is_numeric($data['expire'] ?? null) ? (int) $data['expire'] : 0;
            $limit = is_numeric($data['data_limit'] ?? null) ? (int) $data['data_limit'] : 0;
            if ($expire > 0 && $expire <= $now) {
                return 'expired';
            }
            if ($limit > 0 && is_numeric($data['used_traffic'] ?? null) && (int) $data['used_traffic'] >= $limit) {
                return 'limited';
            }
        }
        return in_array($normalized, ['active', 'expired', 'limited', 'on_hold', 'disabled'], true) ? $normalized : $status;
    }

    public static function observed(string $local, string $provider): string
    {
        if (!in_array($local, ['active', 'end_of_time', 'end_of_volume', 'sendedwarn', 'send_on_hold', 'disabled', 'limited', 'expired', 'on_hold'], true)) {
            return $local;
        }
        return match ($provider) {
            'active' => $local === 'sendedwarn' ? 'sendedwarn' : 'active',
            'expired' => 'end_of_time',
            'limited' => 'end_of_volume',
            'on_hold' => 'send_on_hold',
            'disabled' => 'disabled',
            default => $local,
        };
    }

    public static function invalidate(string $panel, string $username, string $invoice): void
    {
        $prefix = 'faoxima:panelcache:' . $panel . ':' . $username;
        $specific = $prefix . ':order:' . $invoice;
        RedisCache::rx_redis_del([$prefix, $specific, $specific . ':fmt:xray', $specific . ':fmt:sing_box', $specific . ':fmt:clash_meta']);
    }

}
