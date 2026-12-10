<?php

declare(strict_types=1);

namespace Faoxima\Services\Subscriptions;

use InvalidArgumentException;

/** Captures the original term fields of a legacy plan row. */
final readonly class RawPlanTerms
{
    private const FIELDS = [
        'Volume_constraint' => true,
        'Volume' => true,
        'Volume_unit' => true,
        'Service_time' => true,
        'name_product' => true,
    ];

    /** @param array<string, bool|int|float|string|null> $fields */
    private function __construct(private array $fields)
    {
    }

    /** @param array<array-key, mixed> $row */
    public static function fromRow(array $row): self
    {
        $fields = [];
        foreach (array_intersect_key($row, self::FIELDS) as $field => $value) {
            if ($value !== null && !is_scalar($value)) {
                throw new InvalidArgumentException("Expected a scalar or null for plan term field $field.");
            }

            // Copy each value so references in the input row cannot change this snapshot.
            $fields[$field] = $value;
        }

        return new self($fields);
    }

    /**
     * Present fields retain their original scalar type or null. Absent fields are omitted.
     *
     * @return array<string, bool|int|float|string|null>
     */
    public function toArray(): array
    {
        return $this->fields;
    }
}
