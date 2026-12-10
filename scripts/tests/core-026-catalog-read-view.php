<?php

declare(strict_types=1);

use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Catalog\CatalogReadView;
use Faoxima\Orders\Quotes\QuoteLine;
use Faoxima\Orders\Quotes\QuoteReadView;
use Faoxima\Orders\Quotes\QuoteSnapshot;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

function rejects(string $class, callable $call): void
{
    try {
        $call();
    } catch (Throwable $error) {
        same($class, $error::class, 'Rejected input');
        return;
    }
    throw new RuntimeException("Expected $class");
}

function capture(string $script, string $mode): string
{
    $process = proc_open([PHP_BINARY, __DIR__ . '/' . $script, $mode], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException("Could not launch $script");
    }

    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    same(0, proc_close($process), "$script failed");
    if ($output === false) {
        throw new RuntimeException("Could not read $script");
    }
    return $output;
}

// Baseline constraints cover the full real response and keyboard bytes, including the signed
// FX token, category/duration filters, roles, discounts, visibility, stock and callback fallbacks.
same('bfecc29f4b0e6635996ecb937852053e892f244d0b5fd0b012574fe3e2e3e405',
    hash('sha256', capture('core-014-catalog-presentation.php', '--capture')), 'Eight catalog captures match SETUP-022');
same('4e6bb504ea088779072e4d85485c0a56cf1a2dd16e0fa408e58ebcdecd773b85',
    hash('sha256', capture('core-017-quote-display.php', '--json')), 'Legacy quote captures match SETUP-022');

$row = [
    'price_product' => '1700.5',
    'role_prices' => '{"f":"1800","n":"3000"}',
    'Volume_constraint' => '0.5',
    'Service_time' => '0',
];
same(['price' => 2790.0, 'base_price' => 3000.0, 'traffic_gb' => 0.5, 'time_days' => 0],
    CatalogReadView::forMiniApp($row, [], 'n', 7), 'Mini App integer discount and raw casts');
$telegram = CatalogReadView::forTelegram($row, [], 'n', '7.5', true);
same(2775.0, $telegram['amount'], 'Telegram preserves the fractional discount');
same(2, count($telegram['terms']), 'Telegram grid term count');
$compact = CatalogReadView::forTelegram($row, [], null, 0, false);
same('1700.5', $compact['amount'], 'Telegram default role and hidden-price calculation');
same(1, count($compact['terms']), 'Telegram compact term count');
same('1700.5', CatalogReadView::forTelegram($row, [], 'unknown', 0, true)['amount'], 'Unknown role legacy fallback');

$scope = ScopeRef::storeScoped('tenant-demo', 'store-demo');
$issued = '2026-01-15T10:00:00Z';
$expiry = '2026-01-15T10:04:00Z';
$terms = [['key' => 'capacity_count', 'value' => null], ['key' => 'duration_quantity', 'value' => '30']];
$large = Money::irr('9007199254740993');
$lineAmount = Money::irr('-1');
$snapshot = new QuoteSnapshot($scope, 'quote-demo', 'offer-demo', 'catalog-r2', $issued, $expiry, $large, [
    new QuoteLine($lineAmount, $terms),
    new QuoteLine(Money::irr('0'), []),
]);

$before = '2026-01-15T10:03:59Z';
$view = QuoteReadView::fromSnapshot($snapshot, $scope, $before);
same([
    'quote_ref' => 'quote-demo',
    'offer_ref' => 'offer-demo',
    'catalog_revision' => 'catalog-r2',
    'issued_at' => $issued,
    'expires_at' => $expiry,
    'as_of' => $before,
    'expiry_reached' => false,
    'total' => ['amount_minor' => '9007199254740993', 'currency' => 'IRR', 'currency_spec_version' => 1],
    'total_toman' => '900719925474099.3',
    'lines' => [
        [
            'amount' => ['amount_minor' => '-1', 'currency' => 'IRR', 'currency_spec_version' => 1],
            'amount_toman' => '-0.1',
            'terms' => $terms,
        ],
        [
            'amount' => ['amount_minor' => '0', 'currency' => 'IRR', 'currency_spec_version' => 1],
            'amount_toman' => '0',
            'terms' => [],
        ],
    ],
], $view, 'Exact internal evidence view');
$view['lines'][0]['terms'][1]['value'] = '90';
same($terms, $snapshot->lines[0]->terms, 'Changing the projection cannot change snapshot evidence');

foreach ([$expiry, '2026-01-15T10:04:01Z'] as $asOf) {
    $expired = QuoteReadView::fromSnapshot($snapshot, $scope, $asOf);
    same(true, $expired['expiry_reached'], 'At and after the expiry boundary');
    same('9007199254740993', $expired['total']['amount_minor'], 'Expired evidence keeps the captured amount');
}
$noExpiry = new QuoteSnapshot($scope, 'quote-demo', 'offer-demo', 'catalog-r2', $issued, null, Money::irr('0'), []);
$unknown = QuoteReadView::fromSnapshot($noExpiry, $scope, $expiry);
same([null, null], [$unknown['expires_at'], $unknown['expiry_reached']], 'Unknown expiry stays explicit');
same([], $unknown['lines'], 'Total-only evidence stays total-only');
foreach ([
    ScopeRef::storeScoped('tenant-demo', 'elsewhere'),
    ScopeRef::storeScoped('other-tenant', 'store-demo'),
    ScopeRef::tenantWide('tenant-demo'),
] as $wrongScope) {
    rejects(DomainException::class, static fn () => QuoteReadView::fromSnapshot($snapshot, $wrongScope, $before));
}
rejects(InvalidArgumentException::class, static fn () => QuoteReadView::fromSnapshot($snapshot, $scope, '2026-01-15T10:04:00+00:00'));

if (($argv[1] ?? null) === '--benchmark') {
    $operation = static fn () => QuoteReadView::fromSnapshot($snapshot, $scope, $before);
    $samples = [];
    for ($batch = 0; $batch < 10; $batch++) {
        $start = hrtime(true);
        for ($i = 0; $i < 10000; $i++) {
            $operation();
        }
        if ($batch > 0) {
            $samples[] = (hrtime(true) - $start) / 10000000;
        }
    }
    sort($samples);
    printf("Two-line canonical projection: %.3f µs/op median (%.3f–%.3f)\n", $samples[4], min($samples), max($samples));
}

echo "CORE-026 exact catalog parity and scoped canonical quote view passed\n";
