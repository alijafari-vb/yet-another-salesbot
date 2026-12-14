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

        $panel = (string) $invoice['Service_location'];
        $name = (string) $invoice['username'];
        $id = (string) $invoice['id_invoice'];
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return 'عملیات دیگری روی این اشتراک در حال انجام است.';
        }
        try {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
            if ($claim !== null) {
                return $claim->withInvoiceWriter($invoice,
                    static fn (array $current): string => self::moveLocked($pdo, $provider, $current, $owner, $target, $panel, $name, $id, $claim));
            }
            return self::moveLocked($pdo, $provider, $invoice, $owner, $target, $panel, $name, $id);
        } catch (Throwable) {
            return 'هویت اشتراک برای انتقال تأیید نشد.';
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    private static function moveLocked(PDO $pdo, object $provider, array $invoice, string $owner, string $target,
        string $panel, string $name, string $id, ?RebeccaAccountClaims $claim = null): string
    {
        $remote = $claim === null ? $provider->DataUser($panel, $name, 'links', $id) : $claim->invoiceUser($invoice);
        if (!in_array($remote['status'] ?? '', ['active', 'on_hold'], true)
            || ($remote['username'] ?? $name) !== $name) {
            return 'وضعیت اشتراک روی پنل اجازهٔ انتقال نمی‌دهد.';
        }
        $panelRow = Db::select('marzban_panel', '*', 'name_panel', $panel, 'select');
        $rotateAccess = ($panelRow['type'] ?? '') === 'rebecca';
        $panelId = null;
        if ($rotateAccess) {
            $panelId = ServiceSearch::livePanelUserId($pdo, $invoice, $remote['panel_user_id'] ?? null);
            $expected = ServiceSearch::cachedPanelUserId($invoice);
            if ($panelId === null || ($expected !== null && $expected !== $panelId)) {
                return 'هویت اشتراک در ربکا تأیید نشد. از پشتیبانی پیگیری کنید.';
            }
            if ($claim !== null && !SubscriptionAccess::hasTokenColumn($pdo)) {
                return 'ثبت تغییر دسترسی برای این اشتراک در دسترس نیست.';
            }
            if ($claim === null) {
                SubscriptionAccess::ensureTokenColumn($pdo);
            }
        }
        $beforeLink = null;
        if ($claim === null) {
            SubscriptionRefunds::ensureSchema($pdo);
            Statistics::rx_stats_ensure_sales_history($pdo);
        } else {
            if ($remote['subscription_url'] === '') {
                return 'لینک فعلی اشتراک تأیید نشد.';
            }
            $beforeLink = hash('sha256', $remote['subscription_url']);
        }

        $identity = $claim?->invoiceEvidence($invoice);
        $entry = Store::tx($pdo, static function (PDO $pdo) use ($id, $owner, $target, $panel, $name, $rotateAccess, $panelId, $beforeLink, $identity): array {
            $current = SubscriptionRefunds::invoice($pdo, $id, $owner, true);
            if ($current === null || !SubscriptionRefunds::eligible($current)
                || $current['Service_location'] !== $panel || $current['username'] !== $name) {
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
            $priorId = $prior === null ? null : (int) $prior['id'];
            $reason = $beforeLink === null ? SubscriptionInvoice::pendingMutation($pdo, $current, $priorId)
                : (SubscriptionInvoice::stagedPending($pdo, $current, ['service' => $priorId]) === null ? null
                    : 'عملیات قبلی این اشتراک هنوز در حال بررسی است.');
            if ($reason !== null) {
                return ['error' => $reason];
            }

            if ($prior !== null) {
                return ['reference' => (int) $prior['id'], 'phase' => $prior['output'], 'meta' => $meta];
            }
            if ($beforeLink === null) {
                Statistics::snapshotPurchase($pdo, $id);
            } else {
                [$sql, $params] = Statistics::snapshotStatement($id);
                $pdo->prepare($sql)->execute($params);
            }
            if (!$rotateAccess) {
                self::writeOwner($pdo, $current, $target, false);
            }
            $history = $pdo->prepare("INSERT INTO service_other (id_user, username, value, type, time, price, output, status)
                VALUES (?, ?, ?, 'transfertouser', ?, '0', ?, ?)");
            $meta = ['invoice_id' => $id, 'recipient' => $target, 'panel' => $panel, 'panel_user_id' => $panelId];
            if ($beforeLink !== null) {
                $meta['rebecca_before_link'] = $beforeLink;
                $meta['rebecca_identity'] = $identity;
            }
            $history->execute([$owner, $name, json_encode($meta, JSON_THROW_ON_ERROR),
                date('Y/m/d H:i:s'), $rotateAccess ? 'rotation_requested' : '', $rotateAccess ? 'pending' : 'done']);
            return ['reference' => (int) $pdo->lastInsertId(), 'meta' => $meta];
        });
        if (isset($entry['error'])) {
            return $entry['error'];
        }

        if ($rotateAccess) {
            $reference = $entry['reference'];
            $phase = $entry['phase'] ?? 'rotation_requested';
            try {
                if ($claim !== null) {
                    self::rotateOrVerify($pdo, $claim, $invoice, $reference, $phase, $entry['meta']);
                } elseif ($phase !== 'rotation_confirmed') {
                    $revoke = $provider->Revoke_sub($panel, $name);
                    if (($revoke['status'] ?? '') !== 'successful') {
                        $phase = 'rotation_unconfirmed';
                        throw new RuntimeException($phase);
                    }
                    $phase = 'rotation_confirmed';
                    $pdo->prepare("UPDATE service_other SET output = ?, status = 'pending' WHERE id = ? AND status IN ('pending', 'review')")
                        ->execute([$phase, $reference]);
                }
                self::finalize($pdo, $id, $owner, $target, $panel, $name, $reference);
            } catch (Throwable $error) {
                if ($claim === null) {
                    $pdo->prepare("UPDATE service_other SET status = 'review', output = ? WHERE id = ? AND status = 'pending'")
                        ->execute([$phase, $reference]);
                } else {
                    $pdo->prepare("UPDATE service_other SET status='review' WHERE id=? AND status='pending'")->execute([$reference]);
                }
                return 'تکمیل انتقال نیاز به بررسی دارد. شمارهٔ پیگیری FXT-' . $reference . ' را به پشتیبانی بدهید.';
            }
        }
        SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
        SubscriptionStatus::invalidate($panel, $name, $id);
        return '';
    }

    public static function reconcile(PDO $pdo, object $provider, int $reference): string
    {
        $select = $pdo->prepare("SELECT id_user, username, value, output FROM service_other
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
            $invoice = SubscriptionRefunds::invoice($pdo, $id, $entry['id_user']);
            if ($invoice === null || $invoice['username'] !== $entry['username'] || $invoice['Service_location'] !== $meta['panel']) {
                return 'هویت اشتراک روی پنل تأیید نشد.';
            }
            $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
            if ($claim !== null) {
                $claim->withInvoiceWriter($invoice, static function (array $current) use ($pdo, $claim, $entry, $meta, $id, $reference): void {
                    self::rotateOrVerify($pdo, $claim, $current, $reference, $entry['output'], $meta);
                    self::finalize($pdo, $id, $entry['id_user'], $meta['recipient'], $meta['panel'], $entry['username'], $reference);
                });
                SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
                SubscriptionStatus::invalidate($meta['panel'], $entry['username'], $id);
                return 'انتقال اشتراک به گیرندهٔ ثبت‌شده تکمیل شد.';
            }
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

    private static function rotateOrVerify(PDO $pdo, RebeccaAccountClaims $claim, array $invoice, int $reference,
        string $phase, array $meta): void
    {
        if (SubscriptionInvoice::stagedPending($pdo, $invoice, ['service' => $reference]) !== null) {
            throw new RuntimeException('transfer_effect_pending');
        }
        if (isset($meta['rebecca_identity'])) {
            $claim->requireInvoiceEvidence($invoice, $meta['rebecca_identity']);
        }
        $current = $claim->invoiceUser($invoice);
        $before = $meta['rebecca_before_link'] ?? '';
        if ($current['panel_user_id'] !== ($meta['panel_user_id'] ?? null) || $before === '' || $current['subscription_url'] === '') {
            throw new RuntimeException('transfer_identity_changed');
        }
        if ($phase === 'rotation_confirmed' && ($meta['rebecca_after_link'] ?? null) === hash('sha256', $current['subscription_url'])) {
            return;
        }
        if ($phase !== 'rotation_requested' || !hash_equals($before, hash('sha256', $current['subscription_url']))) {
            throw new RuntimeException('transfer_rotation_unconfirmed');
        }
        $write = $pdo->prepare("UPDATE service_other SET output='rotation_sent'
            WHERE id=? AND type='transfertouser' AND status='pending' AND output='rotation_requested'");
        $write->execute([$reference]);
        if ($write->rowCount() !== 1) {
            throw new RuntimeException('transfer_state_changed');
        }
        $after = $claim->rotateInvoice($invoice, $before, $reference);
        if ($after === null) {
            throw new RuntimeException('transfer_rotation_unconfirmed');
        }
        $meta['rebecca_after_link'] = $after;
        $write = $pdo->prepare("UPDATE service_other SET output='rotation_confirmed',value=?
            WHERE id=? AND type='transfertouser' AND status='pending' AND output='rotation_sent'");
        $write->execute([json_encode($meta, JSON_THROW_ON_ERROR), $reference]);
        if ($write->rowCount() !== 1) {
            throw new RuntimeException('transfer_state_changed');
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
    }

}
