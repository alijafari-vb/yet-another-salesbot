<?php

declare(strict_types=1);

use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Storefront\StorefrontCatalogSnapshot;
use Faoxima\Core\Storefront\StorefrontPreviewModel;
use Faoxima\Core\Storefront\StorePublicSnapshot;

require_once (getenv('PLAT016_SOURCE_ROOT') ?: dirname(__DIR__, 2)) . '/src/bootstrap.php';

function assertEqual(mixed $actual, mixed $expected, string $where): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($where);
    }
}

function rejects(string $class, callable $call): void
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

function storefrontInputs(): array
{
    $amber = ScopeRef::storeScoped('tenant-fixture-a', 'store-local-01');
    $jade = ScopeRef::storeScoped('tenant-fixture-b', 'store-local-01');
    return [
        'amber' => [
            'scope' => $amber,
            'brand' => [
                'store_id' => 'store-fixture-amber', 'brand_revision' => 'brand-fixture-a2',
                'locale' => 'fa', 'name' => 'فروشگاه کهربا', 'short_label' => 'کهربا',
                'theme' => ['mode' => 'dark', 'accent' => '#D49B58'], 'logo' => ['kind' => 'initials', 'mark' => 'ک'],
            ],
            'catalog' => [
                'title' => 'طرح‌های نمونه', 'intro' => 'سه طرح نمایشی با جزئیات ساختگی برای نمونهٔ فارسی.',
                'offers' => [
                    ['scope' => $amber, 'local_id' => 'sku-01', 'name' => 'آغاز کهربا', 'label' => 'سبک', 'description' => 'برای یک مسیر کوتاه در نمونهٔ فروشگاه.', 'term' => 'دورهٔ آفتاب', 'allowance' => 'یک پیمانه'],
                    ['scope' => $amber, 'local_id' => 'sku-02', 'name' => 'گام کهربا', 'label' => 'منظم', 'description' => 'برای نمایش یک انتخاب با جزئیات بیشتر.', 'term' => 'دورهٔ سپیده', 'allowance' => 'دو پیمانه'],
                    ['scope' => $amber, 'local_id' => 'sku-03', 'name' => 'گسترهٔ کهربا', 'label' => 'گسترده', 'description' => 'برای نمایش طرحی با نام و سهمیهٔ متفاوت.', 'term' => 'دورهٔ افق', 'allowance' => 'سه پیمانه'],
                ],
            ],
        ],
        'jade' => [
            'scope' => $jade,
            'brand' => [
                'store_id' => 'store-fixture-jade', 'brand_revision' => 'brand-fixture-b1',
                'locale' => 'en', 'name' => 'Jade Store', 'short_label' => 'Jade',
                'theme' => ['mode' => 'light', 'accent' => '#397456'], 'logo' => ['kind' => 'initials', 'mark' => 'J'],
            ],
            'catalog' => [
                'title' => 'Sample plans', 'intro' => 'Three invented plans for the English storefront example.',
                'offers' => [
                    ['scope' => $jade, 'local_id' => 'sku-01', 'name' => 'Jade Starter', 'label' => 'Light use', 'description' => 'A small bundle for a short visit.', 'term' => 'Fern interval', 'allowance' => 'One bundle'],
                    ['scope' => $jade, 'local_id' => 'sku-02', 'name' => 'Jade Trail', 'label' => 'Regular use', 'description' => 'A balanced option for an extended visit.', 'term' => 'Grove interval', 'allowance' => 'Two bundles'],
                    ['scope' => $jade, 'local_id' => 'sku-03', 'name' => 'Jade Canopy', 'label' => 'Extended use', 'description' => 'A larger bundle with a different example term.', 'term' => 'Canopy interval', 'allowance' => 'Three bundles'],
                ],
            ],
        ],
    ];
}

function projectExample(array $example): array
{
    return StorefrontPreviewModel::project(
        $example['scope'],
        new StorePublicSnapshot($example['scope'], $example['brand']),
        new StorefrontCatalogSnapshot($example['scope'], $example['catalog']),
    );
}

$examples = storefrontInputs();
if (($argv[1] ?? '') === '--emit-preview') {
    $models = array_map(projectExample(...), $examples) + ['draft' => null, 'unavailable' => null];
    echo json_encode($models, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_THROW_ON_ERROR), PHP_EOL;
    exit;
}

[$amber, $jade] = array_values($examples);
if (($argv[1] ?? '') === '--benchmark') {
    $large = $amber;
    $offer = $amber['catalog']['offers'][0];
    $large['catalog']['offers'] = [];
    for ($i = 0; $i < 1000; $i++) {
        $large['catalog']['offers'][] = ['local_id' => (string) $i] + $offer;
    }
    foreach ([[$amber, 2000], [$large, 100]] as [$input, $iterations]) {
        projectExample($input);
        $times = [];
        for ($round = 0; $round < 7; $round++) {
            $start = hrtime(true);
            for ($i = 0; $i < $iterations; $i++) {
                $json = json_encode(projectExample($input), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }
            $times[] = (hrtime(true) - $start) / $iterations / 1000;
        }
        sort($times);
        printf("%d offers: median %.2f µs (%.2f–%.2f); %d JSON bytes\n",
            count($input['catalog']['offers']), $times[3], $times[0], $times[6], strlen($json));
    }
    exit;
}

$scopeA = $amber['scope'];
$scopeB = $jade['scope'];
$storeA = new StorePublicSnapshot($scopeA, $amber['brand']);
$storeB = new StorePublicSnapshot($scopeB, $jade['brand']);
$catalogA = new StorefrontCatalogSnapshot($scopeA, $amber['catalog']);
$catalogB = new StorefrontCatalogSnapshot($scopeB, $jade['catalog']);

assertEqual($scopeA->storeId, $scopeB->storeId, 'Test must share a local store identity.');
assertEqual(array_column($amber['catalog']['offers'], 'local_id'), array_column($jade['catalog']['offers'], 'local_id'), 'Test must share local offer IDs.');
assertEqual($storeA->project($scopeA)['direction'], 'rtl', 'Direction follows Persian locale.');
assertEqual($storeB->project($scopeB)['direction'], 'ltr', 'Direction follows English locale.');
assertEqual($storeA->project($scopeA)['theme']['accent'], '#d49b58', 'Accent is normalized.');
assertEqual($catalogB->project($scopeB)['offers'][1]['name'], 'Jade Trail', 'The second store keeps its order and content.');
assertEqual($catalogA->project(ScopeRef::storeScoped($scopeA->tenantId, $scopeA->storeId)), $catalogA->project($scopeA), 'Equal scope values can use different instances.');

foreach ([
    [$scopeA, $storeA, $catalogB],
    [$scopeA, $storeB, $catalogA],
    [$scopeA, $storeB, $catalogB],
    [ScopeRef::storeScoped($scopeA->tenantId, 'store-local-02'), $storeA, $catalogA],
    [ScopeRef::tenantWide($scopeA->tenantId), $storeA, $catalogA],
] as [$scope, $store, $catalog]) {
    rejects(DomainException::class, fn () => StorefrontPreviewModel::project($scope, $store, $catalog));
}
rejects(InvalidArgumentException::class, fn () => new StorePublicSnapshot(ScopeRef::tenantWide($scopeA->tenantId), $amber['brand']));
rejects(InvalidArgumentException::class, fn () => new StorefrontCatalogSnapshot(ScopeRef::tenantWide($scopeA->tenantId), $amber['catalog']));

$extra = [
    'tenant_id' => $scopeA->tenantId, 'customer_id' => 'synthetic-only-customer',
    'is_admin' => true, 'session' => 'synthetic-only-session', 'credential' => 'synthetic-only-credential',
    'price_minor' => 999, 'price_authority' => 'synthetic-only-authority',
];
$augmented = $amber;
$augmented['brand'] += $extra + ['direction' => 'ltr', 'schema_version' => 999];
$augmented['brand']['theme'] += $extra;
$augmented['brand']['logo'] += ['src' => '/fixture/internal-logo.png'];
$augmented['catalog'] += $extra;
$augmented['catalog']['offers'][0] += $extra;
$clean = projectExample($augmented);
assertEqual($clean, projectExample($amber), 'Only allowlisted display fields survive at every level.');
assertEqual(array_keys($clean['store']), ['schema_version', 'store_id', 'brand_revision', 'locale', 'direction', 'name', 'short_label', 'theme', 'logo', 'support'], 'Public store contract keys.');
assertEqual(array_keys($clean['catalog']), ['title', 'intro', 'offers'], 'Catalog contract keys.');
assertEqual(array_keys($clean['catalog']['offers'][0]), ['name', 'label', 'description', 'term', 'allowance'], 'Offer IDs and commercial fields are not public.');
$catalogCopy = $catalogA->project($scopeA);
$catalogCopy['offers'][0]['name'] = 'Edited projection';
assertEqual($catalogA->project($scopeA)['offers'][0]['name'], 'آغاز کهربا', 'Editing a projection cannot mutate its snapshot.');

foreach ([
    ['store_id' => $scopeA->storeId], ['store_id' => $scopeA->tenantId], ['store_id' => 'with spaces'],
    ['store_id' => 12], ['brand_revision' => null], ['locale' => 'untranslated'],
    ['name' => ' '], ['name' => "\xff"], ['name' => "Sample\tstore"], ['name' => str_repeat('a', 257)],
    ['theme' => new stdClass()], ['theme' => ['mode' => 'system', 'accent' => '#ffffff']],
    ['theme' => ['mode' => 'light', 'accent' => 'unknown']],
    ['logo' => ['kind' => 'image']], ['logo' => ['kind' => 'initials', 'mark' => '']],
    ['support' => ['kind' => 'telegram']],
] as $overrides) {
    rejects(InvalidArgumentException::class, fn () => new StorePublicSnapshot($scopeA, $overrides + $amber['brand']));
}

$offer = $amber['catalog']['offers'][0];
foreach ([null, ['unexpected' => $offer], [new stdClass()], [$offer, $offer],
    [['scope' => null] + $offer], [['local_id' => 1] + $offer], [['term' => 30] + $offer], [['name' => "\xff"] + $offer]] as $offers) {
    rejects(InvalidArgumentException::class, fn () => new StorefrontCatalogSnapshot($scopeA, ['offers' => $offers] + $amber['catalog']));
}
foreach ([$scopeB, ScopeRef::storeScoped($scopeA->tenantId, 'store-local-02'), ScopeRef::tenantWide($scopeA->tenantId)] as $foreign) {
    $foreignOffer = ['scope' => $foreign] + $offer;
    rejects(DomainException::class, fn () => new StorefrontCatalogSnapshot(
        $scopeA, ['offers' => [$foreignOffer]] + $amber['catalog'],
    ));
}
$empty = new StorefrontCatalogSnapshot($scopeA, ['offers' => []] + $amber['catalog']);
assertEqual(StorefrontPreviewModel::project($scopeA, $storeA, $empty)['catalog']['offers'], [], 'An empty published catalog is a valid display state.');

echo "PLAT-016 storefront snapshot, exact scope, allowlist and invalid input checks passed.\n";
