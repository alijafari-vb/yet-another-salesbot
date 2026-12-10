<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\ScopeRef;

/** Combines display snapshots only for the exact supplied store scope. */
final class StorefrontPreviewModel
{
    public static function project(
        ScopeRef $expected,
        StorePublicSnapshot $store,
        StorefrontCatalogSnapshot $catalog,
    ): array {
        return [
            'store' => $store->project($expected),
            'catalog' => $catalog->project($expected),
        ];
    }
}
