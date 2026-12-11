<?php

declare(strict_types=1);

namespace Faoxima\Core\Money;

use DivisionByZeroError;
use InvalidArgumentException;
use JsonSerializable;

/** A signed integer numerator divided by a strictly positive integer denominator. */
final readonly class ExactRatio implements JsonSerializable
{
    public const TOWARD_ZERO = 'toward_zero';
    public const AWAY_FROM_ZERO = 'away_from_zero';
    public const FLOOR = 'floor';
    public const CEILING = 'ceiling';
    public const HALF_AWAY_FROM_ZERO = 'half_away_from_zero';
    public const HALF_EVEN = 'half_even';
    public const MAX_FACTORS = 8;

    private function __construct(private ExactInteger $numerator, private ExactInteger $denominator)
    {
    }

    public static function fromStrings(mixed $numerator, mixed $denominator): self
    {
        $top = ExactInteger::parse($numerator);
        $bottom = ExactInteger::parse($denominator);
        if ($bottom->compare(ExactInteger::parse('0')) <= 0) {
            throw new InvalidArgumentException('Ratio denominator must be positive.');
        }
        return new self($top, $bottom);
    }

    /** @return array{numerator: string, denominator: string} */
    public function jsonSerialize(): array
    {
        return ['numerator' => (string) $this->numerator, 'denominator' => (string) $this->denominator];
    }

    public function multiply(Money $amount, mixed $rounding): Money
    {
        return self::multiplyAll($amount, [$this], $rounding);
    }

    public function divide(Money $amount, mixed $rounding): Money
    {
        $numerator = (string) $this->numerator;
        if ($numerator === '0') {
            throw new DivisionByZeroError('Cannot divide Money by a zero ratio.');
        }
        $negative = $numerator[0] === '-';
        $denominator = (string) $this->denominator;
        $inverse = self::fromStrings(
            $negative ? '-' . $denominator : $denominator,
            $negative ? substr($numerator, 1) : $numerator,
        );
        return $inverse->multiply($amount, $rounding);
    }

    /** @param list<self> $ratios Round once, after multiplying all factors. */
    public static function multiplyAll(Money $amount, array $ratios, mixed $rounding): Money
    {
        if (!in_array($rounding, [
            self::TOWARD_ZERO, self::AWAY_FROM_ZERO, self::FLOOR, self::CEILING, self::HALF_AWAY_FROM_ZERO, self::HALF_EVEN,
        ], true)) {
            throw new InvalidArgumentException('An explicit supported rounding mode is required.');
        }
        if (!array_is_list($ratios) || count($ratios) > self::MAX_FACTORS) {
            throw new InvalidArgumentException('Ratio factors must be a bounded list.');
        }

        $numerator = (string) $amount->amountMinor;
        $negative = $numerator[0] === '-';
        $numerator = $negative ? substr($numerator, 1) : $numerator;
        $denominator = '1';
        foreach ($ratios as $ratio) {
            if (!$ratio instanceof self) {
                throw new InvalidArgumentException('Each factor must be an ExactRatio.');
            }
            $factor = (string) $ratio->numerator;
            $factorNegative = $factor[0] === '-';
            $negative = $negative !== $factorNegative;
            $numerator = self::multiplyMagnitudes($numerator, $factorNegative ? substr($factor, 1) : $factor);
            $denominator = self::multiplyMagnitudes($denominator, (string) $ratio->denominator);
        }

        [$quotient, $remainder] = self::divideMagnitudes($numerator, $denominator);
        $truncated = Money::irr($negative && $quotient !== '0' ? '-' . $quotient : $quotient);
        if ($remainder === '0') {
            return $truncated;
        }

        $increment = match ($rounding) {
            self::TOWARD_ZERO => false,
            self::AWAY_FROM_ZERO => true,
            self::FLOOR => $negative,
            self::CEILING => !$negative,
            self::HALF_AWAY_FROM_ZERO, self::HALF_EVEN =>
                self::nearestIncrements($quotient, $remainder, $denominator, $rounding),
        };
        return $increment ? $truncated->add(Money::irr($negative ? '-1' : '1')) : $truncated;
    }

    private static function nearestIncrements(string $quotient, string $remainder, string $denominator, string $mode): bool
    {
        $half = self::compareMagnitudes(self::multiplyMagnitudes($remainder, '2'), $denominator);
        return $half > 0 || ($half === 0 && ($mode === self::HALF_AWAY_FROM_ZERO || (ord($quotient[-1]) - 48) % 2 === 1));
    }

    private static function multiplyMagnitudes(string $left, string $right): string
    {
        if ($left === '0' || $right === '0') {
            return '0';
        }
        if ($left === '1' || $right === '1') {
            return $left === '1' ? $right : $left;
        }

        $digits = array_fill(0, strlen($left) + strlen($right), 0);
        for ($i = strlen($left) - 1; $i >= 0; --$i) {
            $carry = 0;
            $a = ord($left[$i]) - 48;
            for ($j = strlen($right) - 1; $j >= 0; --$j) {
                $position = $i + $j + 1;
                $sum = $a * (ord($right[$j]) - 48) + $digits[$position] + $carry;
                $digits[$position] = $sum % 10;
                $carry = intdiv($sum, 10);
            }
            $digits[$i] = $carry;
        }
        return ltrim(implode('', $digits), '0');
    }

    /** @return array{string, string} Quotient and remainder, with positive divisor. */
    private static function divideMagnitudes(string $dividend, string $divisor): array
    {
        if ($divisor === '1') {
            return [$dividend, '0'];
        }
        if (self::compareMagnitudes($dividend, $divisor) < 0) {
            return ['0', $dividend];
        }

        $multiples = ['0', $divisor];
        for ($digit = 2; $digit <= 9; ++$digit) {
            $multiples[$digit] = self::multiplyMagnitudes($divisor, (string) $digit);
        }

        $quotient = '';
        $remainder = '0';
        for ($i = 0, $length = strlen($dividend); $i < $length; ++$i) {
            $remainder = $remainder === '0' ? $dividend[$i] : $remainder . $dividend[$i];
            // The previous remainder was less than the divisor, so this quotient digit is at most 9.
            $digit = 9;
            while (self::compareMagnitudes($remainder, $multiples[$digit]) < 0) {
                --$digit;
            }
            $quotient .= (string) $digit;
            if ($digit !== 0) {
                $remainder = self::subtractMagnitudes($remainder, $multiples[$digit]);
            }
        }
        return [ltrim($quotient, '0'), $remainder];
    }

    private static function compareMagnitudes(string $left, string $right): int
    {
        $length = strlen($left) <=> strlen($right);
        return $length !== 0 ? $length : (strcmp($left, $right) <=> 0);
    }

    /** The caller supplies left >= right. */
    private static function subtractMagnitudes(string $left, string $right): string
    {
        $result = '';
        $borrow = 0;
        for ($i = strlen($left) - 1, $j = strlen($right) - 1; $i >= 0; --$i, --$j) {
            $digit = ord($left[$i]) - 48 - $borrow - ($j >= 0 ? ord($right[$j]) - 48 : 0);
            $borrow = $digit < 0 ? 1 : 0;
            $result .= chr(48 + $digit + 10 * $borrow);
        }
        return ltrim(strrev($result), '0') ?: '0';
    }
}
