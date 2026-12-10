<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;

/** Store-scoped catalog display strings. Local IDs only identify duplicates at construction. */
final readonly class StorefrontCatalogSnapshot
{
    private const OFFER_FIELDS = ['name', 'label', 'description', 'term', 'allowance'];

    private array $display;

    public function __construct(private ScopeRef $scope, array $catalog)
    {
        if ($scope->kind !== ScopeRef::KIND_STORE) {
            throw new InvalidArgumentException('A store-scoped identity is required.');
        }
        $offers = $catalog['offers'] ?? null;
        if (!is_array($offers) || !array_is_list($offers)) {
            throw new InvalidArgumentException('Expected an ordered list of preview offers.');
        }

        $publicOffers = [];
        $localIds = [];
        foreach ($offers as $offer) {
            $offerScope = is_array($offer) ? ($offer['scope'] ?? null) : null;
            if (!($offerScope instanceof ScopeRef)) {
                throw new InvalidArgumentException('A preview offer must have an explicit scope.');
            }
            $scope->assertSame($offerScope);
            $localId = $offer['local_id'] ?? null;
            if (!is_string($localId) || $localId === '' || isset($localIds[':' . $localId])) {
                throw new InvalidArgumentException('Expected a unique local offer ID within the store.');
            }
            $localIds[':' . $localId] = true;
            $publicOffer = [];
            foreach (self::OFFER_FIELDS as $field) {
                $publicOffer[$field] = self::text($offer[$field] ?? null);
            }
            $publicOffers[] = $publicOffer;
        }

        $this->display = [
            'title' => self::text($catalog['title'] ?? null),
            'intro' => self::text($catalog['intro'] ?? null),
            'offers' => $publicOffers,
        ];
    }

    public function project(ScopeRef $expected): array
    {
        $this->scope->assertSame($expected);
        return $this->display;
    }

    private static function text(mixed $value): string
    {
        if (!is_string($value) || strlen($value) > 1024
            || preg_match('/\p{Cc}/u', $value) !== 0 || preg_match('/[^\p{Z}]/u', $value) !== 1) {
            throw new InvalidArgumentException('Invalid preview catalog text.');
        }
        return $value;
    }
}
