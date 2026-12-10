<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing;

/** Prices for fixed catalog listings. Existing checkout flows resolve their own prices. */
final class CatalogDisplayPrice
{
    /** @return array{price: float|int, base_price: float} */
    public static function forMiniApp(array $product, array $panel, string $role, int $discount): array
    {
        $base = PlanPrices::forRole($product, $role);
        $amount = (float) self::adjustedAmount($product, $panel, $base);

        return ['price' => self::finalize($amount, $panel, $discount), 'base_price' => (float) $base];
    }

    public static function forTelegram(array $product, array $panel, ?string $role, mixed $discount): mixed
    {
        $base = PlanPrices::forRole($product, $role ?? 'f');
        $amount = self::adjustedAmount($product, $panel, $base);

        // Telegram applies the original discount value when its integer part is nonzero.
        return self::finalize($amount, $panel, $discount);
    }

    private static function adjustedAmount(array $product, array $panel, mixed $base): mixed
    {
        if (!empty($product['_fx_applied']) || !array_key_exists('price_product', $product)) {
            return $product['price_product'] ?? null;
        }

        return ExchangePricing::fxAdjustBaseToman($base, $panel, 'product');
    }

    private static function finalize(mixed $amount, array $panel, mixed $discount): mixed
    {
        return ExchangePricing::fxFinalizeAmount(
            ExchangePricing::fxApplyUserDiscount($amount, $discount),
            $panel,
            'product',
        );
    }
}
