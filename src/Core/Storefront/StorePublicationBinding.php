<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\StoreContext;

/** Server-supplied evidence for a specific store and approved brand publication. */
final readonly class StorePublicationBinding
{
    private function __construct(
        private StoreContext $context,
        private PublicStoreRef $reference,
        private string $bindingRevision,
        private string $brandRevision,
        private ?PublicStoreMetadata $published,
    ) {
    }

    /** The approved brand comes from the publication, independently of the legacy read. */
    public static function fromTrustedPublication(
        StoreContext $context,
        PublicStoreRef $reference,
        mixed $bindingRevision,
        mixed $brandRevision,
        mixed $state,
        ?PublicStoreMetadata $approvedBrand,
    ): ?self {
        if (!PublicStoreRef::isWireToken($bindingRevision) || !PublicStoreRef::isWireToken($brandRevision)
            || !in_array($state, ['active', 'draft', 'inactive', 'retired', 'unavailable'], true)) {
            return null;
        }

        $scope = $context->scope();
        if ($reference->value === $scope->tenantId || $reference->value === $scope->storeId) {
            return null;
        }

        if ($approvedBrand !== null && (!$approvedBrand->matchesBinding($context, $reference)
            || $approvedBrand->project($reference->value)['store']['brand_revision'] !== $brandRevision)) {
            return null;
        }

        return new self($context, $reference, $bindingRevision, $brandRevision, $state === 'active' ? $approvedBrand : null);
    }

    public function metadataForRead(
        ?StoreContext $readContext,
        mixed $expectedReference,
        mixed $readBindingRevision,
        mixed $readBrandRevision,
    ): ?PublicStoreMetadata {
        if ($readContext === null || !$this->context->equals($readContext)
            || $this->reference->value !== $expectedReference
            || $this->bindingRevision !== $readBindingRevision
            || $this->brandRevision !== $readBrandRevision) {
            return null;
        }

        return $this->published;
    }
}
