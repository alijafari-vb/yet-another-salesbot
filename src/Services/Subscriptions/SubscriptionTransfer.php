<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Core\Database\Db;
use Faoxima\Core\Database\SelectCache;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use PDO;
use RuntimeException;
use Throwable;

final class SubscriptionTransfer
{
    public static function toUser(PDO $pdo, $provider, array $invoice, string $owner, string $recipient): string
    {
        $target = ServiceSearch::numericId($recipient);
        if ($target === null || $target === $owner) {
            return 'شناسهٔ تلگرام یک کاربر دیگر را وارد کنید.';
        }
        if ((string) $invoice['id_user'] !== $owner || !SubscriptionRefunds::eligible($invoice)
            || SubscriptionInvoice::sharesPanelAccount($pdo, $invoice)) {
            return 'این اشتراک در وضعیت قابل انتقال نیست.';
        }

        if (!\Faoxima\Orders\Checkout\PrimaryPolicy::allows($pdo,'transfer')) return 'این اشتراک در وضعیت قابل انتقال نیست.';
        $panel = (string) $invoice['Service_location'];
        $name = (string) $invoice['username'];
        $id = (string) $invoice['id_invoice'];
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return 'عملیات دیگری روی این اشتراک در حال انجام است.';
        }
        try {
            return self::moveLocked($pdo, $provider, $invoice, $owner, $target, $panel, $name, $id);
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    private static function moveLocked(PDO $pdo, object $provider, array $invoice, string $owner, string $target,
        string $panel, string $name, string $id): string
    {
        $remote = $provider->DataUser($panel, $name, 'links', $id);
        if (!in_array($remote['status'] ?? '', ['active', 'on_hold'], true)
            || ($remote['username'] ?? $name) !== $name) {
            return 'وضعیت اشتراک روی پنل اجازهٔ انتقال نمی‌دهد.';
        }
        $panelRow = Db::select('marzban_panel', '*', 'name_panel', $panel, 'select');
        $rotateAccess = ($panelRow['type'] ?? '') === 'rebecca';
        $panelId = null;
        $fingerprint = null;
        if ($rotateAccess) {
            $panelId = ServiceSearch::livePanelUserId($pdo, $invoice, $remote['panel_user_id'] ?? null);
            $expected = ServiceSearch::cachedPanelUserId($invoice);
            if ($panelId === null || ($expected !== null && $expected !== $panelId)) {
                return 'هویت اشتراک در ربکا تأیید نشد. از پشتیبانی پیگیری کنید.';
            }
            $fingerprint = $provider->rotationFingerprint($panel, $name, $panelId);
            if (!$fingerprint) {
                return 'امکان بررسی تغییر لینک اشتراک وجود ندارد. انتقال انجام نشد.';
            }
            SubscriptionAccess::ensureTokenColumn($pdo);
        }
        SubscriptionRefunds::ensureSchema($pdo);
        Statistics::rx_stats_ensure_sales_history($pdo);

        $entry = Store::tx($pdo, static function (PDO $pdo) use ($id, $owner, $target, $panel, $name, $rotateAccess, $panelId, $fingerprint): array {
            $current = SubscriptionRefunds::invoice($pdo, $id, $owner, true);
            if ($current === null || !SubscriptionRefunds::eligible($current)
                || $current['Service_location'] !== $panel || $current['username'] !== $name
                || ($rotateAccess && ServiceSearch::cachedPanelUserId($current) !== null
                    && ServiceSearch::cachedPanelUserId($current) !== $panelId)) {
                return ['error' => 'وضعیت اشتراک تغییر کرده است. دوباره از فهرست اشتراک‌ها باز کنید.'];
            }
            if (!self::canReceive($pdo, $target)) {
                return ['error' => 'کاربر مقصد پیدا نشد یا امکان دریافت اشتراک ندارد.'];
            }
            $prior = null;
            if ($rotateAccess) {
                $read = $pdo->prepare("SELECT id, output, value FROM service_other
                    WHERE id_user = ? AND BINARY username = ? AND type = 'transfertouser'
                    AND status IN ('pending', 'review')
                    AND BINARY JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(value), value, NULL), '$.invoice_id')) = ?
                    LIMIT 1 FOR UPDATE");
                $read->execute([$owner, $name, $id]);
                $prior = $read->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($prior !== null) {
                    $meta = json_decode((string) $prior['value'], true);
                    if (($meta['recipient'] ?? null) !== $target || ($meta['panel'] ?? null) !== $panel
                        || ($meta['panel_user_id'] ?? null) !== $panelId) {
                        return ['error' => 'انتقال قبلی هنوز در حال بررسی است. شمارهٔ پیگیری FXT-' . $prior['id']];
                    }
                }
            }
            $reason = SubscriptionInvoice::pendingMutation($pdo, $current, $prior === null ? null : (int) $prior['id']);
            if ($reason !== null) {
                return ['error' => $reason];
            }

            if ($prior !== null) {
                return ['reference' => (int) $prior['id'], 'phase' => $prior['output'], 'before' => $meta['before'] ?? null];
            }
            SubscriptionIdentity::record($pdo, $current);
            Statistics::snapshotPurchase($pdo, $id);
            if (!$rotateAccess) {
                self::writeOwner($pdo, $current, $target, false);
            }
            $history = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, output, status)
                VALUES (?, ?, ?, 'transfertouser', ?, '0', ?, ?)");
            $history->execute([$owner, $name, json_encode([
                'invoice_id' => $id, 'recipient' => $target, 'panel' => $panel, 'panel_user_id' => $panelId, 'before' => $fingerprint,
            ], JSON_THROW_ON_ERROR), date('Y/m/d H:i:s'), $rotateAccess ? 'rotation_requested' : '', $rotateAccess ? 'pending' : 'done']);
            return ['reference' => (int) $pdo->lastInsertId()];
        });
        if (isset($entry['error'])) {
            return $entry['error'];
        }

        if ($rotateAccess) {
            $reference = $entry['reference'];
            $phase = $entry['phase'] ?? 'rotation_requested';
            try {
                if ($phase !== 'rotation_confirmed') {
                    // A lost response must never rotate a second time on retry.
                    $phase = 'rotation_unconfirmed';
                    if (!isset($entry['phase'])) {
                        $provider->Revoke_sub($panel, $name, $panelId);
                        $after = $provider->rotationFingerprint($panel, $name, $panelId);
                        $before = $fingerprint;
                    } else {
                        $after = $fingerprint;
                        $before = $entry['before'];
                    }
                    if (!$before || !$after || hash_equals($before, $after)) {
                        throw new RuntimeException($phase);
                    }
                    $phase = 'rotation_confirmed';
                    $pdo->prepare("UPDATE service_other SET output = ?, status = 'pending' WHERE id = ? AND status IN ('pending', 'review')")
                        ->execute([$phase, $reference]);
                }
                self::finalize($pdo, $id, $owner, $target, $panel, $name, $reference);
            } catch (Throwable $error) {
                $pdo->prepare("UPDATE service_other SET status = 'review', output = ? WHERE id = ? AND status = 'pending'")
                    ->execute([$phase, $reference]);
                return 'تکمیل انتقال نیاز به بررسی دارد. شمارهٔ پیگیری FXT-' . $reference . ' را به پشتیبانی بدهید.';
            }
        }
        SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
        SubscriptionStatus::invalidate($panel, $name, $id);
        return '';
    }

    public static function reconcile(PDO $pdo, object $provider, int $reference): string
    {
        $select = $pdo->prepare("SELECT id_user, username, value FROM service_other
            WHERE id = ? AND type = 'transfertouser' AND status IN ('pending', 'review') AND output = 'rotation_confirmed'");
        $select->execute([$reference]);
        $entry = $select->fetch(PDO::FETCH_ASSOC);
        $meta = json_decode((string) ($entry['value'] ?? ''), true);
        if (!$entry || empty($meta['invoice_id']) || empty($meta['panel_user_id']) || empty($meta['panel']) || empty($meta['recipient'])) {
            return 'تغییر لینک یا هویت اشتراک هنوز تأیید نشده است. بررسی دستی لازم است.';
        }

        $id = $meta['invoice_id'];
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return 'عملیات دیگری روی این اشتراک در حال انجام است.';
        }
        try {
            $remote = $provider->DataUser($meta['panel'], $entry['username'], 'links', $id);
            if (!in_array($remote['status'] ?? '', ['active', 'on_hold'], true)
                || ($remote['username'] ?? '') !== $entry['username']
                || ServiceSearch::numericId($remote['panel_user_id'] ?? null) !== $meta['panel_user_id']) {
                return 'هویت اشتراک روی پنل تأیید نشد.';
            }
            self::finalize($pdo, $id, $entry['id_user'], $meta['recipient'], $meta['panel'], $entry['username'], $reference);
            SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
            SubscriptionStatus::invalidate($meta['panel'], $entry['username'], $id);
            return 'انتقال اشتراک به گیرندهٔ ثبت‌شده تکمیل شد.';
        } catch (Throwable $error) {
            error_log('[transfer] reconciliation failed for FXT-' . $reference . ': ' . $error::class);
            return 'تکمیل انتقال تأیید نشد. وضعیت مالک و گیرنده را بررسی کنید.';
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    private static function canReceive(PDO $pdo, string $target): bool
    {
        $find = $pdo->prepare("SELECT 1 FROM user WHERE id = ? AND COALESCE(User_Status, '') <> 'block'");
        $find->execute([$target]);
        return $find->fetchColumn() !== false;
    }

    private static function finalize(PDO $pdo, string $id, string $owner, string $target, string $panel, string $name, int $reference): void
    {
        Store::tx($pdo, static function (PDO $pdo) use ($id, $owner, $target, $panel, $name, $reference): void {
            $current = SubscriptionRefunds::invoice($pdo, $id, $owner, true);
            if (!$current || !SubscriptionRefunds::eligible($current) || $current['Service_location'] !== $panel
                || $current['username'] !== $name || !self::canReceive($pdo, $target)) {
                throw new RuntimeException('transfer_identity_changed');
            }
            $finish = $pdo->prepare("UPDATE service_other SET status = 'done' WHERE id = ? AND type = 'transfertouser'
                AND status IN ('pending', 'review') AND output = 'rotation_confirmed'");
            $finish->execute([$reference]);
            if ($finish->rowCount() !== 1) {
                throw new RuntimeException('transfer_state_changed');
            }
            self::writeOwner($pdo, $current, $target, true);
        });
    }

    private static function writeOwner(PDO $pdo, array $current, string $target, bool $rotateAccess): void
    {
        SubscriptionIdentity::record($pdo, $current);
        $where = ' WHERE id_invoice = ? AND id_user = ?';
        if ($rotateAccess) {
            $write = $pdo->prepare('UPDATE invoice SET id_user = ?, subscription_token = ?, user_info = ?' . $where);
            $info = json_decode((string) ($current['user_info'] ?? ''), true);
            $info = is_array($info) ? array_intersect_key($info, array_flip(['username', 'panel_user_id', 'expire', 'data_limit', 'used_traffic'])) : [];
            $write->execute([$target, SubscriptionAccess::newToken(), json_encode($info, JSON_THROW_ON_ERROR), $current['id_invoice'], $current['id_user']]);
        } else {
            $write = $pdo->prepare('UPDATE invoice SET id_user = ?' . $where);
            $write->execute([$target, $current['id_invoice'], $current['id_user']]);
        }
        if ($write->rowCount() !== 1) {
            throw new RuntimeException('transfer_owner_changed');
        }
        SubscriptionIdentity::record($pdo, SubscriptionRefunds::invoice($pdo, (string) $current['id_invoice'], $target, true));
    }

}
