<?php

declare(strict_types=1);

namespace Faoxima\Core\Agency;

use DomainException;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Scope\StoreContext;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;

/** Persistence for the disposable schema. Transaction ownership stays with the caller. */
final readonly class BotRegistryRepository
{
    public const INSERTED = 'inserted';
    public const DUPLICATE = 'duplicate';

    public function __construct(private PDO $pdo)
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('The registry fixture requires MySQL or MariaDB in exception mode.');
        }
    }

    public function insert(StoreContext $expected, BotRegistryEntry $entry): string
    {
        if (!$this->pdo->inTransaction()) {
            throw new LogicException('The registry fixture requires a caller-owned transaction.');
        }
        $expected->scope()->assertSame($entry->context->scope());
        $key = self::key($expected, $entry->botReference);
        $insert = $this->pdo->prepare(
            'INSERT INTO fixture_bot_registry (tenant_ref, store_ref, bot_ref, revision) VALUES (?, ?, ?, ?)'
        );
        try {
            $insert->execute([...$key, $entry->revision]);
            return self::INSERTED;
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? null) !== '23000' || (int) ($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
        }

        // A locking read sees the actual duplicate even under an older transaction snapshot.
        $existing = $this->read($key, lock: true);
        if ($existing !== null && $existing->equals($entry)) {
            return self::DUPLICATE;
        }
        throw new DomainException('The exact scoped bot identity already has another revision.');
    }

    public function find(StoreContext $context, mixed $botReference): ?BotRegistryEntry
    {
        return $this->read(self::key($context, BotRegistryEntry::requireToken($botReference)), lock: false);
    }

    private function read(array $key, bool $lock): ?BotRegistryEntry
    {
        $statement = $this->pdo->prepare(
            'SELECT tenant_ref, store_ref, bot_ref, revision FROM fixture_bot_registry
             WHERE tenant_ref = ? AND store_ref = ? AND bot_ref = ?' . ($lock ? ' LOCK IN SHARE MODE' : '')
        );
        $statement->execute($key);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        if ([$row['tenant_ref'], $row['store_ref'], $row['bot_ref']] !== $key) {
            throw new DomainException('The storage row did not match the exact registry key.');
        }

        return new BotRegistryEntry(
            new StoreContext(ScopeRef::storeScoped($row['tenant_ref'], $row['store_ref'])),
            $row['bot_ref'],
            $row['revision'],
        );
    }

    private static function key(StoreContext $context, string $botReference): array
    {
        $scope = $context->scope();
        if (strlen($scope->tenantId) > 255 || strlen($scope->storeId) > 255) {
            throw new InvalidArgumentException('The scope exceeds the disposable schema byte limit.');
        }

        return [$scope->tenantId, $scope->storeId, $botReference];
    }
}
