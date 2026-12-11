<?php

declare(strict_types=1);

use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Quotes\QuoteLine;
use Faoxima\Orders\Quotes\QuoteSnapshot;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function quoteContractCheck(bool $valid, string $test): void
{
    if (!$valid) {
        throw new RuntimeException($test);
    }
}

function quoteContractJson(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
}

function quoteContractRead(string $component, string $wire, ScopeRef $expectedScope): JsonSerializable
{
    $decoded = json_decode($wire, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($decoded)) {
        throw new InvalidArgumentException('Wire object required');
    }
    return match ($component) {
        'ScopeRef' => ScopeRef::fromArray($decoded),
        'QuoteLine' => QuoteLine::fromArray($decoded),
        'QuoteSnapshot' => QuoteSnapshot::fromArray($decoded, $expectedScope),
    };
}

if (PHP_SAPI !== 'cli' || $argc > 2 || !in_array($argv[1] ?? '', ['', '--export', '--benchmark'], true)) {
    exit(2);
}
$api = json_decode(file_get_contents(dirname(__DIR__, 2) . '/contracts/v1/openapi.json'), true, flags: JSON_THROW_ON_ERROR);
quoteContractCheck($api['openapi'] === '3.1.0' && $api['paths'] === [], 'OpenAPI remains component-only');
$schemas = $api['components']['schemas'];
$quote = $schemas['QuoteSnapshot']['examples'][0];
$scope = $quote['scope'];
$line = $quote['lines'][0];
$expectedScope = ScopeRef::fromArray($scope);
$golden = quoteContractJson($quote);
quoteContractCheck(hash('sha256', $golden) === 'ab3666ca56b261554418faed4bcc3b819fefd84a757e94acf5f62c1a9d5d7eef',
    'Quote example is byte-identical to the admitted CORE-025 fixture');
quoteContractCheck($schemas['QuoteLine']['examples'][0] === $line && $schemas['ScopeRef']['examples'][1] === $scope, 'Examples share the quote wire values');
quoteContractCheck(quoteContractJson(quoteContractRead('QuoteSnapshot', quoteContractJson(array_reverse($quote, true)), $expectedScope)) === $golden,
    'Input object order is irrelevant and PHP emits stable field order');

$cases = [];
$addWire = static function (string $component, string $name, string $json, bool $schema, ?string $phpDifference = null, ?array $withScope = null) use (&$cases): void {
    $php = $phpDifference === null ? $schema : !$schema;
    $cases[] = compact('component', 'name', 'json', 'schema', 'php', 'phpDifference', 'withScope');
};
$add = static function (string $component, string $name, mixed $value, bool $schema, ?string $phpDifference = null, ?array $withScope = null) use ($addWire): void {
    $addWire($component, $name, quoteContractJson($value), $schema, $phpDifference, $withScope);
};
$add('ScopeRef', 'store', $scope, true);
$add('ScopeRef', 'tenant', $schemas['ScopeRef']['examples'][0], true);
foreach ([
    'astral-and-persian' => 'مستأجر🧾', 'decomposed' => "Cafe\u{0301}", 'format-code-point' => "a\u{200D}b",
    'formerly-separator' => "a\u{180E}b", 'replacement-character' => "a\u{FFFD}", 'private-use' => "\u{E000}",
    'beyond-storage-fixture' => str_repeat('آ', 300),
] as $name => $id) {
    $add('ScopeRef', $name, array_replace($scope, ['store_id' => $id]), true);
}
foreach ([
    'empty' => '', 'missing-type' => null, 'number' => 42, 'space' => 'a b', 'line-feed' => "a\n",
    'c0' => "a\0b", 'delete' => "a\u{007F}", 'c1-last' => "a\u{009F}",
    'nbsp' => "a\u{00A0}", 'ogham' => "a\u{1680}", 'figure-space' => "a\u{2007}",
    'line-separator' => "a\u{2028}", 'paragraph-separator' => "a\u{2029}", 'narrow-nbsp' => "a\u{202F}",
    'medium-space' => "a\u{205F}", 'ideographic-space' => "a\u{3000}",
] as $name => $id) {
    $add('ScopeRef', $name, array_replace($scope, ['tenant_id' => $id]), false);
}
foreach (array_keys($scope) as $key) {
    $add('ScopeRef', "missing-$key", array_diff_key($scope, [$key => true]), false);
}
$add('ScopeRef', 'extra-scope-key', $scope + ['extra' => 'fixture'], false);
$add('ScopeRef', 'tenant-with-store', array_replace($scope, ['kind' => 'tenant', 'store_id' => null]), false);
$add('ScopeRef', 'unknown-kind', array_replace($scope, ['kind' => 'channel']), false);
$addWire('ScopeRef', 'lone-high-surrogate', '{"kind":"tenant","tenant_id":"\uD800"}', false);
$addWire('ScopeRef', 'lone-low-surrogate', '{"kind":"tenant","tenant_id":"\uDC00"}', false);
$addWire('ScopeRef', 'paired-surrogate', '{"kind":"tenant","tenant_id":"\uD83E\uDDFE"}', true);

$add('QuoteLine', 'example', $line, true);
$add('QuoteLine', 'empty-terms', array_replace($line, ['terms' => []]), true);
$statementTerms = [['key' => '۲🧾', 'value' => "متن\n\u{0000}"], ['key' => 'ب', 'value' => ''], ['key' => 'الف', 'value' => null]];
$ordered = array_replace($line, ['terms' => $statementTerms]);
$add('QuoteLine', 'ordered-utf8-terms', $ordered, true);
quoteContractCheck(QuoteLine::fromArray($ordered)->terms === $statementTerms, 'Term order and values are preserved verbatim');
foreach (['9223372036854775807', '-9223372036854775807', '9007199254740993', '-9007199254740993', '0'] as $amount) {
    $add('QuoteLine', "amount-$amount", array_replace($line, ['amount' => array_replace($line['amount'], ['amount_minor' => $amount])]), true);
}
foreach (['9223372036854775808', '-9223372036854775808', '1e3', '-0', '۱۲', "1\n", 9007199254740993, null] as $index => $amount) {
    $add('QuoteLine', "bad-amount-$index", array_replace($line, ['amount' => array_replace($line['amount'], ['amount_minor' => $amount])]), false);
}
foreach ([['currency' => 'IRT'], ['currency_spec_version' => '1'], ['extra' => true]] as $index => $change) {
    $add('QuoteLine', "bad-money-$index", array_replace($line, ['amount' => array_replace($line['amount'], $change)]), false);
}
$add('QuoteLine', 'decimal-version-token', array_replace($line, ['amount' => array_replace($line['amount'], ['currency_spec_version' => 1.0])]), true, 'JSON Schema integers are numeric, PHP requires the decoded int type');
foreach (array_keys($line) as $key) {
    $add('QuoteLine', "missing-$key", array_diff_key($line, [$key => true]), false);
}
$add('QuoteLine', 'extra-key', $line + ['requested_price' => 'fixture'], false);
foreach ([['key' => 'x'], ['value' => 'x'], ['key' => 'x', 'value' => true], ['key' => 'x', 'value' => []],
    ['key' => '', 'value' => 'x'], ['key' => "x\u{2003}", 'value' => 'x'], ['key' => 'x', 'value' => 'y', 'extra' => true]] as $index => $term) {
    $add('QuoteLine', "bad-term-$index", array_replace($line, ['terms' => [$term]]), false);
}
$add('QuoteLine', 'case-sensitive-distinct-term-keys', array_replace($line, ['terms' => [['key' => 'Key', 'value' => null], ['key' => 'key', 'value' => 'changed']]]), true);
$add('QuoteLine', 'duplicate-term-key-not-value', array_replace($line, ['terms' => [['key' => 'same', 'value' => null], ['key' => 'same', 'value' => 'changed']]]), true, 'PHP enforces uniqueness by term key');
$add('QuoteLine', 'duplicate-identical-term', array_replace($line, ['terms' => [$statementTerms[0], $statementTerms[0]]]), true, 'PHP enforces uniqueness by term key');
$add('QuoteLine', 'terms-empty-object', array_replace($line, ['terms' => (object) []]), false, 'PHP associative decoding maps an empty object to a list');
$add('QuoteLine', 'terms-numeric-object', array_replace($line, ['terms' => (object) [$statementTerms[0]]]), false, 'PHP associative decoding maps consecutive numeric object keys to list indices');
$loneValue = str_replace('"duration_quantity","value":"30"', '"duration_quantity","value":"\uDFFF"', quoteContractJson($line));
$addWire('QuoteLine', 'term-value-lone-surrogate', $loneValue, false);

$add('QuoteSnapshot', 'golden', $quote, true);
$add('QuoteSnapshot', 'nullable-expiry-and-independent-total', array_replace($quote, ['expires_at' => null, 'lines' => [],
    'total' => array_replace($quote['total'], ['amount_minor' => '-9223372036854775807'])]), true);
$add('QuoteSnapshot', 'expiry-equals-issue', array_replace($quote, ['expires_at' => $quote['issued_at']]), true);
$add('QuoteSnapshot', 'leap-calendar', array_replace($quote, ['issued_at' => '2024-02-29T23:59:59Z', 'expires_at' => null]), true);
$add('QuoteSnapshot', 'four-digit-year-bounds', array_replace($quote, ['issued_at' => '0001-01-01T00:00:00Z', 'expires_at' => '9999-12-31T23:59:59Z']), true);
$add('QuoteSnapshot', 'unicode-references', array_replace($quote, ['quote_ref' => 'پیشنهاد🧾', 'offer_ref' => "آ\u{200D}ب", 'catalog_revision' => str_repeat('آ', 300)]), true);
$add('QuoteSnapshot', 'line-order-and-repeats', array_replace($quote, ['lines' => [$quote['lines'][1], $line, $line]]), true);
foreach (array_keys($quote) as $key) {
    $add('QuoteSnapshot', "missing-$key", array_diff_key($quote, [$key => true]), false);
}
$add('QuoteSnapshot', 'extra-key', $quote + ['authorization' => 'fixture'], false);
foreach ([['schema_version' => '1'], ['schema_version' => 2], ['quote_ref' => ''], ['offer_ref' => "a\u{0085}"],
    ['catalog_revision' => "r\u{3000}1"], ['expires_at' => true], ['lines' => null],
    ['scope' => ScopeRef::tenantWide('tenant-demo')->toArray()], ['lines' => [$line + ['extra' => 1]]],
    ['total' => array_replace($quote['total'], ['amount_minor' => '9223372036854775808'])],
] as $index => $change) {
    $add('QuoteSnapshot', "bad-field-$index", array_replace($quote, $change), false);
}
foreach (['2024-02-29T00:00:00.001Z', '2024-02-29T00:00:00+00:00', '2024-02-29t00:00:00z', '2024-02-29T00:00:60Z',
    '2024-02-29T24:00:00Z', '0000-01-01T00:00:00Z', '10000-01-01T00:00:00Z', '2024-13-01T00:00:00Z',
    '2024-01-32T00:00:00Z', "2024-02-29T00:00:00Z\n"] as $index => $date) {
    $add('QuoteSnapshot', "bad-timestamp-$index", array_replace($quote, ['issued_at' => $date, 'expires_at' => null]), false);
}
foreach (['2026-02-29T10:00:00Z', '2024-04-31T10:00:00Z', '1900-02-29T00:00:00Z'] as $index => $date) {
    $add('QuoteSnapshot', "bad-calendar-$index", array_replace($quote, ['issued_at' => $date, 'expires_at' => null]), true, 'PHP checks the calendar, date-time is an annotation for structural validation');
}
$add('QuoteSnapshot', 'expiry-before-issue', array_replace($quote, ['expires_at' => '2026-01-15T09:59:59Z']), true, 'PHP compares expiry and issue time');
$add('QuoteSnapshot', 'decimal-version-token', array_replace($quote, ['schema_version' => 1.0]), true, 'JSON Schema integers are numeric, PHP requires the decoded int type');
$add('QuoteSnapshot', 'empty-object-lines', array_replace($quote, ['lines' => (object) []]), false, 'PHP associative decoding maps an empty object to a list');
foreach ([ScopeRef::storeScoped('other-tenant', 'store-demo'), ScopeRef::storeScoped('tenant-demo', 'other-store'),
    ScopeRef::storeScoped('Tenant-demo', 'store-demo'), ScopeRef::tenantWide('tenant-demo')] as $index => $mismatch) {
    $add('QuoteSnapshot', "expected-scope-$index", $quote, true, 'PHP checks the trusted expected scope supplied outside the payload', $mismatch->toArray());
}

$mismatches = 0;
foreach ($cases as $case) {
    $scopeForCase = $case['withScope'] === null ? $expectedScope : ScopeRef::fromArray($case['withScope']);
    $label = $case['component'] . '/' . $case['name'];
    if ($case['php'] !== $case['schema']) {
        $mismatches++;
    }
    try {
        $value = quoteContractRead($case['component'], $case['json'], $scopeForCase);
    } catch (DomainException | InvalidArgumentException | OverflowException | JsonException $error) {
        quoteContractCheck(!$case['php'], "$label: PHP unexpectedly rejected the sample: " . $error->getMessage());
        continue;
    }
    quoteContractCheck($case['php'], "$label: PHP unexpectedly accepted the sample");
    $canonical = quoteContractJson($value);
    quoteContractCheck(quoteContractJson(quoteContractRead($case['component'], $canonical, $scopeForCase)) === $canonical,
        "$label: canonical PHP output failed a round trip");
}
foreach (["{\"kind\":\"tenant\",\"tenant_id\":\"bad\xff\"}", "{\"kind\":\"tenant\",\"tenant_id\":\"\xc0\xaf\"}"] as $invalidUtf8) {
    try {
        quoteContractRead('ScopeRef', $invalidUtf8, $expectedScope);
    } catch (JsonException) {
        continue;
    }
    throw new RuntimeException('JSON decoder must reject invalid raw UTF-8 before schema validation');
}

if (($argv[1] ?? '') === '--export') {
    echo quoteContractJson($cases), "\n";
} else {
    printf("REL-032 PHP %s: %d wire cases, %d labelled PHP/schema distinctions and 2 malformed UTF-8 JSON texts.\n",
        PHP_VERSION, count($cases), $mismatches);
}
if (($argv[1] ?? '') === '--benchmark') {
    $iterations = 2500;
    $times = [];
    for ($run = 0; $run < 8; $run++) {
        $start = hrtime(true);
        for ($i = 0; $i < $iterations; $i++) {
            $encoded = quoteContractJson(quoteContractRead('QuoteSnapshot', $golden, $expectedScope));
            quoteContractCheck($encoded === $golden, 'Benchmark round-trip mismatch');
        }
        if ($run > 0) {
            $times[] = (hrtime(true) - $start) / $iterations / 1000;
        }
    }
    sort($times);
    printf("%d-byte quote, median PHP decode/check/encode %.3f µs (%.3f–%.3f).\n", strlen($golden), $times[3], $times[0], $times[6]);
}
