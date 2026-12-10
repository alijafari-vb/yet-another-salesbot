<?php

declare(strict_types=1);

namespace Faoxima\Orders\Quotes;

use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;

/** Internal quote evidence for a caller-supplied store scope and canonical amounts. */
final readonly class QuoteSnapshot implements JsonSerializable
{
    public const SCHEMA_VERSION = 1;

    public string $quoteRef;
    public string $offerRef;
    public string $catalogRevision;
    public string $issuedAt;
    public ?string $expiresAt;

    /** @var list<QuoteLine> */
    public array $lines;

    /** @param list<QuoteLine> $lines */
    public function __construct(
        public ScopeRef $scope,
        mixed $quoteRef,
        mixed $offerRef,
        mixed $catalogRevision,
        mixed $issuedAt,
        mixed $expiresAt,
        public Money $total,
        array $lines,
    ) {
        self::requireStoreScope($scope);
        $this->quoteRef = self::requireRef($quoteRef);
        $this->offerRef = self::requireRef($offerRef);
        $this->catalogRevision = self::requireRef($catalogRevision);
        $this->issuedAt = self::requireUtcTimestamp($issuedAt);
        $this->expiresAt = $expiresAt === null ? null : self::requireUtcTimestamp($expiresAt);

        if ($this->expiresAt !== null && strcmp($this->expiresAt, $this->issuedAt) < 0) {
            throw new InvalidArgumentException('Quote expiry precedes issue time.');
        }
        if (!array_is_list($lines)) {
            throw new InvalidArgumentException('Quote lines must be a list.');
        }

        $copy = [];
        foreach ($lines as $line) {
            if (!$line instanceof QuoteLine) {
                throw new InvalidArgumentException('Quote lines must contain QuoteLine values.');
            }
            $copy[] = $line;
        }
        $this->lines = $copy;
    }

    public static function fromArray(array $data, ScopeRef $expectedScope): self
    {
        self::requireStoreScope($expectedScope);
        if (count($data) !== 9 || ($data['schema_version'] ?? null) !== self::SCHEMA_VERSION
            || !is_array($data['scope'] ?? null) || !is_array($data['total'] ?? null)
            || !is_array($data['lines'] ?? null) || !array_is_list($data['lines'])
            || !array_key_exists('expires_at', $data)
        ) {
            throw new InvalidArgumentException('Malformed quote snapshot.');
        }

        $scope = ScopeRef::fromArray($data['scope']);
        $scope->assertSame($expectedScope);
        $lines = [];
        foreach ($data['lines'] as $line) {
            if (!is_array($line)) {
                throw new InvalidArgumentException('Malformed quote line.');
            }
            $lines[] = QuoteLine::fromArray($line);
        }
        return new self(
            $scope,
            $data['quote_ref'] ?? null,
            $data['offer_ref'] ?? null,
            $data['catalog_revision'] ?? null,
            $data['issued_at'] ?? null,
            $data['expires_at'],
            Money::fromArray($data['total']),
            $lines,
        );
    }

    public function assertScope(ScopeRef $expectedScope): void
    {
        $this->scope->assertSame($expectedScope);
    }

    /** Null denotes missing expiry evidence. The supplied instant at expiry returns true. */
    public function expiryReachedAt(mixed $asOf): ?bool
    {
        $timestamp = self::requireUtcTimestamp($asOf);
        return $this->expiresAt === null ? null : strcmp($timestamp, $this->expiresAt) >= 0;
    }

    public function jsonSerialize(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'scope' => $this->scope->toArray(),
            'quote_ref' => $this->quoteRef,
            'offer_ref' => $this->offerRef,
            'catalog_revision' => $this->catalogRevision,
            'issued_at' => $this->issuedAt,
            'expires_at' => $this->expiresAt,
            'total' => $this->total->jsonSerialize(),
            'lines' => array_map(static fn (QuoteLine $line): array => $line->jsonSerialize(), $this->lines),
        ];
    }

    public function __serialize(): array
    {
        throw new LogicException('Use the explicit, scope-checked quote array contract.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException('Use the explicit, scope-checked quote array contract.');
    }

    private static function requireStoreScope(ScopeRef $scope): void
    {
        if ($scope->kind !== ScopeRef::KIND_STORE || $scope->storeId === null) {
            throw new InvalidArgumentException('Quote snapshots require explicit store scope.');
        }
    }

    private static function requireRef(mixed $value): string
    {
        if (!is_string($value) || $value === '' || preg_match('/[\p{Z}\p{Cc}]/u', $value) !== 0) {
            throw new InvalidArgumentException('Malformed quote reference.');
        }
        return $value;
    }

    private static function requireUtcTimestamp(mixed $value): string
    {
        if (!is_string($value) || preg_match(
            '/\A([0-9]{4})-([0-9]{2})-([0-9]{2})T(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]Z\z/',
            $value,
            $date,
        ) !== 1 || !checkdate((int) $date[2], (int) $date[3], (int) $date[1])) {
            throw new InvalidArgumentException('Expected an exact UTC timestamp at second precision.');
        }
        return $value;
    }
}
