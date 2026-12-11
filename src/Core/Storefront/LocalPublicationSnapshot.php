<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Scope\StoreContext;
use InvalidArgumentException;
use stdClass;

/** Validates the whole explicitly synthetic publication before projecting a single public reference. */
final readonly class LocalPublicationSnapshot
{
    public const MAX_BYTES = 262144;
    public const MAX_PUBLICATIONS = 16;
    public const MAX_OFFERS = 24;

    private function __construct(private PublicStoreDirectory $directory, private array $batches)
    {
    }

    public static function fromJson(string $json): self
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Local publication snapshot exceeds its size limit.');
        }
        $snapshot = self::fields(json_decode($json, false, 16, JSON_THROW_ON_ERROR), ['schema_version', 'purpose', 'publications']);
        if ($snapshot['schema_version'] !== 1 || $snapshot['purpose'] !== 'synthetic-storefront-preview') {
            throw new InvalidArgumentException('Expected an explicit synthetic storefront snapshot.');
        }
        $records = self::boundedList($snapshot['publications'], self::MAX_PUBLICATIONS);
        $directory = [];
        $batches = [];
        $scopes = [];
        foreach ($records as $record) {
            $publication = self::fields($record, ['scope', 'reference', 'binding_revision', 'state', 'metadata', 'offers']);
            $context = self::context($publication['scope']);
            $scope = json_encode($context->scope(), JSON_THROW_ON_ERROR);
            $reference = PublicStoreRef::fromString($publication['reference']);
            $bindingRevision = PublicStoreRef::fromString($publication['binding_revision'])->value;
            if (isset($scopes[$scope])) {
                throw new InvalidArgumentException('Duplicate store scope in local publication.');
            }
            $scopes[$scope] = true;

            $metadata = null;
            if ($publication['state'] === 'active') {
                $metadata = self::metadata($context, $reference, $publication['metadata']);
                $batch = self::fields($publication['offers'], ['scope', 'reference', 'binding_revision', 'brand_revision', 'items']);
                $brandRevision = $metadata->project($reference->value)['store']['brand_revision'];
                $binding = StorePublicationBinding::fromTrustedPublication($context, $reference, $bindingRevision, $brandRevision, 'active', $metadata);
                if ($binding?->metadataForRead(self::context($batch['scope']), $batch['reference'],
                    $batch['binding_revision'], $batch['brand_revision']) !== $metadata) {
                    throw new InvalidArgumentException('Local offer batch does not match the publication.');
                }
                $batches[':' . $reference->value] = [
                    'store_id' => $reference->value, 'brand_revision' => $brandRevision, 'items' => self::offers($batch['items']),
                ];
            } elseif ($publication['metadata'] !== null || $publication['offers'] !== null) {
                throw new InvalidArgumentException('Disabled local publications must omit display data.');
            }

            $directory[] = ['context' => $context, 'reference' => $reference, 'state' => $publication['state'], 'metadata' => $metadata];
        }
        return new self(new PublicStoreDirectory($directory), $batches);
    }

    public function lookup(mixed $reference): array
    {
        $metadata = $this->directory->lookup($reference);
        $offers = $metadata['state'] === 'available' ? $this->batches[':' . $metadata['store']['store_id']] : null;
        return ['metadata' => $metadata, 'offers' => $offers];
    }

    private static function context(mixed $value): StoreContext
    {
        $scope = self::fields($value, ['kind', 'tenant_id', 'store_id']);
        PublicStoreRef::fromString($scope['tenant_id']);
        PublicStoreRef::fromString($scope['store_id']);
        return new StoreContext(ScopeRef::fromArray($scope));
    }

    private static function metadata(StoreContext $context, PublicStoreRef $reference, mixed $value): PublicStoreMetadata
    {
        $store = self::fields($value, ['store_id', 'brand_revision', 'locale', 'direction', 'name', 'short_label', 'theme', 'logo', 'support']);
        $store['theme'] = self::fields($store['theme'], ['mode', 'accent']);
        $store['logo'] = self::fields($store['logo'], ['kind', 'mark']);
        return PublicStoreMetadata::fromPublication($context, $reference, $store);
    }

    private static function offers(mixed $value): array
    {
        $offers = [];
        $ids = [];
        foreach (self::boundedList($value, self::MAX_OFFERS) as $record) {
            $offer = self::fields($record, ['local_id', 'name', 'description', 'details', 'price']);
            $id = ':' . PublicStoreRef::fromString($offer['local_id'])->value;
            if (isset($ids[$id])) {
                throw new InvalidArgumentException('Duplicate local offer identity.');
            }
            $ids[$id] = true;
            $price = self::fields($offer['price'], ['amount_minor', 'currency', 'currency_spec_version']);
            if (!is_string($price['amount_minor'])) {
                throw new InvalidArgumentException('A sample offer requires a canonical amount string.');
            }
            $offers[] = [
                'name' => self::text($offer['name'], 256),
                'description' => self::text($offer['description'], 512),
                'details' => self::text($offer['details'], 768),
                'price' => Money::fromArray($price)->jsonSerialize(),
            ];
        }
        return $offers;
    }

    private static function text(mixed $value, int $limit): string
    {
        if (!is_string($value) || strlen($value) > $limit || preg_match('/[^\p{Z}]/u', $value) !== 1
            || preg_match('~[<>\p{Cc}]|//|(?<![A-Za-z0-9_])(?:https?|ftp|file|mailto|data|javascript|tel|tg|vbscript):~iu', $value) !== 0) {
            throw new InvalidArgumentException('Invalid local offer display text.');
        }
        return $value;
    }

    private static function fields(mixed $value, array $keys): array
    {
        if (!$value instanceof stdClass) {
            throw new InvalidArgumentException('Expected a local publication object.');
        }
        $fields = get_object_vars($value);
        if (count($fields) !== count($keys) || array_diff_key(array_fill_keys($keys, true), $fields) !== []) {
            throw new InvalidArgumentException('Invalid local publication fields.');
        }
        return $fields;
    }

    private static function boundedList(mixed $value, int $limit): array
    {
        if (!is_array($value) || !array_is_list($value) || count($value) > $limit) {
            throw new InvalidArgumentException('Expected a bounded local publication list.');
        }
        return $value;
    }
}
