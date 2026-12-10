<?php

declare(strict_types=1);

namespace Faoxima\Core\Events;

use DomainException;
use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;
use LogicException;
use PDO;
use PDOException;

/** The caller applies its local effect only after RECORDED, in the same transaction. */
final class TransactionalInbox
{
    public const RECORDED = 'recorded';
    public const DUPLICATE = 'duplicate';

    public static function record(PDO $pdo, ScopeRef $expectedScope, mixed $consumerRef, EventEnvelope $event): string
    {
        if (!$pdo->inTransaction() || $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('Inbox requires a caller-owned MySQL or MariaDB transaction in exception mode.');
        }
        if (!is_string($consumerRef) || preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $consumerRef) !== 1) {
            throw new InvalidArgumentException('Invalid opaque inbox consumer reference.');
        }
        $expectedScope->assertSame($event->scope);
        $eventRef = $event->jsonSerialize()['event_ref'];
        $json = $event->canonicalJson();

        $insert = $pdo->prepare('INSERT INTO event_inbox (consumer_ref, event_ref, envelope) VALUES (?, ?, ?)');
        try {
            $insert->execute([$consumerRef, $eventRef, $json]);
            return self::RECORDED;
        } catch (PDOException $error) {
            if (($error->errorInfo[0] ?? null) !== '23000' || (int) ($error->errorInfo[1] ?? 0) !== 1062) {
                throw $error;
            }
        }

        // Read the current row after a duplicate key. Native lock and snapshot errors propagate.
        $existing = $pdo->prepare('SELECT envelope FROM event_inbox WHERE consumer_ref = ? AND event_ref = ? LOCK IN SHARE MODE');
        $existing->execute([$consumerRef, $eventRef]);
        if ($existing->fetchColumn() === $json) {
            return self::DUPLICATE;
        }
        throw new DomainException('Inbox event reference conflicts for this consumer.');
    }
}
