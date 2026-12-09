<?php

declare(strict_types=1);

namespace Faoxima\Core\Scope;

use DomainException;
use InvalidArgumentException;
use JsonSerializable;

/** Identifies an exact scope. Access to that scope requires a separate authorization check. */
final readonly class ScopeRef implements JsonSerializable
{
    public const KIND_TENANT = 'tenant';
    public const KIND_STORE = 'store';

    private function __construct(
        public string $kind,
        public string $tenantId,
        public ?string $storeId,
    ) {
    }

    // Validate before PHP can coerce IDs at a call site without strict_types.
    public static function tenantWide(mixed $tenantId): self
    {
        return new self(self::KIND_TENANT, self::requireId($tenantId), null);
    }

    public static function storeScoped(mixed $tenantId, mixed $storeId): self
    {
        return new self(self::KIND_STORE, self::requireId($tenantId), self::requireId($storeId));
    }

    public static function fromArray(array $data): self
    {
        $kind = $data['kind'] ?? null;
        if ($kind === self::KIND_TENANT && count($data) === 2) {
            return self::tenantWide($data['tenant_id'] ?? null);
        }
        if ($kind === self::KIND_STORE && count($data) === 3) {
            return self::storeScoped($data['tenant_id'] ?? null, $data['store_id'] ?? null);
        }
        throw new InvalidArgumentException('Malformed scope reference.');
    }

    /** @return array{kind: 'tenant', tenant_id: string}|array{kind: 'store', tenant_id: string, store_id: string} */
    public function toArray(): array
    {
        $data = ['kind' => $this->kind, 'tenant_id' => $this->tenantId];
        if ($this->storeId !== null) {
            $data['store_id'] = $this->storeId;
        }
        return $data;
    }

    public function equals(self $other): bool
    {
        return $this->kind === $other->kind
            && $this->tenantId === $other->tenantId
            && $this->storeId === $other->storeId;
    }

    public function assertSame(self $other): void
    {
        if (!$this->equals($other)) {
            throw new DomainException('Scope references do not match.');
        }
    }

    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function __serialize(): array
    {
        return $this->toArray();
    }

    public function __unserialize(array $data): void
    {
        $scope = self::fromArray($data);
        $this->kind = $scope->kind;
        $this->tenantId = $scope->tenantId;
        $this->storeId = $scope->storeId;
    }

    private static function requireId(mixed $id): string
    {
        if (!is_string($id) || $id === '' || preg_match('/[\p{Z}\p{Cc}]/u', $id) !== 0) {
            throw new InvalidArgumentException('Scope identifiers must be nonempty UTF-8 strings without separators or control characters.');
        }
        return $id;
    }
}
