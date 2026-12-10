<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use InvalidArgumentException;

/** Immutable directory for independent offline generations of a synthetic fixture. */
final readonly class StoreDirectoryFixture
{
    /** @var array<string, array{reference: string, revision: string, projection: ?array}> */
    private array $entries;

    /** @param list<array{binding: StoreBindingFixture, preview: ?StoreDirectoryPreview}> $records */
    public function __construct(array $records)
    {
        $entries = [];
        $references = [];
        foreach ($records as $record) {
            $binding = is_array($record) ? ($record['binding'] ?? null) : null;
            $preview = is_array($record) ? ($record['preview'] ?? null) : null;
            if (!($binding instanceof StoreBindingFixture) || ($preview !== null && !($preview instanceof StoreDirectoryPreview))) {
                throw new InvalidArgumentException('Malformed directory fixture record.');
            }
            if (isset($entries[':' . $binding->entry]) || isset($references[':' . $binding->reference])) {
                throw new InvalidArgumentException('Duplicate fixture entry or public store reference.');
            }
            if ($binding->state === 'active' && $preview === null) {
                throw new InvalidArgumentException('An active binding requires a matching publication.');
            }
            $entries[':' . $binding->entry] = [
                'reference' => $binding->reference,
                'revision' => $binding->bindingRevision,
                'projection' => $preview?->project($binding),
            ];
            $references[':' . $binding->reference] = true;
        }
        $this->entries = $entries;
    }

    public function select(mixed $entry, mixed $reference = null, mixed $bindingRevision = null): ?array
    {
        if (!StoreBindingFixture::isToken($entry) || !StoreBindingFixture::isToken($reference)
            || !StoreBindingFixture::isToken($bindingRevision)) {
            return null;
        }
        $record = $this->entries[':' . $entry] ?? null;
        if ($record === null) {
            return null;
        }
        if ($record['reference'] !== $reference || $record['revision'] !== $bindingRevision) {
            return null;
        }
        return $record['projection'];
    }
}
