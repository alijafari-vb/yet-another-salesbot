<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\StoreContext;

/** Projects the admitted public brand only when an already collected legacy read agrees. */
final class LegacyPublicBrandAdapter
{
    public static function project(
        mixed $presentation,
        ?StorePublicationBinding $binding,
        ?StoreContext $readContext,
        mixed $expectedReference,
        mixed $readBindingRevision,
        mixed $readBrandRevision,
    ): array {
        $metadata = $binding?->metadataForRead($readContext, $expectedReference, $readBindingRevision, $readBrandRevision);
        if ($metadata === null || !is_array($presentation)
            || ($presentation['avatar_state'] ?? null) !== 'initials'
            || ($presentation['logo_url'] ?? null) !== ''
            || ($presentation['is_default_logo'] ?? null) !== false
            || ($presentation['has_custom_logo'] ?? null) !== false) {
            return PublicStoreMetadata::unavailable();
        }

        $envelope = $metadata->project($expectedReference);
        $store = $envelope['store'];
        if (($presentation['name'] ?? null) !== $store['name']
            || ($presentation['title'] ?? null) !== ($store['short_label'] ?? '')
            || ($presentation['mark'] ?? null) !== $store['logo']['mark']
            || ($presentation['mode'] ?? null) !== $store['theme']['mode']
            || ($presentation['accent'] ?? null) !== $store['theme']['accent']) {
            return PublicStoreMetadata::unavailable();
        }

        return $envelope;
    }
}
