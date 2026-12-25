<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing;

/** Deterministic server-side pricing math shared by quotes, orders and displays. */
final class PriceBreakdown
{
    public static function normalizeDiscount(array $discount): ?array
    {
        $type = strtolower(trim((string) ($discount['type'] ?? 'percent')));
        if (!in_array($type, ['percent', 'amount', 'free'], true)) {
            $type = 'percent';
        }
        $value = $discount['value'] ?? 0;
        if (is_string($value)) {
            $value = ExchangePricing::fxNormalizeAmount($value);
        }
        if (!is_int($value) && !is_float($value)) {
            return null;
        }
        $value = (float) $value;
        if (!is_finite($value) || $value < 0) {
            return null;
        }
        if ($type === 'percent' && $value > 100) {
            $value = 100.0;
        }
        $label = trim((string) ($discount['label'] ?? ''));
        if ($label === '') {
            $label = match ($type) {
                'free' => 'رایگان',
                'amount' => number_format($value) . ' تومان',
                default => number_format($value) . '٪',
            };
        }
        return [
            'source' => (string) ($discount['source'] ?? 'discount'),
            'label' => $label,
            'type' => $type,
            'value' => $value,
        ];
    }

    /**
     * Apply discounts sequentially to the remaining amount. Order is the given order;
     * every step is capped at what remains and the total can never make the price negative.
     *
     * @param array<int,array<string,mixed>> $discounts
     * @return array{start:float,discounts:array<int,array<string,mixed>>,total_discount:float,final:float}
     */
    public static function applyDiscounts(float|int $amount, array $discounts): array
    {
        $remaining = round(max(0.0, (float) $amount), 2);
        $start = $remaining;
        $lines = [];
        foreach ($discounts as $raw) {
            if (!is_array($raw)) {
                continue;
            }
            $discount = self::normalizeDiscount($raw);
            if ($discount === null) {
                continue;
            }
            $before = $remaining;
            $requested = match ($discount['type']) {
                'free' => $before,
                'amount' => min($before, $discount['value']),
                default => $before * ($discount['value'] / 100),
            };
            $applied = round(max(0.0, min($before, $requested)), 2);
            $remaining = round(max(0.0, $before - $applied), 2);
            $lines[] = $discount + [
                'base_before' => $before,
                'requested' => round($requested, 2),
                'amount' => $applied,
                'base_after' => $remaining,
                'capped' => $requested > $before + 0.00001,
            ];
        }
        return [
            'start' => $start,
            'discounts' => $lines,
            'total_discount' => round($start - $remaining, 2),
            'final' => $remaining,
        ];
    }

    /** Build the line-by-line explanation model for custom pricing. */
    public static function build(array $parts): array
    {
        $base = round(max(0.0, (float) ($parts['base'] ?? 0)), 2);
        $volume = max(0, (int) ($parts['volume_qty'] ?? 0));
        $volumeUnit = round(max(0.0, (float) ($parts['volume_unit'] ?? 0)), 2);
        $volumeAmount = round($volume * $volumeUnit, 2);
        $time = max(0, (int) ($parts['time_qty'] ?? 0));
        $timeUnit = round(max(0.0, (float) ($parts['time_unit'] ?? 0)), 2);
        $timeAmount = round($time * $timeUnit, 2);
        $ip = max(0, (int) ($parts['ip_qty'] ?? 0));
        $ipUnit = round(max(0.0, (float) ($parts['ip_unit'] ?? 0)), 2);
        $ipAmount = round($ip * $ipUnit, 2);
        $beforeCurrency = round($base + $volumeAmount + $timeAmount + $ipAmount, 2);
        $subtotal = round(max(0.0, (float) ($parts['subtotal'] ?? $beforeCurrency)), 2);
        $currencyAdjustment = round($subtotal - $beforeCurrency, 2);
        $discount = self::applyDiscounts($subtotal, (array) ($parts['discounts'] ?? []));
        $final = round(max(0.0, (float) ($parts['final'] ?? $discount['final'])), 2);
        $rounding = round($final - max(0.0, $subtotal - $discount['total_discount']), 2);
        $rate = (array) ($parts['fx'] ?? []);
        return [
            'base' => $base,
            'volume' => ['quantity' => $volume, 'unit' => $volumeUnit, 'amount' => $volumeAmount],
            'time' => ['quantity' => $time, 'unit' => $timeUnit, 'amount' => $timeAmount],
            'ip' => ['quantity' => $ip, 'unit' => $ipUnit, 'amount' => $ipAmount],
            'subtotal_before_currency' => $beforeCurrency,
            'subtotal' => $subtotal,
            'currency' => [
                'adjustment' => $currencyAdjustment,
                'multiplier' => isset($rate['multiplier']) ? (float) $rate['multiplier'] : 1.0,
                'rate' => isset($rate['current_rate']) ? (float) $rate['current_rate'] : null,
                'base_rate' => isset($rate['base_rate']) ? (float) $rate['base_rate'] : null,
                'pair' => (string) ($rate['pair'] ?? ''),
                'source' => (string) ($rate['source'] ?? 'toman'),
                'version' => (string) ($rate['version'] ?? ''),
                'enabled' => !empty($rate['enabled']),
            ],
            'discount_order' => array_column($discount['discounts'], 'source'),
            'discounts' => $discount['discounts'],
            'total_discount' => $discount['total_discount'],
            'rounding' => $rounding,
            'final' => $final,
            'rate_version' => (string) ($rate['version'] ?? ''),
        ];
    }

    public static function explain(array $breakdown): string
    {
        $money = static fn ($value): string => number_format((float) $value) . ' تومان';
        $lines = [];
        $lines[] = '🧾 توضیح محاسبه';
        $lines[] = '• پایه: ' . $money($breakdown['base'] ?? 0);
        $volume = $breakdown['volume'] ?? [];
        $lines[] = '• حجم: ' . number_format((float) ($volume['quantity'] ?? 0))
            . ' گیگابایت × ' . $money($volume['unit'] ?? 0) . ' = ' . $money($volume['amount'] ?? 0);
        $time = $breakdown['time'] ?? [];
        $lines[] = '• زمان: ' . number_format((float) ($time['quantity'] ?? 0))
            . ' روز × ' . $money($time['unit'] ?? 0) . ' = ' . $money($time['amount'] ?? 0);
        $ip = $breakdown['ip'] ?? [];
        $lines[] = '• IP: ' . number_format((float) ($ip['quantity'] ?? 0))
            . ' × ' . $money($ip['unit'] ?? 0) . ' = ' . $money($ip['amount'] ?? 0);
        $currency = $breakdown['currency'] ?? [];
        $adjustment = (float) ($currency['adjustment'] ?? 0);
        $version = (string) ($currency['version'] ?? '');
        if (!empty($currency['enabled'])) {
            $lines[] = '• ارز: ' . ($currency['pair'] ?? '') . ' · ضریب ' . number_format((float) ($currency['multiplier'] ?? 1), 4)
                . ' · ' . ($adjustment >= 0 ? '+' : '−') . $money(abs($adjustment))
                . ($version !== '' ? ' · نسخهٔ نرخ ' . $version : '');
        } else {
            $lines[] = '• ارز: تومان' . ($version !== '' ? ' · نسخهٔ نرخ ' . $version : '');
        }
        foreach ((array) ($breakdown['discounts'] ?? []) as $discount) {
            $lines[] = '• تخفیف ' . ($discount['label'] ?? $discount['source'] ?? '') . ': −' . $money($discount['amount'] ?? 0)
                . (!empty($discount['capped']) ? ' (تا سقف مبلغ)' : '');
        }
        if (empty($breakdown['discounts'])) {
            $lines[] = '• تخفیف: ۰ تومان';
        }
        $rounding = (float) ($breakdown['rounding'] ?? 0);
        if (abs($rounding) > 0.009) {
            $lines[] = '• گرد کردن نرخ: ' . ($rounding >= 0 ? '+' : '−') . $money(abs($rounding));
        }
        $lines[] = '• مبلغ نهایی: ' . $money($breakdown['final'] ?? 0);
        return "\n" . implode("\n", $lines);
    }
}
