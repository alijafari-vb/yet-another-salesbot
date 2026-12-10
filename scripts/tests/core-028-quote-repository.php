<?php

declare(strict_types=1);

use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Quotes\QuoteLine;
use Faoxima\Orders\Quotes\QuoteReadView;
use Faoxima\Orders\Quotes\QuoteSnapshot;
use Faoxima\Orders\Quotes\QuoteSnapshotRepository as Repository;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function same(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

function rejects(string $class, callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $error) {
        if (!$error instanceof $class) {
            throw new RuntimeException("Expected $class, got " . $error::class, previous: $error);
        }
        return $error;
    }
    throw new RuntimeException("Expected $class");
}

function fixturePdo(): PDO
{
    $dsn = getenv('FAOXIMA_TEST_DSN');
    if ($dsn !== 'mysql:host=127.0.0.1;dbname=faoxima_core_028_quote_repository;charset=utf8mb4') {
        throw new InvalidArgumentException('Use the isolated CORE-028 loopback fixture database.');
    }
    return new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function quote(
    ScopeRef $scope,
    string $ref,
    string $amount = '9007199254740993',
    string $label = 'سرویس آزمایشی / demo',
    ?string $expires = '2026-01-15T10:04:00Z',
): QuoteSnapshot {
    return new QuoteSnapshot($scope, $ref, 'offer-demo', 'rev-ژ', '2026-01-15T10:00:00Z', $expires,
        Money::irr($amount), [
            new QuoteLine(Money::irr('-9223372036854775807'), [
                ['key' => 'label', 'value' => $label],
                ['key' => 'duration_quantity', 'value' => '30'],
                ['key' => 'capacity_count', 'value' => null],
            ]),
            new QuoteLine(Money::irr('9223372036854775807'), []),
            new QuoteLine(Money::irr('0'), []),
        ]);
}

function wire(mixed $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

$writer = fixturePdo();
same([], $writer->query('SHOW FULL TABLES')->fetchAll(), 'CORE-028 fixture database must be empty');
$writer->exec(file_get_contents(__DIR__ . '/fixtures/core-028-quote-schema.sql'));
$reader = fixturePdo();
$scope = ScopeRef::storeScoped('tenant-demo', 'store-demo');
$otherStore = ScopeRef::storeScoped('tenant-demo', 'Store-demo');
$otherTenant = ScopeRef::storeScoped('tenant-other', 'store-demo');
$tenantWide = ScopeRef::tenantWide('tenant-demo');
$main = quote($scope, 'quote-demo');
$changed = quote($scope, 'quote-demo', '9007199254740994');

rejects(LogicException::class, static fn () => Repository::append($writer, $scope, $main));
rejects(InvalidArgumentException::class, static fn () => Repository::find($writer, $tenantWide, $main->quoteRef));
foreach ([123, true, '', 'not whitespace-safe', "invalid\xff", str_repeat('x', 192)] as $badRef) {
    rejects(InvalidArgumentException::class, static fn () => Repository::find($writer, $scope, $badRef));
}
$writer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
rejects(LogicException::class, static fn () => Repository::find($writer, $scope, $main->quoteRef));
$writer->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$writer->beginTransaction();
rejects(DomainException::class, static fn () => Repository::append($writer, $otherStore, $main));
rejects(InvalidArgumentException::class, static fn () => Repository::append($writer, $tenantWide, $main));
same(Repository::APPENDED, Repository::append($writer, $scope, $main), 'Append in caller transaction');
same(true, $writer->inTransaction(), 'Append leaves transaction open');
same(wire($main), wire(Repository::find($writer, $scope, $main->quoteRef)), 'Read own uncommitted write');
same(null, Repository::find($reader, $scope, $main->quoteRef), 'Uncommitted quote stays private');
same(Repository::DUPLICATE, Repository::append($writer, $scope, $main), 'Exact retry in same transaction');
$writer->rollBack();
same(null, Repository::find($reader, $scope, $main->quoteRef), 'Rolled-back quote does not persist');

$writer->beginTransaction();
same(Repository::APPENDED, Repository::append($writer, $scope, $main), 'Rolled-back identity can be appended');
$writer->commit();
$stored = Repository::find($reader, $scope, $main->quoteRef);
same(wire($main), wire($stored), 'All exact snapshot fields commit and hydrate');
same(wire($main), $reader->query('SELECT snapshot FROM quote_snapshot')->fetchColumn(), 'Exact database bytes');
same(null, Repository::find($reader, $otherStore, $main->quoteRef), 'Other store cannot read the row');
same(null, Repository::find($reader, $otherTenant, $main->quoteRef), 'Other tenant cannot read the row');

$view = QuoteReadView::fromSnapshot($stored, $scope, '2026-01-15T10:04:00Z');
same([
    '9007199254740993', '900719925474099.3',
    '-9223372036854775807', '-922337203685477580.7',
    '9223372036854775807', '922337203685477580.7', '0', '0', true,
], [
    $view['total']['amount_minor'], $view['total_toman'],
    $view['lines'][0]['amount']['amount_minor'], $view['lines'][0]['amount_toman'],
    $view['lines'][1]['amount']['amount_minor'], $view['lines'][1]['amount_toman'],
    $view['lines'][2]['amount']['amount_minor'], $view['lines'][2]['amount_toman'], $view['expiry_reached'],
], 'Read view keeps exact amounts, signed fractions, zero and expiry boundary');
same($main->lines[0]->terms, $view['lines'][0]['terms'], 'Unicode and nullable terms reach view');
rejects(DomainException::class, static fn () => QuoteReadView::fromSnapshot($stored, $otherStore, '2026-01-15T10:04:00Z'));

$reader->beginTransaction();
same(Repository::DUPLICATE, Repository::append($reader, $scope, QuoteSnapshot::fromArray($main->jsonSerialize(), $scope)),
    'Canonical bytes classify an independently hydrated, exact duplicate');
rejects(DomainException::class, static fn () => Repository::append($reader, $scope, $changed));
rejects(DomainException::class, static fn () => Repository::append($reader, $scope, quote($scope, $main->quoteRef, label: 'changed term')));
same(true, $reader->inTransaction(), 'Conflict leaves the transaction with the caller');
$reader->commit();

$caseQuote = quote($scope, 'Quote-demo', expires: null);
$independent = [quote($otherStore, $main->quoteRef, '2'), quote($otherTenant, $main->quoteRef, '3'), $caseQuote];
$writer->beginTransaction();
foreach ($independent as $quote) {
    same(Repository::APPENDED, Repository::append($writer, $quote->scope, $quote), 'Byte-distinct scopes and references have independent keys');
}
$writer->commit();
foreach ($independent as $quote) {
    same(wire($quote), wire(Repository::find($reader, $quote->scope, $quote->quoteRef)), 'Exact independent readback');
}
$noExpiry = QuoteReadView::fromSnapshot(Repository::find($reader, $scope, $caseQuote->quoteRef), $scope, '2026-01-15T10:04:00Z');
same([null, null], [$noExpiry['expires_at'], $noExpiry['expiry_reached']], 'Unknown expiry survives persistence');

$limitScope = ScopeRef::storeScoped(str_repeat('x', 191), str_repeat('s', 191));
$limitRef = str_repeat('ژ', 95) . 'x';
$limitOver = quote($limitScope, $limitRef . 'y');
$maxPayload = str_repeat('x', 65535 - strlen(wire(quote($limitScope, $limitRef, label: ''))));
$limitQuote = quote($limitScope, $limitRef, label: $maxPayload);
same(65535, strlen(wire($limitQuote)), 'Exactly a full fixture blob');
$writer->beginTransaction();
rejects(InvalidArgumentException::class, static fn () => Repository::append($writer, $limitScope, $limitOver));
$longScope = ScopeRef::storeScoped($limitScope->tenantId . 'x', $limitScope->storeId);
rejects(InvalidArgumentException::class, static fn () => Repository::append($writer, $longScope, quote($longScope, $limitRef)));
rejects(InvalidArgumentException::class, static fn () => Repository::append(
    $writer, $limitScope, quote($limitScope, $limitRef, label: $maxPayload . 'x'),
));
same(Repository::APPENDED, Repository::append($writer, $limitScope, $limitQuote), 'Exact key and payload byte maxima fit');
$writer->commit();
same(wire($limitQuote), wire(Repository::find($reader, $limitScope, $limitRef)), 'Boundary payload is untruncated');

$seedBad = $writer->prepare('INSERT INTO quote_snapshot (tenant_ref, store_ref, quote_ref, snapshot) VALUES (?, ?, ?, ?)');
$badPayloads = [
    static fn (array $data): string => '{bad json',
    static fn (array $data): string => 'null',
    static fn (array $data): string => "invalid\xff",
    static fn (array $data): string => wire(['schema_version' => 2] + $data),
    static fn (array $data): string => wire(['scope' => $otherStore->toArray()] + $data),
    static fn (array $data): string => wire(['quote_ref' => 'mismatched-row-key'] + $data),
    static fn (array $data): string => wire(['total' => ['currency' => 'IRT'] + $data['total']] + $data),
    static fn (array $data): string => wire(['total' => ['amount_minor' => 9007199254740993] + $data['total']] + $data),
    static fn (array $data): string => wire(['total' => ['amount_minor' => '9223372036854775808'] + $data['total']] + $data),
    static fn (array $data): string => wire(['issued_at' => '2026-02-29T10:00:00Z'] + $data),
    static fn (array $data): string => wire(['lines' => ['bad']] + $data),
    static fn (array $data): string => wire($data) . ' ',
    static fn (array $data): string => '{"schema_version":1,' . substr(wire($data), 1),
    static fn (array $data): string => str_replace('"terms":[]', '"terms":{}', wire($data)),
];
$writer->beginTransaction();
foreach ($badPayloads as $index => $payload) {
    $id = "corrupt-$index";
    $seedBad->execute([$scope->tenantId, $scope->storeId, $id, $payload(quote($scope, $id)->jsonSerialize())]);
    rejects(UnexpectedValueException::class, static fn () => Repository::find($writer, $scope, $id));
}
$writer->rollBack();

$reader->exec('SET SESSION innodb_lock_wait_timeout = 1');
foreach ([true, false] as $commitWinner) {
    $contender = quote($scope, $commitWinner ? 'race-commit' : 'race-rollback');
    $writer->beginTransaction();
    same(Repository::APPENDED, Repository::append($writer, $scope, $contender), 'First connection holds the unique-key lock');
    $reader->beginTransaction();
    same(null, Repository::find($reader, $scope, $contender->quoteRef), 'Second connection cannot see an uncommitted winner');
    $error = rejects(PDOException::class, static fn () => Repository::append($reader, $scope, $contender));
    same(1205, (int) ($error->errorInfo[1] ?? 0), 'Engine lock contention reaches the second caller');
    if ($reader->inTransaction()) {
        $reader->rollBack();
    }
    if ($commitWinner) {
        $writer->commit();
    } else {
        $writer->rollBack();
    }
    $reader->beginTransaction();
    same($commitWinner ? Repository::DUPLICATE : Repository::APPENDED, Repository::append($reader, $scope, $contender),
        'A fresh transaction retries after commit or takes over after rollback');
    $reader->commit();
    same(wire($contender), wire(Repository::find($writer, $scope, $contender->quoteRef)), 'Each race leaves one exact winner');
}

$older = quote($scope, 'older-snapshot');
$snapshotIsolation = $reader->query("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_NUM);
$reader->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$reader->beginTransaction();
same(null, Repository::find($reader, $scope, $older->quoteRef), 'Establish a repeatable-read miss');
$writer->beginTransaction();
same(Repository::APPENDED, Repository::append($writer, $scope, $older), 'Commit the winner after the older snapshot starts');
$writer->commit();
same(null, Repository::find($reader, $scope, $older->quoteRef), 'Older consistent view still misses the winner');
try {
    same(Repository::DUPLICATE, Repository::append($reader, $scope, $older), 'Current read classifies the exact committed winner');
    rejects(DomainException::class, static fn () => Repository::append($reader, $scope, quote($scope, $older->quoteRef, '1')));
    $reader->commit();
    echo "Older snapshot: current locking read classified duplicate and conflict.\n";
} catch (PDOException $error) {
    if (($snapshotIsolation[1] ?? null) !== 'ON' || (int) ($error->errorInfo[1] ?? 0) !== 1020) {
        throw $error;
    }
    if ($reader->inTransaction()) {
        $reader->rollBack();
    }
    $reader->beginTransaction();
    same(Repository::DUPLICATE, Repository::append($reader, $scope, $older), 'Retry an engine snapshot conflict in a fresh transaction');
    rejects(DomainException::class, static fn () => Repository::append($reader, $scope, quote($scope, $older->quoteRef, '1')));
    $reader->commit();
    echo "Older snapshot: engine conflict 1020 propagated and caller retry verified.\n";
}

same(8, (int) $reader->query('SELECT COUNT(*) FROM quote_snapshot')->fetchColumn(), 'Only expected keys survive all transactions');
same(wire($main), wire(Repository::find($reader, $scope, $main->quoteRef)), 'Original snapshot is still byte-exact');

if (($argv[1] ?? null) === '--benchmark') {
    $run = [
        'append' => static fn (int $i): string => Repository::append($writer, $scope, quote($scope, "bench-$i")),
        'duplicate' => static fn (int $i): string => Repository::append($writer, $scope, $main),
        'read and project' => static fn (int $i): array => QuoteReadView::fromSnapshot(
            Repository::find($writer, $scope, $main->quoteRef), $scope, '2026-01-15T10:04:00Z',
        ),
    ];
    foreach ($run as $label => $operation) {
        $samples = [];
        for ($round = 0; $round < 8; $round++) {
            $writer->beginTransaction();
            $start = hrtime(true);
            for ($i = 0; $i < 300; $i++) {
                $operation($i);
            }
            $elapsed = (hrtime(true) - $start) / 300000;
            $writer->rollBack();
            if ($round > 0) {
                $samples[] = $elapsed;
            }
        }
        sort($samples);
        printf("%s: %.3f µs/op median (%.3f–%.3f), %d-byte sample snapshot\n",
            $label, $samples[3], min($samples), max($samples), strlen(wire($main)));
    }
}

printf("CORE-028 scoped quote repository passed (PHP %s, %s).\n", PHP_VERSION, $reader->query('SELECT VERSION()')->fetchColumn());
