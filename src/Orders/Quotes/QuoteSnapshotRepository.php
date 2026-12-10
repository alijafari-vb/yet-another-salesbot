<?php

declare(strict_types=1);

namespace Faoxima\Orders\Quotes;

use DomainException;
use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;
use JsonException;
use LogicException;
use OverflowException;
use PDO;
use PDOException;
use UnexpectedValueException;

/** Stores canonical quote evidence in the CORE-028 fixture representation. */
final class QuoteSnapshotRepository
{
    public const APPENDED = 'appended';
    public const DUPLICATE = 'duplicate';

    private const MAX_KEY_BYTES = 191;
    private const MAX_PAYLOAD_BYTES = 65535;
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private const SELECT = 'SELECT snapshot FROM quote_snapshot WHERE tenant_ref = ? AND store_ref = ? AND quote_ref = ?';

    /** The caller supplies authorized scope and owns commit, rollback and transaction retry. */
    public static function append(PDO $pdo, ScopeRef $expectedScope, QuoteSnapshot $quote): string
    {
        self::requireConnection($pdo);
        if (!$pdo->inTransaction()) {
            throw new LogicException('Quote append requires a caller-owned transaction.');
        }
        $key = self::key($expectedScope, $quote->quoteRef);
        $quote->assertScope($expectedScope);
        $bytes = self::encode($quote);
        if (strlen($bytes) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Quote payload exceeds the fixture byte limit.');
        }

        $insert = $pdo->prepare('INSERT INTO quote_snapshot (tenant_ref, store_ref, quote_ref, snapshot) VALUES (?, ?, ?, ?)');
        try {
            $insert->execute([...$key, $bytes]);
            return self::APPENDED;
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? null) !== '23000' || (int) ($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
        }

        // A current locking read sees the winning row even after an earlier repeatable-read miss.
        $existing = $pdo->prepare(self::SELECT . ' LOCK IN SHARE MODE');
        $existing->execute($key);
        if ($existing->fetchColumn() === $bytes) {
            return self::DUPLICATE;
        }
        throw new DomainException('Quote identity already has different snapshot bytes.');
    }

    /** Reads within the caller's current isolation view. A valid missing key returns null. */
    public static function find(PDO $pdo, ScopeRef $expectedScope, mixed $quoteRef): ?QuoteSnapshot
    {
        self::requireConnection($pdo);
        $key = self::key($expectedScope, $quoteRef);
        $query = $pdo->prepare(self::SELECT);
        $query->execute($key);
        $bytes = $query->fetchColumn();
        if ($bytes === false) {
            return null;
        }
        if (!is_string($bytes) || strlen($bytes) > self::MAX_PAYLOAD_BYTES) {
            throw new UnexpectedValueException('Invalid stored quote payload bytes.');
        }
        try {
            $data = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new InvalidArgumentException('Expected a quote snapshot object.');
            }
            $quote = QuoteSnapshot::fromArray($data, $expectedScope);
            if ($quote->quoteRef !== $quoteRef || self::encode($quote) !== $bytes) {
                throw new InvalidArgumentException('Stored quote identity or canonical bytes do not match.');
            }
            return $quote;
        } catch (JsonException | InvalidArgumentException | DomainException | OverflowException $error) {
            throw new UnexpectedValueException('Invalid stored quote snapshot.', previous: $error);
        }
    }

    private static function requireConnection(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('Quote storage requires MySQL or MariaDB in PDO exception mode.');
        }
    }

    /** @return array{string, string, string} */
    private static function key(ScopeRef $scope, mixed $quoteRef): array
    {
        if ($scope->kind !== ScopeRef::KIND_STORE || $scope->storeId === null
            || strlen($scope->tenantId) > self::MAX_KEY_BYTES || strlen($scope->storeId) > self::MAX_KEY_BYTES) {
            throw new InvalidArgumentException('Quote storage requires an explicit store scope within fixture key bounds.');
        }
        if (!is_string($quoteRef) || $quoteRef === '' || strlen($quoteRef) > self::MAX_KEY_BYTES
            || preg_match('/[\p{Z}\p{Cc}]/u', $quoteRef) !== 0) {
            throw new InvalidArgumentException('Invalid quote reference for fixture storage.');
        }

        return [$scope->tenantId, $scope->storeId, $quoteRef];
    }

    private static function encode(QuoteSnapshot $quote): string
    {
        return json_encode($quote, self::JSON_FLAGS);
    }
}
