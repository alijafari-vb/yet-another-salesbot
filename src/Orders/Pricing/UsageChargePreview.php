<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing;

use Faoxima\Core\Money\ExactInteger;
use Faoxima\Core\Money\ExactRatio;
use Faoxima\Core\Money\Money;
use InvalidArgumentException;
use OverflowException;

/** An exact scenario over synthetic counts and a caller-supplied IRR unit price. */
final class UsageChargePreview
{
    public const ROUNDING_MODES = [
        ExactRatio::TOWARD_ZERO,
        ExactRatio::AWAY_FROM_ZERO,
        ExactRatio::FLOOR,
        ExactRatio::CEILING,
        ExactRatio::HALF_AWAY_FROM_ZERO,
        ExactRatio::HALF_EVEN,
    ];

    /** A scale is the number of quantity subunits in one priced unit. */
    public static function calculate(mixed $quantity, mixed $scale, mixed $unitPriceIrr, mixed $rounding): array
    {
        $quantity = self::unsigned($quantity, 'quantity');
        $scale = self::unsigned($scale, 'scale');
        if ($scale === '0') {
            throw new InvalidArgumentException('invalid_scale');
        }
        $price = Money::irr(self::unsigned($unitPriceIrr, 'unit_price'));
        if (!in_array($rounding, self::ROUNDING_MODES, true)) {
            throw new InvalidArgumentException('invalid_rounding');
        }

        $usage = ExactRatio::fromStrings($quantity, $scale);
        try {
            $charge = $usage->multiply($price, $rounding);
        } catch (OverflowException $error) {
            throw new OverflowException('charge_out_of_range', previous: $error);
        }

        return [
            'quantity_subunits' => $quantity,
            'subunits_per_unit' => $scale,
            'unit_price' => $price->jsonSerialize(),
            'rounding' => $rounding,
            'charge' => $charge->jsonSerialize(),
        ];
    }

    private static function unsigned(mixed $input, string $field): string
    {
        if (!is_string($input) || strlen($input) > 19 || preg_match('/\A(?:0|[1-9][0-9]{0,18})\z/', $input) !== 1) {
            throw new InvalidArgumentException('invalid_' . $field);
        }
        try {
            return (string) ExactInteger::parse($input);
        } catch (OverflowException $error) {
            throw new OverflowException($field . '_out_of_range', previous: $error);
        }
    }
}
