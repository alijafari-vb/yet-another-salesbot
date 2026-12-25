<?php

namespace Faoxima\Orders\Pricing;

use InvalidArgumentException;
use Throwable;

final class CustomDuration
{
    public static function fx_duration_config(array $panel, string $agent): array
    {
        $map = json_decode((string) ($panel['custom_duration_pricing'] ?? ''), true);
        $config = is_array($map) && in_array($agent, ['f', 'n', 'n2'], true) ? ($map[$agent] ?? []) : [];
        $tariffs = [];
        foreach ((array) ($config['tariffs'] ?? []) as $days => $price) {
            $amount = \Faoxima\Orders\Pricing\ExchangePricing::fxNormalizeAmount($price);
            if (ctype_digit((string) $days) && (int) $days > 0 && $amount !== null) {
                $tariffs[(int) $days] = $amount;
            }
        }
        ksort($tariffs, SORT_NUMERIC);
        $surchargeDays = [];
        foreach ((array) ($config['surcharge_days'] ?? []) as $days) {
            if (is_numeric($days) && isset($tariffs[(int)$days])) {
                $surchargeDays[] = (int)$days;
            }
        }
        return ['enabled' => !empty($config['enabled']), 'tariffs' => $tariffs, 'surcharge_days' => array_values(array_unique($surchargeDays))];
    }

    public static function fx_duration_tariffs(array $panel, string $agent): array
    {
        $min = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'maintime', $agent) ?? 0;
        $max = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'maxtime', $agent) ?? 0;
        return array_filter(self::fx_duration_config($panel, $agent)['tariffs'], static function ($days) use ($min, $max) {
            return $days >= $min && $days <= $max;
        }, ARRAY_FILTER_USE_KEY);
    }

    public static function fx_duration_public_tariffs(array $panel, string $agent): array
    {
        $prices = [];
        foreach (self::fx_duration_tariffs($panel, $agent) as $days => $price) {
            $prices[$days] = (float)\Faoxima\Orders\Pricing\ExchangePricing::fxAdjustBaseToman(self::fx_duration_unit_price($panel, $agent, $price, $days), $panel, 'custom_volume');
        }
        return $prices;
    }

    public static function fx_duration_unit_price(array $panel, string $agent, float $tariff, int $days): float
    {
        $base = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'pricecustomvolume', $agent) ?? 0.0;
        return in_array($days, self::fx_duration_config($panel, $agent)['surcharge_days'], true) ? $base + $tariff : ($tariff > 0 ? $tariff : $base);
    }

    public static function fx_custom_ip_limit(array $panel): int
    {
        if (!class_exists(\Faoxima\Services\Panels\ConnectionPolicy::class)) {
            return 0;
        }
        try {
            return max(0, (int) \Faoxima\Services\Panels\ConnectionPolicy::customIpLimit($panel));
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function fx_custom_ip_raw_price(array $panel, string $agent): float
    {
        $raw = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'pricecustomip', $agent);
        if ($raw === null) {
            $map = json_decode((string) ($panel['custom_duration_pricing'] ?? ''), true);
            $role = is_array($map) && in_array($agent, ['f', 'n', 'n2'], true) ? ($map[$agent] ?? []) : [];
            $raw = \Faoxima\Orders\Pricing\ExchangePricing::fxNormalizeAmount($role['ip_price'] ?? ($map['ip_prices'][$agent] ?? 0));
        }
        return (float) ($raw ?? 0.0);
    }

    private static function quantity($value, string $label): int
    {
        if (is_bool($value) || $value === null) {
            throw new InvalidArgumentException("❌ {$label} نامعتبر است.");
        }
        $text = \Faoxima\Orders\Pricing\ExchangePricing::fxAsciiDigits(is_string($value) ? trim($value) : (string) $value);
        if ($text === '' || !preg_match('/^\d{1,10}$/D', $text)) {
            throw new InvalidArgumentException("❌ {$label} باید عدد صحیح نامنفی باشد.");
        }
        $number = (int) $text;
        if ($number > 1000000000) {
            throw new InvalidArgumentException("❌ {$label} خارج از بازه مجاز است.");
        }
        return $number;
    }

    private static function floatAmount($value): float
    {
        if (is_int($value) || is_float($value)) {
            return max(0.0, (float) $value);
        }
        $number = \Faoxima\Orders\Pricing\ExchangePricing::fxNormalizeAmount($value);
        return (float) ($number ?? 0.0);
    }

    public static function fx_custom_resolve(array $panel, string $agent, $volume, $days): array
    {
        $volumeInt = self::quantity($volume, 'حجم');
        $daysInt = self::quantity($days, 'زمان');
        $config = self::fx_duration_config($panel, $agent);
        $volumeUnit = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'pricecustomvolume', $agent) ?? 0.0;
        $timeUnit = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'pricecustomtime', $agent) ?? 0.0;
        if ($config['enabled']) {
            $main = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'mainvolume', $agent) ?? 0;
            $max = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'maxvolume', $agent) ?? 0;
            if (!in_array($agent, ['f', 'n', 'n2'], true)
                || $volumeInt < $main || $volumeInt > $max) {
                throw new InvalidArgumentException('❌ حجم نامعتبر است.');
            }
            $tariffs = self::fx_duration_tariffs($panel, $agent);
            if (!isset($tariffs[$daysInt])) {
                throw new InvalidArgumentException('❌ برای این مدت تعرفه‌ای تعریف نشده است؛ دوباره مدت سرویس را انتخاب کنید.');
            }
            $volumeUnit = self::fx_duration_unit_price($panel, $agent, $tariffs[$daysInt], $daysInt);
            $timeUnit = 0.0;
        } else {
            $main = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'mainvolume', $agent);
            $max = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'maxvolume', $agent);
            if ($max !== null && $max > 0 && ($volumeInt < (int) ($main ?? 0) || $volumeInt > (int) $max)) {
                throw new InvalidArgumentException('❌ حجم نامعتبر است.');
            }
            $minTime = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'maintime', $agent);
            $maxTime = \Faoxima\Orders\Pricing\ExchangePricing::fxPanelRawUnitPrice($panel, 'maxtime', $agent);
            if ($maxTime !== null && $maxTime > 0 && ($daysInt < (int) ($minTime ?? 0) || $daysInt > (int) $maxTime)) {
                throw new InvalidArgumentException('❌ زمان نامعتبر است.');
            }
        }
        $adjustedVolume = self::floatAmount(\Faoxima\Orders\Pricing\ExchangePricing::fxAdjustBaseToman($volumeUnit, $panel, 'custom_volume'));
        $adjustedTime = self::floatAmount(\Faoxima\Orders\Pricing\ExchangePricing::fxAdjustBaseToman($timeUnit, $panel, 'custom_time'));
        $ipLimit = self::fx_custom_ip_limit($panel);
        $ipRaw = self::fx_custom_ip_raw_price($panel, $agent);
        $adjustedIp = self::floatAmount(\Faoxima\Orders\Pricing\ExchangePricing::fxAdjustBaseToman($ipRaw, $panel, 'custom_ip'));
        $price = $volumeInt * $adjustedVolume + $daysInt * $adjustedTime + $ipLimit * $adjustedIp;
        $basePrice = $volumeInt * $volumeUnit + $daysInt * $timeUnit + $ipLimit * $ipRaw;
        $context = \Faoxima\Orders\Pricing\ExchangePricing::fxContext($panel, ['custom_volume', 'custom_time', 'custom_ip']);
        return [
            'mode' => $config['enabled'] ? 'duration' : 'legacy',
            'volume_gb' => $volumeInt,
            'time_days' => $daysInt,
            'price_per_gb' => $adjustedVolume,
            'volume_base_price' => $volumeUnit,
            'time_price' => $adjustedTime,
            'time_base_price' => $timeUnit,
            'ip_limit' => $ipLimit,
            'ip_price' => $adjustedIp,
            'ip_base_price' => $ipRaw,
            'base_price' => $basePrice,
            'price' => $price,
            'rate_version' => (string) ($context['rate_version'] ?? ''),
        ];
    }

    public static function fx_custom_price(array $panel, string $agent, $volume, $days): float
    {
        return self::fx_custom_resolve($panel, $agent, $volume, $days)['price'];
    }

    public static function fx_custom_renew_panel(array $panel, string $agent): array
    {
        if (self::fx_duration_config($panel, $agent)['enabled']) {
            return $panel;
        }
        foreach (['pricecustomvolume', 'pricecustomtime', 'mainvolume', 'maxvolume', 'maintime', 'maxtime'] as $column) {
            $raw = $panel[$column] ?? '';
            $map = is_array($raw) ? $raw : json_decode((string)$raw, true);
            if (!is_array($map)) {
                $map = [$agent => is_numeric($raw) ? $raw : 0];
            }
            foreach ([$agent, 'allusers', 'f'] as $key) {
                if (isset($map[$key]) && $map[$key] !== '') {
                    $map[$agent] = $map[$key];
                    break;
                }
            }
            $panel[$column] = json_encode($map);
        }
        return $panel;
    }

    public static function fx_custom_quote_context(array $panel, $kinds): ?array
    {
        $context = \Faoxima\Orders\Pricing\ExchangePricing::fxContext($panel, $kinds);
        $kinds = (array) $kinds;
        if (!in_array('custom_volume', $kinds, true) || !in_array('custom_time', $kinds, true)) {
            return $context;
        }
        $context = $context ?? ['code_panel' => (string) ($panel['code_panel'] ?? ''), 'current_rate' => 0,
            'base_rate' => 0, 'markup_percent' => 0, 'round_step' => 1, 'fetched_at' => 0, 'rate_version' => ''];
        $values = [];
        foreach (['custom_duration_pricing', 'pricecustomvolume', 'pricecustomtime', 'pricecustomip', 'mainvolume', 'maxvolume', 'maintime', 'maxtime', 'shop_features', '_custom_quote_user', '_custom_quote_total', '_custom_quote_selection', '_custom_reward_base'] as $key) {
            $values[$key] = $panel[$key] ?? null;
        }
        $context['custom_fingerprint'] = hash('sha256', json_encode($values));
        return $context;
    }

    public static function fx_custom_breakdown(array $panel, string $agent, $volume, $days, float $total, array $discounts = []): ?array
    {
        try {
            $resolved = self::fx_custom_resolve($panel, $agent, $volume, $days);
        } catch (Throwable $e) {
            return null;
        }
        $context = \Faoxima\Orders\Pricing\ExchangePricing::fxContext($panel, ['custom_volume', 'custom_time', 'custom_ip']);
        $fx = [
            'enabled' => $context !== null,
            'multiplier' => $context['multiplier'] ?? 1.0,
            'current_rate' => $context['current_rate'] ?? null,
            'base_rate' => $context['base_rate'] ?? null,
            'pair' => $context['pair'] ?? '',
            'source' => $context['source'] ?? 'toman',
            'version' => $resolved['rate_version'] ?? ($context['rate_version'] ?? ''),
        ];
        return \Faoxima\Orders\Pricing\PriceBreakdown::build([
            'base' => 0,
            'volume_qty' => $resolved['volume_gb'],
            'volume_unit' => $resolved['volume_base_price'],
            'time_qty' => $resolved['time_days'],
            'time_unit' => $resolved['time_base_price'],
            'ip_qty' => $resolved['ip_limit'],
            'ip_unit' => $resolved['ip_base_price'],
            'subtotal' => $resolved['price'],
            'discounts' => $discounts,
            'final' => $total,
            'fx' => $fx,
        ]);
    }

    public static function fx_custom_api_quote_panel(array $panel, array $user, array $product, string $flow, string $discountCode = ''): array
    {
        $kinds = ['custom_volume', 'custom_time', 'custom_ip'];
        $agent = (string) ($user['agent'] ?? 'f');
        $basePrice = self::floatAmount($product['price_product'] ?? 0);
        $discounts = [];
        $discountCode = trim($discountCode);
        if ($discountCode !== '') {
            $validation = \Faoxima\Orders\Discounts\DiscountRules::validateSellForCategories(\Faoxima\Api\Runtime\Db::pdo(), $discountCode, $flow, (string)$product['code_product'],
                (string)$panel['code_panel'], \Faoxima\Orders\Catalog\NameCascades::nmProductCategoryList($product), $user, false);
            if (empty($validation['ok'])) {
                throw new InvalidArgumentException((string)($validation['reason'] ?? 'کد تخفیف نامعتبر است.'));
            }
            $discounts[] = [
                'source' => 'code',
                'label' => 'کد ' . $discountCode . ' (' . (string) ($validation['label'] ?? '') . ')',
                'type' => (string) ($validation['value_type'] ?? 'percent'),
                'value' => (float) ($validation['value'] ?? 0),
            ];
        }
        $level = min(100, max(0, (int) ($user['pricediscount'] ?? 0)));
        if ($level > 0) {
            $discounts[] = [
                'source' => 'level',
                'label' => 'تخفیف سطح ' . $level . '٪',
                'type' => 'percent',
                'value' => $level,
            ];
        }
        $applied = \Faoxima\Orders\Pricing\PriceBreakdown::applyDiscounts($basePrice, $discounts);
        if ($flow !== 'buy') {
            $codeOnly = \Faoxima\Orders\Pricing\PriceBreakdown::applyDiscounts($basePrice, array_values(array_filter(
                $discounts,
                static fn (array $discount): bool => ($discount['source'] ?? '') === 'code'
            )));
            $panel['_custom_reward_base'] = $codeOnly['final'];
        }
        $total = \Faoxima\Orders\Pricing\ExchangePricing::fxFinalizeAmount($applied['final'], $panel, $kinds);
        $panel['_custom_quote_user'] = [(string)$user['id'], $agent, $level];
        $panel['_custom_quote_total'] = $total;
        $panel['_custom_quote_selection'] = [$flow, (int)$product['Volume_constraint'], (int)$product['Service_time'], $discountCode];
        $breakdown = self::fx_custom_breakdown($panel, $agent, $product['Volume_constraint'], $product['Service_time'], (float) $total, $discounts);
        if ($breakdown !== null) {
            $breakdown['discounts'] = $applied['discounts'];
            $breakdown['discount_order'] = $applied['orders'] ?? array_column($applied['discounts'], 'source');
            $breakdown['total_discount'] = $applied['total_discount'];
        }
        $panel['_custom_quote_breakdown'] = $breakdown;
        return $panel;
    }

    public static function fx_custom_snapshot(array $panel, string $agent, $volume, $days, $total, ?array $snapshot): ?array
    {
        if (!self::fx_duration_config($panel, $agent)['enabled']
            && self::fx_custom_ip_raw_price($panel, $agent) <= 0) {
            if ($snapshot === null) {
                return null;
            }
            if (is_array($panel['_custom_quote_breakdown'] ?? null)) {
                $snapshot['breakdown'] = $panel['_custom_quote_breakdown'];
                $snapshot['rate_version'] = $panel['_custom_quote_breakdown']['rate_version'] ?? ($snapshot['rate_version'] ?? '');
            }
            return $snapshot;
        }
        $pricing = self::fx_custom_resolve($panel, $agent, $volume, $days);
        $pricing['final_price'] = (float)$total;
        $pricing['group'] = $agent;
        $base = $snapshot ?? ['mode' => 'duration', 'created_at' => time(), 'final_price' => (float)$total];
        if (is_array($panel['_custom_quote_breakdown'] ?? null)) {
            $base['breakdown'] = $panel['_custom_quote_breakdown'];
            $base['rate_version'] = $panel['_custom_quote_breakdown']['rate_version'] ?? ($base['rate_version'] ?? '');
        } else {
            $breakdown = self::fx_custom_breakdown($panel, $agent, $volume, $days, (float) $total);
            if ($breakdown !== null) {
                $base['breakdown'] = $breakdown;
                $base['rate_version'] = $breakdown['rate_version'];
            }
        }
        return array_merge($base, ['custom_pricing' => $pricing]);
    }

    public static function fx_custom_price_text_default(): string
    {
        return "📦 {volume} GB · {days} روز\n💰 {price_per_gb} تومان/GB · مبلغ کل: {total} تومان";
    }

    public static function fx_custom_price_text(array $panel, string $agent, $volume, $days, $total): string
    {
        $resolved = null;
        try {
            $resolved = self::fx_custom_resolve($panel, $agent, $volume, $days);
        } catch (Throwable $e) {
            $resolved = null;
        }
        $breakdown = is_array($panel['_custom_quote_breakdown'] ?? null)
            ? $panel['_custom_quote_breakdown']
            : self::fx_custom_breakdown($panel, $agent, $volume, $days, (float) $total);
        if (!is_array($panel['_custom_quote_breakdown'] ?? null) && $breakdown !== null && $resolved !== null
            && empty($breakdown['discounts'])) {
            $baseline = (float) \Faoxima\Orders\Pricing\ExchangePricing::fxFinalizeAmount($resolved['price'], $panel, ['custom_volume', 'custom_time', 'custom_ip']);
            if ((float) $total < $baseline - 0.5) {
                $implied = [];
                // A bot confirmation may already include a coupon and level discount; show the net line.
                $implied[] = ['source' => 'applied', 'label' => 'تخفیف اعمال‌شده', 'type' => 'amount',
                    'value' => max(0.0, $baseline - (float) $total)];
                $breakdown = self::fx_custom_breakdown($panel, $agent, $volume, $days, (float) $total, $implied);
            }
        }
        if (!self::fx_duration_config($panel, $agent)['enabled'] && $breakdown === null) {
            return '';
        }
        global $datatextbot;
        $key = 'text_custom_price_summary';
        $template = self::fx_custom_price_text_default();
        if (is_array($datatextbot) && array_key_exists($key, $datatextbot)) {
            $template = (string) $datatextbot[$key];
        }
        if (\Faoxima\Core\Database\Db::runtimeReady()) {
            try {
                $row = \Faoxima\Core\Database\Db::select('textbot', '*', 'id_text', $key);
            } catch (Throwable $e) {
                $row = null;
            }
            if (is_array($row) && isset($row['text']) && is_string($row['text'])) {
                $template = $row['text'];
            }
        }
        $template = (string) preg_replace('~^\s*<!--\s*rxrtl:[01]\s*-->\s*~i', '', $template);
        if (trim($template) === '') {
            return '';
        }
        $summary = "\n" . strtr($template, [
            '{volume}' => htmlspecialchars((string) $volume, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '{days}' => htmlspecialchars((string) $days, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'),
            '{price_per_gb}' => number_format((float) ($resolved['price_per_gb'] ?? 0)),
            '{total}' => number_format((float) $total),
        ]);
        return $summary . ($breakdown !== null ? \Faoxima\Orders\Pricing\PriceBreakdown::explain($breakdown) : '');
    }

    public static function fx_duration_keyboard(array $panel, string $agent): string
    {
        $rows = [];
        foreach (self::fx_duration_public_tariffs($panel, $agent) as $days => $price) {
            $rows[] = [['text' => $days . ' روز · ' . number_format($price) . ' تومان/GB',
                'callback_data' => 'cdpick_' . $days, '_rxsk' => 'time_buy']];
        }
        $rows[] = [['text' => '🔙 بازگشت', 'callback_data' => 'backuser']];
        return json_encode(['inline_keyboard' => $rows], JSON_UNESCAPED_UNICODE);
    }
}
