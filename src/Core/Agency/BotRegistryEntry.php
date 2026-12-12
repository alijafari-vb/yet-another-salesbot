<?php

declare(strict_types=1);

namespace Faoxima\Core\Agency;

use Faoxima\Core\Scope\StoreContext;
use InvalidArgumentException;

/** An explicit store record. The caller supplies both identity and revision. */
final readonly class BotRegistryEntry
{
    public string $botReference;
    public string $revision;

    public function __construct(public StoreContext $context, mixed $botReference, mixed $revision)
    {
        $this->botReference = self::requireToken($botReference);
        $this->revision = self::requireToken($revision);
    }

    public function equals(self $other): bool
    {
        return $this->context->equals($other->context)
            && $this->botReference === $other->botReference
            && $this->revision === $other->revision;
    }

    public static function requireToken(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) !== 1) {
            throw new InvalidArgumentException('An opaque bot registry token is required.');
        }

        return $value;
    }
}
