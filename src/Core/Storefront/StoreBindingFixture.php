<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;

/** Expected binding and snapshot labels for one named, offline scenario. */
final readonly class StoreBindingFixture
{
    private function __construct(
        public string $entry,
        public string $reference,
        public ScopeRef $scope,
        public string $bindingRevision,
        public string $brandRevision,
        public string $catalogRevision,
        public string $state,
    ) {
    }

    public static function fromArray(array $input): self
    {
        $fields = ['entry', 'reference', 'scope', 'binding_revision', 'brand_revision', 'catalog_revision', 'state'];
        if (count($input) !== count($fields)) {
            throw new InvalidArgumentException('Malformed fixture binding.');
        }
        foreach (['entry', 'reference', 'binding_revision', 'brand_revision', 'catalog_revision'] as $field) {
            if (!self::isToken($input[$field] ?? null)) {
                throw new InvalidArgumentException('Invalid fixture binding label.');
            }
        }
        $scope = $input['scope'] ?? null;
        if (!($scope instanceof ScopeRef) || $scope->kind !== ScopeRef::KIND_STORE) {
            throw new InvalidArgumentException('An exact store scope is required.');
        }
        if (in_array($input['reference'], [$scope->tenantId, $scope->storeId], true)) {
            throw new InvalidArgumentException('Use a separate public store reference.');
        }
        $state = $input['state'] ?? null;
        if (!in_array($state, ['active', 'draft', 'unavailable'], true)) {
            throw new InvalidArgumentException('Unknown fixture state.');
        }
        return new self($input['entry'], $input['reference'], $scope, $input['binding_revision'],
            $input['brand_revision'], $input['catalog_revision'], $state);
    }

    public static function isToken(mixed $input): bool
    {
        // Only named synthetic inputs. Public identifier issuance and routing are separate decisions.
        return is_string($input) && preg_match('/\A[a-z0-9_-]{1,128}\z/i', $input) === 1;
    }
}
