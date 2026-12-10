<?php

declare(strict_types=1);

namespace Faoxima\Core\Money;

use DomainException;
use InvalidArgumentException;
use JsonSerializable;

/** An exact amount in the canonical currency specification. */
final readonly class Money implements JsonSerializable
{
    public const CURRENCY = 'IRR';
    public const CURRENCY_SPEC_VERSION = 1;

    private function __construct(
        public ExactInteger $amountMinor,
        public string $currency,
        public int $currencySpecVersion,
    ) {
    }

    public static function irr(mixed $amountMinor): self
    {
        return new self(ExactInteger::parse($amountMinor), self::CURRENCY, self::CURRENCY_SPEC_VERSION);
    }

    public static function fromArray(array $data): self
    {
        if (count($data) !== 3 || ($data['currency'] ?? null) !== self::CURRENCY
            || ($data['currency_spec_version'] ?? null) !== self::CURRENCY_SPEC_VERSION
        ) {
            throw new InvalidArgumentException('Unsupported canonical money contract.');
        }
        return self::irr($data['amount_minor'] ?? null);
    }

    public function add(self $other): self
    {
        $this->assertCompatible($other);
        return new self($this->amountMinor->add($other->amountMinor), $this->currency, $this->currencySpecVersion);
    }

    public function subtract(self $other): self
    {
        $this->assertCompatible($other);
        return new self($this->amountMinor->subtract($other->amountMinor), $this->currency, $this->currencySpecVersion);
    }

    public function compare(self $other): int
    {
        $this->assertCompatible($other);
        return $this->amountMinor->compare($other->amountMinor);
    }

    private function assertCompatible(self $other): void
    {
        if ($this->currency !== $other->currency || $this->currencySpecVersion !== $other->currencySpecVersion) {
            throw new DomainException('Money currency specifications do not match.');
        }
    }

    /** @return array{amount_minor: string, currency: string, currency_spec_version: int} */
    public function jsonSerialize(): array
    {
        return [
            'amount_minor' => (string) $this->amountMinor,
            'currency' => $this->currency,
            'currency_spec_version' => $this->currencySpecVersion,
        ];
    }

    public function __serialize(): array
    {
        return $this->jsonSerialize();
    }

    public function __unserialize(array $data): void
    {
        $money = self::fromArray($data);
        $this->__construct($money->amountMinor, $money->currency, $money->currencySpecVersion);
    }
}
