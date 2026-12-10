<?php

declare(strict_types=1);

use Faoxima\Core\Events\EventEnvelope;
use Faoxima\Core\Events\OutboxReadBatch;
use Faoxima\Core\Events\TransactionalInbox;
use Faoxima\Core\Events\TransactionalOutbox;
use Faoxima\Core\Scope\ScopeRef;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

const FLOW_DB = 'faoxima_rel_029_local_event_flow';

function flowAssert(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function flowReject(string $exception, callable $attempt, string $test, ?int $nativeCode = null): void
{
    try {
        $attempt();
    } catch (Throwable $error) {
        if (!$error instanceof $exception || ($nativeCode !== null && (int) ($error->errorInfo[1] ?? 0) !== $nativeCode)) {
            throw $error;
        }
        return;
    }
    throw new RuntimeException($test);
}

function flowConnect(): PDO
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    $user = getenv('FAOXIMA_TEST_DB_USER');
    if (!preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=' . FLOW_DB . ';charset=utf8mb4\z/', $dsn, $match)
        || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
        || $user === false || $user === '') {
        throw new RuntimeException('Use the empty ' . FLOW_DB . ' fixture database on loopback.');
    }
    return new PDO($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
}

function flowProduce(PDO $pdo, ScopeRef $scope, EventEnvelope $event): string
{
    $status = TransactionalOutbox::append($pdo, $scope, $event);
    if ($status === TransactionalOutbox::APPENDED) {
        $wire = $event->jsonSerialize();
        $pdo->prepare('INSERT INTO fixture_published (event_ref, revision) VALUES (?, ?)')
            ->execute([$wire['event_ref'], $wire['payload']['revision']]);
    }
    return $status;
}

function flowConsume(PDO $pdo, ScopeRef $scope, string $consumer, EventEnvelope $event): string
{
    $status = TransactionalInbox::record($pdo, $scope, $consumer, $event);
    if ($status === TransactionalInbox::RECORDED) {
        $wire = $event->jsonSerialize();
        $pdo->prepare('INSERT INTO fixture_applied (consumer_ref, event_ref, observed_sequence, revision, enabled) VALUES (?, ?, ?, ?, ?)')
            ->execute([$consumer, $wire['event_ref'], $wire['aggregate_sequence'], $wire['payload']['revision'], (int) $wire['payload']['enabled']]);
    }
    return $status;
}

function flowEffects(PDO $pdo, string $consumer): array
{
    $select = $pdo->prepare('SELECT event_ref, observed_sequence, revision, enabled FROM fixture_applied WHERE consumer_ref = ? ORDER BY applied_index');
    $select->execute([$consumer]);
    return array_map(static fn (array $row): array => [$row[0], (int) $row[1], (int) $row[2], (int) $row[3]], $select->fetchAll(PDO::FETCH_NUM));
}

function flowCounters(PDO $pdo): array
{
    $values = $pdo->query("SHOW SESSION STATUS WHERE Variable_name IN ('Com_select', 'Com_insert')")->fetchAll(PDO::FETCH_KEY_PAIR);
    return ['select' => (int) $values['Com_select'], 'insert' => (int) $values['Com_insert']];
}

function flowDelta(PDO $pdo, array $before): array
{
    $after = flowCounters($pdo);
    return ['select' => $after['select'] - $before['select'], 'insert' => $after['insert'] - $before['insert']];
}

function flowSequences(OutboxReadBatch $batch): array
{
    return array_map(static fn (EventEnvelope $event): int => $event->jsonSerialize()['aggregate_sequence'], $batch->events);
}

function flowBenchmark(PDO $pdo, ScopeRef $scope, callable $event): void
{
    $aggregate = 'benchmark-aggregate';
    $pdo->beginTransaction();
    for ($i = 1; $i <= 2048; $i++) {
        flowAssert(flowProduce($pdo, $scope, $event($scope, $aggregate, $i, "bench-$i")) === TransactionalOutbox::APPENDED, 'Benchmark fixture append');
    }
    $pdo->commit();
    foreach ([1, 25, OutboxReadBatch::MAX_LIMIT] as $limit) {
        $times = [];
        $before = flowCounters($pdo);
        for ($round = 0; $round < 8; $round++) {
            $start = hrtime(true);
            for ($sample = 0; $sample < 12; $sample++) {
                $cursor = $sample * 159;
                $batch = OutboxReadBatch::read($pdo, $scope, $aggregate, $cursor, $limit);
                flowAssert(count($batch->events) === $limit && $batch->lastObservedSequence === $cursor + $limit
                    && $batch->gaps === [], 'Benchmark page bounds and sequence');
            }
            if ($round > 0) {
                $times[] = (hrtime(true) - $start) / 12 / 1000;
            }
        }
        flowAssert(flowDelta($pdo, $before) === ['select' => 96, 'insert' => 0], 'Exactly one select per benchmark page');
        sort($times);
        printf("2,048 rows, page %d: median %.3f µs (%.3f–%.3f), 1 SELECT per page.\n", $limit, $times[3], $times[0], $times[6]);
    }
}

if (PHP_SAPI !== 'cli' || $argc > 2 || !in_array($argv[1] ?? '', ['', '--benchmark'], true)) {
    exit(2);
}
$pdo = flowConnect();
flowAssert($pdo->query('SELECT DATABASE()')->fetchColumn() === FLOW_DB
    && $pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must match and be empty');
$observer = flowConnect();
$fixtureSchemas = [
    'rel-025-outbox-schema.sql' => ['event_outbox'],
    'rel-026-inbox-schema.sql' => ['event_inbox'],
    'rel-029-event-flow-schema.sql' => ['fixture_published', 'fixture_applied'],
];
$created = [];
try {
    foreach ($fixtureSchemas as $fixture => $tables) {
        $ddl = explode(';', file_get_contents(__DIR__ . '/fixtures/' . $fixture));
        foreach ($tables as $index => $table) {
            $statement = trim($ddl[$index]);
            flowAssert(str_starts_with($statement, "CREATE TABLE $table ("), 'Use the expected fixture table from ' . $fixture);
            $pdo->exec($statement);
            $created[] = $table;
        }
    }
    $observedEffects = static fn (string $consumer): array => flowEffects($observer, $consumer);
    $scope = ScopeRef::storeScoped('tenant-fixture', 'store-fixture');
    $aggregate = 'aggregate-fixture';
    $consumer = 'consumer-fixture';
    $example = json_decode(file_get_contents(dirname(__DIR__, 2) . '/contracts/v1/event-envelope.schema.json'), true, flags: JSON_THROW_ON_ERROR)['examples'][0];
    $event = static fn (ScopeRef $scope, string $aggregate, int $sequence, string $ref): EventEnvelope => EventEnvelope::fromArray(array_replace($example, [
        'event_ref' => $ref, 'aggregate_ref' => $aggregate, 'aggregate_sequence' => $sequence, 'scope' => $scope->toArray(),
        'payload' => ['kind' => 'fixture.recorded', 'revision' => $sequence, 'enabled' => $sequence % 3 !== 0],
    ]));
    $batch = static fn (int $cursor, int $limit = 10): OutboxReadBatch => OutboxReadBatch::read($observer, $scope, $aggregate, $cursor, $limit);
    $one = $event($scope, $aggregate, 1, 'event-one');
    $three = $event($scope, $aggregate, 3, 'event-three');
    $five = $event($scope, $aggregate, 5, 'event-five');
    $seven = $event($scope, $aggregate, 7, 'event-seven');

    $pdo->beginTransaction();
    flowAssert(flowProduce($pdo, $scope, $one) === TransactionalOutbox::APPENDED, 'Append inside the producer transaction');
    flowAssert(flowSequences(OutboxReadBatch::read($pdo, $scope, $aggregate, 0, 1)) === [1] && $pdo->inTransaction(), 'Reader preserves caller transaction');
    flowAssert($batch(0)->events === [] && (int) $observer->query('SELECT COUNT(*) FROM fixture_published')->fetchColumn() === 0, 'No partial producer state is visible');
    $pdo->rollBack();
    flowAssert($batch(0)->events === [] && (int) $observer->query('SELECT COUNT(*) FROM fixture_published')->fetchColumn() === 0, 'Producer rollback removes both writes');

    $pdo->beginTransaction();
    $before = flowCounters($pdo);
    flowAssert(flowProduce($pdo, $scope, $three) === TransactionalOutbox::APPENDED, 'Commit a producer row');
    flowAssert(flowDelta($pdo, $before) === ['select' => 0, 'insert' => 2], 'New producer uses two inserts');
    foreach ([$one, $five] as $next) {
        flowAssert(flowProduce($pdo, $scope, $next) === TransactionalOutbox::APPENDED, 'Write out of sequence for deterministic read ordering');
    }
    $before = flowCounters($pdo);
    flowAssert(flowProduce($pdo, $scope, $three) === TransactionalOutbox::DUPLICATE, 'Exact producer replay');
    flowAssert(flowDelta($pdo, $before) === ['select' => 1, 'insert' => 1], 'Duplicate producer checks the row without inserting a second effect');
    $conflict = $event($scope, $aggregate, 3, 'conflicting-ref');
    flowReject(DomainException::class, static fn () => flowProduce($pdo, $scope, $conflict), 'A different event cannot reuse the scoped aggregate sequence');
    $pdo->commit();
    flowAssert((int) $observer->query('SELECT COUNT(*) FROM fixture_published')->fetchColumn() === 3, 'Producer replay and conflict cause no extra effect');

    $otherScopes = [ScopeRef::storeScoped($scope->tenantId, 'another-store'), ScopeRef::storeScoped('another-tenant', $scope->storeId),
        ScopeRef::tenantWide($scope->tenantId), ScopeRef::storeScoped('Tenant-fixture', $scope->storeId)];
    $pdo->beginTransaction();
    foreach ($otherScopes as $index => $otherScope) {
        flowAssert(flowProduce($pdo, $otherScope, $event($otherScope, $aggregate, 1, "other-$index")) === TransactionalOutbox::APPENDED, 'Same aggregate and sequence in other scopes');
    }
    flowAssert(flowProduce($pdo, $scope, $event($scope, 'Aggregate-fixture', 1, 'capitalized')) === TransactionalOutbox::APPENDED, 'Case-sensitive aggregate');
    $pdo->commit();
    foreach ($otherScopes as $index => $otherScope) {
        $isolated = OutboxReadBatch::read($observer, $otherScope, $aggregate, 0, 10);
        flowAssert(count($isolated->events) === 1 && $isolated->events[0]->jsonSerialize()['event_ref'] === "other-$index", 'Exact tenant, store and scope kind visibility');
    }
    $case = OutboxReadBatch::read($observer, $scope, 'Aggregate-fixture', 0, 10);
    flowAssert(count($case->events) === 1 && $case->events[0]->jsonSerialize()['event_ref'] === 'capitalized', 'Aggregate case does not leak another stream');
    $before = flowCounters($observer);
    $first = $batch(0, 2);
    flowAssert(flowDelta($observer, $before) === ['select' => 1, 'insert' => 0], 'A page executes one read and no insert');
    $second = $batch(3, 2);
    $empty = $batch(5);
    flowAssert(flowSequences($first) === [1, 3] && $first->gaps === [['from' => 2, 'through' => 2]] && $first->lastObservedSequence === 3
        && flowSequences($second) === [5] && $second->gaps === [['from' => 4, 'through' => 4]] && $second->lastObservedSequence === 5
        && $empty->events === [] && $empty->gaps === [] && $empty->lastObservedSequence === null, 'Exclusive bounded pages and observed gaps');
    flowAssert($first->events[0]->canonicalJson() === $one->canonicalJson() && $first->events[1]->canonicalJson() === $three->canonicalJson(), 'Canonical outbox bytes preserved');
    $observer->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, true);
    $observer->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
    flowAssert(flowSequences($batch(0, 2)) === [1, 3], 'Stringified sequences and emulated parameter types preserve exact results');
    $observer->setAttribute(PDO::ATTR_STRINGIFY_FETCHES, false);
    $observer->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

    $before = flowCounters($observer);
    foreach ([['', 0, 1], [1, 0, 1], ["aggregate\n", 0, 1], [str_repeat('a', 129), 0, 1],
        [$aggregate, -1, 1], [$aggregate, '0', 1], [$aggregate, 0.0, 1], [$aggregate, 2147483648, 1],
        [$aggregate, 0, '1'], [$aggregate, 0, 0], [$aggregate, 0, OutboxReadBatch::MAX_LIMIT + 1]] as [$ref, $cursor, $limit]) {
        flowReject(InvalidArgumentException::class, static fn () => OutboxReadBatch::read($observer, $scope, $ref, $cursor, $limit), 'Invalid reader input never queries');
    }
    flowReject(InvalidArgumentException::class, static fn () => OutboxReadBatch::read($observer, ScopeRef::tenantWide('آزمون'), $aggregate, 0, 1), 'Expected scope must be representable in the event contract');
    flowAssert(flowDelta($observer, $before) === ['select' => 0, 'insert' => 0], 'Malformed inputs execute no SQL');
    $observer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    try {
        flowReject(LogicException::class, static fn () => $batch(0), 'Silent SQL failure cannot become an empty batch');
    } finally {
        $observer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }
    $long = str_repeat('A', 128);
    $pdo->beginTransaction();
    flowProduce($pdo, $scope, $event($scope, $long, 2147483647, 'max-sequence'));
    for ($i = 1; $i <= OutboxReadBatch::MAX_LIMIT + 1; $i++) {
        flowProduce($pdo, $scope, $event($scope, 'bounded-fixture', $i, "bounded-$i"));
    }
    $pdo->commit();
    $last = OutboxReadBatch::read($observer, $scope, $long, 2147483645, 1);
    flowAssert($last->lastObservedSequence === 2147483647 && $last->gaps === [['from' => 2147483646, 'through' => 2147483646]]
        && OutboxReadBatch::read($observer, $scope, $long, 2147483647, 1)->events === [], 'Length and integer boundaries');
    $bounded = OutboxReadBatch::read($observer, $scope, 'bounded-fixture', 0, OutboxReadBatch::MAX_LIMIT);
    flowAssert(count($bounded->events) === 100 && $bounded->lastObservedSequence === 100 && $bounded->gaps === []
        && flowSequences(OutboxReadBatch::read($observer, $scope, 'bounded-fixture', 100, 1)) === [101], 'SQL limit caps a larger committed stream');

    $valid = $three->jsonSerialize();
    $invalidEnvelopes = ['{', 'null', ' ' . $three->canonicalJson(), $three->canonicalJson() . "\n",
        json_encode(array_reverse($valid, true), JSON_THROW_ON_ERROR)];
    foreach ([['schema_version' => '1'], ['event_ref' => 'wrong-ref'], ['aggregate_ref' => 'wrong-aggregate'],
        ['aggregate_sequence' => 4], ['scope' => $otherScopes[0]->toArray()]] as $change) {
        $invalidEnvelopes[] = json_encode(array_replace($valid, $change), JSON_THROW_ON_ERROR);
    }
    $replace = $pdo->prepare('UPDATE event_outbox SET envelope = ? WHERE event_ref = ?');
    foreach ($invalidEnvelopes as $bytes) {
        $pdo->beginTransaction();
        $replace->execute([$bytes, 'event-three']);
        flowAssert(flowSequences(OutboxReadBatch::read($pdo, $scope, $aggregate, 0, 1)) === [1], 'A row beyond the page limit is not visited');
        flowReject(UnexpectedValueException::class, static fn () => OutboxReadBatch::read($pdo, $scope, $aggregate, 0, 2), 'Reject an entire page containing an invalid row');
        flowAssert($pdo->inTransaction() && flowSequences($batch(0, 2)) === [1, 3], 'Invalid row rejection does not change or end the transaction');
        $pdo->rollBack();
    }

    $apply = static function (PDO $connection, string $subscriber) use ($scope, $aggregate): array {
        $results = [];
        foreach (OutboxReadBatch::read($connection, $scope, $aggregate, 0, 3)->events as $entry) {
            $results[] = flowConsume($connection, $scope, $subscriber, $entry);
        }
        return $results;
    };
    $expectedEffects = [['event-one', 1, 1, 1], ['event-three', 3, 3, 0], ['event-five', 5, 5, 1]];
    $pdo->beginTransaction();
    $before = flowCounters($pdo);
    flowAssert($apply($pdo, $consumer) === array_fill(0, 3, TransactionalInbox::RECORDED), 'Consume the ordered page in a caller transaction');
    flowAssert(flowDelta($pdo, $before) === ['select' => 1, 'insert' => 6], 'One read and two inserts per newly applied event');
    flowAssert($observedEffects($consumer) === [] && (int) $observer->query('SELECT COUNT(*) FROM event_inbox')->fetchColumn() === 0, 'Neither marker nor effect visible before commit');
    flowReject(PDOException::class, static fn () => $pdo->exec('UPDATE fixture_applied SET observed_sequence = 0'), 'Fixture effect check forces caller rollback');
    $pdo->rollBack();
    flowAssert($observedEffects($consumer) === [] && (int) $observer->query('SELECT COUNT(*) FROM event_inbox')->fetchColumn() === 0, 'Whole consumer batch rolls back with its effects');
    $pdo->beginTransaction();
    flowAssert($apply($pdo, $consumer) === array_fill(0, 3, TransactionalInbox::RECORDED), 'Rolled-back events can be read and applied');
    $pdo->commit();
    flowAssert($observedEffects($consumer) === $expectedEffects && (int) $observer->query('SELECT COUNT(*) FROM event_inbox')->fetchColumn() === 3, 'Commit preserves exact application order and marker count');
    $pdo->beginTransaction();
    $before = flowCounters($pdo);
    flowAssert($apply($pdo, $consumer) === array_fill(0, 3, TransactionalInbox::DUPLICATE), 'Replay returns duplicate for all three events');
    flowAssert(flowDelta($pdo, $before) === ['select' => 4, 'insert' => 3], 'Replay reads one page and one marker per event without effect inserts');
    $changed = EventEnvelope::fromArray(array_replace($one->jsonSerialize(), ['correlation_ref' => 'conflicting-correlation']));
    flowReject(DomainException::class, static fn () => flowConsume($pdo, $scope, $consumer, $changed), 'Conflicting replay is not a duplicate');
    flowReject(DomainException::class, static fn () => flowConsume($pdo, $otherScopes[0], $consumer, $one), 'Consumer cannot use a different expected scope');
    $pdo->commit();
    flowAssert($observedEffects($consumer) === $expectedEffects, 'Duplicate and conflict produce no additional committed effect');
    $pdo->beginTransaction();
    flowAssert($apply($pdo, 'other-consumer') === array_fill(0, 3, TransactionalInbox::RECORDED), 'Second consumer can independently apply the same events');
    $pdo->commit();
    flowAssert($observedEffects('other-consumer') === $expectedEffects && $observedEffects($consumer) === $expectedEffects, 'Consumers keep independent effects');

    $observer->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $pdo->beginTransaction();
    flowAssert(flowProduce($pdo, $scope, $seven) === TransactionalOutbox::APPENDED && $batch(5)->events === [], 'Pending producer key invisible to reader');
    $observer->beginTransaction();
    flowReject(PDOException::class, static fn () => flowProduce($observer, $scope, $seven), 'Same-key producer contention must reach caller', 1205);
    $observer->rollBack();
    $pdo->commit();
    $observer->beginTransaction();
    flowAssert(flowProduce($observer, $scope, $seven) === TransactionalOutbox::DUPLICATE, 'New producer transaction sees the committed winner');
    $observer->commit();
    $page = $batch(5);
    flowAssert(flowSequences($page) === [7] && $page->gaps === [['from' => 6, 'through' => 6]], 'Reader sees producer winner once');
    $received = $page->events[0];
    $pdo->beginTransaction();
    flowAssert(flowConsume($pdo, $scope, $consumer, $received) === TransactionalInbox::RECORDED, 'First consumer holds the marker');
    flowAssert($observedEffects($consumer) === $expectedEffects, 'Consumer effect still invisible before commitment');
    $observer->beginTransaction();
    flowReject(PDOException::class, static fn () => flowConsume($observer, $scope, $consumer, $received), 'Same-key consumer contention must reach caller', 1205);
    $observer->rollBack();
    $pdo->commit();
    $observer->beginTransaction();
    flowAssert(flowConsume($observer, $scope, $consumer, $received) === TransactionalInbox::DUPLICATE, 'New consumer transaction sees the committed winner');
    $observer->commit();
    $expectedEffects[] = ['event-seven', 7, 7, 1];
    flowAssert($observedEffects($consumer) === $expectedEffects
        && (int) $observer->query("SELECT COUNT(*) FROM fixture_published WHERE event_ref = 'event-seven'")->fetchColumn() === 1,
        'Contention leaves exactly one producer and one consumer effect');

    $pdo->beginTransaction();
    flowProduce($pdo, $scope, $event($scope, $aggregate, 8, 'late-eight'));
    $observer->beginTransaction();
    flowProduce($observer, $scope, $event($scope, $aggregate, 9, 'earlier-nine'));
    $observer->commit();
    $gap = $batch(7);
    flowAssert(flowSequences($gap) === [9] && $gap->gaps === [['from' => 8, 'through' => 8]], 'Later sequence visible before earlier commit');
    $pdo->commit();
    flowAssert($batch(9)->events === [] && flowSequences($batch(7)) === [8, 9] && $batch(7)->gaps === [], 'Observed sequence is not safe to treat as a delivery checkpoint');

    if (($argv[1] ?? '') === '--benchmark') {
        flowBenchmark($pdo, $scope, $event);
    }
    printf("REL-029 PHP %s / SQL %s: bounded ordered pages, read-time gaps, producer and consumer rollback, and two native same-key timeouts (1205) passed.\n",
        PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
} finally {
    foreach ([$pdo, $observer] as $connection) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
    foreach (array_reverse($created) as $table) {
        $pdo->exec("DROP TABLE `$table`");
    }
}
