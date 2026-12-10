<?php

declare(strict_types=1);

namespace Faoxima\Core\Events;

use DateTimeImmutable;
use DateTimeZone;
use Faoxima\Core\Scope\ScopeRef;
use InvalidArgumentException;
use JsonSerializable;

/** Immutable internal v1 wire value for the synthetic foundation slice. */
final readonly class EventEnvelope implements JsonSerializable
{
    private function __construct(public ScopeRef $scope, private array $wire)
    {
    }

    public static function fromArray(array $data): self
    {
        self::requireFields($data, ['schema_version', 'event_ref', 'aggregate_ref', 'aggregate_sequence',
            'producer', 'occurred_at', 'correlation_ref', 'scope', 'payload']);
        if ($data['schema_version'] !== 1 || !is_array($data['scope']) || !is_array($data['payload'])) {
            throw new InvalidArgumentException('Malformed event envelope.');
        }
        $scope = ScopeRef::fromArray($data['scope']);
        self::requireRef($scope->tenantId);
        if ($scope->storeId !== null) {
            self::requireRef($scope->storeId);
        }

        $producer = $data['producer'];
        if (!is_string($producer) || preg_match('/\A[a-z][a-z0-9.-]{0,63}\z/', $producer) !== 1) {
            throw new InvalidArgumentException('Invalid event producer.');
        }

        $payload = $data['payload'];
        self::requireFields($payload, ['kind', 'revision', 'enabled']);
        if ($payload['kind'] !== 'fixture.recorded' || !is_bool($payload['enabled'])) {
            throw new InvalidArgumentException('Invalid synthetic event payload.');
        }

        // Rebuild every object in a fixed order so equality does not depend on input ordering.
        return new self($scope, [
            'schema_version' => 1,
            'event_ref' => self::requireRef($data['event_ref']),
            'aggregate_ref' => self::requireRef($data['aggregate_ref']),
            'aggregate_sequence' => self::requireSequence($data['aggregate_sequence']),
            'producer' => $producer,
            'occurred_at' => self::requireUtc($data['occurred_at']),
            'correlation_ref' => self::requireRef($data['correlation_ref']),
            'scope' => $scope->toArray(),
            'payload' => [
                'kind' => 'fixture.recorded',
                'revision' => self::requireSequence($payload['revision']),
                'enabled' => $payload['enabled'],
            ],
        ]);
    }

    public function jsonSerialize(): array
    {
        return $this->wire;
    }

    public function canonicalJson(): string
    {
        return json_encode($this->wire, JSON_THROW_ON_ERROR);
    }

    public function __serialize(): array
    {
        return $this->wire;
    }

    public function __unserialize(array $data): void
    {
        $event = self::fromArray($data);
        $this->scope = $event->scope;
        $this->wire = $event->wire;
    }

    private static function requireFields(array $data, array $fields): void
    {
        if (count($data) !== count($fields) || array_diff_key(array_flip($fields), $data) !== []) {
            throw new InvalidArgumentException('Unexpected event fields.');
        }
    }

    private static function requireRef(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A[A-Za-z0-9_-]{1,128}\z/', $value) !== 1) {
            throw new InvalidArgumentException('Invalid opaque event reference.');
        }
        return $value;
    }

    private static function requireSequence(mixed $value): int
    {
        if (!is_int($value) || $value < 1 || $value > 2147483647) {
            throw new InvalidArgumentException('Invalid positive event integer.');
        }
        return $value;
    }

    private static function requireUtc(mixed $value): string
    {
        if (!is_string($value) || preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/', $value) !== 1) {
            throw new InvalidArgumentException('Expected an event timestamp in UTC to the second.');
        }
        $format = 'Y-m-d\TH:i:s\Z';
        $parsed = DateTimeImmutable::createFromFormat('!' . $format, $value, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format($format) !== $value) {
            throw new InvalidArgumentException('Invalid event calendar timestamp.');
        }
        return $value;
    }
}
