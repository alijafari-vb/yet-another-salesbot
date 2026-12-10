<?php

declare(strict_types=1);

namespace Faoxima\Orders\Presentation;

/** Read-only presentation of legacy administration rows. Renderers escape text for their own context. */
final class OrderDisplay
{
    /** Telegram's source tag determines how legacy states are described. */
    public static function telegram(string $source, ?string $kind, ?string $state, mixed $amount): array
    {
        [$kindLabel, $kindMarker] = match ($kind) {
            'purchase' => ['خرید اشتراک', '🆕'],
            'extend_user', 'wallet_renewal' => ['تمدید اشتراک', '🔄'],
            'extra_user' => ['خرید حجم اضافه', '💾'],
            'extra_time_user' => ['خرید زمان اضافه', '📅'],
            'receipt' => ['پرداخت', '💳'],
            default => ['نوع نامشخص', '▫️'],
        };
        $normalized = strtolower((string) $state);
        [$stateLabel, $stateMarker] = match ($normalized) {
            'paid' => $source === 'r' ? ['انجام‌شده', '✅'] : ['پرداخت ثبت شده', '💳'],
            'done', 'completed' => ['انجام‌شده', '✅'],
            'active', 'sendedwarn', 'on_hold', 'send_on_hold', 'end_of_time', 'end_of_volume',
            'limited', 'disabled', 'disabledn', 'disablebyadmin' => ['سرویس ایجاد شده', '✅'],
            'waiting', 'review', 'manual_review' => ['در انتظار بررسی', '⚠️'],
            'unpaid' => ['در انتظار پرداخت', '⏳'],
            'wallet_pending', 'pending', 'processing', 'applying' => ['در حال پردازش', '⏳'],
            'refunded' => ['بازپرداخت‌شده', '↩️'],
            'reject', 'rejected' => ['ردشده', '❌'],
            'cancelled', 'canceled' => ['لغوشده', '❌'],
            'removebyadmin', 'removebyuser' => ['اشتراک حذف شده', '❌'],
            'expire', 'expired' => $source === 'i' ? ['سرویس ایجاد شده', '✅'] : ['مهلت پایان یافته', '❌'],
            'unsuccessful', 'failed', 'refundable' => ['ناموفق', '❌'],
            default => [$normalized === '' ? 'نامشخص' : $normalized, '▫️'],
        };

        return self::present($kind, $state, $amount, $kindLabel, $kindMarker, $stateLabel, $stateMarker, web: false);
    }

    /** Web purchase display keeps the supplied filter labels and row-specific overrides. */
    public static function webPurchase(?string $state, mixed $amount, array $statusOptions): array
    {
        [$label, $badge] = match ($state) {
            'unpaid' => ['در انتظار پرداخت', 'badge-unpaid'],
            'active' => ['فعال', 'badge-active'],
            'disabledn' => ['ناموجود در پنل', 'badge-gray'],
            'disabled' => ['غیرفعال شده', 'badge-gray'],
            'end_of_time' => ['اتمام زمان', 'badge-danger'],
            'end_of_volume' => ['اتمام حجم', 'badge-danger'],
            'sendedwarn' => ['هشدار پایانی', 'badge-warning'],
            'send_on_hold' => ['در انتظار اولین اتصال', 'badge-info'],
            'removebyuser' => ['حذف توسط کاربر', 'badge-gray'],
            'removebyadmin' => ['حذف توسط ادمین', 'badge-danger'],
            'nm_refund_pending', 'pending' => [$statusOptions[$state] ?? 'وضعیت نامشخص', 'badge-warning'],
            'paid' => ['پرداخت ثبت شده', 'badge-info'],
            default => [$statusOptions[$state ?? ''] ?? 'وضعیت نامشخص', 'badge-gray'],
        };

        return self::present('purchase', $state, $amount, 'خرید اشتراک', '', $label, $badge, web: true);
    }

    /** The web operation list also displays types outside the Telegram directory's query. */
    public static function webOperation(?string $kind, ?string $state, mixed $amount): array
    {
        [$kindLabel, $kindBadge] = match ($kind) {
            'extend_user', 'wallet_renewal' => ['تمدید اشتراک', 'badge-success'],
            'extend_user_by_admin' => ['تمدید توسط ادمین', 'badge-info'],
            'extra_user' => ['حجم اضافه', 'badge-purple'],
            'extra_time_user' => ['زمان اضافه', 'badge-purple'],
            'transfertouser' => ['انتقال اشتراک', 'badge-warning'],
            'extends_not_user' => ['تمدید (خارج از لیست)', 'badge-gray'],
            'change_location' => ['تغییر موقعیت', 'badge-cyan'],
            'admin_subscription_status' => ['تغییر وضعیت توسط مدیر', 'badge-info'],
            default => [$kind === null || $kind === '' ? 'نامشخص' : $kind, 'badge-gray'],
        };
        [$stateLabel, $stateMarker] = match ($state) {
            'pending', 'processing', 'applying' => ['در حال پردازش', 'waiting'],
            'review', 'manual_review' => ['نیاز به بررسی', 'review'],
            'done', 'completed' => ['تکمیل شد', 'success'],
            'failed' => ['ناموفق یا برگشت داده‌شده', 'failed'],
            'paid' => ['پرداخت ثبت شده', ''],
            default => [$state ?: 'ثبت نشده', ''],
        };

        return self::present($kind, $state, $amount, $kindLabel, $kindBadge, $stateLabel, $stateMarker, web: true);
    }

    /**
     * @return array{raw_kind: ?string, raw_state: ?string, raw_amount: mixed,
     *     kind_label: string, kind_marker: string, state_label: string, state_marker: string,
     *     amount_label: string, show_currency: bool}
     */
    private static function present(
        ?string $kind,
        ?string $state,
        mixed $amount,
        string $kindLabel,
        string $kindMarker,
        string $stateLabel,
        string $stateMarker,
        bool $web,
    ): array {
        $numeric = is_numeric($amount);
        $free = $web && $numeric && (float) $amount === 0.0;

        return [
            'raw_kind' => $kind,
            'raw_state' => $state,
            'raw_amount' => $amount,
            'kind_label' => $kindLabel,
            'kind_marker' => $kindMarker,
            'state_label' => $stateLabel,
            'state_marker' => $stateMarker,
            'amount_label' => $free ? 'رایگان' : ($numeric ? number_format((float) $amount) : '—'),
            'show_currency' => $numeric && !$free,
        ];
    }
}
