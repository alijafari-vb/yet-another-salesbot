<?php

declare(strict_types=1);

use Faoxima\Core\Money\ExactRatio;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Accounting\CommercialCostEvidence;
use Faoxima\Orders\Accounting\CommercialRefundEvidence;
use Faoxima\Orders\Accounting\JournalEntry;
use Faoxima\Orders\Accounting\JournalPosting;
use Faoxima\Orders\Accounting\JournalRepository;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Orders\Pricing\CanonicalPriceComparison;
use Faoxima\Orders\Pricing\CommercialPriceTrace;
use Faoxima\Orders\Pricing\PurchasePriceStages;
use Faoxima\Orders\Quotes\QuoteLine;
use Faoxima\Orders\Quotes\QuoteSnapshot;
use Faoxima\Orders\Quotes\QuoteSnapshotRepository;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function core055Same(mixed $expected, mixed $observed, string $test): void
{
    if ($expected !== $observed) {
        throw new RuntimeException($test . ': expected ' . var_export($expected, true) . ', observed ' . var_export($observed, true));
    }
}

function core055Rejects(string $class, callable $work): void
{
    try {
        $work();
    } catch (Throwable $error) {
        if (!$error instanceof $class) {
            throw new RuntimeException('Unexpected fixture exception ' . $error::class, previous: $error);
        }
        return;
    }
    throw new RuntimeException('Expected ' . $class);
}

function core055Amount(?Money $amount): ?string
{
    return $amount === null ? null : (string) $amount->amountMinor;
}

function core055Fact(string $source, ?string $amount, string $unit = 'IRR'): array
{
    return ['source' => $source, 'unit' => $unit, 'amount' => $amount === null ? null : Money::irr($amount)];
}

function core055Wire(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

/** Read actual isolated SQL rows and the exact stored quote and journal through admitted readers. */
function core055Readback(ScopeRef $scope, QuoteSnapshot $quote): array
{
    $dsn = (string) getenv('FAOXIMA_TEST_DSN');
    if (preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_055_commercial_evidence;charset=utf8mb4\z/', $dsn) !== 1) {
        throw new InvalidArgumentException('Use the isolated CORE-055 loopback fixture.');
    }
    $pdo = new PDO($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    core055Same(0, (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn(),
        'Fixture schema is empty');
    foreach (['core-028-quote-schema.sql', 'core-034-journal-schema.sql'] as $schema) {
        $pdo->exec((string) file_get_contents(__DIR__ . '/fixtures/' . $schema));
    }
    $pdo->exec(CheckoutSchema::tableDdl());
    $pdo->exec('CREATE TABLE Payment_report (id_order VARCHAR(32) PRIMARY KEY, checkout_ref VARCHAR(32), price_irr BIGINT) ENGINE=InnoDB');
    $pdo->beginTransaction();
    QuoteSnapshotRepository::append($pdo, $scope, $quote);
    JournalRepository::append($pdo, $scope, new JournalEntry($scope, 'funding-1', 'checkout-1', [
        new JournalPosting('fixture-accepted', Money::irr('102000')),
        new JournalPosting('fixture-wallet', Money::irr('-22000')),
        new JournalPosting('fixture-external', Money::irr('-80000')),
    ]));
    $pdo->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,wallet_amount,external_amount,
        payment_order_id,meta,created_at,updated_at) VALUES ('checkout-1','fixture','getconfigafterpay','fixture-purchase',
        102000,22000,80000,'payment-1',?,1,1)")->execute([core055Wire(['quote_ref' => 'quote-1'])]);
    $pdo->exec("INSERT INTO Payment_report VALUES ('payment-1','checkout-1',80000)");
    $pdo->commit();

    $pdo->exec('SET TRANSACTION READ ONLY');
    $pdo->beginTransaction();
    $row = $pdo->query("SELECT checkout_id,final_price,wallet_amount,external_amount,payment_order_id,meta
        FROM checkout_order WHERE checkout_id='checkout-1'")->fetch(PDO::FETCH_ASSOC);
    $payment = $pdo->query("SELECT id_order,checkout_ref,price_irr FROM Payment_report WHERE id_order='payment-1'")->fetch(PDO::FETCH_ASSOC);
    core055Same($row['payment_order_id'], $payment['id_order'], 'Original SQL checkout links the exact payment');
    $storedQuote = QuoteSnapshotRepository::find($pdo, $scope, $quote->quoteRef);
    core055Same(core055Wire($quote), core055Wire($storedQuote), 'Quote reader preserves original bytes');
    $journal = JournalRepository::find($pdo, $scope, 'funding-1');
    core055Same($row['checkout_id'], $journal?->referenceRef, 'Original journal links the exact checkout');
    core055Same(['102000', '-22000', '-80000'], array_map(static fn (JournalPosting $posting): string => (string) $posting->amount->amountMinor,
        $journal->postings), 'Journal postings independently confirm both payment portions');

    return [$pdo, $storedQuote, ['scope' => $scope, 'ref' => $row['checkout_id'],
        'quote_ref' => json_decode($row['meta'], true, flags: JSON_THROW_ON_ERROR)['quote_ref'],
        'payment_ref' => $row['payment_order_id'],
        'wallet' => Money::irr((string) $row['wallet_amount']), 'external' => Money::irr((string) $row['external_amount'])]
        + core055Fact('checkout-order', (string) $row['final_price']),
        ['scope' => $scope, 'ref' => $payment['id_order'], 'checkout_ref' => $payment['checkout_ref']]
        + core055Fact('payment-report', (string) $payment['price_irr'])];
}

$scope = ScopeRef::storeScoped('fixture-tenant', 'fixture-store');
$asOf = new DateTimeImmutable('2026-01-01T10:05:00Z');
$quote = new QuoteSnapshot($scope, 'quote-1', 'fixed-offer', 'revision-1', '2026-01-01T10:00:00Z', '2026-01-01T10:10:00Z',
    Money::irr('102000'), [new QuoteLine(Money::irr('102000'), [['key' => 'duration_days', 'value' => '30']])]);
$pdo = null;
if (($argv[1] ?? null) === '--pure') {
    $checkout = ['scope' => $scope, 'ref' => 'checkout-1', 'quote_ref' => 'quote-1', 'payment_ref' => 'payment-1', 'wallet' => Money::irr('22000'),
        'external' => Money::irr('80000')] + core055Fact('checkout-order', '102000');
    $payment = ['scope' => $scope, 'ref' => 'payment-1', 'checkout_ref' => 'checkout-1'] + core055Fact('payment-report', '80000');
} else {
    [$pdo, $quote, $checkout, $payment] = core055Readback($scope, $quote);
}

$offer = ['scope' => $scope, 'kind' => 'fixed', 'offer_ref' => 'fixed-offer', 'revision' => 'revision-1',
    'quote_ref' => 'quote-1'] + core055Fact('catalog', '100000');
$steps = [
    ['key' => 'personal', 'source' => 'fixture-discount', 'change' => ExactRatio::fromStrings('90', '100'),
        'rounding' => ExactRatio::HALF_EVEN, 'observed' => core055Fact('bot-price', '90000')],
    ['key' => 'coupon', 'source' => 'fixture-coupon', 'change' => Money::irr('-5000'), 'observed' => core055Fact('bot-price', '85000')],
    ['key' => 'fx', 'source' => 'fixture-fx', 'change' => ExactRatio::fromStrings('6', '5'),
        'rounding' => ExactRatio::HALF_EVEN, 'observed' => core055Fact('bot-price', '102000')],
];
$price = static fn (array $candidate = [], ?array $adjustments = null, ?DateTimeImmutable $clock = null,
    ?array $funding = null, ?array $confirmed = null): array => CommercialPriceTrace::inspect($scope,
        array_replace($offer, $candidate), $adjustments ?? $steps, $quote, $funding ?? $checkout, $confirmed ?? $payment, $clock ?? $asOf);
$trace = $price();
core055Same('verified', $trace['state'], 'Fixed price, accepted quote, checkout, funding and payment agree');
core055Same(['100000', '90000', '85000', '102000', '102000', '102000', '102000', '80000'],
    array_map(static fn (array $row): ?string => core055Amount($row['observed']), $trace['stages']), 'Independent price stage oracle');
core055Same(core055Wire($trace), core055Wire($price()), 'Trace repeats deterministically');
core055Same('90000', (string) PurchasePriceStages::miniAppPersonalAmount(100000, 10), 'Legacy helper matches the independent personal stage');
$changed = $steps;
$changed[1]['observed']['amount'] = Money::irr('84000');
core055Same('coupon', $price(adjustments: $changed)['first_divergent_stage'], 'Later matching figures do not hide first divergence');
$changed[0]['observed']['unit'] = 'legacy_recorded_units';
$partial = $price(adjustments: $changed);
core055Same(['personal', 'coupon', null], [$partial['first_unverified_stage'], $partial['first_divergent_stage'],
    $partial['stages'][1]['observed']], 'Unverified unit is separate from known divergence');
core055Same('quote_revision_changed', $price(['revision' => 'revision-2'])['stages'][4]['reason'], 'Changed revision blocks a match');
core055Same('quote_outside_observed_window', $price(clock: new DateTimeImmutable('2026-01-01T10:10:00Z'))['stages'][4]['reason'], 'Expiry observation at equality');
core055Same('quote_identity_unavailable', CommercialPriceTrace::inspect($scope, $offer, $steps, null, null, null, $asOf)['stages'][4]['reason'],
    'A missing quote never verifies recorded payment');
core055Same('checkout', $price(funding: array_replace($checkout, ['quote_ref' => 'other-quote']))['first_divergent_stage'], 'Exact quote link');
core055Same('payment', $price(confirmed: array_replace($payment, ['checkout_ref' => 'other-checkout']))['first_divergent_stage'], 'Exact payment link');
core055Same('payment_checkout_conflict', $price(confirmed: array_replace($payment, ['ref' => 'prior-attempt']))['stages'][7]['reason'],
    'An observed amount from another payment attempt on the same checkout stays separate');
$split = $price(funding: array_replace($checkout, ['wallet' => Money::irr('21999')]));
core055Same(['funding', 'payment'], [$split['first_divergent_stage'], $split['first_unverified_stage']], 'A conflicting split cannot verify payment');
core055Rejects(DomainException::class, fn () => $price(confirmed: array_replace($payment, ['scope' => ScopeRef::storeScoped('fixture-tenant', 'other')])));
core055Rejects(InvalidArgumentException::class, fn () => $price(adjustments: [$steps[0], $steps[0]]));

$custom = ['scope' => $scope, 'kind' => 'custom', 'offer_ref' => 'custom-offer', 'revision' => 'revision-1',
    'quote_ref' => 'custom-quote'] + core055Fact('custom-input', '5');
$customQuote = new QuoteSnapshot($scope, 'custom-quote', 'custom-offer', 'revision-1', '2026-01-01T10:00:00Z', '2026-01-01T10:10:00Z', Money::irr('6'), []);
$customRatios = [['ratio' => ExactRatio::fromStrings('1', '2'), 'rounding' => ExactRatio::HALF_AWAY_FROM_ZERO],
    ['ratio' => ExactRatio::fromStrings('2', '1'), 'rounding' => ExactRatio::HALF_EVEN]];
$customSteps = [
    ['key' => 'discount', 'source' => 'fixture', 'change' => $customRatios[0]['ratio'], 'rounding' => $customRatios[0]['rounding'],
        'observed' => core055Fact('mini-app-price', '3')],
    ['key' => 'fx', 'source' => 'fixture', 'change' => $customRatios[1]['ratio'], 'rounding' => $customRatios[1]['rounding'],
        'observed' => core055Fact('mini-app-price', '6')],
];
$customTrace = CommercialPriceTrace::inspect($scope, $custom, $customSteps, $customQuote, null, null, $asOf);
$ratioComparison = CanonicalPriceComparison::compare(Money::irr('5'), $customRatios, ExactRatio::HALF_EVEN);
core055Same(['6', '5', '6', 'checkout'], [core055Amount($ratioComparison['staged']), core055Amount($ratioComparison['single_round']),
    core055Amount($customTrace['stages'][3]['observed']), $customTrace['first_unverified_stage']], 'Custom staged and single-round evidence');
$widePrice = '9007199254740995';
$wide = CommercialPriceTrace::inspect($scope, array_replace($offer, ['amount' => Money::irr($widePrice)]), [],
    new QuoteSnapshot($scope, 'quote-1', 'fixed-offer', 'revision-1', '2026-01-01T10:00:00Z', '2026-01-01T10:10:00Z', Money::irr($widePrice), []),
    array_replace($checkout, ['amount' => Money::irr($widePrice), 'wallet' => Money::irr('5'), 'external' => Money::irr('9007199254740990')]),
    array_replace($payment, ['amount' => Money::irr('9007199254740990')]), $asOf);
core055Same('verified', $wide['state'], 'Exact mixed funding above JavaScript safe integer range');
core055Same(true, str_contains(core055Wire($wide), '"amount_minor":"9007199254740995"'), 'Wire preserves wide decimal as a string');

$cycleKey = ['scope' => $scope, 'invoice_ref' => 'invoice-1', 'cycle_ref' => 'cycle-1'];
$cycle = $cycleKey + ['payment_ref' => 'funded-renewal-1'] + core055Fact('paid-cycle', '60000');
$components = [
    $cycleKey + ['ref' => 'extra-1', 'kind' => 'extra', 'attribution' => 'attributed', 'payment_ref' => 'paid-extra-1'] + core055Fact('extra-row', '10000'),
    $cycleKey + ['ref' => 'gift-renewal', 'kind' => 'renewal', 'attribution' => 'excluded'] + core055Fact('gift-row', '5000'),
];
$service = $cycleKey + ['source' => 'verified-provider-observation', 'freshness' => 'current', 'observed_at' => $asOf,
    'traffic' => ['state' => 'known', 'unit' => 'bytes', 'remaining' => '2', 'total' => '3'],
    'time' => ['state' => 'known', 'unit' => 'seconds', 'remaining' => '3', 'total' => '7']];
$settlements = [$cycleKey + ['ref' => 'settlement-1'] + core055Fact('recorded-settlement', '5000')];
$comparison = ['source' => 'fixture-explicit-basis', 'basis' => Money::irr('70000'), 'rounding' => ExactRatio::FLOOR];
$refund = static fn (?array $observation = null, ?array $attributed = null, ?array $recorded = null, ?array $basis = null): array =>
    CommercialRefundEvidence::inspect($scope, $cycle, $attributed ?? $components, $observation ?? $service, $recorded ?? $settlements,
        $asOf, $basis ?? $comparison);
$attribution = $refund();
core055Same(['verified', '70000', '20000', '5000', 'excluded', 'verified'], [$attribution['state'], core055Amount($attribution['funded_total']),
    core055Amount($attribution['comparison']['amount']), core055Amount($attribution['recorded_settlements'][0]['amount']),
    $attribution['components'][1]['state'], $attribution['settlement_state']], 'Attribution, arithmetic and recorded effects stay independent');
core055Same(core055Wire($attribution), core055Wire($refund()), 'Repeated refund evidence retains exact original references');
$unbounded = ['state' => 'unbounded', 'unit' => 'bytes'];
core055Same('30000', core055Amount($refund(array_replace($service, ['traffic' => $unbounded]))['comparison']['amount']), 'Unbounded traffic factor');
$zero = array_replace($service['traffic'], ['remaining' => '0']);
core055Same('0', core055Amount($refund(array_replace($service, ['traffic' => $zero]))['comparison']['amount']), 'Verified finite zero');
foreach ([['traffic' => ['state' => 'unknown', 'unit' => 'bytes']], ['freshness' => 'stale'],
    ['observed_at' => $asOf->modify('+1 second')], ['cycle_ref' => 'wrong-cycle']] as $change) {
    core055Same(null, $refund(array_replace($service, $change))['comparison'], 'Unusable observations cannot produce a comparison');
}
$ambiguous = [$components[0], array_replace($components[0], ['cycle_ref' => 'other-cycle'])];
core055Same('conflict', $refund(attributed: $ambiguous)['state'], 'Duplicate or conflicting attribution');
core055Same(null, $refund(attributed: [array_replace($components[0], ['attribution' => 'unknown'])])['funded_total'], 'Unknown component attribution blocks a complete basis');
core055Same('conflict', $refund(recorded: [$settlements[0], $settlements[0]])['settlement_state'], 'Duplicate settlement references remain visible');
core055Same('comparison_basis_exceeds_attributed_funding', $refund(basis: array_replace($comparison, ['basis' => Money::irr('70001')]))['comparison_reason'],
    'A proposed comparison cannot exceed the attributed evidence');
core055Rejects(InvalidArgumentException::class, fn () => $refund(array_replace($service, ['traffic' => $unbounded + ['remaining' => '2']])));
core055Rejects(DomainException::class, fn () => $refund(recorded: [array_replace($settlements[0], ['scope' => ScopeRef::storeScoped('other', 'fixture-store')])]));

$costFact = static fn (string $ref, string $source, ?string $amount): array => ['scope' => $scope, 'reference' => 'checkout-1',
    'source_ref' => $ref, 'effective_at' => $asOf] + core055Fact($source, $amount);
$facts = ['price' => $costFact('price-1', 'recorded-checkout', '102000'), 'direct_cost' => $costFact('cost-1', 'cost-record', '34000'),
    'overhead' => $costFact('overhead-1', 'overhead-record', '2000'), 'fee' => $costFact('fee-1', 'recorded-fee', '1000')];
$scenario = ['mode' => 'markup', 'rate_bp' => '2000', 'increment_toman' => '100'];
$cost = static fn (array $changes = []): array => CommercialCostEvidence::inspect($scope, 'checkout-1', $asOf, array_replace($facts, $changes), $scenario);
$observedCost = $cost();
core055Same(['verified', '37000', '65000', ['numerator' => '65000', 'denominator' => '102000'], '4500'], [$observedCost['state'],
    core055Amount($observedCost['cost_basis']), core055Amount($observedCost['difference']), $observedCost['margin']->jsonSerialize(),
    $observedCost['scenario']['price_toman']], 'Independent cost, difference, ratio and scenario');
core055Same(core055Wire($observedCost), core055Wire($cost()), 'Cost evidence repeats deterministically');
core055Same('36000', core055Amount($cost(['fee' => $costFact('fee-1', 'recorded-fee', '0')])['cost_basis']), 'Recorded zero fee is valid');
foreach ([['amount' => null], ['unit' => 'legacy_recorded_units'], ['effective_at' => $asOf->modify('+1 second')]] as $change) {
    $incomplete = $cost(['fee' => array_replace($facts['fee'], $change)]);
    core055Same([['fee'], null, null], [$incomplete['unresolved_facts'], $incomplete['difference'], $incomplete['scenario']], 'An unusable fee withholds the basis');
}
$priceZero = $cost(['price' => $costFact('price-1', 'recorded-checkout', '0')]);
core055Same(['-37000', null, 'zero_price'], [core055Amount($priceZero['difference']), $priceZero['margin'], $priceZero['margin_reason']], 'Zero price has no margin ratio');
core055Same('conflict', $cost(['fee' => array_replace($facts['fee'], ['reference' => 'other-checkout'])])['state'], 'Fee must relate to the exact record');
core055Same('whole_toman_basis_required', $cost(['fee' => $costFact('fee-1', 'recorded-fee', '1001')])['scenario_reason'],
    'Exact recorded fractions are preserved without rounding a scenario input');
core055Rejects(OverflowException::class, fn () => $cost(['direct_cost' => $costFact('cost-1', 'cost-record', '9223372036854775807')]));
core055Rejects(DomainException::class, fn () => $cost(['fee' => array_replace($facts['fee'], ['scope' => ScopeRef::storeScoped('fixture-tenant', 'other')])]));

if ($pdo !== null) {
    core055Same(true, $pdo->inTransaction(), 'The fixture-owned read-only transaction remains under caller control');
    $pdo->rollBack();
    core055Same([1, 1, 1, 1], array_map(static fn (string $table): int => (int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn(),
        ['quote_snapshot', 'checkout_order', 'Payment_report', 'journal_entry']), 'Original source row counts stay exact');
}

printf("CORE-055 commercial evidence passed on PHP %s (%s).\n", PHP_VERSION, $pdo?->getAttribute(PDO::ATTR_SERVER_VERSION) ?? 'pure CLI');
