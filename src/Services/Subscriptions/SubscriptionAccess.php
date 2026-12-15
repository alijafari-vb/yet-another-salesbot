<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use PDO;
use Throwable;
use Faoxima\Payments\Fulfillment\Store;
use PDOException;

final class SubscriptionAccess
{
    /** Serve the original feed only after authorizing its existing invoice token. */
    public static function feed(PDO $pdo, string $token, object $provider): array
    {
        $invoice = self::lookup($pdo, $token, ServiceSearch::VISIBLE_STATUS);
        if ($invoice === null) {
            return ['code' => 404, 'links' => []];
        }
        try {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
            if ($claim !== null) {
                $links = $claim->subscriptionFeedLinks($invoice);
                return ['code' => $links === [] ? 503 : 200, 'links' => $links];
            }
            $panel = $pdo->prepare("SELECT 1 FROM marzban_panel WHERE name_panel=? AND type='rebecca' LIMIT 1");
            $panel->execute([$invoice['Service_location']]);
            if ($panel->fetchColumn() !== false) {
                return ['code' => 503, 'links' => []];
            }
            $data = $provider->DataUser($invoice['Service_location'], $invoice['username'], 'links', (string) $invoice['id_invoice']);
            return ($data['status'] ?? 'Unsuccessful') === 'Unsuccessful'
                ? ['code' => 502, 'links' => []] : ['code' => 200, 'links' => $data['links'] ?? []];
        } catch (\InvalidArgumentException) {
            return ['code' => 503, 'links' => []];
        }
    }

    public static function hasTokenColumn(PDO $pdo): bool
    {
        return $pdo->query("SHOW COLUMNS FROM invoice LIKE 'subscription_token'")->fetchColumn() !== false;
    }

    public static function ensureTokenColumn(PDO $pdo): void
    {
        if (!self::hasTokenColumn($pdo)) {
            try {
                $pdo->exec('ALTER TABLE invoice ADD COLUMN subscription_token VARCHAR(48) NULL UNIQUE');
            } catch (PDOException $error) {
                if (!self::hasTokenColumn($pdo)) {
                    throw $error;
                }
            }
        }
    }

    public static function newToken(): string
    {
        return 'fx_' . bin2hex(random_bytes(22));
    }

    public static function rotate(PDO $pdo, object $provider, array $invoice, array $panel): array
    {
        $id = (string) $invoice['id_invoice'];
        if (!SubscriptionInvoice::holdChange($pdo, $id)) {
            return ['status' => 'Unsuccessful', 'msg' => 'عملیات دیگری روی این اشتراک در حال انجام است.'];
        }
        try {
            return self::rotateLocked($pdo, $provider, $invoice, $panel, $id);
        } finally {
            SubscriptionInvoice::releaseChange($pdo, $id);
        }
    }

    private static function rotateLocked(PDO $pdo, object $provider, array $invoice, array $panel, string $id): array
    {
        if (SubscriptionInvoice::hasOpenTransfer($pdo, $id)) {
            return ['status' => 'Unsuccessful', 'msg' => 'عملیات دیگری روی این اشتراک در حال انجام است.'];
        }
        $current = SubscriptionInvoice::find($pdo, (string) $invoice['id_user'], (string) $invoice['username'], $id);
        if ($current === null || $current['Service_location'] !== $invoice['Service_location']
            || $current['Status'] === 'disablebyadmin' || SubscriptionInvoice::sharesPanelAccount($pdo, $current)) {
            return ['status' => 'Unsuccessful', 'msg' => 'تعویض لینک برای این اشتراک در دسترس نیست.'];
        }
        try {
            $claim = RebeccaAccountClaims::forInvoice($pdo, $current);
            if ($claim !== null) {
                if (($invoice['subscription_token'] ?? null) !== ($current['subscription_token'] ?? null)) {
                    return ['status' => 'Unsuccessful', 'msg' => 'لینک این اشتراک تغییر کرده است. جزئیات را دوباره باز کنید.'];
                }
                return self::rotateStaged($pdo, $claim, $current, $panel);
            }
        } catch (Throwable) {
            return ['status' => 'Unsuccessful', 'msg' => 'تعویض لینک در ربکا تأیید نشد.'];
        }
        $location = (string) $current['Service_location'];
        $name = (string) $current['username'];
        $live = $provider->DataUser($location, $name, 'links', $id);
        if (!in_array($live['status'] ?? '', ['active', 'limited', 'expired'], true)) {
            return ['status' => 'Unsuccessful', 'msg' => 'وضعیت اشتراک روی پنل اجازهٔ تعویض لینک نمی‌دهد.'];
        }

        $isRebecca = ($panel['type'] ?? '') === 'rebecca';
        if ($isRebecca) {
            $panelId = ServiceSearch::livePanelUserId($pdo, $current, $live['panel_user_id'] ?? null);
            $saved = ServiceSearch::cachedPanelUserId($current);
            if ($panelId === null || ($saved !== null && $saved !== $panelId)) {
                return ['status' => 'Unsuccessful', 'msg' => 'هویت اشتراک در ربکا تأیید نشد.'];
            }
            self::ensureTokenColumn($pdo);
        }
        $result = $provider->Revoke_sub($location, $name);
        if (($result['status'] ?? '') === 'successful' && $isRebecca) {
            $token = self::newToken();
            \Faoxima\Core\Database\Db::update('invoice', 'subscription_token', $token, 'id_invoice', $id);
            $result['panel_user_id'] = $panelId;
            if (($panel['subvip'] ?? '') === 'onsubvip' && !empty($GLOBALS['domainhosts'])) {
                $result['subscription_url'] = 'https://' . $GLOBALS['domainhosts'] . '/sub/' . $token;
            }
        }
        if (($result['status'] ?? '') === 'successful') {
            \Faoxima\Admin\Activity\ActivityHistory::recordRotation($pdo, $current);
        }
        SubscriptionStatus::invalidate($location, $name, $id);
        return $result;
    }

    private static function rotateStaged(PDO $pdo, RebeccaAccountClaims $claim, array $invoice, array $panel): array
    {
        $failure = ['status' => 'Unsuccessful', 'msg' => 'تعویض لینک در ربکا تأیید نشد.'];
        if (!self::hasTokenColumn($pdo)) {
            return $failure;
        }
        return $claim->withInvoiceWriter($invoice, static function (array $current, string $lease) use ($pdo, $claim, $invoice, $panel, $failure): array {
            $id = (string) $current['id_invoice'];
            if (($invoice['subscription_token'] ?? null) !== ($current['subscription_token'] ?? null)
                || $current['Status'] === 'disablebyadmin' || SubscriptionInvoice::stagedPending($pdo, $current) !== null) {
                return $failure;
            }
            $live = $claim->invoiceUser($current);
            if (!in_array($live['status'], ['active','limited','expired'], true) || $live['subscription_url'] === '') {
                return $failure;
            }
            $before = hash('sha256', $live['subscription_url']);
            $operation = $claim->startControl($current, $lease, 'subscription_rotate', $before);
            $after = $claim->rotateInvoice($current, $before, $operation);
            if ($after === null) {
                $claim->finishControl($operation, 'review');
                return $failure;
            }
            $live = $claim->invoiceUser($current);
            if ($after !== hash('sha256', $live['subscription_url'])) {
                $claim->finishControl($operation, 'review');
                return $failure;
            }
            $token = self::newToken();
            Store::tx($pdo, static function () use ($pdo, $claim, $current, $live, $token, $operation, $id): void {
                $cache = json_decode((string) $current['user_info'], true, flags: JSON_THROW_ON_ERROR);
                $cache['subscription_url'] = $live['subscription_url'];
                $write = $pdo->prepare('UPDATE invoice SET subscription_token=?, user_info=? WHERE BINARY id_invoice=?
                    AND BINARY id_user=? AND BINARY username=? AND BINARY Service_location=?');
                $write->execute([$token, json_encode($cache, JSON_THROW_ON_ERROR), $id, $current['id_user'],
                    $current['username'], $current['Service_location']]);
                if ($write->rowCount() !== 1) {
                    throw new \RuntimeException('rebecca_rotation_projection_changed');
                }
                $claim->finishControl($operation, 'done');
                \Faoxima\Admin\Activity\ActivityHistory::recordRotation($pdo, $current);
            });
            \Faoxima\Core\Database\SelectCache::clearSelectCacheRow('invoice', 'id_invoice', $id);
            SubscriptionStatus::invalidate($current['Service_location'], $current['username'], $id);
            $link = ($panel['subvip'] ?? '') === 'onsubvip' && !empty($GLOBALS['domainhosts'])
                ? 'https://' . $GLOBALS['domainhosts'] . '/sub/' . $token : $live['subscription_url'];
            return ['status' => 'successful', 'panel_user_id' => $live['panel_user_id'], 'subscription_url' => $link,
                'configs' => $live['links'] ?? []];
        });
    }

    public static function lookup(PDO $pdo, string $token, string $scope, array $params = []): ?array
    {
        if (!preg_match('/^[A-Za-z0-9_-]{1,200}$/D', $token)) {
            return null;
        }
        if (preg_match('/^fx_[0-9a-f]{44}$/D', $token)) {
            if (!self::hasTokenColumn($pdo)) {
                return null;
            }
            $field = 'subscription_token';
        } else {
            $field = 'id_invoice';
        }
        $query = $pdo->prepare("SELECT * FROM invoice WHERE ($scope) AND $field = :access_token LIMIT 1");
        $query->execute($params + [':access_token' => $token]);
        $invoice = $query->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false || $invoice[$field] !== $token
            || ($field === 'id_invoice' && !empty($invoice['subscription_token']))) {
            return null;
        }
        return $invoice;
    }
}
