<?php

declare(strict_types=1);

namespace Faoxima\Orders\Quotes;

use Faoxima\Core\Money\Money;
use InvalidArgumentException;
use JsonSerializable;

/** One supplied amount with ordered, already-resolved term evidence. */
final readonly class QuoteLine implements JsonSerializable
{
    /** @var list<array{key: string, value: string|null}> */
    public array $terms;

    /** @param list<array{key: string, value: string|null}> $terms */
    public function __construct(public Money $amount, array $terms)
    {
        if (!array_is_list($terms)) {
            throw new InvalidArgumentException('Quote terms must be a list.');
        }

        $seen = [];
        $copy = [];
        foreach ($terms as $term) {
            if (!is_array($term) || count($term) !== 2 || !array_key_exists('value', $term)) {
                throw new InvalidArgumentException('Malformed quote term.');
            }
            $key = $term['key'] ?? null;
            $value = $term['value'];
            if (!is_string($key) || $key === '' || preg_match('/[\p{Z}\p{Cc}]/u', $key) !== 0
                || ($value !== null && (!is_string($value) || preg_match('//u', $value) !== 1))
                || isset($seen[$key])
            ) {
                throw new InvalidArgumentException('Malformed or duplicate quote term.');
            }

            $seen[$key] = true;
            $copy[] = ['key' => $key, 'value' => $value];
        }
        $this->terms = $copy;
    }

    public static function fromArray(array $data): self
    {
        if (count($data) !== 2 || !is_array($data['amount'] ?? null) || !is_array($data['terms'] ?? null)) {
            throw new InvalidArgumentException('Malformed quote line.');
        }
        return new self(Money::fromArray($data['amount']), $data['terms']);
    }

    public function jsonSerialize(): array
    {
        return ['amount' => $this->amount->jsonSerialize(), 'terms' => $this->terms];
    }

    public function __serialize(): array
    {
        return $this->jsonSerialize();
    }

    public function __unserialize(array $data): void
    {
        $line = self::fromArray($data);
        $this->__construct($line->amount, $line->terms);
    }
}
