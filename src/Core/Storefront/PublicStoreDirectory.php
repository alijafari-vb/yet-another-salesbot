<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\StoreContext;
use InvalidArgumentException;

/** An immutable, in-memory publication snapshot. Persistent reference non-reuse belongs to the registry. */
final readonly class PublicStoreDirectory
{
    private const STATES = ['active', 'draft', 'inactive', 'retired', 'unavailable'];

    /** @var array<string, ?array> */
    private array $entries;

    /** @param list<array{context: StoreContext, reference: PublicStoreRef, state: string, metadata: ?PublicStoreMetadata}> $publications */
    public function __construct(array $publications)
    {
        if (!array_is_list($publications)) {
            throw new InvalidArgumentException('Store publications must be an explicit list.');
        }
        $entries = [];
        foreach ($publications as $publication) {
            if (!is_array($publication) || count($publication) !== 4 || !array_key_exists('metadata', $publication)) {
                throw new InvalidArgumentException('Invalid store publication.');
            }
            $context = $publication['context'] ?? null;
            $reference = $publication['reference'] ?? null;
            $state = $publication['state'] ?? null;
            $metadata = $publication['metadata'];
            if (!$context instanceof StoreContext || !$reference instanceof PublicStoreRef || !in_array($state, self::STATES, true)
                || ($metadata !== null && !$metadata instanceof PublicStoreMetadata)) {
                throw new InvalidArgumentException('Invalid store publication.');
            }
            $key = ':' . $reference->value;
            if (array_key_exists($key, $entries)) {
                throw new InvalidArgumentException('Duplicate public store reference.');
            }
            $scope = $context->scope();
            if (in_array($reference->value, [$scope->tenantId, $scope->storeId], true)
                || ($metadata !== null && !$metadata->matchesBinding($context, $reference))
                || ($state === 'active' && $metadata === null)) {
                throw new InvalidArgumentException('Invalid store publication binding.');
            }

            // Disabled records reserve the reference in this snapshot without retaining private or stale data.
            $entries[$key] = $state === 'active' ? $metadata->project($reference->value) : null;
        }
        $this->entries = $entries;
    }

    public function lookup(mixed $expectedReference): array
    {
        if (PublicStoreRef::isWireToken($expectedReference)) {
            return $this->entries[':' . $expectedReference] ?? PublicStoreMetadata::unavailable();
        }
        return PublicStoreMetadata::unavailable();
    }
}
