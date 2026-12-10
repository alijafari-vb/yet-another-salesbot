<?php

declare(strict_types=1);

namespace Faoxima\Core\Storefront;

use InvalidArgumentException;

/** An opaque reference in the v1 public contract. It confers no permissions. */
final readonly class PublicStoreRef
{
    private function __construct(public string $value)
    {
    }

    public static function fromString(mixed $value): self
    {
        if (!self::isWireToken($value)) {
            throw new InvalidArgumentException('Invalid public store reference.');
        }
        return new self($value);
    }

    // Both reference and revision use this logical wire syntax. Issuance is separate.
    public static function isWireToken(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) === 1;
    }
}
