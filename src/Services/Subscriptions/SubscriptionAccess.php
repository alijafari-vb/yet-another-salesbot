<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use PDO;
use PDOException;

final class SubscriptionAccess
{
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
        if (!\Faoxima\Orders\Checkout\PrimaryPolicy::allows($pdo,'rotate')) {
            return ['status'=>'Unsuccessful','msg'=>'تعویض لینک برای این اشتراک در دسترس نیست.'];
        }
        $id = (string) $invoice['id_invoice'];
        if (!SubscriptionInvoice::holdChange($pdo, $id) || SubscriptionInvoice::hasOpenTransfer($pdo, $id)) {
            return ['status' => 'Unsuccessful', 'msg' => 'عملیات دیگری روی این اشتراک در حال انجام است.'];
        }
        $current = SubscriptionInvoice::find($pdo, (string) $invoice['id_user'], (string) $invoice['username'], $id);
        if ($current === null || $current['Service_location'] !== $invoice['Service_location']
            || $current['Status'] === 'disablebyadmin' || SubscriptionInvoice::sharesPanelAccount($pdo, $current)) {
            return ['status' => 'Unsuccessful', 'msg' => 'تعویض لینک برای این اشتراک در دسترس نیست.'];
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
