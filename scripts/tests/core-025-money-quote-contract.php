<?php

declare(strict_types=1);

use Faoxima\Core\Money\IrrDisplay;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Quotes\QuoteLine;
use Faoxima\Orders\Quotes\QuoteSnapshot;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function check(bool $passed, string $test): void
{
    if (!$passed) {
        throw new RuntimeException($test);
    }
}

function rejects(string $class, callable $call): void
{
    try {
        $call();
    } catch (Throwable $error) {
        check($error instanceof $class, "Expected $class, got " . $error::class . ': ' . $error->getMessage());
        return;
    }
    throw new RuntimeException("Expected $class");
}

function encode(JsonSerializable $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

$cases = [
    ['0', '0'],
    ['1', '0.1'],
    ['-1', '-0.1'],
    ['9', '0.9'],
    ['10', '1'],
    ['-10', '-1'],
    ['100', '10'],
    ['-101', '-10.1'],
    ['9007199254740993', '900719925474099.3'],
    ['9223372036854775807', '922337203685477580.7'],
    ['-9223372036854775807', '-922337203685477580.7'],
];

foreach ($cases as [$amount, $toman]) {
    $money = Money::irr($amount);
    $expected = '{"amount_minor":"' . $amount . '","currency":"IRR","currency_spec_version":1}';
    check(encode($money) === $expected, "Money JSON bytes for $amount");
    check(encode(Money::fromArray(json_decode($expected, true, 512, JSON_THROW_ON_ERROR))) === $expected, 'JSON round-trip');
    check(encode(unserialize(serialize($money), ['allowed_classes' => [Money::class]])) === $expected, 'Native Money round-trip');
    check(IrrDisplay::tomanV1($money) === $toman, "Toman v1 exact digits for $amount");
}

foreach (['', '+0', '+1', '-0', '001', '-01', ' 1', "1\n", '۱', '1,000', '1.0', '1e3',
    0, 9007199254740993, 5.0, true, null, [], new stdClass()] as $bad) {
    rejects(InvalidArgumentException::class, static fn () => Money::irr($bad));
}
rejects(InvalidArgumentException::class, static fn () => array_map(Money::irr(...), [1]));
foreach (['9223372036854775808', '-9223372036854775808'] as $bad) {
    rejects(OverflowException::class, static fn () => Money::irr($bad));
}

$moneyWire = ['amount_minor' => '9007199254740993', 'currency' => 'IRR', 'currency_spec_version' => 1];
foreach ([
    ['currency' => 'USD'], ['currency' => 'IRT'], ['currency' => 'irr'], ['currency' => null],
    ['currency_spec_version' => 2], ['currency_spec_version' => '1'], ['currency_spec_version' => 1.0],
    ['currency_spec_version' => true], ['amount_minor' => 9007199254740993], ['amount_minor' => '1.2'],
    ['unit' => 'toman'],
] as $change) {
    rejects(InvalidArgumentException::class, static fn () => Money::fromArray($change + $moneyWire));
}
foreach (array_keys($moneyWire) as $key) {
    rejects(InvalidArgumentException::class, static fn () => Money::fromArray(array_diff_key($moneyWire, [$key => true])));
}

$max = Money::irr('9223372036854775807');
$min = Money::irr('-9223372036854775807');
$one = Money::irr('1');
$minusOne = Money::irr('-1');
$large = Money::irr('9007199254740993');
check((string) $large->add($one)->amountMinor === '9007199254740994', 'Exact addition above the JS safe range');
check((string) $large->subtract($one)->amountMinor === '9007199254740992', 'Exact subtraction above the JS safe range');
check((string) $max->add($min)->amountMinor === '0', 'Exact cancellation at bounds');
check((string) $min->subtract($min)->amountMinor === '0', 'Equal negatives leave canonical zero');
check($min->compare($max) < 0 && $max->compare($min) > 0 && $max->compare($max) === 0, 'Signed order');
check($large->compare(Money::irr('9007199254740992')) > 0, 'Distinct neighboring large values');
rejects(OverflowException::class, static fn () => $max->add($one));
rejects(OverflowException::class, static fn () => $min->add($minusOne));
rejects(OverflowException::class, static fn () => $max->subtract($minusOne));
rejects(OverflowException::class, static fn () => $min->subtract($one));
rejects(Error::class, static fn () => $one->amountMinor = $max->amountMinor);

$scope = ScopeRef::storeScoped('tenant-demo', 'store-demo');
$issued = '2026-01-15T10:00:00Z';
$expiry = '2026-01-15T10:04:00Z';
$duration = '30';
$terms = [
    ['key' => 'duration_quantity', 'value' => &$duration],
    ['key' => 'duration_unit', 'value' => 'day'],
    ['key' => 'capacity_count', 'value' => null],
];
$line = new QuoteLine($large, $terms);
$alternate = new QuoteLine($minusOne, []);
$lines = [&$line, $alternate];
$quote = new QuoteSnapshot($scope, 'quote-demo', 'offer-demo', 'catalog-r1', $issued, $expiry, $large, $lines);

// Keep these bytes shared across synthetic consumers, with no channel or locale fields.
$golden = '{"schema_version":1,"scope":{"kind":"store","tenant_id":"tenant-demo","store_id":"store-demo"},'
    . '"quote_ref":"quote-demo","offer_ref":"offer-demo","catalog_revision":"catalog-r1",'
    . '"issued_at":"2026-01-15T10:00:00Z","expires_at":"2026-01-15T10:04:00Z",'
    . '"total":{"amount_minor":"9007199254740993","currency":"IRR","currency_spec_version":1},'
    . '"lines":[{"amount":{"amount_minor":"9007199254740993","currency":"IRR","currency_spec_version":1},'
    . '"terms":[{"key":"duration_quantity","value":"30"},{"key":"duration_unit","value":"day"},{"key":"capacity_count","value":null}]},'
    . '{"amount":{"amount_minor":"-1","currency":"IRR","currency_spec_version":1},"terms":[]}]}';
check(encode($quote) === $golden, 'Stable channel-neutral quote bytes');
$array = json_decode($golden, true, 512, JSON_THROW_ON_ERROR);
check(encode(QuoteSnapshot::fromArray($array, $scope)) === $golden, 'Scoped snapshot round-trip');
check(encode(QuoteSnapshot::fromArray(array_reverse($array, true), $scope)) === $golden, 'Input map order is irrelevant');
check(encode(unserialize(serialize($line), ['allowed_classes' => [QuoteLine::class]])) === encode($line), 'Native line round-trip');

$duration = '90';
$terms[1]['value'] = 'hour';
$line = $alternate;
$lines[1] = $line;
$copy = $quote->jsonSerialize();
$copy['lines'][0]['terms'][0]['value'] = '60';
check(encode($quote) === $golden, 'Snapshot is independent of original arrays, aliases and exported copies');
rejects(Error::class, static fn () => $quote->lines[0] = $alternate);
rejects(Error::class, static fn () => $quote->lines[0]->terms[0]['value'] = '90');
rejects(Error::class, static fn () => $quote->scope->storeId = 'mutated');
rejects(LogicException::class, static fn () => serialize($quote));

$quote->assertScope(ScopeRef::storeScoped('tenant-demo', 'store-demo'));
foreach ([ScopeRef::storeScoped('tenant-demo', 'elsewhere'), ScopeRef::storeScoped('other-tenant', 'store-demo')] as $other) {
    rejects(DomainException::class, static fn () => QuoteSnapshot::fromArray($array, $other));
    rejects(DomainException::class, static fn () => $quote->assertScope($other));
}
$tenantWide = ScopeRef::tenantWide('tenant-demo');
rejects(InvalidArgumentException::class, static fn () => QuoteSnapshot::fromArray($array, $tenantWide));
rejects(InvalidArgumentException::class, static fn () => new QuoteSnapshot(
    $tenantWide, 'quote-demo', 'offer-demo', 'catalog-r1', $issued, $expiry, $large, [],
));

check($quote->expiryReachedAt('2026-01-15T10:03:59Z') === false, 'Second before expiry');
check($quote->expiryReachedAt($expiry) === true, 'Exact expiry boundary');
check($quote->expiryReachedAt('2026-01-15T10:04:01Z') === true, 'Second after expiry');
$noExpiry = QuoteSnapshot::fromArray(['expires_at' => null, 'lines' => [], 'total' => Money::irr('0')->jsonSerialize()] + $array, $scope);
check($noExpiry->expiryReachedAt($expiry) === null && $noExpiry->lines === [], 'Unavailable expiry and total-only quote are representable');
check((string) $noExpiry->total->amountMinor === '0', 'A supplied zero total remains zero');
$equal = QuoteSnapshot::fromArray(['expires_at' => $issued] + $array, $scope);
check($equal->expiryReachedAt($issued) === true, 'Equal issue and expiry is representable evidence');
$leapDay = '2028-02-29T00:00:00Z';
check(QuoteSnapshot::fromArray(['issued_at' => $leapDay, 'expires_at' => null] + $array, $scope)->issuedAt === $leapDay,
    'Leap day round-trip');

foreach ([
    ['schema_version' => '1'], ['schema_version' => 2], ['channel' => 'telegram'],
    ['quote_ref' => ''], ['quote_ref' => 10], ['quote_ref' => "bad\xff"],
    ['offer_ref' => "one\ntwo"], ['catalog_revision' => 'r 1'], ['catalog_revision' => null],
    ['expires_at' => '2026-01-15T09:59:59Z'], ['issued_at' => '2026-02-29T10:00:00Z'],
    ['issued_at' => '2026-01-15T10:00:00+00:00'], ['issued_at' => '2026-01-15T10:00:00.123Z'],
    ['issued_at' => '2026-01-15T24:00:00Z'], ['issued_at' => '2026-01-15T10:00:60Z'], ['issued_at' => 0],
    ['scope' => ['kind' => 'store', 'tenant_id' => 'tenant-demo', 'store_id' => null]],
    ['total' => ['amount_minor' => '1.25'] + $moneyWire], ['lines' => [2 => $array['lines'][0]]],
    ['lines' => ['bad']], ['lines' => [['amount' => $moneyWire]]],
] as $change) {
    rejects(InvalidArgumentException::class, static fn () => QuoteSnapshot::fromArray($change + $array, $scope));
}
foreach (array_keys($array) as $key) {
    rejects(InvalidArgumentException::class, static fn () => QuoteSnapshot::fromArray(array_diff_key($array, [$key => true]), $scope));
}
rejects(InvalidArgumentException::class, static fn () => $quote->expiryReachedAt('now'));
foreach ([
    [1 => ['key' => 'duration', 'value' => '30']], [['key' => 'duration']], [['key' => 12, 'value' => null]],
    [['key' => 'bad term', 'value' => '10']], [['key' => 'duration', 'value' => 30]],
    [['key' => 'label', 'value' => "bad\xff"]], [['key' => 'duration', 'value' => null, 'unit' => 'day']],
    [['key' => 'dup', 'value' => null], ['key' => 'dup', 'value' => 'second']],
] as $badTerms) {
    rejects(InvalidArgumentException::class, static fn () => new QuoteLine($large, $badTerms));
}

if (($argv[1] ?? null) === '--fixture') {
    echo $golden . PHP_EOL;
    exit;
}
if (($argv[1] ?? null) === '--benchmark') {
    $operations = [
        'money round-trip and exact toman display' => static fn () => IrrDisplay::tomanV1(
            Money::fromArray(json_decode(encode($large), true, 512, JSON_THROW_ON_ERROR)),
        ),
        'two-line quote round-trip' => static fn () => QuoteSnapshot::fromArray(
            json_decode(encode($quote), true, 512, JSON_THROW_ON_ERROR), $scope,
        ),
    ];
    $iterations = 10000;
    foreach ($operations as $label => $operation) {
        $samples = [];
        for ($run = 0; $run < 10; $run++) {
            $start = hrtime(true);
            for ($n = 0; $n < $iterations; $n++) {
                $operation();
            }
            if ($run > 0) {
                $samples[] = (hrtime(true) - $start) / $iterations / 1000;
            }
        }
        sort($samples);
        printf("%s: %.3f µs/op median (%.3f–%.3f), %d iterations × 9\n", $label, $samples[4], min($samples), max($samples), $iterations);
    }
    printf("Money wire %d bytes, quote fixture %d bytes\n", strlen(encode($large)), strlen($golden));
}
echo "CORE-025 money and quote contract passed\n";
