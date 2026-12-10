<?php

declare(strict_types=1);

namespace Faoxima\Core\Events;

use DomainException;
use Faoxima\Core\Scope\ScopeRef;
use LogicException;
use PDO;
use PDOException;

/** Local append primitive. The caller owns all transaction boundaries and domain idempotency. */
final class TransactionalOutbox
{
    public const APPENDED = 'appended';
    public const DUPLICATE = 'duplicate';

    public static function append(PDO $pdo, ScopeRef $expectedScope, EventEnvelope $event): string
    {
        if (!$pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('Outbox requires a caller-owned MySQL or MariaDB transaction in exception mode.');
        }
        $expectedScope->assertSame($event->scope);
        $data = $event->jsonSerialize();
        $json = $event->canonicalJson();

        $insert = $pdo->prepare(
            'INSERT INTO event_outbox
                (event_ref, scope_kind, tenant_ref, store_ref, aggregate_ref, aggregate_sequence, envelope)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        try {
            $insert->execute([
                $data['event_ref'], $expectedScope->kind, $expectedScope->tenantId, $expectedScope->storeId ?? '',
                $data['aggregate_ref'], $data['aggregate_sequence'], $json,
            ]);
            return self::APPENDED;
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? null) !== '23000' || (int) ($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
        }

        // Use a current locking read after a duplicate-key error. Native snapshot conflicts propagate.
        $existing = $pdo->prepare('SELECT envelope FROM event_outbox WHERE event_ref = ? LOCK IN SHARE MODE');
        $existing->execute([$data['event_ref']]);
        if ($existing->fetchColumn() === $json) {
            return self::DUPLICATE;
        }
        throw new DomainException('Outbox event reference or aggregate sequence conflicts.');
    }
}
