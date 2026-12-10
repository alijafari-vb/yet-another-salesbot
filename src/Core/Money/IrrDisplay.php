<?php

declare(strict_types=1);

namespace Faoxima\Core\Money;

use DomainException;

/** Exact presentation denominations for canonical IRR. */
final class IrrDisplay
{
    private function __construct()
    {
    }

    /** Toman v1 (10 IRR per toman). Returns an ungrouped decimal without rounding. */
    public static function tomanV1(Money $money): string
    {
        if ($money->currency !== Money::CURRENCY || $money->currencySpecVersion !== 1) {
            throw new DomainException('Toman v1 requires IRR currency specification v1.');
        }

        $rial = (string) $money->amountMinor;
        $negative = $rial[0] === '-';
        $digits = $negative ? substr($rial, 1) : $rial;
        $whole = substr($digits, 0, -1);
        $fraction = $digits[-1];

        return ($negative ? '-' : '') . ($whole === '' ? '0' : $whole)
            . ($fraction === '0' ? '' : '.' . $fraction);
    }
}
