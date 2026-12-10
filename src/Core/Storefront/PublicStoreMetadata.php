<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\StoreContext;
use InvalidArgumentException;

/** Immutable public projection for an explicitly bound, trusted publication. */
final readonly class PublicStoreMetadata
{
    private const VERSION = 1;
    private const STORE_FIELDS = ['store_id', 'brand_revision', 'locale', 'direction', 'name', 'short_label', 'theme', 'logo', 'support'];

    private function __construct(private StoreContext $context, private PublicStoreRef $reference, private array $store)
    {
    }

    public static function fromPublication(StoreContext $context, PublicStoreRef $reference, array $store): self
    {
        self::requireFields($store, self::STORE_FIELDS);
        $scope = $context->scope();
        if ($store['store_id'] !== $reference->value || in_array($reference->value, [$scope->tenantId, $scope->storeId], true)) {
            throw new InvalidArgumentException('The public store reference must match its binding and be distinct from internal IDs.');
        }
        if (!PublicStoreRef::isWireToken($store['brand_revision'])) {
            throw new InvalidArgumentException('Invalid public brand revision.');
        }

        $direction = match ($store['locale']) {
            'fa' => 'rtl',
            'en' => 'ltr',
            default => throw new InvalidArgumentException('Invalid public store locale.'),
        };
        if ($store['direction'] !== $direction || $store['support'] !== null) {
            throw new InvalidArgumentException('Invalid public store direction or support field.');
        }

        $theme = $store['theme'];
        self::requireFields($theme, ['mode', 'accent']);
        if (!in_array($theme['mode'], ['light', 'dark'], true)
            || !is_string($theme['accent']) || preg_match('/\A#[A-Fa-f0-9]{6}\z/', $theme['accent']) !== 1) {
            throw new InvalidArgumentException('Invalid public store theme.');
        }

        $logo = $store['logo'];
        self::requireFields($logo, ['kind', 'mark']);
        if ($logo['kind'] !== 'initials') {
            throw new InvalidArgumentException('Invalid public store logo.');
        }

        return new self($context, $reference, [
            'store_id' => $reference->value,
            'brand_revision' => $store['brand_revision'],
            'locale' => $store['locale'],
            'direction' => $direction,
            'name' => self::requireText($store['name'], 256),
            'short_label' => $store['short_label'] === null ? null : self::requireText($store['short_label'], 128),
            'theme' => ['mode' => $theme['mode'], 'accent' => strtolower($theme['accent'])],
            'logo' => ['kind' => 'initials', 'mark' => self::requireText($logo['mark'], 32)],
            'support' => null,
        ]);
    }

    public function matchesBinding(StoreContext $context, PublicStoreRef $reference): bool
    {
        return $this->context->equals($context) && $this->reference->value === $reference->value;
    }

    public function project(mixed $expectedReference): array
    {
        if ($expectedReference !== $this->reference->value) {
            return self::unavailable();
        }
        return ['schema_version' => self::VERSION, 'state' => 'available', 'store' => $this->store];
    }

    /** @return array{schema_version: 1, state: 'unavailable', store: null} */
    public static function unavailable(): array
    {
        return ['schema_version' => self::VERSION, 'state' => 'unavailable', 'store' => null];
    }

    private static function requireFields(mixed $fields, array $names): void
    {
        if (!is_array($fields) || count($fields) !== count($names) || array_diff_key(array_fill_keys($names, true), $fields) !== []) {
            throw new InvalidArgumentException('Invalid public store field set.');
        }
    }

    private static function requireText(mixed $value, int $maxBytes): string
    {
        // The wire pattern uses ASCII word boundaries and case matching for schemes.
        if (!is_string($value) || strlen($value) > $maxBytes
            || preg_match('/[^\p{Z}]/u', $value) !== 1
            || preg_match('/[<>\p{Cc}]/u', $value) !== 0
            || preg_match('~//|(?<![A-Za-z0-9_])(?:https?|ftp|file|mailto|data|javascript|tel|tg|vbscript):~', strtolower($value)) !== 0) {
            throw new InvalidArgumentException('Invalid public store display text.');
        }
        return $value;
    }
}
