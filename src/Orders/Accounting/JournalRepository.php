<?php

declare(strict_types=1);

namespace Faoxima\Orders\Accounting;

use DomainException;
use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;
use JsonException;
use LogicException;
use OverflowException;
use PDO;
use PDOException;
use TypeError;
use UnexpectedValueException;

/** Stores canonical journal entries in the CORE-034 fixture representation. */
final class JournalRepository
{
    public const APPENDED = 'appended';
    public const DUPLICATE = 'duplicate';

    private const MAX_PAYLOAD_BYTES = 65535;
    private const JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
    private const SELECT = 'SELECT entry FROM journal_entry WHERE tenant_ref = ? AND store_ref = ? AND entry_ref = ?';

    /** The caller supplies authorized scope and owns commit, rollback and transaction retry. */
    public static function append(PDO $pdo, ScopeRef $expectedScope, JournalEntry $entry): string
    {
        self::requireConnection($pdo);
        if (!$pdo->inTransaction()) {
            throw new LogicException('Journal append requires a caller-owned transaction.');
        }
        $key = self::key($expectedScope, $entry->entryRef);
        $entry->scope->assertSame($expectedScope);
        $bytes = self::encode($entry);
        if (strlen($bytes) > self::MAX_PAYLOAD_BYTES) {
            throw new InvalidArgumentException('Journal payload exceeds the fixture byte limit.');
        }

        $insert = $pdo->prepare('INSERT INTO journal_entry (tenant_ref, store_ref, entry_ref, entry) VALUES (?, ?, ?, ?)');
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
        throw new DomainException('Journal identity already has different entry bytes.');
    }

    /** Reads within the caller's current isolation view. A valid missing key returns null. */
    public static function find(PDO $pdo, ScopeRef $expectedScope, mixed $entryRef): ?JournalEntry
    {
        self::requireConnection($pdo);
        $key = self::key($expectedScope, $entryRef);
        $query = $pdo->prepare(self::SELECT);
        $query->execute($key);
        $bytes = $query->fetchColumn();
        if ($bytes === false) {
            return null;
        }
        if (!is_string($bytes) || strlen($bytes) > self::MAX_PAYLOAD_BYTES) {
            throw new UnexpectedValueException('Invalid stored journal payload bytes.');
        }
        try {
            $data = json_decode($bytes, true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($data)) {
                throw new InvalidArgumentException('Expected a journal entry object.');
            }
            $entry = JournalEntry::fromArray($data, $expectedScope);
            if ($entry->entryRef !== $entryRef || self::encode($entry) !== $bytes) {
                throw new InvalidArgumentException('Stored journal identity or canonical bytes do not match.');
            }
            return $entry;
        } catch (JsonException | InvalidArgumentException | DomainException | OverflowException | TypeError $error) {
            throw new UnexpectedValueException('Invalid stored journal entry.', previous: $error);
        }
    }

    private static function requireConnection(PDO $pdo): void
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('Journal storage requires MySQL or MariaDB in PDO exception mode.');
        }
    }

    /** @return array{string, string, string} */
    private static function key(ScopeRef $scope, mixed $entryRef): array
    {
        JournalEntry::requireScope($scope);
        return [$scope->tenantId, $scope->storeId, JournalPosting::requireReference($entryRef)];
    }

    private static function encode(JournalEntry $entry): string
    {
        return json_encode($entry, self::JSON_FLAGS);
    }
}
