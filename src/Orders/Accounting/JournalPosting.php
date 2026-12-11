<?php

declare(strict_types=1);

namespace Faoxima\Orders\Accounting;

use Faoxima\Core\Money\Money;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;

final readonly class JournalPosting implements JsonSerializable
{
    public const MAX_REFERENCE_BYTES = 191;

    public string $accountRef;

    public function __construct(mixed $accountRef, public Money $amount)
    {
        $this->accountRef = self::requireReference($accountRef);
        if ((string) $amount->amountMinor === '0') {
            throw new InvalidArgumentException('A journal posting must have a nonzero amount.');
        }
    }

    public static function fromArray(array $data): self
    {
        if (count($data) !== 2 || !is_array($data['amount'] ?? null)) {
            throw new InvalidArgumentException('Malformed journal posting.');
        }
        return new self($data['account_ref'] ?? null, Money::fromArray($data['amount']));
    }

    public static function requireReference(mixed $reference): string
    {
        if (!is_string($reference) || $reference === '' || strlen($reference) > self::MAX_REFERENCE_BYTES
            || preg_match('/[\p{Z}\p{Cc}]/u', $reference) !== 0) {
            throw new InvalidArgumentException('Invalid bounded journal reference.');
        }
        return $reference;
    }

    public function jsonSerialize(): array
    {
        return ['account_ref' => $this->accountRef, 'amount' => $this->amount->jsonSerialize()];
    }

    public function __serialize(): array
    {
        throw new LogicException('Use the explicit journal posting array contract.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException('Use the explicit journal posting array contract.');
    }
}
