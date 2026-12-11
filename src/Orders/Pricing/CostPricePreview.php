<?php

declare(strict_types=1);

namespace Faoxima\Orders\Pricing;

use Faoxima\Core\Money\ExactRatio;
use Faoxima\Core\Money\IrrDisplay;
use Faoxima\Core\Money\Money;
use InvalidArgumentException;
use OverflowException;

/** Calculation for manually supplied whole-toman scenario inputs. */
final class CostPricePreview
{
    public const MAX_WHOLE_TOMAN = '922337203685477580';
    public const MAX_MARKUP_BP = 100000;
    public const MAX_MARGIN_BP = 9999;

    /**
     * @return array{total_toman: string, price_toman: string, difference_toman: string,
     *     achieved_margin: array{numerator: string, denominator: string}|null, achieved_margin_bp: string|null}
     */
    public static function calculate(mixed $cost, mixed $overhead, mixed $mode, mixed $rateBp, mixed $increment): array
    {
        $base = self::wholeToman($cost, 'cost');
        $extra = self::wholeToman($overhead, 'overhead');
        if ($mode !== 'markup' && $mode !== 'margin') {
            throw new InvalidArgumentException('mode');
        }
        $rate = (int) self::digits($rateBp, 6, 'rate');
        $maxRate = $mode === 'markup' ? self::MAX_MARKUP_BP : self::MAX_MARGIN_BP;
        if ($rate > $maxRate) {
            throw new InvalidArgumentException('rate');
        }
        $step = self::wholeToman($increment, 'increment');
        $stepRial = $step->amountMinor->toInt();
        if ($stepRial === 0) {
            throw new InvalidArgumentException('increment');
        }

        $total = $base->add($extra);
        $factor = $mode === 'markup'
            ? ExactRatio::fromStrings((string) (10000 + $rate), '10000')
            : ExactRatio::fromStrings('10000', (string) (10000 - $rate));

        // For an integral rial step, ceiling to rial then ceiling to step is one exact step ceiling.
        $rial = $factor->multiply($total, ExactRatio::CEILING)->amountMinor->toInt();
        $steps = intdiv($rial, $stepRial) + (int) ($rial % $stepRial !== 0);
        $price = ExactRatio::fromStrings((string) $steps, '1')->multiply($step, ExactRatio::CEILING);
        $difference = $price->subtract($total);
        $priceToman = IrrDisplay::tomanV1($price);
        $differenceToman = IrrDisplay::tomanV1($difference);
        $margin = $priceToman === '0' ? null : ExactRatio::fromStrings($differenceToman, $priceToman);
        $marginBp = $margin?->multiply(Money::irr('10000'), ExactRatio::HALF_AWAY_FROM_ZERO);
        return [
            'total_toman' => IrrDisplay::tomanV1($total),
            'price_toman' => $priceToman,
            'difference_toman' => $differenceToman,
            'achieved_margin' => $margin?->jsonSerialize(),
            'achieved_margin_bp' => $marginBp === null ? null : (string) $marginBp->amountMinor,
        ];
    }

    private static function wholeToman(mixed $input, string $field): Money
    {
        $digits = self::digits($input, strlen(self::MAX_WHOLE_TOMAN), $field);
        if (strlen($digits) === strlen(self::MAX_WHOLE_TOMAN) && strcmp($digits, self::MAX_WHOLE_TOMAN) > 0) {
            throw new OverflowException($field);
        }
        return Money::irr($digits === '0' ? '0' : $digits . '0');
    }

    private static function digits(mixed $input, int $maxDigits, string $field): string
    {
        if (!is_string($input) || strlen($input) > $maxDigits * 2
            || preg_match('/\A[0-9۰-۹٠-٩]{1,' . $maxDigits . '}\z/u', $input) !== 1) {
            throw new InvalidArgumentException($field);
        }
        $ascii = strtr($input, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        return ltrim($ascii, '0') ?: '0';
    }
}
