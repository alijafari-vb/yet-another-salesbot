<?php

declare(strict_types=1);

use Faoxima\Core\Agency\BotRegistryEntry;
use Faoxima\Core\Agency\BotRegistryRepository;
use Faoxima\Core\Scope\ScopeRef;
use Faoxima\Core\Scope\StoreContext;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function registryDb(): PDO
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    $user = getenv('FAOXIMA_TEST_DB_USER');
    if (!preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=[0-9]{1,5})?;dbname=faoxima_plat_027_bot_registry;charset=utf8mb4\z/', $dsn)
        || $user === false || $user === '') {
        throw new RuntimeException('Use the empty loopback faoxima_plat_027_bot_registry database.');
    }

    return new PDO($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_TIMEOUT => 4,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
}

function registryCheck(bool $condition, string $test): void
{
    if (!$condition) {
        throw new RuntimeException($test);
    }
}

function registryReject(string $type, callable $call): Throwable
{
    try {
        $call();
    } catch (Throwable $error) {
        if ($error instanceof $type) {
            return $error;
        }
        throw $error;
    }
    throw new RuntimeException('Expected ' . $type);
}

function store(string $tenant, string $store): StoreContext
{
    return new StoreContext(ScopeRef::storeScoped($tenant, $store));
}

$pdo = registryDb();
$other = registryDb();
registryCheck($pdo->query('SELECT DATABASE()')->fetchColumn() === 'faoxima_plat_027_bot_registry'
    && $pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Registry fixture must be empty');
$repository = new BotRegistryRepository($pdo);
$observer = new BotRegistryRepository($other);
$alpha = store('tenant-01', 'shop');
$beta = store('tenant-02', 'shop');
$sibling = store('tenant-01', 'Shop');
$entry = new BotRegistryEntry($alpha, 'bot-01', 'R1');
$conflict = new BotRegistryEntry($alpha, 'bot-01', 'r1');
$race = new BotRegistryEntry($alpha, 'bot-race', 'R1');

foreach ([null, false, 1, [], '', 'bot/one', "x\n", str_repeat('x', 129), 'نام'] as $invalid) {
    registryReject(InvalidArgumentException::class, static fn () => new BotRegistryEntry($alpha, $invalid, 'r1'));
    registryReject(InvalidArgumentException::class, static fn () => new BotRegistryEntry($alpha, 'bot', $invalid));
    registryReject(InvalidArgumentException::class, static fn () => $repository->find($alpha, $invalid));
}
registryReject(LogicException::class, static fn () => $repository->insert($alpha, $entry));
registryReject(InvalidArgumentException::class, static fn () => $repository->find(store(str_repeat('x', 256), 's'), 'bot'));
registryCheck($entry->equals(new BotRegistryEntry(store('tenant-01', 'shop'), 'bot-01', 'R1'))
    && !$entry->equals($conflict) && !$entry->equals(new BotRegistryEntry($beta, 'bot-01', 'R1')), 'Exact immutable value');
registryReject(Error::class, static fn () => $entry->revision = 'next');

$pdo->exec(file_get_contents(__DIR__ . '/fixtures/plat-027-bot-registry-schema.sql'));
try {
    $pdo->beginTransaction();
    registryReject(DomainException::class, static fn () => $repository->insert($beta, $entry));
    registryCheck($repository->insert($alpha, $entry) === BotRegistryRepository::INSERTED, 'Initial insert');
    registryCheck($observer->find($alpha, 'bot-01') === null, 'Uncommitted record remains private to caller');
    registryCheck($repository->find($alpha, 'bot-01')?->equals($entry) === true, 'Caller reads own data');
    registryCheck($repository->insert($alpha, $entry) === BotRegistryRepository::DUPLICATE, 'Exact replay is a duplicate');
    registryReject(DomainException::class, static fn () => $repository->insert($alpha, $conflict));
    registryCheck($repository->find($alpha, 'bot-01')?->revision === 'R1', 'Conflicting replay preserves revision');
    registryCheck($pdo->inTransaction(), 'Repository leaves the transaction open');
    $pdo->commit();

    foreach ([$beta, $sibling, store('Tenant-01', 'shop')] as $scope) {
        registryCheck($observer->find($scope, 'bot-01') === null, 'Reads never fall back across scope');
    }
    registryCheck($observer->find($alpha, 'BOT-01') === null, 'Opaque bot identity is case sensitive');
    $pdo->beginTransaction();
    foreach ([$beta, $sibling] as $scope) {
        $peer = new BotRegistryEntry($scope, 'bot-01', 'local');
        registryCheck($repository->insert($scope, $peer) === BotRegistryRepository::INSERTED, 'Independent scoped key');
    }
    $unicode = store(str_repeat('آ', 127) . 'x', "cafe\u{0301}");
    $max = new BotRegistryEntry($unicode, str_repeat('X', 128), str_repeat('Y', 128));
    registryCheck($repository->insert($unicode, $max) === BotRegistryRepository::INSERTED, 'Exact fixture byte limits');
    $pdo->commit();
    registryCheck($observer->find($unicode, $max->botReference)?->equals($max) === true, 'Boundary round trip without normalization');
    registryCheck($observer->find(store($unicode->scope()->tenantId, 'café'), $max->botReference) === null, 'Unicode equivalents stay distinct');

    $other->exec('SET SESSION innodb_lock_wait_timeout = 1');
    $pdo->beginTransaction();
    $repository->insert($alpha, $race);
    $other->beginTransaction();
    $timeout = registryReject(PDOException::class, static fn () => $observer->insert($alpha, $race));
    registryCheck((int) $timeout->errorInfo[1] === 1205, 'Native lock timeout must propagate');
    $other->rollBack();
    $pdo->rollBack();
    registryCheck($observer->find($alpha, 'bot-race') === null, 'Neither competing transaction persisted');
    $other->beginTransaction();
    registryCheck($observer->insert($alpha, $race) === BotRegistryRepository::INSERTED, 'Another caller can insert after rollback');
    $other->commit();

    $late = new BotRegistryEntry($alpha, 'bot-late', 'R1');
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $pdo->beginTransaction();
    registryCheck($repository->find($alpha, 'bot-late') === null, 'Open an earlier consistent snapshot');
    $other->beginTransaction();
    $observer->insert($alpha, $late);
    $other->commit();
    registryCheck($repository->find($alpha, 'bot-late') === null, 'Consistent read is still older');
    try {
        registryCheck($repository->insert($alpha, $late) === BotRegistryRepository::DUPLICATE, 'Duplicate classification uses the current row');
    } catch (PDOException $error) {
        $isolation = $pdo->query("SHOW SESSION VARIABLES LIKE 'innodb_snapshot_isolation'")->fetch(PDO::FETCH_NUM);
        registryCheck(($isolation[1] ?? null) === 'ON' && (int) $error->errorInfo[1] === 1020, 'Only native snapshot conflict is expected');
    }
    $pdo->rollBack();
    registryCheck($observer->find($alpha, 'bot-late')?->equals($late) === true, 'One committed late record');

    if (($argv[1] ?? '') === '--benchmark') {
        $samples = [];
        for ($round = 0; $round < 7; $round++) {
            $start = hrtime(true);
            for ($i = 0; $i < 300; $i++) {
                $observer->find($alpha, 'bot-01');
            }
            $samples[] = (hrtime(true) - $start) / 300 / 1000;
        }
        sort($samples);
        printf("Scoped lookup median %.2f µs (%.2f–%.2f).\n", $samples[3], $samples[0], $samples[6]);
    }
    $version = $pdo->query('SELECT VERSION()')->fetchColumn();
} finally {
    foreach ([$pdo, $other] as $connection) {
        if ($connection->inTransaction()) {
            $connection->rollBack();
        }
    }
    $pdo->exec('DROP TABLE fixture_bot_registry');
}
$readFailure = registryReject(PDOException::class, static fn () => $repository->find($alpha, 'bot-01'));
registryCheck($readFailure->getCode() === '42S02', 'Native read failure does not become an unknown bot');
printf("PLAT-027 registry passed on PHP %s / SQL %s (1205, rollback, scoped replay, native read failure).\n", PHP_VERSION, $version);
