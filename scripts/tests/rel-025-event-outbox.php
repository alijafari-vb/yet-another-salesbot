<?php

declare(strict_types=1);

use Faoxima\Core\Events\EventEnvelope;
use Faoxima\Core\Events\TransactionalOutbox;
use Faoxima\Core\Money\ExactInteger;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Storefront\StorePublicSnapshot;

if (PHP_SAPI !== 'cli') {
    exit(2);
}
require dirname(__DIR__, 2) . '/src/bootstrap.php';

function outboxAssert(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function outboxReject(string $exception, callable $call, string $test): void
{
    try {
        $call();
    } catch (Throwable $error) {
        if (!$error instanceof $exception) {
            throw new RuntimeException($test, 0, $error);
        }
        return;
    }
    throw new RuntimeException($test . ': unexpectedly accepted');
}

function outboxDocument(string $filename): array
{
    return json_decode(file_get_contents($filename), true, flags: JSON_THROW_ON_ERROR);
}

/** Check only the keywords used by the local schemas, without adding CI dependencies. */
function outboxMatches(mixed $value, array $schema, array $document): bool
{
    if (isset($schema['$ref'])) {
        $ref = $schema['$ref'];
        outboxAssert(str_starts_with($ref, '#/'), 'Only local schema references are allowed');
        $target = $document;
        foreach (explode('/', substr($ref, 2)) as $part) {
            $target = $target[$part];
        }
        if (!outboxMatches($value, $target, $document)) {
            return false;
        }
    }

    $validType = match ($schema['type'] ?? null) {
        'object' => is_array($value) && !array_is_list($value),
        'string' => is_string($value),
        'integer' => is_int($value),
        'null' => $value === null,
        'boolean' => is_bool($value),
        null => true,
        default => throw new RuntimeException('Unexpected fixture schema type.'),
    };
    if (!$validType
        || (array_key_exists('const', $schema) && $value !== $schema['const'])
        || (isset($schema['enum']) && !in_array($value, $schema['enum'], true))
        || (isset($schema['minimum']) && $value < $schema['minimum'])
        || (isset($schema['maximum']) && $value > $schema['maximum'])) {
        return false;
    }

    if (isset($schema['pattern'])) {
        // JSON Schema's ECMAScript Unicode escapes use a different spelling in PCRE.
        $pattern = preg_replace_callback('/\\\\u([0-9A-Fa-f]{4})/', static fn ($hex) => '\\x{' . $hex[1] . '}', $schema['pattern']);
        // ECMAScript's word characters are ASCII for the published patterns; PCRE /u uses Unicode.
        $word = '[A-Za-z0-9_]';
        $asciiBoundary = '(?:(?<=' . $word . ')(?!' . $word . ')|(?<!' . $word . ')(?=' . $word . '))';
        $pattern = str_replace('\\b', $asciiBoundary, $pattern);
        if (preg_match('~' . $pattern . '~u', $value) !== 1) {
            return false;
        }
    }
    if ((isset($schema['maxLength']) && preg_match_all('/./us', $value) > $schema['maxLength'])
        || (isset($schema['x-max-utf8-bytes']) && strlen($value) > $schema['x-max-utf8-bytes'])) {
        return false;
    }
    if (($schema['format'] ?? null) === 'date-time'
        && !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
        return false;
    }
    if (isset($schema['properties'])) {
        if (array_diff($schema['required'] ?? [], array_keys($value)) !== []
            || (($schema['additionalProperties'] ?? true) === false && array_diff_key($value, $schema['properties']) !== [])) {
            return false;
        }
        foreach (array_intersect_key($value, $schema['properties']) as $field => $property) {
            if (!outboxMatches($property, $schema['properties'][$field], $document)) {
                return false;
            }
        }
    }
    if (isset($schema['oneOf'])) {
        $matches = 0;
        foreach ($schema['oneOf'] as $candidate) {
            $matches += (int) outboxMatches($value, $candidate, $document);
        }
        return $matches === 1;
    }
    return true;
}

function outboxSchemaCases(array $api, array $schema): array
{
    $cases = ['Money' => [], 'StorePublicEnvelope' => [], 'EventEnvelope' => []];
    $money = $api['components']['schemas']['Money']['examples'][0];
    foreach (['0', '-1', '12345', '9007199254740993', '-9007199254740993', '9223372036854775807', '-9223372036854775807'] as $amount) {
        $cases['Money'][] = [array_replace($money, ['amount_minor' => $amount]), true];
        outboxAssert((string) ExactInteger::parse($amount) === $amount, 'Canonical Money string agrees with ExactInteger');
    }
    foreach (['9223372036854775808', '-9223372036854775808', '9223372036854780000', '9999999999999999999', '-0', '00', '+1', '1.0', '1e3', '۱', "1\n", 12, null] as $amount) {
        $cases['Money'][] = [array_replace($money, ['amount_minor' => $amount]), false];
        try {
            ExactInteger::parse($amount);
            throw new RuntimeException('Invalid amount entered the ExactInteger domain');
        } catch (InvalidArgumentException|OverflowException) {
        }
    }
    $cases['Money'][] = [array_replace($money, ['currency' => 'IRT']), false];
    $cases['Money'][] = [array_replace($money, ['currency_spec_version' => '1']), false];
    $cases['Money'][] = [$money + ['rounding' => 'unknown'], false];

    [$public, $unavailable] = $api['components']['schemas']['StorePublicEnvelope']['examples'];
    $store = $public['store'];
    $changeStore = static fn (array $changes): array => array_replace($public, ['store' => array_replace($store, $changes)]);
    $cases['StorePublicEnvelope'] = [
        [$public, true],
        [$unavailable, true],
        [$changeStore(['locale' => 'en', 'direction' => 'ltr', 'short_label' => 'Example']), true],
        [$changeStore(['name' => str_repeat('آ', 128)]), true],
        [$changeStore(['store_id' => str_repeat('x', 128)]), true],
        [$changeStore(['locale' => 'en']), false],
        [$changeStore(['direction' => 'ltr']), false],
        [$changeStore(['locale' => 'ar']), false],
        [$changeStore(['name' => str_repeat('آ', 129)]), false],
        [$changeStore(['name' => " \u{2003}"]), false],
        [$changeStore(['name' => '<b>fixture</b>']), false],
        [$changeStore(['name' => 'Open HTTPS://fixture.invalid']), false],
        [$changeStore(['short_label' => '//fixture.invalid']), false],
        [$changeStore(['logo' => ['kind' => 'initials', 'mark' => 'tel:123']]), false],
        [$changeStore(['name' => "test\n"]), false],
        [$changeStore(['store_id' => "opaque-demo\n"]), false],
        [$changeStore(['brand_revision' => str_repeat('x', 129)]), false],
        [$changeStore(['theme' => ['mode' => 'auto', 'accent' => '#336699']]), false],
        [$changeStore(['logo' => ['kind' => 'image', 'url' => 'https://fixture.invalid/logo']]), false],
        [$changeStore(['support' => 'https://fixture.invalid/support']), false],
        [$changeStore(['tenant_id' => 'private-fixture']), false],
        [array_replace($public, ['state' => 'inactive']), false],
        [array_replace($public, ['schema_version' => 2]), false],
        [array_replace($unavailable, ['store' => $store]), false],
        [$unavailable + ['reason' => 'fixture'], false],
    ];
    foreach (['name' => 256, 'short_label' => 128, 'logo.mark' => 32] as $field => $limit) {
        $atLimit = str_repeat('آ', intdiv($limit, 2));
        $textCases = [
            ['ناحیهTEL:123', false],
            ['ATel:123', true],
            ['1tEl:123', true],
            ['_TEL:123', true],
            ['(mAiLtO:demo)', false],
            ['httpſ:demo', true],
            ['فروشگاه نمونه', true],
            ['Demo & Co.', true],
            ['<b>Demo</b>', false],
            ['HTTPS://fixture.invalid', false],
            ['//fixture.invalid', false],
            ["Demo\u{0085}", false],
            [" \u{2003}", false],
            [substr($atLimit, 2) . 'x', true],
            [$atLimit, true],
            [$atLimit . 'x', false],
        ];
        foreach ($textCases as [$text, $expected]) {
            $changes = $field === 'logo.mark' ? ['logo' => ['kind' => 'initials', 'mark' => $text]] : [$field => $text];
            $cases['StorePublicEnvelope'][] = [$changeStore($changes), $expected];
        }
    }
    $scope = ScopeRef::storeScoped('fixture-tenant', 'internal-fixture-store');
    $snapshot = (new StorePublicSnapshot($scope, $store))->project($scope);
    unset($snapshot['schema_version']);
    outboxAssert($snapshot === $store, 'Published sample agrees with the existing StorePublicSnapshot projection');

    $event = $schema['examples'][0];
    $cases['EventEnvelope'] = [
        [$event, true],
        [array_replace($event, ['scope' => ['kind' => 'tenant', 'tenant_id' => 'tenant-synthetic']]), true],
        [array_replace($event, ['aggregate_sequence' => 2147483647, 'event_ref' => str_repeat('x', 128)]), true],
        [array_replace($event, ['occurred_at' => '0001-01-01T00:00:00Z']), true],
        [array_replace($event, ['occurred_at' => '2023-02-29T12:00:00Z']), false],
        [array_replace($event, ['occurred_at' => '2024-02-29T12:00:00+00:00']), false],
        [array_replace($event, ['occurred_at' => "2024-02-29T12:00:00Z\n"]), false],
        [array_replace($event, ['occurred_at' => '0000-01-01T00:00:00Z']), false],
        [array_replace($event, ['occurred_at' => '2024-02-29T23:59:60Z']), false],
        [array_replace($event, ['aggregate_sequence' => 2147483648]), false],
        [array_replace($event, ['aggregate_sequence' => 0]), false],
        [array_replace($event, ['aggregate_sequence' => '1']), false],
        [array_replace($event, ['event_ref' => str_repeat('x', 129)]), false],
        [array_replace($event, ['correlation_ref' => 'event/fixture']), false],
        [array_replace($event, ['schema_version' => '1']), false],
        [array_replace($event, ['producer' => 'Fixture']), false],
        [array_replace($event, ['scope' => ['kind' => 'tenant', 'tenant_id' => 'tenant-synthetic', 'store_id' => null]]), false],
        [array_replace($event, ['scope' => ['kind' => 'store', 'tenant_id' => 'tenant-synthetic']]), false],
        [array_replace($event, ['scope' => ['kind' => 'tenant', 'tenant_id' => 'tenant with separator']]), false],
        [array_replace($event, ['payload' => array_replace($event['payload'], ['enabled' => 'true'])]), false],
        [array_replace($event, ['payload' => array_replace($event['payload'], ['revision' => -1])]), false],
        [array_replace($event, ['payload' => $event['payload'] + ['private_value' => 'synthetic-only']]), false],
        [$event + ['extra' => 'synthetic-only'], false],
    ];
    return $cases;
}

function outboxConnect(): PDO
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    $user = getenv('FAOXIMA_TEST_DB_USER');
    if (!preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=([0-9]{1,5}))?;dbname=faoxima_rel_025_event_outbox;charset=utf8mb4\z/', $dsn, $match)
        || (isset($match[1]) && ((int) $match[1] < 1 || (int) $match[1] > 65535))
        || $user === false || $user === '') {
        throw new RuntimeException('Use the empty faoxima_rel_025_event_outbox fixture database on loopback.');
    }
    return new PDO($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
}

function outboxCount(PDO $pdo): int
{
    return (int) $pdo->query('SELECT COUNT(*) FROM event_outbox')->fetchColumn();
}

function outboxRevision(PDO $pdo): int
{
    return (int) $pdo->query("SELECT revision FROM fixture_record WHERE id = 'record-fixture'")->fetchColumn();
}

function outboxBench(PDO $pdo, ScopeRef $scope, array $sample): void
{
    $events = [];
    for ($i = 1; $i <= 200; $i++) {
        $events[] = EventEnvelope::fromArray(array_replace($sample, [
            'event_ref' => "bench-$i", 'aggregate_ref' => 'bench-aggregate', 'aggregate_sequence' => $i,
        ]));
    }
    $update = $pdo->prepare("UPDATE fixture_record SET revision = ? WHERE id = 'record-fixture'");
    $measurements = [[], []];
    // Warm both paths once, then compare the medians of seven rollback-only runs.
    for ($run = 0; $run < 8; $run++) {
        foreach ([0, 1] as $append) {
            $start = hrtime(true);
            $pdo->beginTransaction();
            foreach ($events as $index => $event) {
                $update->execute([$index + 2]);
                if ($append) {
                    outboxAssert(TransactionalOutbox::append($pdo, $scope, $event) === TransactionalOutbox::APPENDED, 'Benchmark append');
                }
            }
            $pdo->rollBack();
            if ($run > 0) {
                $measurements[$append][] = (hrtime(true) - $start) / 1000000;
            }
        }
    }
    sort($measurements[0]);
    sort($measurements[1]);
    printf("200 changes, median domain only %.3f ms, domain + outbox %.3f ms\n", $measurements[0][3], $measurements[1][3]);
}

$root = dirname(__DIR__, 2);
$api = outboxDocument($root . '/contracts/v1/openapi.json');
$schema = outboxDocument($root . '/contracts/v1/event-envelope.schema.json');
outboxAssert($api['openapi'] === '3.1.0' && $api['paths'] === [], 'OpenAPI components only, no endpoints');
$cases = outboxSchemaCases($api, $schema);
foreach ($cases as $name => $samples) {
    $document = $name === 'EventEnvelope' ? $schema : $api;
    $component = $name === 'EventEnvelope' ? $schema : $api['components']['schemas'][$name];
    foreach ($samples as $index => [$value, $valid]) {
        outboxAssert(outboxMatches($value, $component, $document) === $valid, "$name schema case $index");
        if ($name === 'EventEnvelope') {
            if ($valid) {
                outboxAssert(EventEnvelope::fromArray($value)->jsonSerialize() === $value, "PHP event roundtrip $index");
            } else {
                outboxReject(InvalidArgumentException::class, static fn () => EventEnvelope::fromArray($value), "PHP event rejection $index");
            }
        }
    }
}

if (($argv[1] ?? '') === '--schema-cases') {
    echo json_encode($cases, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit;
}

$sample = $schema['examples'][0];
$event = EventEnvelope::fromArray($sample);
$scope = $event->scope;
$shuffled = array_reverse($sample, true);
$shuffled['payload'] = array_reverse($shuffled['payload'], true);
$shuffled['scope'] = array_reverse($shuffled['scope'], true);
$duplicate = EventEnvelope::fromArray($shuffled);
outboxAssert($duplicate->canonicalJson() === $event->canonicalJson(), 'Canonical bytes independent of input key order');
outboxAssert(unserialize(serialize($event))->canonicalJson() === $event->canonicalJson(), 'Validated serialization roundtrip');
outboxAssert(json_decode(json_encode($event, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR) === $sample, 'Stable JSON wire shape');
$clone = $event->jsonSerialize();
$clone['payload']['enabled'] = false;
outboxAssert($event->jsonSerialize()['payload']['enabled'] === true, 'Returned payload does not mutate event');

$pdo = outboxConnect();
outboxAssert($pdo->query('SELECT DATABASE()')->fetchColumn() === 'faoxima_rel_025_event_outbox', 'Unexpected fixture database');
outboxAssert($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must be empty');
$observer = outboxConnect();
$cleanup = [];
try {
    $ddl = explode(';', trim(file_get_contents(__DIR__ . '/fixtures/rel-025-outbox-schema.sql')));
    foreach (['event_outbox', 'fixture_record'] as $i => $table) {
        $pdo->exec(trim($ddl[$i]));
        $cleanup[] = $table;
    }
    $pdo->exec("INSERT INTO fixture_record VALUES ('record-fixture', 0)");
    outboxReject(LogicException::class, static fn () => TransactionalOutbox::append($pdo, $scope, $event), 'No implicit transaction');
    outboxAssert(outboxCount($pdo) === 0, 'No append in autocommit');
    $pdo->beginTransaction();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
    try {
        outboxReject(LogicException::class, static fn () => TransactionalOutbox::append($pdo, $scope, $event), 'Silent SQL failure cannot be reported as a successful append');
    } finally {
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->rollBack();
    }

    foreach ([false, true] as $commit) {
        $pdo->beginTransaction();
        $pdo->exec("UPDATE fixture_record SET revision = 1 WHERE id = 'record-fixture'");
        outboxAssert(TransactionalOutbox::append($pdo, $scope, $event) === TransactionalOutbox::APPENDED, 'Append under caller transaction');
        outboxAssert($pdo->inTransaction(), 'Append leaves transaction open');
        outboxAssert(outboxCount($observer) === 0 && outboxRevision($observer) === 0, 'Separate connection cannot observe partial changes');
        $commit ? $pdo->commit() : $pdo->rollBack();
        outboxAssert(outboxCount($observer) === (int) $commit && outboxRevision($observer) === (int) $commit, 'Both records follow caller commit or rollback');
    }

    $pdo->beginTransaction();
    $pdo->exec("UPDATE fixture_record SET revision = 2 WHERE id = 'record-fixture'");
    outboxAssert(TransactionalOutbox::append($pdo, $scope, $duplicate) === TransactionalOutbox::DUPLICATE, 'Exact replay detected with re-ordered keys');
    outboxAssert($pdo->inTransaction() && outboxRevision($pdo) === 2, 'The caller still owns rollback on replay');
    $pdo->rollBack();

    $differentPayload = array_replace($sample['payload'], ['enabled' => false]);
    $changes = [
        ['payload' => $differentPayload],
        ['correlation_ref' => 'another-correlation'],
        ['event_ref' => 'another-event'],
        ['scope' => ScopeRef::storeScoped('another-tenant', 'store-synthetic')->toArray()],
    ];
    foreach ($changes as $change) {
        $different = EventEnvelope::fromArray(array_replace($sample, $change));
        $pdo->beginTransaction();
        $pdo->exec("UPDATE fixture_record SET revision = 2 WHERE id = 'record-fixture'");
        outboxReject(DomainException::class, static fn () => TransactionalOutbox::append($pdo, $different->scope, $different), 'Changed event or reused aggregate position conflicts');
        outboxAssert($pdo->inTransaction(), 'Conflict leaves transaction open');
        $pdo->rollBack();
    }
    foreach ([
        ScopeRef::storeScoped('another-tenant', 'store-synthetic'),
        ScopeRef::storeScoped('tenant-synthetic', 'another-store'),
        ScopeRef::tenantWide('tenant-synthetic'),
    ] as $wrong) {
        $pdo->beginTransaction();
        outboxReject(DomainException::class, static fn () => TransactionalOutbox::append($pdo, $wrong, $event), 'Expected scope must match exactly');
        $pdo->rollBack();
    }
    outboxAssert(outboxCount($observer) === 1 && outboxRevision($observer) === 1, 'Duplicate/conflicting mutations were rolled back by caller');
    outboxAssert($pdo->query('SELECT envelope FROM event_outbox')->fetchColumn() === $event->canonicalJson(), 'Stored bytes remain unchanged');

    $pdo->beginTransaction();
    foreach ([
        ['event_ref' => 'Event-synthetic', 'aggregate_ref' => 'Aggregate-synthetic'],
        ['event_ref' => 'other-store-event', 'scope' => ScopeRef::storeScoped('tenant-synthetic', 'another-store')->toArray()],
        ['event_ref' => 'other-tenant-event', 'scope' => ScopeRef::storeScoped('another-tenant', 'store-synthetic')->toArray()],
        ['event_ref' => 'tenant-event', 'scope' => ScopeRef::tenantWide('tenant-synthetic')->toArray()],
    ] as $change) {
        $other = EventEnvelope::fromArray(array_replace($sample, $change));
        outboxAssert(TransactionalOutbox::append($pdo, $other->scope, $other) === TransactionalOutbox::APPENDED, 'Exact aggregate identity includes case, store and tenant');
    }
    outboxAssert(outboxCount($pdo) === 5, 'Scope isolation and exact identities');
    $pdo->rollBack();

    $later = EventEnvelope::fromArray(array_replace($sample, ['event_ref' => 'later-event', 'aggregate_sequence' => 2]));
    $snapshotIsolation = $pdo->query("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_NUM);
    $snapshotEnforced = ($snapshotIsolation[1] ?? null) === 'ON';
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    outboxAssert(outboxCount($pdo) === 1, 'Start an older repeatable-read snapshot');
    $observer->beginTransaction();
    outboxAssert(TransactionalOutbox::append($observer, $scope, $later) === TransactionalOutbox::APPENDED, 'Second connection wins append');
    $observer->commit();
    outboxAssert(outboxCount($pdo) === 1, 'Consistent read remains in the older snapshot');
    try {
        $result = TransactionalOutbox::append($pdo, $scope, $later);
        outboxAssert($result === TransactionalOutbox::DUPLICATE, 'Duplicate current read observes the committed winner');
        echo "Older snapshot: classified committed winner by current read.
";
    } catch (PDOException $error) {
        if (!$snapshotEnforced || (int) ($error->errorInfo[1] ?? 0) !== 1020) {
            throw $error;
        }
        echo "Older snapshot: engine conflict 1020 propagated to caller.
";
    }
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    outboxAssert(outboxCount($observer) === 2, 'The older snapshot did not append an extra event');
    $pdo->beginTransaction();
    outboxAssert(TransactionalOutbox::append($pdo, $scope, $later) === TransactionalOutbox::DUPLICATE, 'Exact replay in a transaction with a current view');
    $pdo->rollBack();

    if (($argv[1] ?? '') === '--benchmark') {
        outboxBench($pdo, $scope, $sample);
    }
    printf("REL-025 contracts (%d cases) and transactional fixture passed on PHP %s / SQL %s.\n",
        array_sum(array_map('count', $cases)), PHP_VERSION, $pdo->query('SELECT VERSION()')->fetchColumn());
} finally {
    foreach ([$pdo, $observer] as $connection) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
    foreach (array_reverse($cleanup) as $table) {
        $pdo->exec("DROP TABLE `$table`");
    }
}
