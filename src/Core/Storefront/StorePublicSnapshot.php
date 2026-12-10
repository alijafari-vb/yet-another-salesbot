<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;

/** Proposed public brand projection for synthetic storefront previews. */
final readonly class StorePublicSnapshot
{
    private array $display;

    public function __construct(private ScopeRef $scope, array $display)
    {
        if ($scope->kind !== ScopeRef::KIND_STORE) {
            throw new InvalidArgumentException('A store-scoped identity is required.');
        }
        $reference = self::token($display['store_id'] ?? null);
        if ($reference === $scope->storeId || $reference === $scope->tenantId) {
            throw new InvalidArgumentException('Use a separate public store reference.');
        }
        $locale = $display['locale'] ?? null;
        $direction = match ($locale) {
            'fa' => 'rtl',
            'en' => 'ltr',
            default => throw new InvalidArgumentException('Unsupported preview locale.'),
        };
        $theme = $display['theme'] ?? null;
        if (!is_array($theme)) {
            throw new InvalidArgumentException('Invalid preview theme.');
        }
        $mode = $theme['mode'] ?? null;
        $accent = $theme['accent'] ?? null;
        if (!in_array($mode, ['light', 'dark'], true) || !is_string($accent) || !preg_match('/\A#[a-f0-9]{6}\z/i', $accent)) {
            throw new InvalidArgumentException('Invalid preview theme.');
        }

        $logo = $display['logo'] ?? null;
        if (!is_array($logo) || ($logo['kind'] ?? null) !== 'initials' || ($display['support'] ?? null) !== null) {
            throw new InvalidArgumentException('The offline preview accepts initials and no support destination.');
        }

        $this->display = [
            'schema_version' => 1,
            'store_id' => $reference,
            'brand_revision' => self::token($display['brand_revision'] ?? null),
            'locale' => $locale,
            'direction' => $direction,
            'name' => self::text($display['name'] ?? null, 256),
            'short_label' => isset($display['short_label']) ? self::text($display['short_label'], 128) : null,
            'theme' => ['mode' => $mode, 'accent' => strtolower($accent)],
            'logo' => ['kind' => 'initials', 'mark' => self::text($logo['mark'] ?? null, 32)],
            'support' => null,
        ];
    }

    public function project(ScopeRef $expected): array
    {
        $this->scope->assertSame($expected);
        return $this->display;
    }

    private static function token(mixed $value): string
    {
        // Test syntax for an opaque, display-safe reference. Issuance and namespace are undecided.
        if (!is_string($value) || !preg_match('/\A[a-z0-9_-]{1,128}\z/i', $value)) {
            throw new InvalidArgumentException('Invalid preview reference.');
        }
        return $value;
    }

    private static function text(mixed $value, int $maxBytes): string
    {
        if (!is_string($value) || strlen($value) > $maxBytes
            || preg_match('/\p{Cc}/u', $value) !== 0 || preg_match('/[^\p{Z}]/u', $value) !== 1) {
            throw new InvalidArgumentException('Invalid preview brand text.');
        }
        return $value;
    }
}
