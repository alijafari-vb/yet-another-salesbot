<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use Faoxima\Orders\Pricing\ExchangePricing;
use Faoxima\Services\Fulfillment\Adjustments;
use Faoxima\Services\Fulfillment\ProviderState;
use InvalidArgumentException;
use PDO;

final class ExtraPurchase
{
    public static function stagedPlan(array $live, string $kind, mixed $amount, int $now): array
    {
        $snapshot = ProviderState::snapshotFromDatauser($live, 'rebecca');
        if (empty($snapshot['ok']) || !in_array($kind, ['time','volume'], true) || !is_numeric($amount)
            || !is_finite((float) $amount) || (float) $amount <= 0
            || !in_array($snapshot['status'], ['active','limited','expired','on_hold'], true)
            || self::stateError($kind, $snapshot['data_limit'], $snapshot['status'], $snapshot['expire']) !== null) {
            throw new InvalidArgumentException('rebecca_extension_ineligible');
        }
        $field = $kind === 'time' ? 'expire' : 'data_limit';
        $increase = round((float) $amount * ($kind === 'time' ? 86400 : RX_PF_GIB));
        $base = $kind === 'time' ? max($now, $snapshot[$field]) : $snapshot[$field];
        if ($increase <= 0 || $increase >= (PHP_INT_MAX - $base)) {
            throw new InvalidArgumentException('rebecca_extension_amount_invalid');
        }
        return [
            'before' => ProviderState::limits($snapshot) + ['ok' => true, 'exists' => true, 'status' => $snapshot['status']],
            'target' => $kind === 'time' ? Adjustments::extraTimeTarget($snapshot, $amount, $now)
                : Adjustments::extraVolumeTarget($snapshot, $amount),
        ];
    }

    public static function stagedProjection(array $invoice, string $kind): array
    {
        $cycle = $kind === 'time' ? 'time' : 'volume';
        $json = "IF(JSON_VALID(notifctions),notifctions,'{}')";
        $invalidation = array_key_exists('invalidated_at', $invoice) ? ', invalidated_at=NULL' : '';
        return [
            "UPDATE invoice SET uuid=NULL, Status='active'$invalidation, notifctions=JSON_SET($json,
                '$.{$cycle}_cycle', CAST(COALESCE(JSON_UNQUOTE(JSON_EXTRACT($json,'$.{$cycle}_cycle')),0) AS UNSIGNED)+1,
                '$.$cycle', JSON_EXTRACT('false','$'), '$.{$cycle}_report', JSON_EXTRACT('false','$'))
                WHERE BINARY id_invoice=? AND BINARY id_user=? AND BINARY Service_location=? AND BINARY username=?
                AND Status IN ('active','sendedwarn','end_of_time','end_of_volume','expired','limited','send_on_hold','on_hold')",
            [$invoice['id_invoice'], $invoice['id_user'], $invoice['Service_location'], $invoice['username']],
        ];
    }

    public static function projectStaged(PDO $pdo, array $invoice, string $kind): void
    {
        [$sql, $params] = self::stagedProjection($invoice, $kind);
        $pdo->prepare($sql)->execute($params);
    }

    public static function bounds(array $panel, string $role, string $kind): array
    {
        if ($kind === 'volume') {
            return ExtraVolumeLimits::forRole($panel, $role);
        }

        $min = $panel['maintime'] ?? [];
        $max = $panel['maxtime'] ?? [];
        $min = is_array($min) ? $min : json_decode((string) $min, true);
        $max = is_array($max) ? $max : json_decode((string) $max, true);
        $upper = (int) ($max[$role] ?? 0);
        return [max(1, (int) ($min[$role] ?? 1)), $upper > 0 ? $upper : 9999];
    }

    public static function timeError(array $panel, string $role, int $days): ?string
    {
        [$min, $max] = self::bounds($panel, $role, 'time');
        if ($max < $min) {
            return 'بازهٔ خرید زمان اضافه برای این گروه درست تنظیم نشده است.';
        }
        return $days >= $min && $days <= $max ? null : "زمان مجاز برای خرید اضافه از $min تا $max روز است.";
    }

    public static function unitPrice(array $panel, string $role, string $kind): float
    {
        $field = $kind === 'time' ? 'priceextratime' : 'priceextravolume';
        $price = ExchangePricing::fxPanelRawUnitPrice($panel, $field, $role) ?? 0.0;
        return (float) ExchangePricing::fxAdjustBaseToman($price, $panel, 'extra_' . $kind);
    }

    public static function finalPrice(float $price, array $panel, string $kind, int $discount): int
    {
        $discounted = ExchangePricing::fxApplyUserDiscount($price, $discount);
        return (int) round(ExchangePricing::fxFinalizeAmount($discounted, $panel, 'extra_' . $kind));
    }

    public static function stateError(string $kind, ?int $dataLimit, string $status, ?int $expire = null): ?string
    {
        if ($kind === 'time' && in_array($status, ['on_hold', 'send_on_hold'], true)) {
            return 'برای خرید زمان اضافه ابتدا اشتراک را با اولین اتصال فعال کنید.';
        }
        if ($kind === 'time' && $expire === 0) {
            return 'مدت اشتراک نامحدود است.';
        }
        if ($kind === 'volume' && $dataLimit === 0) {
            return 'این اشتراک حجم نامحدود دارد.';
        }
        return null;
    }
}
