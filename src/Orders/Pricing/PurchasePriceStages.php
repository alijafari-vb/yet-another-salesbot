<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing;

/** Pure arithmetic for legacy purchase stages. Prices and discounts keep their native PHP types. */
final class PurchasePriceStages
{
    /** Common quote-check arithmetic; each caller supplies its existing discount representation. */
    public static function quoteCheckAmount(mixed $amount, mixed $discount): mixed
    {
        return ExchangePricing::fxApplyUserDiscount($amount, $discount);
    }

    /** Mini App clamps after the original nonzero gate, including negative inputs clamped to zero. */
    public static function miniAppPersonalAmount(mixed $amount, int $discount): mixed
    {
        if ($discount === 0) {
            return $amount;
        }
        // The legacy array-element expression reports the discount operand first on a TypeError.
        $delta = self::personalDiscountDelta(min(100, max(0, $discount)), $amount);
        return $amount - $delta;
    }

    /** Telegram retains this intermediate result before subtracting and sending its discount message. */
    public static function personalDiscountDelta(mixed $amount, mixed $discount): int|float
    {
        return ($amount * $discount) / 100;
    }
}
