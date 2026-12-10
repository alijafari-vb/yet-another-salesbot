<?php

declare(strict_types=1);

use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Scope\StoreContext;
use Faoxima\Core\Storefront\LegacyBrandPresentation;
use Faoxima\Core\Storefront\LegacyPublicBrandAdapter;
use Faoxima\Core\Storefront\PublicStoreMetadata;
use Faoxima\Core\Storefront\PublicStoreRef;
use Faoxima\Core\Storefront\StorePublicationBinding;

require (getenv('PLAT026_SOURCE_ROOT') ?: dirname(__DIR__, 2)) . '/src/bootstrap.php';

function same(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function approvedPayload(string $reference, string $locale, string $direction, string $name, ?string $label, string $mark, string $mode, string $accent): array
{
    return [
        'store_id' => $reference,
        'brand_revision' => 'brand-r1',
        'locale' => $locale,
        'direction' => $direction,
        'name' => $name,
        'short_label' => $label,
        'theme' => ['mode' => $mode, 'accent' => $accent],
        'logo' => ['kind' => 'initials', 'mark' => $mark],
        'support' => null,
    ];
}

function measure(callable $read): array
{
    for ($i = 0; $i < 2000; $i++) {
        $read();
    }
    $samples = [];
    for ($round = 0; $round < 7; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < 100000; $i++) {
            $read();
        }
        $samples[] = (hrtime(true) - $start) / 100000 / 1000;
    }
    sort($samples);
    return [$samples[3], $samples[0], $samples[6]];
}

$settingsA = [
    'brand_name' => ' فروشگاه آفتاب ', 'brand_title' => ' آفتاب ', 'brand_mark' => ' آ ',
    'brand_accent' => ' #336699 ', 'brand_mode' => ' light ', 'brand_force_dark' => 'off',
    'brand_logo_state' => 'initials',
];
$settingsB = [
    'brand_name' => 'Cloud Studio', 'brand_title' => '', 'brand_mark' => 'CS',
    'brand_accent' => '#AABbCC', 'brand_mode' => 'light', 'brand_force_dark' => '1',
    'brand_logo_state' => 'initials',
];
$directory = sys_get_temp_dir() . '/yasb-plat026-' . bin2hex(random_bytes(6));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Could not create synthetic asset directory.');
}
try {
    $tinyGif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);
    if (!is_string($tinyGif) || file_put_contents($directory . '/tiny.gif', $tinyGif) === false
        || file_put_contents($directory . '/default_logo.jpg', $tinyGif) === false) {
        throw new RuntimeException('Could not prepare synthetic legacy images.');
    }
    $legacyA = LegacyBrandPresentation::forApi($settingsA, $directory);
    $legacyB = LegacyBrandPresentation::forApi($settingsB, $directory);
    $imageBrand = LegacyBrandPresentation::forApi(['brand_logo' => 'tiny.gif'] + $settingsA, $directory);
    $defaultLogo = LegacyBrandPresentation::forApi(['brand_logo_state' => 'default'] + $settingsA, $directory);
    $fallbackText = LegacyBrandPresentation::forApi(['brand_logo_state' => 'initials'], $directory);
    $unapprovedColor = LegacyBrandPresentation::forApi(['brand_accent' => 'invalid-color'] + $settingsA, $directory);
    $invalidText = LegacyBrandPresentation::forApi(['brand_mark' => 'ناحیهTEL:123'] + $settingsA, $directory);
    $boundaryText = LegacyBrandPresentation::forApi([
        'brand_name' => str_repeat('آ', 128), 'brand_title' => str_repeat('آ', 64), 'brand_mark' => str_repeat('آ', 16),
    ] + $settingsA, $directory);
} finally {
    foreach (glob($directory . '/*') as $asset) {
        unlink($asset);
    }
    rmdir($directory);
}

$contextA = new StoreContext(ScopeRef::storeScoped('synthetic-private-tenant-a', 'synthetic-private-local'));
$contextB = new StoreContext(ScopeRef::storeScoped('synthetic-private-tenant-b', 'synthetic-private-local'));
$sibling = new StoreContext(ScopeRef::storeScoped('synthetic-private-tenant-a', 'synthetic-private-sibling'));
$refA = PublicStoreRef::fromString('public-sun');
$refB = PublicStoreRef::fromString('public-cloud');
// These are approved values supplied independently of the legacy read above.
$storeA = approvedPayload('public-sun', 'fa', 'rtl', 'فروشگاه آفتاب', 'آفتاب', 'آ', 'light', '#336699');
$storeB = approvedPayload('public-cloud', 'en', 'ltr', 'Cloud Studio', null, 'CS', 'dark', '#aabbcc');
$metadataA = PublicStoreMetadata::fromPublication($contextA, $refA, $storeA);
$metadataB = PublicStoreMetadata::fromPublication($contextB, $refB, $storeB);
$bindingA = StorePublicationBinding::fromTrustedPublication($contextA, $refA, 'binding-r1', 'brand-r1', 'active', $metadataA);
$bindingB = StorePublicationBinding::fromTrustedPublication($contextB, $refB, 'binding-r1', 'brand-r1', 'active', $metadataB);
$apiInfo = $legacyA + [
    'is_admin' => true, 'session_token' => 'synthetic-private-session', 'tenant_id' => $contextA->scope()->tenantId,
    'customer_id' => 'synthetic-private-customer', 'support' => 'https://fixture.invalid/contact',
    'store_id' => 'untrusted-store', 'binding_revision' => 'untrusted-binding', 'brand_revision' => 'untrusted-revision',
    'locale' => 'ar', 'direction' => 'ltr',
];
$readA = static fn (mixed $display): array => LegacyPublicBrandAdapter::project(
    $display, $bindingA, $contextA, 'public-sun', 'binding-r1', 'brand-r1',
);
$readB = static fn (mixed $display): array => LegacyPublicBrandAdapter::project(
    $display, $bindingB, $contextB, 'public-cloud', 'binding-r1', 'brand-r1',
);
$expectedA = ['schema_version' => 1, 'state' => 'available', 'store' => $storeA];
$expectedB = ['schema_version' => 1, 'state' => 'available', 'store' => $storeB];
$neutralJson = '{"schema_version":1,"state":"unavailable","store":null}';
$neutral = json_decode($neutralJson, true, flags: JSON_THROW_ON_ERROR);

$availableA = $readA($apiInfo);
$availableB = $readB($legacyB);
$unavailable = $readA($imageBrand);
same($availableA, $expectedA, 'Exact Persian public projection from an actual API-style payload');
same($availableB, $expectedB, 'Exact English public projection including null short label');
same(json_encode($unavailable, JSON_THROW_ON_ERROR), $neutralJson, 'Exact neutral envelope for an unsupported image');
if (($argv[1] ?? '') === '--fixture') {
    echo json_encode(['StorePublicEnvelope' => [[$availableA, true], [$availableB, true], [$unavailable, true]]],
        JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit;
}
if (($argv[1] ?? '') === '--benchmark') {
    printf("Verified legacy publication median %.3f µs (%.3f–%.3f)\n", ...measure(static fn () => $readA($apiInfo)));
    printf("Unsupported image median %.3f µs (%.3f–%.3f)\n", ...measure(static fn () => $readA($imageBrand)));
    printf("Stale revision median %.3f µs (%.3f–%.3f)\n", ...measure(static fn () => LegacyPublicBrandAdapter::project(
        $apiInfo, $bindingA, $contextA, 'public-sun', 'binding-r1', 'brand-expired',
    )));
    exit;
}

same($legacyA, [
    'name' => 'فروشگاه آفتاب', 'mark' => 'آ', 'title' => 'آفتاب', 'logo_url' => '', 'avatar_state' => 'initials',
    'is_default_logo' => false, 'has_custom_logo' => false, 'accent' => '#336699', 'mode' => 'light',
], 'Legacy API shape and normalization remain intact');
same([$legacyB['title'], $legacyB['mode'], $legacyB['accent']], ['', 'dark', '#aabbcc'], 'Legacy force-dark and empty title remain intact');
same([$imageBrand['avatar_state'], $defaultLogo['avatar_state']], ['custom', 'default'], 'Actual API reports both unsupported logo states');
same([str_starts_with($imageBrand['logo_url'], 'data:image/gif;'), str_starts_with($defaultLogo['logo_url'], 'data:image/gif;')],
    [true, true], 'Existing API still reads both synthetic image payloads');
same([$fallbackText['name'], $fallbackText['mark'], $fallbackText['accent'], $fallbackText['avatar_state']],
    ['faoxima', 'M', '#7c5cff', 'initials'], 'Legacy normalizer falls back even without approved fields');
same(str_contains(json_encode($availableA, JSON_THROW_ON_ERROR), 'synthetic-private'), false, 'No private input data in visible output');
same(json_encode($bindingA, JSON_THROW_ON_ERROR), '{}', 'Binding does not serialize its internal data to JSON');
same($readA($legacyB), $neutral, 'An unrelated legacy brand cannot use another store binding');
same($readB($legacyA), $neutral, 'The same applies in the other direction');
same(LegacyPublicBrandAdapter::project($apiInfo, $bindingA, new StoreContext($contextA->scope()), 'public-sun', 'binding-r1', 'brand-r1'),
    $expectedA, 'An equivalent explicitly supplied scope resolves the approved brand');

foreach ([
    [$legacyA, null, $contextA, 'public-sun', 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, null, 'public-sun', 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $contextB, 'public-sun', 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $sibling, 'public-sun', 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, $refB->value, 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, 'PUBLIC-SUN', 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, 'unknown', 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, $legacyA['name'], 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, $contextA->scope()->storeId, 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, false, 'binding-r1', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, 'public-sun', 'binding-r0', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, 'public-sun', 'binding-r1', 'brand-r0'],
    [$legacyA, $bindingA, $contextA, 'public-sun', '', 'brand-r1'],
    [$legacyA, $bindingA, $contextA, 'public-sun', 'binding-r1', 1],
] as $input) {
    same(json_encode(LegacyPublicBrandAdapter::project(...$input), JSON_THROW_ON_ERROR), $neutralJson,
        'Missing, foreign, invalid or stale read evidence is indistinguishable from unknown');
}
foreach (['draft', 'inactive', 'retired', 'unavailable', 'unknown', 'active'] as $state) {
    $binding = StorePublicationBinding::fromTrustedPublication($contextA, $refA, 'binding-r1', 'brand-r1', $state,
        $state === 'active' ? null : $metadataA);
    same(LegacyPublicBrandAdapter::project($apiInfo, $binding, $contextA, 'public-sun', 'binding-r1', 'brand-r1'), $neutral,
        'Nonpublished state or missing publication evidence: ' . $state);
}
foreach ([
    [false, 'brand-r1', 'active', $metadataA],
    [str_repeat('b', 129), 'brand-r1', 'active', $metadataA],
    ['binding-r1', [], 'active', $metadataA],
    ['binding-r1', 'brand-r2', 'active', $metadataA],
    ['binding-r1', 'brand-r1', 'unknown', $metadataA],
    ['binding-r1', 'brand-r1', 'active', $metadataB],
] as $input) {
    same(StorePublicationBinding::fromTrustedPublication($contextA, $refA, ...$input), null, 'Malformed or conflicting trusted binding');
}
$metadataAlias = PublicStoreMetadata::fromPublication($contextA, $refB, ['store_id' => $refB->value] + $storeA);
same(StorePublicationBinding::fromTrustedPublication($contextA, $refA, 'binding-r1', 'brand-r1', 'active', $metadataAlias),
    null, 'Approved record for a different reference in the same store is rejected');
same(StorePublicationBinding::fromTrustedPublication($contextA, PublicStoreRef::fromString($contextA->scope()->tenantId),
    'binding-r1', 'brand-r1', 'inactive', null), null, 'An internal ID cannot be the public reference even when inactive');

foreach ([null, 'unstructured', [], $fallbackText, $defaultLogo, $imageBrand, $invalidText, $unapprovedColor] as $other) {
    same($readA($other), $neutral, 'Incompatible or unapproved legacy view is neutral');
}
foreach (array_keys($legacyA) as $field) {
    $incomplete = $legacyA;
    unset($incomplete[$field]);
    same($readA($incomplete), $neutral, 'Missing legacy API evidence: ' . $field);
}
foreach ([
    ['name' => 'فروشگاه آفتاب '], ['name' => '<b>فروشگاه آفتاب</b>'], ['name' => str_repeat('آ', 129)],
    ['title' => null], ['mark' => 'https://fixture.invalid/'], ['mode' => 1], ['accent' => '#000000'],
    ['avatar_state' => 'custom'], ['logo_url' => $imageBrand['logo_url']], ['is_default_logo' => 0], ['has_custom_logo' => true],
] as $overrides) {
    same($readA($overrides + $legacyA), $neutral, 'Mixed, noncanonical or inconsistent display data fails closed');
}

$boundaryBrand = approvedPayload('public-sun', 'fa', 'rtl', str_repeat('آ', 128), str_repeat('آ', 64), str_repeat('آ', 16), 'light', '#336699');
$boundaryMetadata = PublicStoreMetadata::fromPublication($contextA, $refA, $boundaryBrand);
$boundaryBinding = StorePublicationBinding::fromTrustedPublication($contextA, $refA, 'binding-r1', 'brand-r1', 'active', $boundaryMetadata);
same(LegacyPublicBrandAdapter::project($boundaryText, $boundaryBinding, $contextA, 'public-sun', 'binding-r1', 'brand-r1')['store'],
    $boundaryBrand, 'Approved fields at the UTF-8 byte limit keep their exact values');
foreach (['name', 'title', 'mark'] as $field) {
    $oversize = [$field => $boundaryText[$field] . 'X'] + $boundaryText;
    same(LegacyPublicBrandAdapter::project($oversize, $boundaryBinding, $contextA, 'public-sun', 'binding-r1', 'brand-r1'),
        $neutral, 'One byte over the approved field limit: ' . $field);
}

$nextBrandRevision = 'brand-r2';
$updatedMetadata = PublicStoreMetadata::fromPublication($contextA, $refA, ['brand_revision' => $nextBrandRevision] + $storeA);
$updated = StorePublicationBinding::fromTrustedPublication($contextA, $refA, 'binding-r2', $nextBrandRevision, 'active', $updatedMetadata);
same(LegacyPublicBrandAdapter::project($legacyA, $updated, $contextA, 'public-sun', 'binding-r2', $nextBrandRevision)['store']['brand_revision'],
    $nextBrandRevision, 'A newly approved generation can publish identical display content');
same(LegacyPublicBrandAdapter::project($legacyA, $updated, $contextA, 'public-sun', 'binding-r1', 'brand-r1'),
    $neutral, 'Old read stays neutral even when display content is identical');
same($readA($legacyA), $expectedA, 'Old generation is immutable');
echo "PLAT-026 explicit legacy brand publication, neutral outcomes, and v1 fixture passed.\n";
