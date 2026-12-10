<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\ScopeRef;
use DomainException;
use InvalidArgumentException;

/** Binds the PLAT-016 projection to the two expected snapshot revisions. */
final readonly class StoreDirectoryPreview
{
    private array $projection;
    private string $catalogRevision;

    public function __construct(
        private ScopeRef $scope,
        StorePublicSnapshot $brand,
        StorefrontCatalogSnapshot $catalog,
        mixed $catalogRevision,
    ) {
        if (!StoreBindingFixture::isToken($catalogRevision)) {
            throw new InvalidArgumentException('Invalid fixture catalog revision.');
        }
        $this->catalogRevision = $catalogRevision;
        $this->projection = StorefrontPreviewModel::project($scope, $brand, $catalog);
    }

    public function project(StoreBindingFixture $binding): ?array
    {
        $this->scope->assertSame($binding->scope);
        $store = $this->projection['store'];
        if ($store['store_id'] !== $binding->reference || $store['brand_revision'] !== $binding->brandRevision
            || $this->catalogRevision !== $binding->catalogRevision) {
            throw new DomainException('The fixture publication disagrees with its binding.');
        }
        return $binding->state === 'active' ? $this->projection : null;
    }
}
