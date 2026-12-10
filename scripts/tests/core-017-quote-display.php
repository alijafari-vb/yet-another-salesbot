<?php

declare(strict_types=1);

use Faoxima\Orders\Catalog\OfferPresentation;
use Faoxima\Orders\Catalog\QuoteDisplayLine;
use Faoxima\Orders\Catalog\QuoteDisplayPreview;
use Faoxima\Orders\Catalog\QuoteDisplaySnapshot;
use Faoxima\Orders\Pricing\CatalogDisplayPrice;
use Faoxima\Services\Subscriptions\RawPlanTerms;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

const REVISION = 'catalog-fixture-4';
const CAPTURED = 1760000000;
const AS_OF = 1760000030;

function same(mixed $actual, mixed $expected, string $where): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($where . PHP_EOL . var_export($actual, true));
    }
}

function rejects(callable $call, string $where, string $exception = InvalidArgumentException::class): void
{
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof $exception) {
            return;
        }
        throw $error;
    }
    throw new RuntimeException("$where was accepted.");
}

function captureAdapters(): array
{
    $process = proc_open([PHP_BINARY, __DIR__ . '/core-014-catalog-presentation.php', '--capture'], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch the existing catalog fixture.');
    }
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    same(proc_close($process), 0, 'Catalog fixture process');
    return array_map(
        static fn (string $capture): array => json_decode($capture, true, flags: JSON_THROW_ON_ERROR),
        json_decode($json, true, flags: JSON_THROW_ON_ERROR),
    );
}

function adapterSnapshots(): array
{
    $captures = captureAdapters();
    // The existing fixture binds this known code and these raw fields to the same synthetic row.
    $row = ['name_product' => 'پیش‌فرض تست', 'Volume_constraint' => '20', 'Service_time' => '60',
        'Volume_unit' => null, 'Volume' => null, 'price_product' => '50000', 'role_prices' => '{"n":"33333.5","n2":"44444"}'];
    $terms = RawPlanTerms::fromRow($row);
    [$offer, $retail] = $captures['api-browser']['obj'];
    same([$offer['id'], $retail['id'], $offer['name']], ['offer', 'retail-only', $row['name_product']], 'Customer API identity and order');
    $miniPricing = CatalogDisplayPrice::forMiniApp($row, [], 'f', 0);
    $miniTerms = OfferPresentation::miniAppTerms($terms);
    same([$offer['price'], $offer['base_price'], $offer['traffic_gb'], $offer['time_days']],
        [(int) $miniPricing['price'], (int) $miniPricing['base_price'], (int) $miniTerms['traffic_gb'], $miniTerms['time_days']],
        'Customer API wire numbers');
    same([$retail['price'], $retail['traffic_gb'], $retail['time_days']], [1500, 5, 20], 'Retail-only API wire numbers');

    $keyboard = $captures['telegram-stock']['inline_keyboard'];
    $cells = $keyboard[1];
    same($cells[0]['callback_data'], 'pick_offer-retained', 'Reseller keyboard identity');
    $telegramAmount = CatalogDisplayPrice::forTelegram($row, [], 'n', '7.5');
    same($telegramAmount, 30833.4875, 'Typed reseller amount before label formatting');
    same(array_column($cells, 'text'), [...OfferPresentation::telegramTerms($terms, true),
        number_format((float) $telegramAmount) . ' تومان'], 'Reseller keyboard cells');

    // Empty API identity cannot be used to bind the fallback in the Telegram keyboard without separate evidence.
    $ambiguous = $captures['api-grid']['obj'][1];
    same([$ambiguous['id'], $ambiguous['traffic_gb'], $ambiguous['time_days']], ['', 0, 0], 'Legacy ambiguous API row');
    rejects(static fn () => line($ambiguous['id'], $terms, $ambiguous['price']), 'Empty source identity');

    $mini = new QuoteDisplaySnapshot('customer-listing', REVISION, 'mini_app', 'f', CAPTURED, AS_OF, [
        line($offer['id'], $terms, $offer['price'], 'toman', 'legacy_display'),
        line($retail['id'], RawPlanTerms::fromRow([
            'name_product' => 'مشتری', 'Volume_constraint' => '5', 'Service_time' => '20', 'Volume_unit' => null, 'Volume' => null,
        ]), $retail['price'], 'toman', 'legacy_display'),
    ]);
    $telegram = new QuoteDisplaySnapshot('reseller-listing', REVISION, 'telegram', 'n', CAPTURED, AS_OF, [
        line('offer', $terms, $telegramAmount, 'toman', 'legacy_display', channel: 'telegram', role: 'n'),
    ]);

    same([$mini->lines[0]->amount, $telegram->lines[0]->amount], [50000, 30833.4875], 'Different role observations');
    same([$mini->lines[0]->rawTerms->toArray(), $telegram->lines[0]->rawTerms->toArray()], [$terms->toArray(), $terms->toArray()],
        'Shared original terms');
    return [$mini, $telegram];
}

function line(
    string $offer,
    RawPlanTerms $raw,
    mixed $amount,
    ?string $unit = 'toman',
    string $provenance = 'fixture_explicit',
    bool $available = true,
    string $revision = REVISION,
    string $channel = 'mini_app',
    string $role = 'f',
    int $captured = CAPTURED,
): QuoteDisplayLine {
    return new QuoteDisplayLine($offer, $revision, $channel, $role, $captured, $raw, $available, $amount, $unit, $provenance);
}

function fixtureSnapshot(): QuoteDisplaySnapshot
{
    $ambiguous = RawPlanTerms::fromRow([
        'Volume_constraint' => null, 'Volume' => '1.235', 'Volume_unit' => ' mb ', 'Service_time' => 'bad',
        'name_product' => 'Fallback volume',
    ]);
    return new QuoteDisplaySnapshot('display-cases', REVISION, 'mini_app', 'f', CAPTURED, AS_OF, [
        line('fraction', $ambiguous, '1250.450'),
        line('explicit-zero', RawPlanTerms::fromRow(['name_product' => 'Explicit zero', 'Volume_constraint' => '0', 'Service_time' => 0]), '0.00'),
        line('missing-unit', RawPlanTerms::fromRow(['name_product' => 'Unit unrecorded', 'Volume' => 0.0]), '9007199254740993', null),
        line('bad-amount', RawPlanTerms::fromRow(['name_product' => 'Malformed amount', 'Volume' => '<script>alert(1)</script>', 'Service_time' => null]), '1e3'),
        line('unavailable', RawPlanTerms::fromRow(['name_product' => 'Unavailable offer']), '87654321', available: false),
    ]);
}

function verifySnapshots(array $captures): void
{
    [$mini, $telegram, $sample] = $captures;
    same(array_column($mini->lines, 'offerRef'), ['offer', 'retail-only'], 'Original order');
    same(array_column($sample->lines, 'priceState'), ['finite', 'free', 'indicative', 'unknown', 'unavailable'], 'Display states');
    $decoded = json_decode($sample->toJson(), true, flags: JSON_THROW_ON_ERROR);
    same($decoded['kind'], 'quote_display', 'Display contract discriminator');
    same(array_keys($decoded), ['schema_version', 'kind', 'fixture_ref', 'catalog_revision', 'channel', 'role', 'captured_at', 'as_of', 'lines'],
        'Snapshot allowlist excludes order, payment and checkout data');
    same($decoded['lines'][0]['price']['observed_amount'], ['type' => 'string', 'value' => '1250.450'], 'Decimal digits and scale');
    same($decoded['lines'][0]['raw_terms'], [
        'Volume_constraint' => ['type' => 'null', 'value' => null],
        'Volume' => ['type' => 'string', 'value' => '1.235'],
        'Volume_unit' => ['type' => 'string', 'value' => ' mb '],
        'Service_time' => ['type' => 'string', 'value' => 'bad'],
        'name_product' => ['type' => 'string', 'value' => 'Fallback volume'],
    ], 'Original term strings and null retained');
    same(array_key_exists('Volume', $decoded['lines'][1]['raw_terms']), false, 'Absent term distinct from null');
    same($decoded['lines'][1]['raw_terms']['Service_time'], ['type' => 'int', 'value' => '0'], 'Raw zero preserved');
    same($decoded['lines'][2]['raw_terms']['Volume'], ['type' => 'float', 'value' => 0.0], 'Raw float zero preserved');
    same($decoded['lines'][2]['price']['observed_amount']['value'], '9007199254740993', 'Wide numeric string exact');
    $wire = json_decode($telegram->toJson(), true, flags: JSON_THROW_ON_ERROR);
    same($wire['lines'][0]['price']['observed_amount'], ['type' => 'float', 'value' => 30833.4875], 'Legacy float preserved');
    same($wire['lines'][0]['price']['state'], 'indicative', 'Legacy numeric observation is indicative');

    $empty = RawPlanTerms::fromRow([]);
    foreach ([
        [0, 'toman', 'legacy_display', 'indicative'],
        [0, null, 'fixture_explicit', 'indicative'],
        [0, 'toman', 'unknown', 'unknown'],
        [0.0, 'toman', 'fixture_explicit', 'free'],
        [0.000001, 'toman', 'fixture_explicit', 'finite'],
        ['0.00000000000000000000000001', 'toman', 'fixture_explicit', 'finite'],
        ['000.000', 'toman', 'fixture_explicit', 'free'],
        [null, 'toman', 'fixture_explicit', 'unknown'],
        [false, 'toman', 'fixture_explicit', 'unknown'],
        ['1,250', 'toman', 'fixture_explicit', 'unknown'],
        [-1, 'toman', 'fixture_explicit', 'unknown'],
        [' 0 ', 'toman', 'fixture_explicit', 'unknown'],
    ] as [$amount, $unit, $provenance, $expected]) {
        same(line('amount', $empty, $amount, $unit, $provenance)->priceState, $expected, 'Amount state for ' . var_export($amount, true));
    }
    $wide = line('wide', $empty, 9007199254740993)->jsonSerialize();
    same($wide['price']['observed_amount'], ['type' => 'int', 'value' => '9007199254740993'], 'Wide integer wire representation');
    $value = '5.0';
    $mutable = RawPlanTerms::fromRow(['Volume' => &$value, 'Service_time' => 2]);
    $original = line('copy', $mutable, '12');
    $replacement = line('replacement', $empty, null);
    $slot = $original;
    $snapshot = new QuoteDisplaySnapshot('immutability', REVISION, 'mini_app', 'f', CAPTURED, AS_OF, [&$slot]);
    $value = 'changed';
    $slot = $replacement;
    same($snapshot->lines[0], $original, 'Referenced input slot cannot change snapshot');
    same($original->rawTerms->toArray()['Volume'], '5.0', 'Referenced raw field cannot change line');
    rejects(static fn () => $snapshot->lines[0] = $replacement, 'Readonly list', Error::class);
    rejects(static fn () => $original->amount = 'changed', 'Readonly amount', Error::class);
    $reordered = line('copy', RawPlanTerms::fromRow(['Service_time' => 2, 'Volume' => '5.0']), '12');
    same(json_encode($reordered, JSON_THROW_ON_ERROR), json_encode($original, JSON_THROW_ON_ERROR), 'Stable field order');

    foreach ([
        '' => $mini->lines, 'wrong-lines' => [null], 'duplicates' => [$original, $original], 'empty' => [],
        'not-list' => [5 => $original], 'stale-revision' => [line('stale', $empty, 1, revision: 'previous')],
        'stale-time' => [line('stale', $empty, 1, captured: CAPTURED - 1)],
        'foreign-channel' => [line('foreign', $empty, 1, channel: 'telegram')],
        'foreign-role' => [line('foreign', $empty, 1, role: 'n2')],
    ] as $id => $lines) {
        rejects(static fn () => new QuoteDisplaySnapshot($id, REVISION, 'mini_app', 'f', CAPTURED, AS_OF, $lines), $id);
    }
    rejects(static fn () => new QuoteDisplaySnapshot('future', REVISION, 'mini_app', 'f', CAPTURED, CAPTURED - 1, [$original]), 'Future observation');
    rejects(static fn () => new QuoteDisplaySnapshot('invalid-role', REVISION, 'mini_app', 'admin', CAPTURED, AS_OF, [$original]), 'Invalid role');
    rejects(static fn () => new QuoteDisplaySnapshot('missing-revision', '', 'mini_app', 'f', CAPTURED, AS_OF, [$original]), 'Missing revision');
    rejects(static fn () => new QuoteDisplaySnapshot('missing-time', REVISION, 'mini_app', 'f', 0, AS_OF, [$original]), 'Missing time');
    rejects(static fn () => line('bad', $empty, INF), 'Infinite observation');
    rejects(static fn () => line('bad', $empty, NAN), 'NaN observation');
    rejects(static fn () => line('bad', $empty, []), 'Nonscalar amount', TypeError::class);
    rejects(static fn () => line('bad', $empty, "bad\xff"), 'Invalid UTF-8 amount');
    rejects(static fn () => line('bad', RawPlanTerms::fromRow(['Volume' => INF]), 1), 'Unserializable term');
    rejects(static fn () => line('bad', $empty, 1, ' tomans '), 'Malformed unit');
    rejects(static fn () => line('bad', $empty, 1, provenance: 'payment'), 'Unrecognized provenance');
}

$action = $argv[1] ?? '';
if ($action === '--benchmark') {
    // Time only the in-memory boundary. No subprocess, SQL, external rates or browser.
    $samples = [];
    for ($batch = 0; $batch <= 9; ++$batch) {
        $start = hrtime(true);
        for ($i = 0; $i < 3000; ++$i) {
            $snapshot = fixtureSnapshot();
            $json = $snapshot->toJson();
        }
        $samples[] = (hrtime(true) - $start) / 3000 / 1000;
    }
    array_shift($samples);
    sort($samples);
    printf("Five lines, capture and serialize: %.3f µs median (%.3f–%.3f), %d JSON bytes\n",
        $samples[4], $samples[0], $samples[8], strlen($json));
    exit;
}
$captures = [...adapterSnapshots(), fixtureSnapshot()];
verifySnapshots($captures);
$preview = QuoteDisplayPreview::render(...$captures);
same(str_contains($preview, '<script>'), false, 'HTML escaping');
same(str_contains($preview, '87654321'), false, 'Unavailable amount omitted from HTML');
same(str_contains($preview, '9007199254740993'), true, 'Wide price digits in preview');
if ($action === '--preview') {
    echo $preview, PHP_EOL;
} elseif ($action === '--json') {
    echo implode(PHP_EOL, array_map(static fn (QuoteDisplaySnapshot $snapshot): string => $snapshot->toJson(), $captures)), PHP_EOL;
} else {
    printf("CORE-017 quote display passed on PHP %s (real Mini App and Telegram fixtures, five display states).\n", PHP_VERSION);
}
