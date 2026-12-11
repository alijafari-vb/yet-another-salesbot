<?php

declare(strict_types=1);

namespace Faoxima\Orders\Accounting;

use Faoxima\Core\Money\ExactInteger;
use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;
use JsonSerializable;
use LogicException;

final readonly class JournalEntry implements JsonSerializable
{
    public const SCHEMA_VERSION = 1;
    public const MAX_POSTINGS = 64;

    public string $entryRef;
    public string $referenceRef;

    /** @var list<JournalPosting> */
    public array $postings;

    /** @param list<JournalPosting> $postings */
    public function __construct(public ScopeRef $scope, mixed $entryRef, mixed $referenceRef, array $postings)
    {
        self::requireScope($scope);
        $this->entryRef = JournalPosting::requireReference($entryRef);
        $this->referenceRef = JournalPosting::requireReference($referenceRef);
        self::requirePostingCount($postings);

        $copy = [];
        $positive = [];
        $negative = [];
        $zero = ExactInteger::parse('0');
        foreach ($postings as $posting) {
            if (!$posting instanceof JournalPosting) {
                throw new InvalidArgumentException('Expected an immutable journal posting.');
            }
            $copy[] = $posting;
            $value = $posting->amount->amountMinor;
            if ($value->compare($zero) > 0) {
                $positive[] = $value;
            } else {
                $negative[] = $value;
            }
        }

        // Add an opposite sign while the residual is nonzero. No partial sum can overflow.
        $residual = $zero;
        while ($positive !== [] || $negative !== []) {
            $next = $residual->compare($zero) > 0 ? array_pop($negative) : array_pop($positive);
            if ($next === null) {
                throw new InvalidArgumentException('Journal postings must balance exactly.');
            }
            $residual = $residual->add($next);
        }
        if ($residual->compare($zero) !== 0) {
            throw new InvalidArgumentException('Journal postings must balance exactly.');
        }
        $this->postings = $copy;
    }

    public static function fromArray(array $data, ScopeRef $expectedScope): self
    {
        self::requireScope($expectedScope);
        if (count($data) !== 5 || ($data['schema_version'] ?? null) !== self::SCHEMA_VERSION
            || !is_array($data['scope'] ?? null) || !is_array($data['postings'] ?? null)) {
            throw new InvalidArgumentException('Malformed journal entry.');
        }
        $scope = ScopeRef::fromArray($data['scope']);
        $scope->assertSame($expectedScope);
        self::requirePostingCount($data['postings']);
        $postings = [];
        foreach ($data['postings'] as $posting) {
            if (!is_array($posting)) {
                throw new InvalidArgumentException('Malformed journal posting.');
            }
            $postings[] = JournalPosting::fromArray($posting);
        }
        return new self($scope, $data['entry_ref'] ?? null, $data['reference_ref'] ?? null, $postings);
    }

    public static function requireScope(ScopeRef $scope): void
    {
        if ($scope->kind !== ScopeRef::KIND_STORE || $scope->storeId === null) {
            throw new InvalidArgumentException('Journal entries require explicit store scope.');
        }
        JournalPosting::requireReference($scope->tenantId);
        JournalPosting::requireReference($scope->storeId);
    }

    private static function requirePostingCount(array $postings): void
    {
        if (!array_is_list($postings) || count($postings) < 2 || count($postings) > self::MAX_POSTINGS) {
            throw new InvalidArgumentException('A journal entry requires 2 to 64 ordered postings.');
        }
    }

    public function jsonSerialize(): array
    {
        return [
            'schema_version' => self::SCHEMA_VERSION,
            'scope' => $this->scope->toArray(),
            'entry_ref' => $this->entryRef,
            'reference_ref' => $this->referenceRef,
            'postings' => array_map(static fn (JournalPosting $posting): array => $posting->jsonSerialize(), $this->postings),
        ];
    }

    public function __serialize(): array
    {
        throw new LogicException('Use the explicit, scope-checked journal array contract.');
    }

    public function __unserialize(array $data): void
    {
        throw new LogicException('Use the explicit, scope-checked journal array contract.');
    }
}
