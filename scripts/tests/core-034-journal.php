<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Core\Money\Money;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Orders\Accounting\JournalEntry;
use Faoxima\Orders\Accounting\JournalPosting;
use Faoxima\Orders\Accounting\JournalRepository as Journal;
use Faoxima\Orders\Quotes\QuoteSnapshot;

require_once dirname(__DIR__, 2) . '/src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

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
    if ($dsn !== 'mysql:host=127.0.0.1;dbname=faoxima_core_034_journal;charset=utf8mb4') {
        throw new InvalidArgumentException('Use the isolated CORE-034 journal loopback fixture.');
    }
    return new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER'), getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
}

function wire(mixed $data): string
{
    return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

if (($argv[1] ?? null) === '--fixture-contender') {
    $connection = fixturePdo();
    $payload = json_decode(fgets(STDIN), true, flags: JSON_THROW_ON_ERROR);
    $scope = ScopeRef::fromArray($payload['scope']);
    $contender = JournalEntry::fromArray($payload, $scope);
    $connection->exec('SET SESSION innodb_lock_wait_timeout = 8');
    $connection->beginTransaction();
    fwrite(STDOUT, $connection->query('SELECT CONNECTION_ID()')->fetchColumn() . "\n");
    try {
        $outcome = Journal::append($connection, $scope, $contender);
        $connection->commit();
    } catch (DomainException) {
        $connection->rollBack();
        $outcome = 'conflict';
    }
    fwrite(STDOUT, $outcome . "\n");
    exit(0);
}

function completeContendedAppend(PDO $winner, PDO $observer, JournalEntry $contender, bool $commit): string
{
    $worker = proc_open([PHP_BINARY, __FILE__, '--fixture-contender'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
    if (!is_resource($worker)) {
        throw new RuntimeException('Failed to start isolated journal contender');
    }
    try {
        fwrite($pipes[0], wire($contender) . "\n");
        fclose($pipes[0]);
        $identity = trim((string) fgets($pipes[1]));
        if (!ctype_digit($identity)) {
            throw new RuntimeException('Contender did not start: ' . $identity . stream_get_contents($pipes[1]));
        }
        $thread = (int) $identity;
        $wait = $observer->prepare('SELECT INFO FROM information_schema.PROCESSLIST WHERE ID = ?');
        $deadline = hrtime(true) + 3000000000;
        do {
            $wait->execute([$thread]);
            if (str_starts_with((string) $wait->fetchColumn(), 'INSERT INTO journal_entry ')) {
                $commit ? $winner->commit() : $winner->rollBack();
                $outcome = trim(stream_get_contents($pipes[1]));
                fclose($pipes[1]);
                same(0, proc_close($worker), 'Concurrent contender exits normally');
                return $outcome;
            }
            $wait->closeCursor();
            usleep(10000);
        } while (hrtime(true) < $deadline);
        $winner->rollBack();
        throw new RuntimeException('Native overlapping append did not enter the unique-key lock wait: ' . stream_get_contents($pipes[1]));
    } finally {
        if ($winner->inTransaction()) {
            $winner->rollBack();
        }
        if (is_resource($pipes[1])) {
            fclose($pipes[1]);
        }
        if (is_resource($worker)) {
            proc_close($worker);
        }
    }
}

$writer = fixturePdo();
same([], $writer->query('SHOW FULL TABLES')->fetchAll(), 'Journal fixture schema must start empty');
$writer->exec(file_get_contents(__DIR__ . '/fixtures/core-034-journal-schema.sql'));
$writer->exec('CREATE TABLE fixture_witness (marker INT PRIMARY KEY) ENGINE=InnoDB');
$reader = fixturePdo();
$scope = ScopeRef::storeScoped('tenant-demo', 'store-demo');
$storeCase = ScopeRef::storeScoped('tenant-demo', 'Store-demo');
$tenantCase = ScopeRef::storeScoped('Tenant-demo', 'store-demo');
$tenantWide = ScopeRef::tenantWide('tenant-demo');

$quote = new QuoteSnapshot($scope, 'quote-ژ', 'offer-demo', 'revision-demo', '2026-01-15T10:00:00Z',
    null, Money::irr('9007199254740993'), []);
$positive = new JournalPosting('opaque/A', Money::irr('9007199254740993'));
$negative = new JournalPosting('opaque/B', Money::irr('-9007199254740993'));
$main = new JournalEntry($scope, 'entry-demo', $quote->quoteRef, [$positive, $negative, $positive, $negative]);
$reordered = new JournalEntry($scope, $main->entryRef, $quote->quoteRef, [$negative, $positive, $positive, $negative]);
same($quote->quoteRef, $main->referenceRef, 'Only the opaque admitted quote reference is copied');
same(['opaque/A', 'opaque/B', 'opaque/A', 'opaque/B'], array_column($main->postings, 'accountRef'), 'Repeat occurrences and order survive');
same(wire($main), wire(JournalEntry::fromArray($main->jsonSerialize(), $scope)), 'Exact object hydration');
rejects(LogicException::class, static fn () => serialize($main));
rejects(LogicException::class, static fn () => serialize($positive));
rejects(Error::class, static function () use ($main, $negative): void {
    $main->postings[0] = $negative;
});
$alias = $positive;
$entryFromAlias = new JournalEntry($scope, 'aliases', $quote->quoteRef, [&$alias, $negative]);
$alias = $negative;
same($positive, $entryFromAlias->postings[0], 'Caller references cannot change the entry');

foreach (['0', '-0', '01', '1.0', '1e3', 1, 1.5, true] as $bad) {
    rejects(InvalidArgumentException::class, static fn () => new JournalPosting('opaque/A', Money::irr($bad)));
}
rejects(OverflowException::class, static fn () => Money::irr('-9223372036854775808'));
rejects(OverflowException::class, static fn () => Money::irr('9223372036854775808'));
foreach (['', "bad ref", "bad\xff", 42, true, str_repeat('ژ', 96)] as $bad) {
    rejects(InvalidArgumentException::class, static fn () => new JournalPosting($bad, $positive->amount));
    rejects(InvalidArgumentException::class, static fn () => Journal::find($reader, $scope, $bad));
}
foreach ([[], [$positive], [1 => $positive, 2 => $negative], [$positive, $positive], [$positive, 'invalid']] as $bad) {
    rejects(InvalidArgumentException::class, static fn () => new JournalEntry($scope, 'invalid', 'ref', $bad));
}
rejects(InvalidArgumentException::class, static fn () => new JournalEntry($tenantWide, 'entry', 'ref', [$positive, $negative]));
rejects(InvalidArgumentException::class, static fn () => new JournalEntry($scope, 'entry', '', [$positive, $negative]));

$longRef = str_repeat('ژ', 95) . 'x';
$maxPlus = new JournalPosting($longRef, Money::irr('9223372036854775807'));
$maxMinus = new JournalPosting(str_repeat('"', 191), Money::irr('-9223372036854775807'));
$maxList = [...array_fill(0, 32, $maxPlus), ...array_fill(0, 32, $maxMinus)];
$longScope = ScopeRef::storeScoped(str_repeat('x', 191), str_repeat('s', 191));
$maxEntry = new JournalEntry($longScope, $longRef, $longRef, $maxList);
new JournalEntry($longScope, $longRef, $longRef, array_reverse($maxList));
rejects(InvalidArgumentException::class, static fn () => new JournalEntry($scope, $longRef, 'ref', [...$maxList, $positive]));
$one = new JournalPosting('opaque/C', Money::irr('1'));
$minusAlmostMax = new JournalPosting('opaque/D', Money::irr('-9223372036854775806'));
$minusTwo = new JournalPosting('opaque/E', Money::irr('-2'));
new JournalEntry($scope, 'sum', 'ref', [$maxPlus, $one, $minusAlmostMax, $minusTwo]);
rejects(InvalidArgumentException::class, static fn () => new JournalEntry($scope, 'sum', 'ref', [$maxPlus, $one, $minusAlmostMax]));
rejects(LogicException::class, static fn () => Journal::append($writer, $scope, $main));

$witness = static fn (): int => (int) $reader->query('SELECT COUNT(*) FROM fixture_witness')->fetchColumn();
foreach ([false, true] as $commit) {
    $writer->beginTransaction();
    rejects(DomainException::class, static fn () => Journal::append($writer, $storeCase, $main));
    $writer->exec('INSERT INTO fixture_witness VALUES (1)');
    same(Journal::APPENDED, Journal::append($writer, $scope, $main), 'Append in caller transaction');
    same(Journal::DUPLICATE, Journal::append($writer, $scope, $main), 'Retry in caller transaction');
    same(true, $writer->inTransaction(), 'Caller still owns the transaction');
    same(wire($main), wire(Journal::find($writer, $scope, $main->entryRef)), 'Read own write');
    same([0, null], [$witness(), Journal::find($reader, $scope, $main->entryRef)], 'Both writes stay private');
    $commit ? $writer->commit() : $writer->rollBack();
    same($commit ? [1, wire($main)] : [0, 'null'],
        [$witness(), wire(Journal::find($reader, $scope, $main->entryRef))], 'Both writes share commit or rollback');
}
same(wire($main), $reader->query('SELECT entry FROM journal_entry')->fetchColumn(), 'Exact canonical bytes');
same(null, Journal::find($reader, $storeCase, $main->entryRef), 'Miss across stores');
same(null, Journal::find($reader, $tenantCase, $main->entryRef), 'Miss across tenants');
$writer->beginTransaction();
same(Journal::DUPLICATE, Journal::append($writer, $scope, JournalEntry::fromArray($main->jsonSerialize(), $scope)), 'Hydrated duplicate');
rejects(DomainException::class, static fn () => Journal::append($writer, $scope, $reordered));
rejects(DomainException::class, static fn () => Journal::append($writer, $scope,
    new JournalEntry($scope, $main->entryRef, 'other-ref', $main->postings)));
$independent = [
    new JournalEntry($scope, 'Entry-demo', 'other-ref', [$positive, $negative]),
    new JournalEntry($storeCase, $main->entryRef, 'other-ref', [$positive, $negative]),
    new JournalEntry($tenantCase, $main->entryRef, 'other-ref', [$positive, $negative]),
    $maxEntry,
];
foreach ($independent as $entry) {
    same(Journal::APPENDED, Journal::append($writer, $entry->scope, $entry), 'Binary key variants are independent');
}
$writer->commit();
foreach ($independent as $entry) {
    same(wire($entry), wire(Journal::find($reader, $entry->scope, $entry->entryRef)), 'Binary identity and byte boundaries round trip');
}

$corrupt = [
    static fn (array $data): string => '{bad json',
    static fn (array $data): string => 'null',
    static fn (array $data): string => wire($data) . ' ',
    static fn (array $data): string => wire(array_replace($data, ['schema_version' => '1'])),
    static fn (array $data): string => wire(['extra' => null] + $data),
    static fn (array $data): string => wire(array_replace($data, ['scope' => $storeCase->toArray()])),
    static fn (array $data): string => wire(array_replace($data, ['entry_ref' => 'wrong-id'])),
    static fn (array $data): string => wire(array_replace($data, ['postings' => [null, null]])),
    static fn (array $data): string => wire(array_replace($data, ['postings' => array_fill(0, 2, $data['postings'][0])])),
];
foreach (['currency' => 'IRT', 'currency_spec_version' => 2, 'amount_minor' => 9007199254740993] as $k => $v) {
    $corrupt[] = static function (array $data) use ($k, $v): string {
        $data['postings'][0]['amount'][$k] = $v;
        return wire($data);
    };
}
$seed = $writer->prepare('INSERT INTO journal_entry (tenant_ref, store_ref, entry_ref, entry) VALUES (?, ?, ?, ?)');
$writer->beginTransaction();
foreach ($corrupt as $i => $mutate) {
    $key = "corrupt-$i";
    $data = $main->jsonSerialize();
    $data['entry_ref'] = $key;
    $seed->execute([$scope->tenantId, $scope->storeId, $key, $mutate($data)]);
    rejects(UnexpectedValueException::class, static fn () => Journal::find($writer, $scope, $key));
}
$writer->rollBack();

$reader->exec('SET SESSION innodb_lock_wait_timeout = 1');
$writer->beginTransaction();
$locked = new JournalEntry($scope, 'lock-timeout', 'source', [$positive, $negative]);
same(Journal::APPENDED, Journal::append($writer, $scope, $locked), 'First caller holds unique key');
$reader->beginTransaction();
same(null, Journal::find($reader, $scope, $locked->entryRef), 'Contender has an older view');
$error = rejects(PDOException::class, static fn () => Journal::append($reader, $scope, $locked));
same(1205, (int) ($error->errorInfo[1] ?? 0), 'Native lock timeout propagates');
$reader->rollBack();
$writer->rollBack();

foreach (['duplicate', 'conflict', 'takeover'] as $outcome) {
    $winner = new JournalEntry($scope, "race-$outcome", 'source', [$positive, $negative]);
    $contender = $outcome === 'conflict' ? new JournalEntry($scope, $winner->entryRef, 'other', $winner->postings) : $winner;
    $writer->beginTransaction();
    same(Journal::APPENDED, Journal::append($writer, $scope, $winner), 'First caller holds unique key');
    same($outcome === 'takeover' ? Journal::APPENDED : $outcome,
        completeContendedAppend($writer, $reader, $contender, $outcome !== 'takeover'), 'Classify the waiting contender');
    same(wire($winner), wire(Journal::find($writer, $scope, $winner->entryRef)), 'Only the exact successful contender persists');
}

$older = new JournalEntry($scope, 'older-snapshot', 'source', [$positive, $negative]);
$isolation = $reader->query("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_NUM);
$reader->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
$reader->beginTransaction();
same(null, Journal::find($reader, $scope, $older->entryRef), 'Establish repeatable read');
$writer->beginTransaction();
same(Journal::APPENDED, Journal::append($writer, $scope, $older), 'Commit inside the older view');
$writer->commit();
same(null, Journal::find($reader, $scope, $older->entryRef), 'Consistent read still misses the winner');
try {
    same(Journal::DUPLICATE, Journal::append($reader, $scope, $older), 'Current locking read classifies the winner');
} catch (PDOException $error) {
    if (($isolation[1] ?? null) !== 'ON' || (int) ($error->errorInfo[1] ?? 0) !== 1020) {
        throw $error;
    }
    $reader->rollBack();
    $reader->beginTransaction();
    same(Journal::DUPLICATE, Journal::append($reader, $scope, $older), 'Caller retries native snapshot conflict');
}
$reader->commit();
same(9, (int) $reader->query('SELECT COUNT(*) FROM journal_entry')->fetchColumn(), 'Only expected keys survive');

if (($argv[1] ?? null) === '--benchmark') {
    foreach ([$main, $maxEntry] as $entry) {
        $benchScope = $entry->scope;
        $new = [];
        for ($i = 0; $i < 200; $i++) {
            $new[] = new JournalEntry($benchScope, "benchmark-$i", $entry->referenceRef, $entry->postings);
        }
        $operations = [
            'append' => static fn (int $i) => Journal::append($writer, $benchScope, $new[$i]),
            'duplicate' => static fn () => Journal::append($writer, $benchScope, $entry),
            'find' => static fn () => Journal::find($writer, $benchScope, $entry->entryRef),
        ];
        foreach ($operations as $label => $operation) {
            $samples = [];
            for ($round = 0; $round < 8; $round++) {
                $writer->beginTransaction();
                $start = hrtime(true);
                for ($i = 0; $i < count($new); $i++) {
                    $operation($i);
                }
                $microseconds = (hrtime(true) - $start) / (1000 * count($new));
                $writer->rollBack();
                if ($round > 0) {
                    $samples[] = $microseconds;
                }
            }
            sort($samples);
            printf("%s %d bytes: %.1f µs/op median (%.1f–%.1f)\n", $label, strlen(wire($entry)),
                $samples[3], min($samples), max($samples));
        }
    }
}

$writer->exec('DROP TABLE journal_entry');
rejects(PDOException::class, static fn () => Journal::find($reader, $scope, $main->entryRef));
$writer->beginTransaction();
rejects(PDOException::class, static fn () => Journal::append($writer, $scope, $main));
$writer->rollBack();
printf("CORE-034 journal passed (PHP %s, %s).\n", PHP_VERSION, $reader->query('SELECT VERSION()')->fetchColumn());
