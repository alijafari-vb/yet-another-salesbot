<?php

declare(strict_types=1);

namespace Faoxima\Core\Events;

use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;
use JsonException;
use LogicException;
use PDO;
use UnexpectedValueException;

/** A bounded observation of one aggregate. The caller owns authorization, transactions and cursor decisions. */
final readonly class OutboxReadBatch
{
    public const MAX_LIMIT = 100;
    private const MAX_SEQUENCE = 2147483647;
    private const MAX_ENVELOPE_BYTES = 2048;

    /**
     * @param list<EventEnvelope> $events
     * @param list<array{from: int, through: int}> $gaps
     */
    private function __construct(
        public array $events,
        public array $gaps,
        public ?int $lastObservedSequence,
    ) {
    }

    public static function read(PDO $pdo, ScopeRef $scope, mixed $aggregateRef, mixed $afterSequence, mixed $limit): self
    {
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
            || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
            throw new LogicException('Outbox reads require MySQL or MariaDB in exception mode.');
        }
        if (!self::isEventRef($aggregateRef) || !self::isEventRef($scope->tenantId)
            || ($scope->storeId !== null && !self::isEventRef($scope->storeId))
            || !is_int($afterSequence) || $afterSequence < 0 || $afterSequence > self::MAX_SEQUENCE
            || !is_int($limit) || $limit < 1 || $limit > self::MAX_LIMIT) {
            throw new InvalidArgumentException('Outbox reads require exact scope, aggregate, cursor and limit.');
        }

        $store = $scope->storeId ?? '';
        $select = $pdo->prepare(
            'SELECT event_ref, scope_kind, tenant_ref, store_ref, aggregate_ref, aggregate_sequence, envelope
               FROM event_outbox
              WHERE scope_kind = ? AND tenant_ref = ? AND store_ref = ? AND aggregate_ref = ? AND aggregate_sequence > ?
              ORDER BY aggregate_sequence ASC LIMIT ?'
        );
        $select->bindValue(1, $scope->kind);
        $select->bindValue(2, $scope->tenantId);
        $select->bindValue(3, $store);
        $select->bindValue(4, $aggregateRef);
        $select->bindValue(5, $afterSequence, PDO::PARAM_INT);
        $select->bindValue(6, $limit, PDO::PARAM_INT);
        $select->execute();

        $events = $gaps = [];
        $previous = $afterSequence;
        try {
            while (($row = $select->fetch(PDO::FETCH_NUM)) !== false) {
                [$eventRef, $rowKind, $rowTenant, $rowStore, $rowAggregate, $rowSequence, $envelope] = $row;
                if ($rowKind !== $scope->kind || $rowTenant !== $scope->tenantId || $rowStore !== $store
                    || $rowAggregate !== $aggregateRef || !is_string($envelope) || strlen($envelope) > self::MAX_ENVELOPE_BYTES) {
                    throw new UnexpectedValueException('Invalid outbox row.');
                }
                try {
                    $decoded = json_decode($envelope, true, 8, JSON_THROW_ON_ERROR);
                    if (!is_array($decoded)) {
                        throw new UnexpectedValueException('Invalid outbox envelope.');
                    }
                    $event = EventEnvelope::fromArray($decoded);
                } catch (JsonException | InvalidArgumentException $error) {
                    throw new UnexpectedValueException('Invalid outbox envelope.', 0, $error);
                }
                $wire = $event->jsonSerialize();
                $sequence = $wire['aggregate_sequence'];
                if (!$event->scope->equals($scope) || $wire['event_ref'] !== $eventRef || $wire['aggregate_ref'] !== $aggregateRef
                    || !in_array($rowSequence, [$sequence, (string) $sequence], true)
                    || $sequence <= $previous || $event->canonicalJson() !== $envelope) {
                    throw new UnexpectedValueException('Outbox envelope does not match the canonical row identity.');
                }
                if ($sequence - $previous > 1) {
                    $gaps[] = ['from' => $previous + 1, 'through' => $sequence - 1];
                }
                $events[] = $event;
                $previous = $sequence;
            }
        } finally {
            $select->closeCursor();
        }
        return new self($events, $gaps, $events === [] ? null : $previous);
    }

    private static function isEventRef(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) === 1;
    }
}
