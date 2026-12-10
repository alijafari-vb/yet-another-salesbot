<?php

declare(strict_types=1);

use Faoxima\Core\Events\EventEnvelope;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Scope\StoreContext;
use Faoxima\Core\Storefront\PublicStoreDirectory;
use Faoxima\Core\Storefront\PublicStoreMetadata;
use Faoxima\Core\Storefront\PublicStoreRef;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function parityAssert(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function parityExport(string $script, string $option): array
{
    // Use the fixture's JSON export so its database test is never loaded here.
    $process = proc_open([PHP_BINARY, __DIR__ . '/' . $script, $option], [
        0 => ['file', '/dev/null', 'r'],
        1 => ['pipe', 'w'],
        2 => STDERR,
    ], $pipes);
    parityAssert(is_resource($process), "Unable to start $script");
    try {
        $json = stream_get_contents($pipes[1]);
    } finally {
        fclose($pipes[1]);
        $status = proc_close($process);
    }
    parityAssert($status === 0 && $json !== false, "Export from $script failed (exit $status)");
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function projectStoreCase(array $wire, StoreContext $context): array
{
    // Check the outer wire here. The PHP publisher accepts only the inner store with a trusted binding.
    if (count($wire) !== 3 || ($wire['schema_version'] ?? null) !== 1 || !array_key_exists('store', $wire)) {
        throw new InvalidArgumentException('Malformed public envelope fixture.');
    }
    if (($wire['state'] ?? null) === 'unavailable' && $wire['store'] === null) {
        return PublicStoreMetadata::unavailable();
    }
    if (($wire['state'] ?? null) !== 'available' || !is_array($wire['store'])) {
        throw new InvalidArgumentException('Invalid public envelope state.');
    }
    $ref = PublicStoreRef::fromString($wire['store']['store_id'] ?? null);
    return PublicStoreMetadata::fromPublication($context, $ref, $wire['store'])->project($ref->value);
}

$schemaCases = parityExport('rel-025-event-outbox.php', '--schema-cases');
$publicationCases = parityExport('plat-025-public-store-contract.php', '--text-cases');
$cases = $schemaCases;
array_push($cases['StorePublicEnvelope'], ...$publicationCases['StorePublicEnvelope']);
$money = $schemaCases['Money'][0][0];
[$public, $unavailable] = [$schemaCases['StorePublicEnvelope'][0][0], $schemaCases['StorePublicEnvelope'][1][0]];
$event = $schemaCases['EventEnvelope'][0][0];

foreach (['9007199254740991', '9007199254740992', '9007199254740994', '9223372036854775806'] as $magnitude) {
    foreach ([$magnitude, '-' . $magnitude] as $amount) {
        $cases['Money'][] = [array_replace($money, ['amount_minor' => $amount]), true];
    }
}
foreach (["\u{2212}1", "12\u{2003}", '1۱', false, []] as $amount) {
    $cases['Money'][] = [array_replace($money, ['amount_minor' => $amount]), false];
}
$cases['Money'][] = [array_diff_key($money, ['amount_minor' => true]), false];
$cases['Money'][] = [array_replace($money, ['currency_spec_version' => 2]), false];

foreach (['name' => 256, 'short_label' => 128, 'mark' => 32] as $field => $limit) {
    $examples = [['éTEL:123', false], ['💡tEl:123', false], ['é_TEL:123', true], ['💡1TEL:123', true]];
    foreach (['آ', '€', '💡'] as $symbol) {
        foreach ([-1, 0, 1] as $delta) {
            $examples[] = [str_repeat('x', $limit + $delta - strlen($symbol)) . $symbol, $delta <= 0];
        }
    }
    foreach ($examples as [$text, $valid]) {
        $wire = $public;
        if ($field === 'mark') {
            $wire['store']['logo']['mark'] = $text;
        } else {
            $wire['store'][$field] = $text;
        }
        $cases['StorePublicEnvelope'][] = [$wire, $valid];
    }
}
$upper = $public;
$upper['store']['theme']['accent'] = '#AABbCC';
$upper['store']['store_id'] = 'Opaque-demo';
$cases['StorePublicEnvelope'][] = [$upper, true];
$cases['StorePublicEnvelope'][] = [array_diff_key($unavailable, ['store' => true]), false];
$cases['StorePublicEnvelope'][] = [array_replace($unavailable, ['schema_version' => 2]), false];

foreach ([
    [['occurred_at' => '2000-02-29T23:59:59Z'], true],
    [['occurred_at' => '1900-02-29T23:59:59Z'], false],
    [['event_ref' => 'Event_A-1'], true],
    [['event_ref' => 'Event_A-۱'], false],
    [['payload' => array_replace($event['payload'], ['revision' => 2147483647])], true],
    [['payload' => array_replace($event['payload'], ['revision' => 2147483648])], false],
] as [$change, $valid]) {
    $cases['EventEnvelope'][] = [array_replace($event, $change), $valid];
}

$context = new StoreContext(ScopeRef::storeScoped('parity-tenant', 'parity-internal-store'));
foreach ($cases as $name => &$examples) {
    $unique = [];
    $outcomes = [];
    foreach ($examples as $index => [$value, $expected]) {
        $label = "$name sample $index";
        $key = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
        if (array_key_exists($key, $outcomes)) {
            parityAssert($outcomes[$key] === $expected, "$label contradicts another fixture");
            continue;
        }
        $outcomes[$key] = $expected;
        $unique[] = [$value, $expected];
        $value = json_decode($key, true, flags: JSON_THROW_ON_ERROR);
        try {
            $result = match ($name) {
                'Money' => Money::fromArray($value)->jsonSerialize(),
                'StorePublicEnvelope' => projectStoreCase($value, $context),
                'EventEnvelope' => EventEnvelope::fromArray($value)->jsonSerialize(),
            };
        } catch (InvalidArgumentException|OverflowException $error) {
            parityAssert(!$expected, "$label unexpectedly rejected: " . $error->getMessage());
            continue;
        }
        parityAssert($expected, "$label unexpectedly accepted");
        if ($name === 'StorePublicEnvelope' && $value['state'] === 'available') {
            $value['store']['theme']['accent'] = strtolower($value['store']['theme']['accent']);
        }
        parityAssert($result === $value, "$label changed canonical data");
    }
    $examples = $unique;
}
unset($examples);

$ref = PublicStoreRef::fromString($public['store']['store_id']);
$publication = PublicStoreMetadata::fromPublication($context, $ref, $public['store']);
$directory = new PublicStoreDirectory([['context' => $context, 'reference' => $ref, 'state' => 'active', 'metadata' => $publication]]);
parityAssert($directory->lookup($ref->value) === $public, 'An exact active match remains available');
foreach (['unknown', strtoupper($ref->value), $context->scope()->storeId, null, 123, "invalid\n"] as $miss) {
    parityAssert($directory->lookup($miss) === $unavailable && $publication->project($miss) === $unavailable, 'Unknown or mismatched reference projects neutral');
}
foreach (['draft', 'inactive', 'retired', 'unavailable'] as $state) {
    $directory = new PublicStoreDirectory([['context' => $context, 'reference' => $ref, 'state' => $state, 'metadata' => $publication]]);
    parityAssert($directory->lookup($ref->value) === $unavailable, "Publication state $state projects neutral");
}

if (($argv[1] ?? '') === '--export') {
    echo json_encode($cases, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
} else {
    printf("REL-026 PHP %s: %d Money, %d StorePublicEnvelope, %d EventEnvelope cases and 10 neutral lookups passed.\n",
        PHP_VERSION, count($cases['Money']), count($cases['StorePublicEnvelope']), count($cases['EventEnvelope']));
}
