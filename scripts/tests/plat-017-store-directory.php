<?php

declare(strict_types=1);

use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Storefront\StoreBindingFixture;
use Faoxima\Core\Storefront\StoreDirectoryFixture;
use Faoxima\Core\Storefront\StoreDirectoryPreview;
use Faoxima\Core\Storefront\StorefrontCatalogSnapshot;
use Faoxima\Core\Storefront\StorePublicSnapshot;

require_once (getenv('PLAT017_SOURCE_ROOT') ?: dirname(__DIR__, 2)) . '/src/bootstrap.php';

function expectSame(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test);
    }
}

function expectRejection(string $class, callable $call): void
{
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof $class) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("Expected $class.");
}

function bindingInput(string $key, ScopeRef $scope, array $overrides = []): array
{
    return $overrides + [
        'entry' => "sample-$key", 'reference' => "store-fixture-$key", 'scope' => $scope,
        'binding_revision' => 'binding-r1', 'brand_revision' => 'brand-r1',
        'catalog_revision' => 'catalog-r1', 'state' => 'active',
    ];
}

function record(array $input, array $brand = [], array $catalog = []): array
{
    $binding = StoreBindingFixture::fromArray($input);
    $scope = $binding->scope;
    $offers = $catalog['offers'] ?? [
        ['Jade Starter', 'Light use', 'A small bundle for a short visit.', 'Fern interval', 'One bundle'],
        ['Jade Trail', 'Regular use', 'A balanced option for an extended visit.', 'Grove interval', 'Two bundles'],
        ['Jade Canopy', 'Extended use', 'A larger bundle with a different example term.', 'Canopy interval', 'Three bundles'],
    ];
    $snapshot = $binding->state === 'unavailable' ? null : new StoreDirectoryPreview(
        $scope,
        new StorePublicSnapshot($scope, $brand + [
            'store_id' => $binding->reference, 'brand_revision' => $binding->brandRevision,
            'locale' => 'en', 'name' => 'Jade Store', 'short_label' => 'Jade',
            'theme' => ['mode' => 'light', 'accent' => '#397456'], 'logo' => ['kind' => 'initials', 'mark' => 'J'],
        ]),
        new StorefrontCatalogSnapshot($scope, [
            'title' => $catalog['title'] ?? 'Sample plans',
            'intro' => $catalog['intro'] ?? 'Three invented plans for the English storefront example.',
            'offers' => array_map(
                static fn (int $index, array $offer): array => [
                    'scope' => $scope, 'local_id' => 'sku-' . ($index + 1),
                    'name' => $offer[0], 'label' => $offer[1], 'description' => $offer[2],
                    'term' => $offer[3], 'allowance' => $offer[4],
                ],
                array_keys($offers),
                $offers,
            ),
        ]),
        $binding->catalogRevision,
    );
    return ['binding' => $binding, 'preview' => $snapshot];
}

function selectBinding(StoreDirectoryFixture $directory, StoreBindingFixture $binding): ?array
{
    return $directory->select($binding->entry, $binding->reference, $binding->bindingRevision);
}

$scopeA = ScopeRef::storeScoped('tenant-fixture-a', 'store-local-01');
$scopeB = ScopeRef::storeScoped('tenant-fixture-b', 'store-local-01');
$inputA = bindingInput('amber', $scopeA);
$inputB = bindingInput('jade', $scopeB);
$brandA = [
    'locale' => 'fa', 'name' => 'فروشگاه کهربا', 'short_label' => 'کهربا',
    'theme' => ['mode' => 'dark', 'accent' => '#d49b58'], 'logo' => ['kind' => 'initials', 'mark' => 'ک'],
];
$catalogA = [
    'title' => 'طرح‌های نمونه', 'intro' => 'سه طرح نمایشی با جزئیات ساختگی برای نمونهٔ فارسی.',
    'offers' => [
        ['آغاز کهربا', 'سبک', 'برای یک مسیر کوتاه در نمونهٔ فروشگاه.', 'دورهٔ آفتاب', 'یک پیمانه'],
        ['گام کهربا', 'منظم', 'برای نمایش یک انتخاب با جزئیات بیشتر.', 'دورهٔ سپیده', 'دو پیمانه'],
        ['گسترهٔ کهربا', 'گسترده', 'برای نمایش طرحی با نام و سهمیهٔ متفاوت.', 'دورهٔ افق', 'سه پیمانه'],
    ],
];
$amber = record($inputA, $brandA, $catalogA);
$jade = record($inputB);
$draft = record(bindingInput('draft', ScopeRef::storeScoped($scopeA->tenantId, 'store-local-02'), ['state' => 'draft']),
    ['name' => 'Unpublished fixture']);
$unavailable = record(bindingInput('unavailable', ScopeRef::storeScoped($scopeA->tenantId, 'store-local-03'), ['state' => 'unavailable']));
$updatedInput = ['binding_revision' => 'binding-r2', 'brand_revision' => 'brand-r2', 'catalog_revision' => 'catalog-r2'] + $inputA;
$updatedCatalog = $catalogA;
$updatedCatalog['offers'][1] = ['سپیدهٔ کهربا', 'به‌روز', 'نسخهٔ تازهٔ این طرح نمونه.', 'دورهٔ نو', 'چهار پیمانه'];
$updatedAmber = record($updatedInput, ['name' => 'فروشگاه کهربای تازه', 'short_label' => 'کهربای تازه'] + $brandA, $updatedCatalog);
$initial = new StoreDirectoryFixture([$amber, $jade, $draft, $unavailable]);
$updated = new StoreDirectoryFixture([$updatedAmber, $jade, $draft, $unavailable]);

if (($argv[1] ?? '') === '--emit-preview') {
    $models = [
        'amber' => selectBinding($initial, $amber['binding']),
        'jade' => selectBinding($initial, $jade['binding']),
        'amber-updated' => selectBinding($updated, $updatedAmber['binding']),
        'draft' => selectBinding($initial, $draft['binding']),
        'unknown' => $initial->select($inputA['entry'], 'unlisted-reference', $inputA['binding_revision']),
        'unavailable' => selectBinding($initial, $unavailable['binding']),
        'stale' => selectBinding($updated, $amber['binding']),
    ];
    echo json_encode($models, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

if (($argv[1] ?? '') === '--benchmark') {
    $records = [$amber, $jade, $draft, $unavailable];
    for ($i = count($records); $i < 1024; $i++) {
        $records[] = record(bindingInput("bench-$i", ScopeRef::storeScoped("tenant-bench-$i", 'store-local-01')));
    }
    foreach ([[$initial, array_slice($records, 0, 4)], [new StoreDirectoryFixture($records), $records]] as [$directory, $probes]) {
        $size = count($probes);
        $lookup = static function (int $index) use ($directory, $probes, $size, $jade, $draft): void {
            selectBinding($directory, $probes[$index % $size]['binding']);
            selectBinding($directory, $jade['binding']);
            selectBinding($directory, $draft['binding']);
            $directory->select('missing', 'unlisted', 'binding-r1');
        };
        for ($i = 0; $i < 1000; $i++) {
            $lookup($i);
        }
        $times = [];
        for ($round = 0; $round < 7; $round++) {
            $start = hrtime(true);
            for ($i = 0; $i < 10000; $i++) {
                $lookup($i);
            }
            $times[] = (hrtime(true) - $start) / 40000 / 1000;
        }
        sort($times);
        printf("%d entries: median %.3f µs/lookup (%.3f–%.3f)\n", $size, $times[3], $times[0], $times[6]);
    }
    exit;
}

$oldView = selectBinding($initial, $amber['binding']);
$newView = selectBinding($updated, $updatedAmber['binding']);
expectSame($scopeA->storeId, $scopeB->storeId, 'The fixture needs overlapping local store IDs.');
expectSame('Jade Trail', selectBinding($initial, $jade['binding'])['catalog']['offers'][1]['name'], 'Jade keeps its own second offer.');
expectSame($oldView['store']['store_id'], $newView['store']['store_id'], 'The public reference stays stable across generations.');
expectSame('brand-r1', $oldView['store']['brand_revision'], 'Original brand revision remains valid in the original generation.');
expectSame('brand-r2', $newView['store']['brand_revision'], 'The updated generation supplies the new brand.');
expectSame('سپیدهٔ کهربا', $newView['catalog']['offers'][1]['name'], 'A changed catalog revision supplies the new display row.');
expectSame(['store', 'catalog'], array_keys($newView), 'Internal binding state and revisions are not part of the projection.');
$modified = $newView;
$modified['store']['name'] = 'Changed by caller';
expectSame($newView, selectBinding($updated, $updatedAmber['binding']), 'A returned projection cannot mutate its directory.');
$publicationOnly = [
    'binding' => StoreBindingFixture::fromArray(['binding_revision' => $inputA['binding_revision']] + $updatedInput),
    'preview' => $updatedAmber['preview'],
];
expectSame($newView, selectBinding(new StoreDirectoryFixture([$publicationOnly]), $amber['binding']),
    'A fixture can independently change snapshot revisions while keeping the binding revision.');

foreach ([$draft, $unavailable, $amber] as $entry) {
    expectSame(null, selectBinding($updated, $entry['binding']), 'Draft, unavailable and stale selections are neutral.');
}
foreach ([
    ['missing', $inputA['reference'], 'binding-r1'], [$inputA['entry']], [$inputA['entry'], $inputA['reference']],
    [$inputA['entry'], '', 'binding-r1'], [$inputA['entry'], 'unlisted', 'binding-r1'],
    [$inputA['entry'], $inputB['reference'], 'binding-r1'], [$inputB['entry'], $inputA['reference'], 'binding-r1'],
    [strtoupper($inputA['entry']), $inputA['reference'], 'binding-r1'],
    [$inputA['entry'], strtoupper($inputA['reference']), 'binding-r1'], [$inputA['entry'], 123, 'binding-r1'],
    [$inputA['entry'], $inputA['reference'], null], [$inputA['entry'], $inputA['reference'], 'binding-r2'],
] as $selection) {
    expectSame(null, $initial->select(...$selection), 'An invalid or incomplete selection cannot fall back.');
}

foreach ([
    ['reference' => null], ['reference' => 'not a reference'], ['reference' => $scopeA->storeId],
    ['reference' => $scopeA->tenantId], ['entry' => 'https://example.test'], ['binding_revision' => 1],
    ['brand_revision' => ''], ['catalog_revision' => ''], ['state' => 'unknown'],
    ['scope' => ScopeRef::tenantWide($scopeA->tenantId)], ['extra' => 'unknown'],
] as $invalid) {
    expectRejection(InvalidArgumentException::class, fn () => StoreBindingFixture::fromArray($invalid + $inputA));
}
$missingReference = $inputA;
unset($missingReference['reference']);
expectRejection(InvalidArgumentException::class, fn () => StoreBindingFixture::fromArray($missingReference));
expectRejection(InvalidArgumentException::class, fn () => new StoreDirectoryFixture([['binding' => $amber['binding']]]));
expectRejection(InvalidArgumentException::class, fn () => new StoreDirectoryFixture([$amber, $amber]));
expectRejection(InvalidArgumentException::class, fn () => new StoreDirectoryFixture([$amber, record(['entry' => 'another-entry'] + $inputA)]));
expectRejection(InvalidArgumentException::class, fn () => new StoreDirectoryFixture([$amber, record(['reference' => $inputA['reference']] + $inputB)]));
expectRejection(InvalidArgumentException::class, fn () => new StoreDirectoryFixture([$amber, record(['reference' => 'another-reference'] + $inputA)]));
foreach ([
    ['scope' => $scopeB], ['scope' => ScopeRef::storeScoped($scopeA->tenantId, 'store-local-02')],
    ['reference' => $inputB['reference']], ['brand_revision' => 'expect-new-brand'], ['catalog_revision' => 'expect-new-catalog'],
] as $mismatch) {
    $binding = StoreBindingFixture::fromArray($mismatch + $inputA);
    expectRejection(DomainException::class, fn () => new StoreDirectoryFixture([['binding' => $binding, 'preview' => $amber['preview']]]));
}

echo "PLAT-017 passed explicit selection, neutral failures, exact scope and revision invariants.\n";
