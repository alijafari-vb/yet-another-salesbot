<?php

declare(strict_types=1);

namespace Faoxima\Services\Panels\Drivers;

use RuntimeException;

/** Typed Rebecca failure. Existing RuntimeException catches keep working. */
final class RebeccaException extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message = '',
        public readonly ?int $httpStatus = null,
        public readonly array $details = []
    ) {
        parent::__construct($message !== '' ? $message : $errorCode);
    }

    public static function fromResult(array $result, string $fallback = 'unavailable'): self
    {
        return new self(
            (string) ($result['code'] ?? $fallback),
            (string) ($result['msg'] ?? ''),
            isset($result['http_code']) ? (int) $result['http_code'] : null,
            $result
        );
    }
}
