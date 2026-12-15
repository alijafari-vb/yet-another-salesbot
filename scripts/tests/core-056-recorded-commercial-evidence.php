<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Core\Money\ExactRatio;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Accounting\CommercialRecordedEvidence;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Orders\Quotes\QuoteLine;
use Faoxima\Orders\Quotes\QuoteSnapshot;
use Faoxima\Orders\Quotes\QuoteSnapshotRepository;
use Faoxima\Payments\Fulfillment\Schema as PaymentSchema;
use Faoxima\Payments\Fulfillment\WalletSchema;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function core056Same(mixed $expected, mixed $observed, string $test): void
{
    if ($expected !== $observed) {
        throw new RuntimeException($test . ': expected ' . var_export($expected, true) . ', observed ' . var_export($observed, true));
    }
}

function core056Wire(mixed $value): string
{
    return json_encode($value, JSON_THROW_ON_ERROR);
}

function core056Minor(?Money $money): ?string
{
    return $money === null ? null : (string) $money->amountMinor;
}

function core056Rows(PDO $pdo, string $sql, array $params = []): array
{
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchAll(PDO::FETCH_ASSOC);
}

function core056Read(PDO $pdo, string $owner, string $checkoutRef): array
{
    $checkout = core056Rows($pdo,
        'SELECT * FROM checkout_order WHERE BINARY checkout_id=BINARY ? AND BINARY id_user=BINARY ? LIMIT 2', [$checkoutRef, $owner]);
    $ref = $checkout[0]['payment_order_id'] ?? null;
    $journal = core056Rows($pdo, 'SELECT * FROM payment_fulfillment WHERE BINARY id_order=BINARY ? LIMIT 2', [$ref]);
    $payment = core056Rows($pdo, 'SELECT * FROM Payment_report WHERE id=? AND BINARY id_user=BINARY ? LIMIT 2',
        [$journal[0]['payment_report_id'] ?? null, $owner]);
    $candidates = core056Rows($pdo, 'SELECT checkout_id, id_user, payment_order_id FROM checkout_order
        WHERE BINARY payment_order_id=BINARY ? AND BINARY id_user=BINARY ? LIMIT 2', [$ref, $owner]);
    $meta = json_decode($checkout[0]['meta'] ?? 'null', true, flags: JSON_THROW_ON_ERROR);
    $invoice = core056Rows($pdo, 'SELECT * FROM invoice WHERE BINARY id_invoice=BINARY ? AND BINARY id_user=BINARY ? LIMIT 2',
        [$meta['invoice_id'] ?? null, $owner]);
    $history = core056Rows($pdo, 'SELECT * FROM invoice_sales_history WHERE BINARY id_invoice=BINARY ? AND BINARY id_user=BINARY ? LIMIT 2',
        [$meta['invoice_id'] ?? null, $owner]);
    return ['checkout' => $checkout, 'journal' => $journal, 'payment' => $payment, 'payment_checkouts' => $candidates,
        'invoice' => $invoice, 'history' => $history];
}

function core056Seed(PDO $pdo, ScopeRef $scope): void
{
    core056Same(0, (int) $pdo->query('SELECT COUNT(*) FROM information_schema.tables WHERE TABLE_SCHEMA=DATABASE()')->fetchColumn(),
        'Native fixture schema starts empty');
    $pdo->exec((string) file_get_contents(__DIR__ . '/fixtures/core-028-quote-schema.sql'));
    $pdo->exec(CheckoutSchema::tableDdl());
    $pdo->exec(PaymentSchema::tableDdl());
    $pdo->exec(Statistics::rx_stats_sales_history_schema());
    $pdo->exec(WalletSchema::walletDefinition()['table']);
    $pdo->exec("CREATE TABLE Payment_report (
        id INT UNSIGNED PRIMARY KEY, id_order VARCHAR(191) NOT NULL, id_user VARCHAR(200) NOT NULL,
        id_invoice VARCHAR(500) NOT NULL, price VARCHAR(200) NOT NULL, payment_Status VARCHAR(30) NOT NULL,
        time VARCHAR(200) NOT NULL, KEY idx_pr_id_order (id_order)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE invoice (
        id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(200) NOT NULL, Service_location VARCHAR(200) NOT NULL,
        price_product VARCHAR(200), time_sell VARCHAR(200), name_product VARCHAR(200), Status VARCHAR(50),
        discount_amount VARCHAR(200), discount_code VARCHAR(200)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE cancel_service (
        id INT UNSIGNED PRIMARY KEY, id_user VARCHAR(200) NOT NULL, id_invoice VARCHAR(200), status VARCHAR(20) NOT NULL,
        refund_amount BIGINT UNSIGNED, resolved_at VARCHAR(20), request_kind VARCHAR(12) NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->beginTransaction();

    foreach ([
        ['quote-fixed-r1', 'fixed-offer', 'revision-1', '2026-01-01T10:00:00Z', '102000'],
        ['quote-fixed-r2', 'fixed-offer', 'revision-2', '2026-01-01T10:03:00Z', '130000'],
        ['quote-fixed-r3', 'fixed-offer', 'revision-3', '2026-01-01T10:07:00Z', '140000'],
        ['quote-custom', 'custom-offer', 'revision-1', '2026-01-01T10:00:00Z', '16000'],
    ] as [$quoteRef, $offer, $revision, $issuedAt, $total]) {
        QuoteSnapshotRepository::append($pdo, $scope, new QuoteSnapshot($scope, $quoteRef, $offer, $revision, $issuedAt,
            '2026-01-01T10:10:00Z', Money::irr($total), [new QuoteLine(Money::irr($total), [['key' => 'duration_days', 'value' => '30']])]));
    }

    $pdo->exec("INSERT INTO invoice (id_invoice,id_user,Service_location,price_product,time_sell,name_product,Status) VALUES
        ('invoice-fixed','fixture-owner','Fixture panel','10200','1767261660','Fixed fixture','active'),
        ('invoice-custom','fixture-owner','Fixture panel','1600','1767261660','Custom fixture','active'),
        ('invoice-archived','fixture-owner','Fixture panel','7400','1767261660','Archived fixture','active')");
    foreach (['invoice-fixed', 'invoice-custom', 'invoice-archived'] as $invoice) {
        [$sql, $params] = Statistics::snapshotStatement($invoice, 1767261720);
        $pdo->prepare($sql)->execute($params);
    }
    $pdo->exec("UPDATE invoice SET price_product='13000' WHERE id_invoice='invoice-fixed'");
    $pdo->exec("DELETE FROM invoice WHERE id_invoice='invoice-archived'");

    $insert = $pdo->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,wallet_amount,external_amount,
        status,payment_order_id,settle_order_id,meta,created_at,updated_at)
        VALUES (?, 'fixture-owner', 'getconfigafterpay', ?, ?, ?, ?, 'completed', ?, ?, ?, 1767261660, 1767261720)");
    foreach ([
        ['checkout-fixed', 'invoice-fixed', 'payment-fixed', 'payment-fixed', '10200', '2200', '8000'],
        ['checkout-custom', 'invoice-custom', 'payment-custom', null, '1600', '0', '1600'],
        ['checkout-missing', 'invoice-custom', 'payment-missing', null, '1600', '0', '1600'],
        ['checkout-rival-a', 'invoice-custom', 'payment-rival', null, '1600', '0', '1600'],
        ['checkout-rival-b', 'invoice-custom', 'payment-rival', null, '1600', '0', '1600'],
        ['checkout-conflict', 'invoice-custom', 'payment-conflict', null, '1600', '0', '1600'],
        ['checkout-archived', 'invoice-archived', 'payment-archived', null, '7400', '0', '7400'],
    ] as [$checkout, $invoice, $payment, $settled, $total, $wallet, $external]) {
        $insert->execute([$checkout, 'getconfigafterpay|' . $invoice, $total, $wallet, $external, $payment, $settled,
            core056Wire(['invoice_id' => $invoice, 'invoice_panel' => 'Fixture panel'])]);
    }

    $pdo->exec("INSERT INTO Payment_report VALUES
        (41,'payment-fixed','fixture-owner','getconfigafterpay|invoice-fixed','8000.0000','paid','2026/01/01 13:31:00'),
        (42,'payment-custom','fixture-owner','getconfigafterpay|invoice-custom','1600','paid','1767261660'),
        (43,'payment-rival','fixture-owner','getconfigafterpay|invoice-custom','1600','paid','1767261660'),
        (44,'payment-conflict','fixture-owner','getconfigafterpay|invoice-WRONG','1600','paid','1767261660'),
        (45,'payment-fixed','fixture-owner','getconfigafterpay|invoice-fixed','13000','paid','1767261660'),
        (46,'payment-replacement','fixture-owner','getconfigafterpay|invoice-fixed','8000','paid','1767261660')");
    $pdo->exec("INSERT INTO payment_fulfillment (id,id_order,payment_report_id,operation_type,state,created_at,updated_at,completed_at) VALUES
        (91,'payment-fixed',41,'getconfigafterpay','completed',1767261660,1767261720,1767261720),
        (92,'payment-custom',42,'getconfigafterpay','processing',1767261660,1767261720,NULL),
        (93,'payment-rival',43,'getconfigafterpay','completed',1767261660,1767261720,1767261720),
        (94,'payment-conflict',44,'getconfigafterpay','completed',1767261660,1767261720,1767261720),
        (95,'payment-replacement',46,'getconfigafterpay','completed',1767261660,1767261720,1767261720)");
    $pdo->exec("INSERT INTO cancel_service VALUES (51,'fixture-owner','invoice-fixed','accept',500,'1767261780','refund')");
    $pdo->exec("INSERT INTO wallet_ledger (id, id_user, direction, amount, category, ref_table, ref_id, created_at)
        VALUES (61,'fixture-owner','credit',500,'refund','invoice','invoice-fixed','2026-01-01 10:03:00')");
    $pdo->commit();
}

$dsn = (string) getenv('FAOXIMA_TEST_DSN');
if (preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_056_recorded_commercial_evidence;charset=utf8mb4\z/', $dsn) !== 1) {
    throw new RuntimeException('Use the empty, dedicated loopback CORE-056 fixture database.');
}
$pdo = new PDO($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$scope = ScopeRef::storeScoped('fixture-tenant', 'fixture-store');
$owner = 'fixture-owner';
$asOf = new DateTimeImmutable('2026-01-01T10:05:00Z');
$observedAt = new DateTimeImmutable('2026-01-01T10:04:00Z');
core056Seed($pdo, $scope);

$sourceRows = static fn (): array => [
    core056Rows($pdo, 'SELECT * FROM quote_snapshot ORDER BY quote_ref'),
    core056Rows($pdo, 'SELECT * FROM checkout_order ORDER BY id'),
    core056Rows($pdo, 'SELECT * FROM Payment_report ORDER BY id'),
    core056Rows($pdo, 'SELECT * FROM payment_fulfillment ORDER BY id'),
    core056Rows($pdo, 'SELECT * FROM invoice ORDER BY id_invoice'),
    core056Rows($pdo, 'SELECT * FROM invoice_sales_history ORDER BY id_invoice'),
    core056Rows($pdo, 'SELECT * FROM cancel_service ORDER BY id'),
    core056Rows($pdo, 'SELECT * FROM wallet_ledger ORDER BY id'),
];
$before = core056Wire($sourceRows());
$pdo->exec('SET TRANSACTION READ ONLY');
$pdo->beginTransaction();

$fixed = core056Read($pdo, $owner, 'checkout-fixed');
$custom = core056Read($pdo, $owner, 'checkout-custom');
$archived = core056Read($pdo, $owner, 'checkout-archived');
$readQuote = static fn (string $ref): QuoteSnapshot => QuoteSnapshotRepository::find($pdo, $scope, $ref)
    ?? throw new RuntimeException('Native quote read failed for ' . $ref);
$unit = static fn (string $ref, string $source): array => ['scope' => $scope, 'owner' => $owner, 'ref' => $ref, 'source' => $source,
    'unit' => 'toman_v1', 'observed_at' => $observedAt];
$fact = static fn (string $source, string $amount): array => ['source' => $source, 'unit' => 'IRR', 'amount' => Money::irr($amount)];
$fixedQuotes = array_map($readQuote, ['quote-fixed-r3', 'quote-fixed-r2', 'quote-fixed-r1', 'quote-custom']);
$fixedEvidence = [
    'units' => ['checkout_order' => $unit('checkout-fixed', 'fixture-checkout-unit'), 'Payment_report' => $unit('41', 'fixture-report-unit'),
        'invoice_sales_history' => $unit('invoice-fixed', 'fixture-history-unit')],
    'pricing' => [
        'kind' => 'fixed',
        'binding' => $unit('checkout-fixed', 'fixture-original-binding') + [
            'quote_ref' => 'quote-fixed-r1', 'offer_ref' => 'fixed-offer', 'catalog_revision' => 'revision-1',
        ],
        'base' => $unit('quote-fixed-r1', 'fixture-catalog-revision-1') + ['amount' => '10000'],
        'quotes' => $fixedQuotes,
        'revision_sources' => [
            'quote-fixed-r2' => $unit('quote-fixed-r2', 'fixture-revision-observation'),
            'quote-fixed-r3' => array_replace($unit('quote-fixed-r3', 'fixture-revision-observation'),
                ['observed_at' => new DateTimeImmutable('2026-01-01T10:08:00Z')]),
        ],
        'adjustments' => [
            ['key' => 'coupon', 'source' => 'fixture-coupon', 'change' => Money::irr('-15000'), 'observed' => $fact('fixture-coupon-row', '85000')],
            ['key' => 'fx', 'source' => 'fixture-fx', 'change' => ExactRatio::fromStrings('6', '5'),
                'rounding' => ExactRatio::HALF_EVEN, 'observed' => $fact('fixture-fx-row', '102000')],
        ],
    ],
];

$request = core056Rows($pdo, 'SELECT * FROM cancel_service WHERE id=51 AND BINARY id_invoice=BINARY ? AND BINARY id_user=BINARY ?',
    ['invoice-fixed', $owner])[0];
$credit = core056Rows($pdo, "SELECT * FROM wallet_ledger WHERE id=61 AND BINARY id_user=BINARY ? AND ref_table='invoice'
    AND BINARY ref_id=BINARY ? AND direction='credit' AND category='refund'", [$owner, 'invoice-fixed'])[0];
core056Same(['accept', '500', '500', '2026-01-01 10:03:00'],
    [$request['status'], (string) $request['refund_amount'], (string) $credit['amount'], $credit['created_at']],
    'Native refund request and independent ledger credit agree');
$cycle = ['scope' => $scope, 'invoice_ref' => $request['id_invoice'], 'cycle_ref' => 'fixture-original-cycle'];
$fixedEvidence['refund'] = [
    'cycle' => $cycle + ['payment_ref' => 'payment-fixed'] + $fact('fixture-designated-funded-cycle', '102000'),
    'service' => $cycle + ['source' => 'fixture-service-observation', 'freshness' => 'current', 'observed_at' => $observedAt,
        'traffic' => ['state' => 'known', 'unit' => 'bytes', 'remaining' => '2', 'total' => '3'],
        'time' => ['state' => 'known', 'unit' => 'seconds', 'remaining' => '3', 'total' => '7']],
    'settlements' => [$cycle + ['ref' => (string) $credit['id']]
        + $fact('fixture-wallet-credit', (string) ($credit['amount'] * 10))],
    'comparison' => ['source' => 'fixture-explicit-basis', 'basis' => Money::irr('70000'), 'rounding' => ExactRatio::FLOOR],
];

$costFact = static fn (string $ref, string $amount): array => $fact('fixture-independent-cost-records', $amount)
    + ['scope' => $scope, 'reference' => 'checkout-fixed', 'source_ref' => $ref, 'effective_at' => $observedAt];
$fixedEvidence['cost'] = ['facts' => ['direct_cost' => $costFact('vendor-1', '34000'), 'overhead' => $costFact('allocation-1', '2000'),
    'fee' => $costFact('fee-1', '1000')], 'scenario' => ['mode' => 'markup', 'rate_bp' => '2000', 'increment_toman' => '100']];
$inspect = static fn (array $rows, array $evidence, string $ref = 'checkout-fixed', ?DateTimeImmutable $clock = null): array
    => CommercialRecordedEvidence::inspect($scope, $owner, $ref, $clock ?? $asOf, $rows, $evidence);

$shown = $inspect($fixed, $fixedEvidence);
core056Same(['10200', '2200', '8000', '41', '91', '8000.0000', '13000', '10200', 'payment-fixed'], [
    (string) $fixed['checkout'][0]['final_price'], (string) $fixed['checkout'][0]['wallet_amount'],
    (string) $fixed['checkout'][0]['external_amount'], (string) $fixed['payment'][0]['id'], (string) $fixed['journal'][0]['id'],
    $fixed['payment'][0]['price'], $fixed['invoice'][0]['price_product'], $fixed['history'][0]['price_product'],
    $fixed['checkout'][0]['payment_order_id'],
], 'Independent native checkout, report, journal, current invoice and archived sale oracle');
core056Same(['verified', 'verified', '41', '91', 'payment-fixed', '2026-01-01T10:01:00+00:00', '2026-01-01T10:02:00+00:00'],
    [$shown['checkout']['funding']['state'], $shown['payment']['state'], $shown['payment']['report_ref'], $shown['payment']['journal_ref'],
        $shown['payment']['order_ref'], $shown['payment']['report_created_at'], $shown['payment']['journal_completed_at']],
    'The original report is selected by journal primary key despite a different same-order report and another attempt');
core056Same(['102000', '22000', '80000', '80000', '102000'], array_map('core056Minor', [
    $shown['checkout']['amount']['money'], $shown['checkout']['wallet']['money'], $shown['checkout']['external']['money'],
    $shown['payment']['amount']['money'], $shown['original_price']['amount']['money'],
]), 'Read model normalizes only the witnessed units and retains the original sale');
core056Same(['verified', 'quote-fixed-r1', ['100000', '85000', '102000', '102000', '102000', '102000', '80000']],
    [$shown['price']['state'], $shown['price']['trace']['quote_ref'],
        array_map(static fn (array $stage): ?string => core056Minor($stage['observed']), $shown['price']['trace']['stages'])],
    'Fixed offer, dated adjustments, quote, mixed funding and original payment agree');
core056Same([['quote-fixed-r1', 'revision-1', true, '102000'], ['quote-fixed-r2', 'revision-2', false, '130000']],
    array_map(static fn (array $item): array => [$item['quote_ref'], $item['revision'], $item['original'], core056Minor($item['amount'])],
        $shown['price']['quote_revisions']), 'As-of original and later revision stay distinct with a future revision withheld');
core056Same(['verified', '102000', '20000', '61', '5000'], [$shown['refund']['state'], core056Minor($shown['refund']['evidence']['funded_total']),
    core056Minor($shown['refund']['evidence']['comparison']['amount']), $shown['refund']['evidence']['recorded_settlements'][0]['ref'],
    core056Minor($shown['refund']['evidence']['recorded_settlements'][0]['amount'])], 'Comparison and recorded credit stay independent');
core056Same(['verified', '37000', '65000', '4500'], [$shown['cost']['state'], core056Minor($shown['cost']['evidence']['cost_basis']),
    core056Minor($shown['cost']['evidence']['difference']), $shown['cost']['evidence']['scenario']['price_toman']],
    'Independently sourced costs and explicit scenario agree with the oracle');

$customEvidence = [
    'units' => ['checkout_order' => $unit('checkout-custom', 'fixture-checkout-unit'), 'Payment_report' => $unit('42', 'fixture-report-unit')],
    'pricing' => ['kind' => 'custom', 'binding' => $unit('checkout-custom', 'fixture-custom-binding') + [
        'quote_ref' => 'quote-custom', 'offer_ref' => 'custom-offer', 'catalog_revision' => 'revision-1',
    ], 'base' => $unit('quote-custom', 'fixture-custom-input') + ['amount' => '1500'], 'quotes' => [$readQuote('quote-custom')],
        'adjustments' => [['key' => 'fixture-option', 'source' => 'fixture-custom-option', 'change' => Money::irr('1000'),
            'observed' => $fact('fixture-custom-total', '16000')]]],
];
$customShown = $inspect($custom, $customEvidence, 'checkout-custom');
core056Same(['verified', 'custom', '0', '16000', 'paid', 'processing', null, 'unknown', 'unknown'],
    [$customShown['price']['state'], $customShown['price']['trace']['kind'], core056Minor($customShown['checkout']['wallet']['money']),
        core056Minor($customShown['payment']['amount']['money']), $customShown['payment']['report_status'],
        $customShown['payment']['journal_status'], $customShown['payment']['journal_completed_at'],
        $customShown['cost']['state'], $customShown['original_price']['state']], 'Custom total and recorded payment remain distinct from fulfillment');
core056Same(core056Wire([$shown, $customShown]), core056Wire([
    $inspect(core056Read($pdo, $owner, 'checkout-fixed'), $fixedEvidence),
    $inspect(core056Read($pdo, $owner, 'checkout-custom'), $customEvidence, 'checkout-custom'),
]), 'Repeated native reads produce byte-identical result payloads');

foreach ([
    'checkout-missing' => ['unknown', 'payment_report_absent'],
    'checkout-rival-a' => ['conflict', 'payment_checkout_ambiguous'],
    'checkout-conflict' => ['conflict', 'payment_record_link_conflict'],
] as $ref => $expected) {
    $observed = $inspect(core056Read($pdo, $owner, $ref), [], $ref)['payment'];
    core056Same($expected, [$observed['state'], $observed['reason']], $ref);
}
$replaceRow = static fn (array $rows, string $source, array $patch): array
    => array_replace($rows, [$source => [array_replace($rows[$source][0], $patch)]]);
$missing = $inspect($fixed, []);
$archiveOnly = $inspect($archived, ['units' => ['invoice_sales_history' => $unit('invoice-archived', 'fixture-history-unit')]],
    'checkout-archived');
core056Same(['invoice_absent', 'verified', '74000'], [$archiveOnly['invoice']['reason'], $archiveOnly['original_price']['state'],
    core056Minor($archiveOnly['original_price']['amount']['money'])], 'Archived owner and invoice ID support the retained sale after invoice deletion');
core056Same(['checkout', 'payment', 'invoice', 'original_price', 'price', 'refund', 'cost'],
    array_keys(array_slice($missing, 4)), 'Stable envelope section order');
core056Same([null, 'unknown', null, 'recorded_quote_binding_unavailable', null, null],
    [$missing['checkout']['amount']['money'], $missing['payment']['state'], $missing['original_price']['amount']['money'],
        $missing['price']['reason'], $missing['refund']['evidence'], $missing['cost']['evidence']], 'No default unit, quote binding, refund or cost');
core056Same(['state' => 'conflict', 'reason' => 'checkout_identity_conflict'],
    $inspect($replaceRow($fixed, 'checkout', ['id_user' => 'Fixture-owner']), $fixedEvidence)['checkout'],
    'A differently cased owner cannot access the checkout');
core056Same(['state' => 'unknown', 'reason' => 'checkout_unavailable'],
    $inspect($replaceRow($fixed, 'checkout', ['id_user' => 'other-owner']), $fixedEvidence)['payment'],
    'Other owner records do not flow into downstream projections');
core056Same('exact_report_journal_link_unavailable',
    $inspect($replaceRow($fixed, 'journal', ['payment_report_id' => null]), $fixedEvidence)['payment']['reason'], 'Older journal without a bound report');
core056Same('payment_journal_unavailable',
    $inspect(array_replace($fixed, ['journal' => null]), $fixedEvidence)['payment']['reason'], 'Unavailable source differs from observed absence');
core056Same('payment_record_link_conflict',
    $inspect($replaceRow($fixed, 'payment', ['id' => 45]), $fixedEvidence)['payment']['reason'], 'Same-order replacement report is excluded');
core056Same('payment_record_link_conflict',
    $inspect($replaceRow($fixed, 'payment', ['id_order' => 'payment-replacement']), $fixedEvidence)['payment']['reason'],
    'A separate paid attempt cannot substitute for the original');
core056Same('checkout_operation_or_settlement_conflict',
    $inspect($replaceRow($fixed, 'checkout', ['settle_order_id' => 'payment-replacement']), $fixedEvidence)['payment']['reason'], 'Conflicting settlement marker');
core056Same('payment_confirmation_unavailable',
    $inspect($replaceRow($fixed, 'payment', ['payment_Status' => 'waiting']), $fixedEvidence)['payment']['reason'],
    'A journal completion does not attest a pending payment');
$underpaid = $inspect($replaceRow($fixed, 'payment', ['price' => '7999.99']), $fixedEvidence);
core056Same('amount_not_exact_in_rial', $underpaid['payment']['reason'], 'Fraction below one rial is not rounded');
$underpaid = $inspect($replaceRow($fixed, 'payment', ['price' => '7999.9']), $fixedEvidence);
core056Same(['79999', 'payment', 'external_funding_amount_conflict'], [core056Minor($underpaid['payment']['amount']['money']),
    $underpaid['price']['trace']['first_divergent_stage'], $underpaid['refund']['reason']], 'Exact shortfall appears as divergence and withholds refund comparison');
$split = $inspect($replaceRow($fixed, 'checkout', ['wallet_amount' => 2201]), $fixedEvidence);
core056Same(['funding_amount_conflict', 'funding'], [$split['checkout']['funding']['reason'],
    $split['price']['trace']['first_divergent_stage']], 'Known conflicting mixed funding is represented');
$wide = $fixedEvidence;
$wide['units']['checkout_order']['unit'] = 'IRR';
$overflow = $inspect($replaceRow($fixed, 'checkout', ['final_price' => '9223372036854775807',
    'wallet_amount' => '9223372036854775807', 'external_amount' => '1']), $wide);
core056Same(['funding_sum_out_of_range', 'conflict'], [$overflow['checkout']['funding']['reason'], $overflow['price']['state']],
    'Out-of-range sum cannot crash an existing-record read');
core056Same('amount_out_of_range',
    $inspect($replaceRow($fixed, 'payment', ['price' => '922337203685477581']), $fixedEvidence)['payment']['reason'],
    'Out-of-range legacy unit conversion stays unknown');
core056Same('amount_invalid_or_unavailable',
    $inspect($replaceRow($fixed, 'payment', ['price' => '8e3']), $fixedEvidence)['payment']['reason'], 'No float parsing');
core056Same('invoice_history_identity_conflict',
    $inspect($replaceRow($fixed, 'history', ['id_user' => 'another-owner']), $fixedEvidence)['original_price']['reason'], 'Foreign archived sale excluded');
core056Same('invoice_identity_conflict',
    $inspect($replaceRow($fixed, 'invoice', ['Service_location' => 'Other panel']), $fixedEvidence)['invoice']['reason'], 'Exact invoice panel required');

$changed = $fixedEvidence;
$changed['units']['Payment_report']['ref'] = '45';
core056Same('source_binding_conflict', $inspect($fixed, $changed)['payment']['reason'], 'A witness belongs to one report ID');
$changed['units']['Payment_report'] = array_replace($fixedEvidence['units']['Payment_report'], ['observed_at' => $asOf->modify('+1 second')]);
core056Same('source_observed_after_as_of', $inspect($fixed, $changed)['payment']['reason'], 'A future unit observation cannot verify payment');
$changed['units']['Payment_report'] = array_replace($fixedEvidence['units']['Payment_report'], ['unit' => 'legacy-untyped']);
core056Same('amount_unit_unverified', $inspect($fixed, $changed)['payment']['reason'], 'Opaque legacy unit stays unverified');
$changed['units']['Payment_report'] = array_replace($fixedEvidence['units']['Payment_report'],
    ['scope' => ScopeRef::storeScoped('fixture-tenant', 'different-store')]);
core056Same('source_binding_conflict', $inspect($fixed, $changed)['payment']['reason'], 'A same-owner witness cannot cross stores');
$changed = $fixedEvidence;
$changed['pricing']['quotes'] = [$readQuote('quote-fixed-r2')];
core056Same([null, 'quote_identity_unavailable', false], [
    $inspect($fixed, $changed)['price']['trace']['quote_ref'], $inspect($fixed, $changed)['price']['trace']['stages'][3]['reason'],
    $inspect($fixed, $changed)['price']['quote_revisions'][0]['original'],
], 'Newer quote is visible without substituting for the original');
$changed['pricing']['quotes'] = $fixedQuotes;
$changed['pricing']['binding']['catalog_revision'] = 'revision-wrong';
core056Same('original_quote_binding_conflict', $inspect($fixed, $changed)['price']['reason'], 'Original snapshot and witness revision must agree');
$changed['pricing']['binding']['owner'] = 'other-owner';
core056Same('source_binding_conflict', $inspect($fixed, $changed)['price']['reason'], 'Quote binding cannot cross owners');
$changed = $fixedEvidence;
$changed['pricing']['binding']['observed_at'] = new DateTimeImmutable('2026-01-01T09:59:59Z');
core056Same('original_quote_binding_predates_issue', $inspect($fixed, $changed)['price']['reason'], 'Original observation cannot precede quote issuance');
$changed = $fixedEvidence;
$changed['pricing']['revision_sources']['quote-fixed-r2']['owner'] = 'other-owner';
core056Same(['quote-fixed-r1'], array_column($inspect($fixed, $changed)['price']['quote_revisions'], 'quote_ref'),
    'Shared store and offer alone cannot expose another owner revision');
$changed = $fixedEvidence;
$changed['pricing']['quotes'][] = $readQuote('quote-fixed-r2');
core056Same('quote_revision_observation_ambiguous', $inspect($fixed, $changed)['price']['reason'], 'Duplicate observed revision is ambiguous');
$expired = $inspect($fixed, $fixedEvidence, clock: new DateTimeImmutable('2026-01-01T10:10:00Z'));
core056Same(['quote_outside_observed_window', true, '102000'], [$expired['price']['trace']['stages'][3]['reason'],
    $expired['price']['quote_revisions'][0]['original'], core056Minor($expired['original_price']['amount']['money'])],
    'Historical observations survive a lapsed quote window');
$changed = $fixedEvidence;
$changed['refund']['cycle']['invoice_ref'] = 'invoice-custom';
core056Same('refund_cycle_link_conflict', $inspect($fixed, $changed)['refund']['reason'], 'Refund cycle must match exact linked invoice');
$changed = $fixedEvidence;
$changed['refund']['service']['freshness'] = 'stale';
$refund = $inspect($fixed, $changed)['refund']['evidence'];
core056Same([null, '5000'], [$refund['comparison'], core056Minor($refund['recorded_settlements'][0]['amount'])],
    'Stale service observation withholds calculation independently of the recorded credit');
unset($changed['cost']['facts']['fee']);
$cost = $inspect($fixed, $changed)['cost']['evidence'];
core056Same([['fee'], null, null], [$cost['unresolved_facts'], $cost['cost_basis'], $cost['difference']],
    'Missing fee stays unresolved and never defaults to a numeric value');

core056Same(true, $pdo->inTransaction(), 'Caller still owns the read-only transaction');
$pdo->rollBack();
core056Same($before, core056Wire($sourceRows()), 'Full original row bytes and counts remain unchanged after inspection');
printf("CORE-056 recorded commercial evidence passed on PHP %s (%s).\n", PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
