<?php

declare(strict_types=1);

use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Scope\StoreContext;
use Faoxima\Core\Storefront\PublicStoreDirectory;
use Faoxima\Core\Storefront\PublicStoreMetadata;
use Faoxima\Core\Storefront\PublicStoreRef;
use Faoxima\Core\Storefront\StorePublicSnapshot;

require (getenv('PLAT025_SOURCE_ROOT') ?: dirname(__DIR__, 2)) . '/src/bootstrap.php';

function same(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function rejects(callable $attempt, string $test): void
{
    try {
        $attempt();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Expected an invalid argument: ' . $test);
}

function publication(StoreContext $context, PublicStoreRef $reference, string $state, ?PublicStoreMetadata $metadata): array
{
    return compact('context', 'reference', 'state', 'metadata');
}

function measure(callable $operation, int $iterations): array
{
    $samples = [];
    for ($round = 0; $round < 7; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            $operation();
        }
        $samples[] = (hrtime(true) - $start) / $iterations / 1000;
    }
    sort($samples);
    return [$samples[3], $samples[0], $samples[6]];
}

$availableJson = '{"schema_version":1,"state":"available","store":{"store_id":"opaque-demo","brand_revision":"r1","locale":"fa","direction":"rtl","name":"Demo","short_label":null,"theme":{"mode":"light","accent":"#336699"},"logo":{"kind":"initials","mark":"D"},"support":null}}';
$neutralJson = '{"schema_version":1,"state":"unavailable","store":null}';
$wire = json_decode($availableJson, true, flags: JSON_THROW_ON_ERROR);
$neutral = json_decode($neutralJson, true, flags: JSON_THROW_ON_ERROR);
$brand = $wire['store'];

$textCases = [];
foreach (['name' => 256, 'short_label' => 128, 'logo.mark' => 32] as $field => $limit) {
    $exactBytes = str_repeat('آ', intdiv($limit, 2));
    $examples = [
        ['persian-adjacent-scheme', 'ناحیهTEL:123', false],
        ['ascii-letter-adjacent', 'ATel:123', true],
        ['ascii-digit-adjacent', '1tEl:123', true],
        ['ascii-underscore-adjacent', '_TEL:123', true],
        ['mixed-case-scheme', '(mAiLtO:demo)', false],
        ['non-ascii-case-lookalike', 'httpſ:demo', true],
        ['persian-text', 'فروشگاه نمونه', true],
        ['english-text', 'Demo & Co.', true],
        ['html', '<b>Demo</b>', false],
        ['explicit-url', 'HTTPS://fixture.invalid', false],
        ['protocol-relative-url', '//fixture.invalid', false],
        ['control-character', "Demo\u{0085}", false],
        ['unicode-separators-only', " \u{2003}", false],
        ['below-utf8-limit', substr($exactBytes, 2) . 'x', true],
        ['exact-utf8-limit', $exactBytes, true],
        ['above-utf8-limit', $exactBytes . 'x', false],
    ];
    foreach ($examples as [$case, $value, $expected]) {
        $sample = $wire;
        if ($field === 'logo.mark') {
            $sample['store']['logo']['mark'] = $value;
        } else {
            $sample['store'][$field] = $value;
        }
        $textCases[$field . '/' . $case] = [$sample, $expected];
    }
}

if (($argv[1] ?? '') === '--text-cases') {
    echo json_encode(['StorePublicEnvelope' => array_values($textCases)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit;
}

if (($argv[1] ?? '') === '--benchmark') {
    foreach ([16, 1024] as $size) {
        $records = [];
        for ($i = 0; $i < $size; $i++) {
            $context = new StoreContext(ScopeRef::storeScoped('fixture-tenant-' . $i, 'fixture-local'));
            $ref = PublicStoreRef::fromString('public-' . $i);
            $metadata = PublicStoreMetadata::fromPublication($context, $ref, ['store_id' => $ref->value] + $brand);
            $records[] = publication($context, $ref, 'active', $metadata);
        }
        $directory = new PublicStoreDirectory($records);
        $reference = 'public-' . ($size - 1);
        for ($i = 0; $i < 2000; $i++) {
            $directory->lookup($reference);
            $directory->lookup('unknown');
        }
        printf("%d records, construction median %.3f µs (%.3f–%.3f)\n", $size,
            ...measure(static fn () => new PublicStoreDirectory($records), 100));
        printf("%d records, hit median %.3f µs (%.3f–%.3f)\n", $size,
            ...measure(static fn () => $directory->lookup($reference), 100000));
        printf("%d records, miss median %.3f µs (%.3f–%.3f)\n", $size,
            ...measure(static fn () => $directory->lookup('unknown'), 100000));
    }
    exit;
}

$contextA = new StoreContext(ScopeRef::storeScoped('synthetic-tenant-alpha', 'synthetic-local-01'));
$contextB = new StoreContext(ScopeRef::storeScoped('synthetic-tenant-beta', 'synthetic-local-01'));
$sibling = new StoreContext(ScopeRef::storeScoped('synthetic-tenant-alpha', 'synthetic-local-02'));
$sameContext = new StoreContext(ScopeRef::fromArray($contextA->scope()->toArray()));
same($contextA->equals($sameContext), true, 'By-value scope equality');
same([$contextA->equals($contextB), $contextA->equals($sibling)], [false, false], 'Both tenant and store are exact scope identifiers');
rejects(static fn () => new StoreContext(ScopeRef::tenantWide('synthetic-tenant-alpha')), 'tenant-wide context');

$refA = PublicStoreRef::fromString('opaque-demo');
$refB = PublicStoreRef::fromString('opaque-other');
$refSibling = PublicStoreRef::fromString('opaque-sibling');
$metadataA = PublicStoreMetadata::fromPublication($contextA, $refA, array_reverse($brand, true));
$metadataB = PublicStoreMetadata::fromPublication($contextB, $refB, [
    'store_id' => $refB->value, 'locale' => 'en', 'direction' => 'ltr', 'name' => 'Other brand', 'short_label' => 'Other',
    'theme' => ['mode' => 'dark', 'accent' => '#AABbCC'],
] + $brand);
$metadataSibling = PublicStoreMetadata::fromPublication($sibling, $refSibling, ['store_id' => $refSibling->value, 'name' => 'Sibling'] + $brand);
$snapshot = new StorePublicSnapshot($contextA->scope(), $brand);
$legacyDisplay = $snapshot->project($contextA->scope());
unset($legacyDisplay['schema_version']);
same($metadataA->project($refA->value)['store'], $legacyDisplay, 'Historical brand projection parity');
same(json_encode($metadataA->project($refA->value), JSON_THROW_ON_ERROR), $availableJson, 'Exact ARCHITECTURE-001 positive JSON');
same($metadataA->matchesBinding($sameContext, PublicStoreRef::fromString('opaque-demo')), true, 'Exact binding accepts equivalent values');
same($metadataA->matchesBinding($contextB, $refA), false, 'Another tenant sharing the local store ID fails binding');
same($metadataA->matchesBinding($sibling, $refA), false, 'Another store in the same tenant fails binding');
same($metadataA->matchesBinding($contextA, $refB), false, 'Another public reference fails binding');

$records = [
    publication($sameContext, $refA, 'active', $metadataA),
    publication($contextB, $refB, 'active', $metadataB),
    publication($sibling, $refSibling, 'active', $metadataSibling),
];
$lifecycle = ['draft', 'inactive', 'retired', 'unavailable'];
foreach ($lifecycle as $state) {
    $reference = PublicStoreRef::fromString('fixture-state-' . $state);
    $metadata = PublicStoreMetadata::fromPublication($contextA, $reference, [
        'store_id' => $reference->value, 'name' => 'synthetic-state-only-' . $state,
    ] + $brand);
    $records[] = publication($contextA, $reference, $state, $state === 'unavailable' ? null : $metadata);
}
$directory = new PublicStoreDirectory($records);
same($directory->lookup('opaque-demo'), $wire, 'Canonical positive lookup');
same($directory->lookup('opaque-other')['store']['theme'], ['mode' => 'dark', 'accent' => '#aabbcc'], 'Independent English store and canonical accent');
same($directory->lookup('opaque-sibling')['store']['name'], 'Sibling', 'Independent store of the same tenant');
same(json_encode($directory->lookup('opaque-demo'), JSON_THROW_ON_ERROR), $availableJson, 'Directory emits exact interoperable JSON');

foreach ([...array_map(static fn (string $state): string => 'fixture-state-' . $state, $lifecycle),
    'unknown', 'Demo', 'synthetic-local-01', 'synthetic-tenant-alpha', 'Opaque-Demo', 'opaque-demo ', '', '۰', null, [], 0, true, $refA,
] as $missing) {
    same(json_encode($directory->lookup($missing), JSON_THROW_ON_ERROR), $neutralJson, 'Neutral outcome across all unavailable inputs');
    same($metadataA->project($missing), $neutral, 'An available projection also requires an exact expected reference string');
}
same((new PublicStoreDirectory([]))->lookup($refA->value), $neutral, 'Empty directory gets no default');
same(PublicStoreMetadata::unavailable(), $neutral, 'Exact ARCHITECTURE-001 neutral JSON shape');

foreach ([null, '', ' opaque-demo', 'opaque-demo' . "\n", 'مغازه', '/shop', 'a.b', 'a%20b', str_repeat('r', 129), [], 1, true] as $invalid) {
    rejects(static fn () => PublicStoreRef::fromString($invalid), 'logical reference syntax or native type');
}
same(PublicStoreRef::fromString('-')->value, '-', 'One-byte reference boundary');
same(strlen(PublicStoreRef::fromString(str_repeat('R', 128))->value), 128, '128-byte reference boundary');

$numericRecords = [];
foreach (['007', '7', 'Same', 'same'] as $value) {
    $reference = PublicStoreRef::fromString($value);
    $metadata = PublicStoreMetadata::fromPublication($contextA, $reference, ['store_id' => $value] + $brand);
    $numericRecords[] = publication($contextA, $reference, 'active', $metadata);
}
$numericDirectory = new PublicStoreDirectory($numericRecords);
foreach (['007', '7', 'Same', 'same'] as $value) {
    same($numericDirectory->lookup($value)['store']['store_id'], $value, 'Opaque tokens remain byte-exact and non-coercing');
}
same($numericDirectory->lookup(7), $neutral, 'No conversion from an integer lookup');

foreach ([
    ['store_id' => $refB->value], ['store_id' => 17], ['brand_revision' => 1], ['brand_revision' => 'r/2'],
    ['locale' => 'fr'], ['direction' => 'ltr'], ['theme' => null], ['theme' => ['mode' => 'light']],
    ['theme' => ['mode' => 'auto', 'accent' => '#336699']], ['theme' => ['mode' => 'light', 'accent' => '#fff']],
    ['theme' => $brand['theme'] + ['url' => 'https://store.invalid']], ['logo' => ['kind' => 'url', 'mark' => 'D']],
    ['logo' => (object) $brand['logo']], ['logo' => $brand['logo'] + ['path' => 'local.png']],
    ['support' => ['url' => 'https://store.invalid']], ['support' => false], ['short_label' => str_repeat('x', 129)],
    ['name' => str_repeat('ی', 129)], ['name' => "\xFF"], ['name' => "\u{00a0} "], ['name' => "Broken\nrecord"],
    ['name' => '<b>Brand</b>'], ['name' => 'See https://store.invalid'], ['short_label' => '//store.invalid'],
    ['logo' => ['kind' => 'initials', 'mark' => 'data:brand']], ['logo' => ['kind' => 'initials', 'mark' => str_repeat('A', 33)]],
    ['tenant_id' => 'synthetic-private-tenant'], ['session_token' => 'synthetic-private-session'], ['customer_id' => 'synthetic-private-customer'],
] as $overrides) {
    rejects(static fn () => PublicStoreMetadata::fromPublication($contextA, $refA, $overrides + $brand), 'allowlist or display validation');
}
foreach ($textCases as $label => [$sample, $expected]) {
    $publish = static fn () => PublicStoreMetadata::fromPublication($contextA, $refA, $sample['store']);
    if ($expected) {
        same($publish()->project($refA->value), $sample, $label . ' preserves public text');
    } else {
        rejects($publish, $label);
    }
}
foreach (array_keys($brand) as $field) {
    $incomplete = $brand;
    unset($incomplete[$field]);
    rejects(static fn () => PublicStoreMetadata::fromPublication($contextA, $refA, $incomplete), 'required store field ' . $field);
}
foreach ([$contextA->scope()->storeId, $contextA->scope()->tenantId] as $internal) {
    $reference = PublicStoreRef::fromString($internal);
    rejects(static fn () => PublicStoreMetadata::fromPublication($contextA, $reference, ['store_id' => $internal] + $brand),
        'public reference equals a private identity');
    rejects(static fn () => new PublicStoreDirectory([publication($contextA, $reference, 'retired', null)]),
        'retired reference still cannot equal a private identity');
}
$maxName = str_repeat('ی', 128);
$boundary = PublicStoreMetadata::fromPublication($contextA, $refA, [
    'brand_revision' => str_repeat('r', 128), 'name' => $maxName, 'short_label' => str_repeat('A', 128),
    'logo' => ['kind' => 'initials', 'mark' => str_repeat('A', 32)],
] + $brand);
same($boundary->project($refA->value)['store']['name'], $maxName, 'A UTF-8 name exactly at the byte limit');

foreach ([
    ['arbitrary-key' => $records[0]],
    [null],
    [array_diff_key($records[0], ['metadata' => null])],
    [$records[0] + ['origin' => 'other']],
    [publication($contextA, $refA, 'active', null)],
    [publication($contextA, $refA, 'unknown', $metadataA)],
    [publication($contextB, $refA, 'active', $metadataA)],
    [publication($sibling, $refA, 'inactive', $metadataA)],
    [publication($contextA, $refB, 'draft', $metadataA)],
    [$records[0], $records[0]],
    [publication($contextB, $refA, 'retired', null), $records[0]],
    [publication($contextB, $refA, 'retired', null), publication($sibling, $refA, 'draft', null)],
] as $invalid) {
    rejects(static fn () => new PublicStoreDirectory($invalid), 'malformed publication, mismatched binding or duplicate reference');
}

$revision = 'r2';
$themeAccent = '#445566';
$next = ['brand_revision' => &$revision, 'name' => 'Demo renewed', 'theme' => ['mode' => 'light', 'accent' => &$themeAccent]] + $brand;
$nextMetadata = PublicStoreMetadata::fromPublication($contextA, $refA, $next);
$nextDirectory = new PublicStoreDirectory([publication($contextA, $refA, 'active', $nextMetadata)]);
$revision = 'r-mutated';
$themeAccent = '#554433';
$read = $nextDirectory->lookup($refA->value);
$read['store']['theme']['accent'] = '#000000';
$read['store']['name'] = 'client mutation';
same($nextDirectory->lookup($refA->value)['store'], [
    'store_id' => 'opaque-demo', 'brand_revision' => 'r2', 'locale' => 'fa', 'direction' => 'rtl', 'name' => 'Demo renewed',
    'short_label' => null, 'theme' => ['mode' => 'light', 'accent' => '#445566'], 'logo' => ['kind' => 'initials', 'mark' => 'D'], 'support' => null,
], 'Publication is unchanged after mutation of aliased input and output arrays');
same($directory->lookup($refA->value), $wire, 'Old publication remains immutable after a new revision');
same((new PublicStoreDirectory([publication($contextA, $refA, 'retired', $metadataA)]))->lookup($refA->value),
    $neutral, 'A retired generation clears a previously active result');
same(json_encode([$contextA, $metadataA, $directory], JSON_THROW_ON_ERROR), '[{},{},{}]', 'Internal objects have no implicit public JSON');
echo "PLAT-025 public store contract, lifecycle, scope, and immutability passed.\n";
