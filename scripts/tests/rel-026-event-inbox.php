<?php

declare(strict_types=1);

use Faoxima\Core\Events\EventEnvelope;
use Faoxima\Core\Events\TransactionalInbox;
use Faoxima\Core\Events\TransactionalOutbox;
use Faoxima\Core\Scope\ScopeRef;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function inboxAssert(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function inboxReject(string $exception, callable $call, string $test): void
{
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof $exception) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException($test);
}

function inboxConnect(): PDO
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    $user = getenv('FAOXIMA_TEST_DB_USER');
    if (!preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=faoxima_rel_026_event_inbox;charset=utf8mb4\z/', $dsn, $match)
        || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
        || $user === false || $user === '') {
        throw new RuntimeException('Use the empty faoxima_rel_026_event_inbox fixture database on loopback.');
    }
    return new PDO($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
}

function projectionWriter(PDO $pdo): PDOStatement
{
    return $pdo->prepare(
        'INSERT INTO fixture_projection
            (consumer_ref, scope_kind, tenant_ref, store_ref, aggregate_ref, revision, enabled, applications)
         VALUES (?, ?, ?, ?, ?, ?, ?, 1)
         ON DUPLICATE KEY UPDATE revision = ?, enabled = ?, applications = applications + 1'
    );
}

function applyProjection(PDOStatement $update, string $consumer, EventEnvelope $event): void
{
    $scope = $event->scope;
    $data = $event->jsonSerialize();
    $revision = $data['payload']['revision'];
    $enabled = (int) $data['payload']['enabled'];
    $update->execute([
        $consumer, $scope->kind, $scope->tenantId, $scope->storeId ?? '', $data['aggregate_ref'],
        $revision, $enabled, $revision, $enabled,
    ]);
}

function consumeFixture(PDO $pdo, PDOStatement $update, string $consumer, EventEnvelope $event): string
{
    $result = TransactionalInbox::record($pdo, $event->scope, $consumer, $event);
    if ($result === TransactionalInbox::RECORDED) {
        applyProjection($update, $consumer, $event);
    }
    return $result;
}

function inboxCount(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM event_inbox')->fetchColumn();
}

function fixtureProjection(PDO $pdo): array
{
    $rows = $pdo->query(
        'SELECT consumer_ref, scope_kind, tenant_ref, store_ref, aggregate_ref, revision, enabled, applications
         FROM fixture_projection ORDER BY consumer_ref, scope_kind, tenant_ref, store_ref, aggregate_ref'
    )->fetchAll(PDO::FETCH_NUM);
    return array_map(static function (array $row): array {
        [$consumer, $kind, $tenant, $store, $aggregate, $revision, $enabled, $applications] = $row;
        return [$consumer, $kind, $tenant, $store, $aggregate, (int) $revision, (int) $enabled, (int) $applications];
    }, $rows);
}

function inboxBenchmark(PDO $pdo, PDOStatement $update, array $sample): void
{
    $events = [];
    for ($i = 1; $i <= 200; $i++) {
        $events[] = EventEnvelope::fromArray(array_replace($sample, [
            'event_ref' => "bench-$i", 'aggregate_ref' => 'bench-aggregate', 'aggregate_sequence' => $i,
            'payload' => ['kind' => 'fixture.recorded', 'revision' => $i, 'enabled' => $i % 2 === 0],
        ]));
    }
    $paths = ['projection', 'outbox', 'inbox', 'outbox+inbox'];
    $samples = array_fill_keys($paths, []);
    for ($round = 0; $round < 8; $round++) {
        // Rotate measurement order to limit warm-cache ordering effects.
        for ($offset = 0; $offset < count($paths); $offset++) {
            $path = $paths[($round + $offset) % count($paths)];
            $start = hrtime(true);
            $pdo->beginTransaction();
            foreach ($events as $event) {
                if ($path === 'outbox' || $path === 'outbox+inbox') {
                    inboxAssert(TransactionalOutbox::append($pdo, $event->scope, $event) === TransactionalOutbox::APPENDED, 'Benchmark outbox');
                }
                if ($path === 'inbox' || $path === 'outbox+inbox') {
                    inboxAssert(consumeFixture($pdo, $update, 'bench-consumer', $event) === TransactionalInbox::RECORDED, 'Benchmark inbox');
                } else {
                    applyProjection($update, 'bench-consumer', $event);
                }
            }
            $pdo->rollBack();
            if ($round > 0) {
                $samples[$path][] = (hrtime(true) - $start) / 1000000;
            }
        }
    }
    foreach ($samples as $path => $times) {
        sort($times);
        printf("200 changes, %s median %.3f ms (%.3f–%.3f)\n", $path, $times[3], $times[0], $times[6]);
    }
}

$sample = json_decode(file_get_contents(dirname(__DIR__, 2) . '/contracts/v1/event-envelope.schema.json'), true, flags: JSON_THROW_ON_ERROR)['examples'][0];
$event = EventEnvelope::fromArray($sample);
$scope = $event->scope;
$consumer = 'fixture-consumer';
$pdo = inboxConnect();
inboxAssert($pdo->query('SELECT DATABASE()')->fetchColumn() === 'faoxima_rel_026_event_inbox', 'Unexpected fixture database');
inboxAssert($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must be empty');
$observer = inboxConnect();
$fixtures = ['rel-026-inbox-schema.sql' => ['event_inbox', 'fixture_projection']];
$benchmark = ($argv[1] ?? '') === '--benchmark';
if ($benchmark) {
    $fixtures['rel-025-outbox-schema.sql'] = ['event_outbox', 'fixture_record'];
}
$created = [];
try {
    foreach ($fixtures as $fixture => $tables) {
        $ddl = explode(';', file_get_contents(__DIR__ . '/fixtures/' . $fixture));
        foreach ($tables as $index => $table) {
            $pdo->exec(trim($ddl[$index]));
            $created[] = $table;
        }
    }
    $update = projectionWriter($pdo);
    $secondaryUpdate = projectionWriter($observer);
    inboxReject(LogicException::class, static fn () => TransactionalInbox::record($pdo, $scope, $consumer, $event), 'Autocommit must fail');
    $pdo->beginTransaction();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    try {
        inboxReject(LogicException::class, static fn () => TransactionalInbox::record($pdo, $scope, $consumer, $event), 'Silent error mode must fail');
    } finally {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->rollBack();
    }
    inboxAssert(inboxCount($observer) === 0, 'Guards leave the inbox empty');

    $pdo->beginTransaction();
    inboxAssert(TransactionalInbox::record($pdo, $scope, $consumer, $event) === TransactionalInbox::RECORDED, 'Record in caller transaction');
    applyProjection($update, $consumer, $event);
    inboxAssert($pdo->inTransaction() && inboxCount($pdo) === 1 && count(fixtureProjection($pdo)) === 1, 'Caller sees both pending writes');
    inboxAssert(inboxCount($observer) === 0 && fixtureProjection($observer) === [], 'Connection cannot observe partial writes');
    // Force the caller into its failure path after both writes were made.
    inboxReject(PDOException::class, static fn () => $pdo->exec('UPDATE fixture_projection SET revision = 0'), 'Projection check constraint must fail');
    $pdo->rollBack();
    inboxAssert(inboxCount($observer) === 0 && fixtureProjection($observer) === [], 'Effect failure rolls back marker and projection');

    $pdo->beginTransaction();
    inboxAssert(consumeFixture($pdo, $update, $consumer, $event) === TransactionalInbox::RECORDED, 'Rolled-back event is eligible again');
    $pdo->commit();
    $projected = fixtureProjection($observer);
    inboxAssert(inboxCount($observer) === 1 && $projected === [[
        $consumer, $scope->kind, $scope->tenantId, $scope->storeId, $sample['aggregate_ref'], $sample['payload']['revision'], 1, 1,
    ]], 'The committed marker and effect become visible together');

    $reordered = array_reverse($sample, true);
    $reordered['scope'] = array_reverse($sample['scope'], true);
    $reordered['payload'] = array_reverse($sample['payload'], true);
    $pdo->beginTransaction();
    inboxAssert(consumeFixture($pdo, $update, $consumer, EventEnvelope::fromArray($reordered)) === TransactionalInbox::DUPLICATE, 'Exact replay ignores key order');
    $pdo->commit();
    inboxAssert(inboxCount($observer) === 1 && fixtureProjection($observer) === $projected, 'Exact replay has no application effect');

    $differentScopes = [
        ScopeRef::storeScoped('other-tenant', $scope->storeId),
        ScopeRef::storeScoped($scope->tenantId, 'other-store'),
        ScopeRef::tenantWide($scope->tenantId),
    ];
    $changes = [
        ['payload' => array_replace($sample['payload'], ['enabled' => false])],
        ['correlation_ref' => 'different-correlation'],
        ['scope' => $differentScopes[0]->toArray()],
    ];
    $pdo->beginTransaction();
    foreach ($differentScopes as $wrong) {
        inboxReject(DomainException::class, static fn () => TransactionalInbox::record($pdo, $wrong, $consumer, $event), 'Expected scope must match exactly');
    }
    foreach (['', 123, null, [], 'مصرف', "consumer\n", str_repeat('c', 129)] as $invalid) {
        inboxReject(InvalidArgumentException::class, static fn () => TransactionalInbox::record($pdo, $scope, $invalid, $event), 'Reject malformed consumer reference');
    }
    foreach ($changes as $change) {
        $conflict = EventEnvelope::fromArray(array_replace($sample, $change));
        inboxReject(DomainException::class, static fn () => consumeFixture($pdo, $update, $consumer, $conflict), 'Same consumer and event ref with different bytes must conflict');
    }
    inboxAssert($pdo->inTransaction() && inboxCount($pdo) === 1 && fixtureProjection($pdo) === $projected, 'Rejections preserve caller transaction and do not alter the projection');
    $pdo->rollBack();
    inboxAssert($observer->query('SELECT envelope FROM event_inbox')->fetchColumn() === $event->canonicalJson(), 'Exact canonical bytes survive duplicate and conflict');

    $pdo->beginTransaction();
    foreach (['second-consumer', 'Fixture-consumer', str_repeat('c', 128)] as $otherConsumer) {
        inboxAssert(consumeFixture($pdo, $update, $otherConsumer, $event) === TransactionalInbox::RECORDED, 'Consumers each have an independent event identity');
    }
    $caseEvent = EventEnvelope::fromArray(array_replace($sample, ['event_ref' => strtoupper($sample['event_ref'])]));
    inboxAssert(consumeFixture($pdo, $update, $consumer, $caseEvent) === TransactionalInbox::RECORDED, 'Event identifiers are case-sensitive');
    foreach ($differentScopes as $index => $otherScope) {
        $scoped = EventEnvelope::fromArray(array_replace($sample, ['event_ref' => 'scoped-' . $index, 'scope' => $otherScope->toArray()]));
        inboxAssert(consumeFixture($pdo, $update, $consumer, $scoped) === TransactionalInbox::RECORDED, 'Distinct events apply to their explicit scopes');
    }
    $rows = fixtureProjection($pdo);
    $scopedKeys = array_map(static fn (array $row): array => array_slice($row, 1, 3), array_filter($rows, static fn (array $row): bool => $row[0] === $consumer));
    foreach ([$scope, ...$differentScopes] as $expectedScope) {
        inboxAssert(in_array([$expectedScope->kind, $expectedScope->tenantId, $expectedScope->storeId ?? ''], $scopedKeys, true), 'Different scope projects into its own row');
    }
    inboxAssert(inboxCount($pdo) === 8 && count($rows) === 7, 'Case, scope and consumer isolation');
    $pdo->rollBack();
    inboxAssert(inboxCount($observer) === 1 && fixtureProjection($observer) === $projected, 'Rollback restores an existing projection as well as inserted rows');

    $later = EventEnvelope::fromArray(array_replace($sample, [
        'event_ref' => 'later-event', 'aggregate_sequence' => 2,
        'payload' => ['kind' => 'fixture.recorded', 'revision' => 2, 'enabled' => false],
    ]));
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $pdo->beginTransaction();
    inboxAssert(consumeFixture($pdo, $update, $consumer, $later) === TransactionalInbox::RECORDED, 'First writer holds the event and projection locks');
    $observer->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $observer->beginTransaction();
    try {
        consumeFixture($observer, $secondaryUpdate, $consumer, $later);
        throw new RuntimeException('Lock timeout must reach the second caller');
    } catch (PDOException $error) {
        if ((int) ($error->errorInfo[1] ?? 0) !== 1205) {
            throw $error;
        }
    }
    $observer->rollBack();
    $pdo->rollBack();
    inboxAssert(inboxCount($observer) === 1 && fixtureProjection($observer) === $projected, 'Contending callers left no partial effect after rollback');
    echo "Concurrent insert: engine lock timeout 1205 propagated to second caller.\n";

    $snapshotIsolation = $pdo->query("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_NUM);
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    inboxAssert(inboxCount($pdo) === 1, 'Start an older repeatable-read snapshot');
    $observer->beginTransaction();
    inboxAssert(consumeFixture($observer, $secondaryUpdate, $consumer, $later) === TransactionalInbox::RECORDED, 'Second connection wins and applies the effect');
    $observer->commit();
    inboxAssert(inboxCount($pdo) === 1, 'Consistent read remains in the older snapshot');
    try {
        inboxAssert(consumeFixture($pdo, $update, $consumer, $later) === TransactionalInbox::DUPLICATE, 'Locking read sees the committed winner');
        echo "Older snapshot: classified committed winner by current read.\n";
    } catch (PDOException $error) {
        if (($snapshotIsolation[1] ?? null) !== 'ON' || (int) ($error->errorInfo[1] ?? 0) !== 1020) {
            throw $error;
        }
        echo "Older snapshot: engine conflict 1020 propagated to caller.\n";
    }
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->beginTransaction();
    inboxAssert(consumeFixture($pdo, $update, $consumer, $later) === TransactionalInbox::DUPLICATE, 'Current replay sees winner');
    $pdo->commit();
    $projected[0][5] = 2;
    $projected[0][6] = 0;
    $projected[0][7] = 2;
    inboxAssert(inboxCount($observer) === 2 && fixtureProjection($observer) === $projected, 'Concurrent winner applied exactly once');

    if ($benchmark) {
        inboxBenchmark($pdo, $update, $sample);
    }
    printf("REL-026 transactional inbox passed on PHP %s / SQL %s.\n", PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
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
