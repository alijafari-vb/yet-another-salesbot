<?php

declare(strict_types=1);

namespace Faoxima\Core\Money;

use InvalidArgumentException;
use JsonSerializable;
use LogicException;
use OverflowException;

/** An integer in the symmetric signed 64-bit range with a canonical decimal representation. */
final readonly class ExactInteger implements JsonSerializable
{
    private const MAX_MAGNITUDE = '9223372036854775807';

    private function __construct(private string $magnitude, private bool $negative)
    {
    }

    public static function parse(mixed $decimal): self
    {
        // A string parameter would let weak PHP callers coerce numbers or booleans.
        if (!is_string($decimal) || preg_match('/\A(?:0|-?[1-9][0-9]*)\z/', $decimal) !== 1) {
            throw new InvalidArgumentException('exact_integer_noncanonical');
        }
        $negative = $decimal[0] === '-';
        return self::checked($negative ? substr($decimal, 1) : $decimal, $negative);
    }

    public function __toString(): string
    {
        return $this->negative ? '-' . $this->magnitude : $this->magnitude;
    }

    public function jsonSerialize(): string
    {
        return (string) $this;
    }

    public function toInt(): int
    {
        if (PHP_INT_SIZE !== 8 || (string) PHP_INT_MAX !== self::MAX_MAGNITUDE) {
            throw new LogicException('exact_integer_requires_64_bit_php');
        }
        return (int) (string) $this;
    }

    public function compare(self $other): int
    {
        if ($this->negative !== $other->negative) {
            return $this->negative ? -1 : 1;
        }
        $order = self::compareMagnitude($this->magnitude, $other->magnitude);
        return $this->negative ? -$order : $order;
    }

    public function add(self $other): self
    {
        if ($this->negative === $other->negative) {
            return self::checked(self::addMagnitude($this->magnitude, $other->magnitude), $this->negative);
        }
        $order = self::compareMagnitude($this->magnitude, $other->magnitude);
        if ($order === 0) {
            return new self('0', false);
        }
        [$larger, $smaller] = $order > 0 ? [$this, $other] : [$other, $this];
        return new self(self::subtractMagnitude($larger->magnitude, $smaller->magnitude), $larger->negative);
    }

    public function subtract(self $other): self
    {
        // The symmetric range allows exact negation of every nonzero value.
        $negative = !$other->negative && $other->magnitude !== '0';
        return $this->add(new self($other->magnitude, $negative));
    }

    private static function checked(string $magnitude, bool $negative): self
    {
        if (self::compareMagnitude($magnitude, self::MAX_MAGNITUDE) > 0) {
            throw new OverflowException('exact_integer_out_of_range');
        }
        return new self($magnitude, $negative);
    }

    private static function compareMagnitude(string $left, string $right): int
    {
        $length = strlen($left) <=> strlen($right);
        return $length !== 0 ? $length : (strcmp($left, $right) <=> 0);
    }

    private static function addMagnitude(string $left, string $right): string
    {
        $digits = '';
        $carry = 0;
        for ($i = strlen($left) - 1, $j = strlen($right) - 1; $i >= 0 || $j >= 0 || $carry > 0; $i--, $j--) {
            $sum = $carry + ($i >= 0 ? ord($left[$i]) - 48 : 0) + ($j >= 0 ? ord($right[$j]) - 48 : 0);
            $digits .= chr(48 + ($sum % 10));
            $carry = intdiv($sum, 10);
        }
        return strrev($digits);
    }

    private static function subtractMagnitude(string $larger, string $smaller): string
    {
        $digits = '';
        $borrow = 0;
        for ($i = strlen($larger) - 1, $j = strlen($smaller) - 1; $i >= 0; $i--, $j--) {
            $difference = ord($larger[$i]) - 48 - $borrow - ($j >= 0 ? ord($smaller[$j]) - 48 : 0);
            $borrow = $difference < 0 ? 1 : 0;
            $digits .= chr(48 + $difference + 10 * $borrow);
        }
        return ltrim(strrev($digits), '0');
    }
}
