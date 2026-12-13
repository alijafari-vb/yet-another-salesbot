<?php

declare(strict_types=1);

use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;
use Faoxima\Services\Renewal\ReservationStore;

require_once __DIR__ . '/core-043-manual-subscription-rename.php';

final class Core044Db extends PDO
{
    public bool $denyDdl = false;
    public bool $failEvidenceWrite = false;

    public function exec(string $statement): int|false
    {
        $this->checkSql($statement);
        return parent::exec($statement);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->checkSql($query);
        if ($this->failEvidenceWrite && str_contains($query, "SET state='observed'")) {
            throw new PDOException('fixture interrupted before durable provider ID');
        }
        return parent::prepare($query, $options);
    }

    private function checkSql(string $statement): void
    {
        if ($this->denyDdl && preg_match('/\A\s*(?:CREATE|ALTER|DROP|TRUNCATE|RENAME)\b/i', $statement)) {
            throw new RuntimeException('Request attempted DDL');
        }
    }
}

function core044Db(string $test): Core044Db
{
    $dsn = (string) getenv('FAOXIMA_TEST_DSN');
    core043Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_044_rebecca_' . $test . ';charset=utf8mb4\z/', $dsn) === 1,
        'Use the exact isolated CORE-044 loopback schema.');
    return new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

function core044Setup(PDO $pdo, string $origin): array
{
    $panel = core043Setup($pdo, $origin);
    $pdo->exec('ALTER TABLE marzban_panel ADD rebecca_service_id VARCHAR(19) DEFAULT "7", ADD conecton VARCHAR(24), ADD subvip VARCHAR(24), ADD position INT DEFAULT 1');
    $panel['rebecca_service_id'] = '7';
    return $panel;
}

function core044Json(int $code, array $values): array
{
    return [$code, json_encode($values, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
}

function core044FixtureRoutes(string $name, int $id, array $options = []): array
{
    $user = ['id' => $id, 'username' => $name, 'status' => 'active', 'expire' => 2100000000, 'data_limit' => 10485760,
        'used_traffic' => 0, 'subscription_url' => '/fake/' . $name];
    return [
        '/api/user/' . $name => [404, '{"detail":"User not found"}'],
        'POST /api/v2/users' => core044Json(201, ['id' => $id, 'username' => $name, 'status' => 'active']),
        '/api/users/by-id/' . $id => core044Json(200, array_replace($user, $options)),
    ];
}

function core044Payload(): array
{
    return ['from_id' => '101', 'username' => 'fixture', 'type' => 'buy', 'expire' => 2100000000, 'data_limit' => 10485760];
}

function core044Denied(callable $work, string $case): void
{
    try {
        $work();
    } catch (InvalidArgumentException|RuntimeException $error) {
        core043Check(str_starts_with($error->getMessage(), 'rebecca_claim_'), "$case unexpected rejection.");
        return;
    }
    throw new RuntimeException("$case unexpectedly succeeded.");
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$pdo = core044Db('account_claims');
if (($argv[1] ?? '') === '--create') {
    $panel = $pdo->query("SELECT * FROM marzban_panel WHERE id=1")->fetch(PDO::FETCH_ASSOC);
    $GLOBALS['setting'] = ['panel_curl_timeout' => 5];
    $pdo->denyDdl = true;
    $identity = Claims::forPanel($pdo, $panel);
    echo $identity->provision(Claims::INVOICE, $argv[2], $argv[3], [], core044Payload())['panel_user_id'] ?? 'review';
    exit;
}

$fixture = new Core041RebeccaFixture();
$otherFixture = new Core041RebeccaFixture();
try {
    $panel = core044Setup($pdo, $fixture->origin);
    core043Check(!Claims::available($pdo) && Claims::forPanel($pdo, $panel) === null, 'Absent optional schema preserves legacy mode.');
    Claims::install($pdo);
    Claims::install($pdo);
    $pdo->prepare("INSERT INTO marzban_panel (id,code_panel,name_panel,type,status,url_panel,api_key) VALUES
        (2,'r2','other Rebecca','rebecca','active',?,'fixture-only')")->execute([$otherFixture->origin]);
    $otherPanel = $pdo->query("SELECT * FROM marzban_panel WHERE id=2")->fetch(PDO::FETCH_ASSOC);
    $pdo->denyDdl = true;
    $identity = Claims::forPanel($pdo, $panel);
    $other = Claims::forPanel($pdo, $otherPanel);
    $add = $pdo->prepare("INSERT INTO invoice (id_invoice,Service_location,username) VALUES (?,?,?)");
    $add->execute(['invoice-alpha', $panel['name_panel'], 'alpha_Name']);
    $payload = core044Payload();
    $identity->reserve(Claims::INVOICE, 'invoice-alpha', 'alpha_Name');
    $add->execute(['invoice-duplicate', $panel['name_panel'], 'ALPHA_NAME']);
    core044Denied(static fn () => $identity->reserve(Claims::INVOICE, 'invoice-duplicate', 'ALPHA_NAME'), 'Case alias');
    $pdo->exec("DELETE FROM invoice WHERE id_invoice='invoice-duplicate'");
    core044Denied(static fn () => $identity->reserve(Claims::INVOICE, 'invoice-alpha', 'wrong_name'), 'Immutable owner and alias');

    $id = 9007199254740993;
    $fixture->set(core044FixtureRoutes('alpha_Name', $id));
    $start = hrtime(true);
    $remote = $identity->provision(Claims::INVOICE, 'invoice-alpha', 'alpha_Name', [], $payload);
    $elapsed = (hrtime(true) - $start) / 1e6;
    core043Check($remote['panel_user_id'] === (string) $id && $remote['username'] === 'alpha_Name', 'Lossless provider ID with exact alias.');
    $trace = $fixture->calls();
    core043Check(count($trace) === 3 && $trace[0] === ['GET', '/api/user/alpha_Name']
        && $trace[1][0] === 'POST' && $trace[1][1] === '/api/v2/users'
        && $trace[2] === ['GET', '/api/users/by-id/' . $id], 'Typed absence, one POST, one exact ID verification.');
    core043Check(json_decode($trace[1][2], true) === ['username' => 'alpha_Name', 'data_limit' => 10485760,
        'service_id' => 7, 'note' => '101 | fixture | buy', 'ip_limit' => 0, 'expire' => 2100000000], 'Existing create request fields.');

    $add->execute(['invoice-other-panel', $otherPanel['name_panel'], 'alpha_Name']);
    $other->reserve(Claims::INVOICE, 'invoice-other-panel', 'alpha_Name');
    $otherFixture->set(core044FixtureRoutes('alpha_Name', $id));
    core043Check($other->provision(Claims::INVOICE, 'invoice-other-panel', 'alpha_Name', [], $payload)['panel_user_id'] === (string) $id,
        'Same numeric ID on a different panel is distinct.');

    $add->execute(['invoice-unknown', $panel['name_panel'], 'unknown_name']);
    $identity->reserve(Claims::INVOICE, 'invoice-unknown', 'unknown_name');
    $fixture->set(['/api/user/unknown_name' => core044Json(200, ['id' => 91, 'username' => 'unknown_name', 'status' => 'active'])]);
    $fixture->clearCalls();
    core043Check($identity->provision(Claims::INVOICE, 'invoice-unknown', 'unknown_name', [], $payload) === null
        && $identity->provision(Claims::INVOICE, 'invoice-unknown', 'unknown_name', [], $payload, readOnly: true) === null
        && $fixture->calls() === [['GET', '/api/user/unknown_name']], 'A matching alias alone is never owned or replayed.');

    $add->execute(['invoice-rejected', $panel['name_panel'], 'denied_name']);
    $identity->reserve(Claims::INVOICE, 'invoice-rejected', 'denied_name');
    $fixture->set(['/api/user/denied_name' => [404, '{"detail":"User not found"}'],
        'POST /api/v2/users' => [403, '{"detail":"You\'re not allowed"}']]);
    $fixture->clearCalls();
    core043Check($identity->provision(Claims::INVOICE, 'invoice-rejected', 'denied_name', [], $payload)['no_mutation'] === true
        && $identity->provision(Claims::INVOICE, 'invoice-rejected', 'denied_name', [], $payload) === null
        && count(core043Writes($fixture)) === 1, 'Pinned pre-commit rejection is definite and cannot replay.');

    $add->execute(['invoice-partial', $panel['name_panel'], 'partial_name']);
    $identity->reserve(Claims::INVOICE, 'invoice-partial', 'partial_name');
    $fixture->set(array_replace(core044FixtureRoutes('partial_name', 124), ['/api/users/by-id/124' => [503, '{}']]));
    $fixture->clearCalls();
    core043Check($identity->provision(Claims::INVOICE, 'invoice-partial', 'partial_name', [], $payload) === null, 'Hold typed acknowledgement pending postflight.');
    $fixture->set(core044FixtureRoutes('partial_name', 124));
    core043Check($identity->provision(Claims::INVOICE, 'invoice-partial', 'partial_name', [], $payload, readOnly: true)['panel_user_id'] === '124'
        && count(core043Writes($fixture)) === 1, 'Only the persisted provider ID recovers by read.');

    $add->execute(['invoice-crash', $panel['name_panel'], 'crash_name']);
    $identity->reserve(Claims::INVOICE, 'invoice-crash', 'crash_name');
    $fixture->set(core044FixtureRoutes('crash_name', 125));
    $fixture->clearCalls();
    $pdo->failEvidenceWrite = true;
    try {
        $identity->provision(Claims::INVOICE, 'invoice-crash', 'crash_name', [], $payload);
        throw new RuntimeException('Expected an interrupted evidence write.');
    } catch (PDOException) {
        $pdo->failEvidenceWrite = false;
    }
    core043Check($identity->provision(Claims::INVOICE, 'invoice-crash', 'crash_name', [], $payload) === null
        && count(core043Writes($fixture)) === 1, 'Crash after remote commit cannot resend or adopt by alias.');

    $add->execute(['invoice-race', $panel['name_panel'], 'race_name']);
    $identity->reserve(Claims::INVOICE, 'invoice-race', 'race_name');
    $routes = core044FixtureRoutes('race_name', 126);
    $routes['POST /api/v2/users'][2] = 750000;
    $fixture->set($routes);
    $fixture->clearCalls();
    $child = proc_open([PHP_BINARY, __FILE__, '--create', 'invoice-race', 'race_name'],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], STDERR], $pipes);
    core043Check(is_resource($child), 'Competing process available.');
    $deadline = hrtime(true) + 4_000_000_000;
    while (core043Writes($fixture) === [] && hrtime(true) < $deadline) {
        usleep(10000);
    }
    core043Check(count(core043Writes($fixture)) === 1, 'First write is dispatched before competing retry.');
    $concurrent = $identity->provision(Claims::INVOICE, 'invoice-race', 'race_name', [], $payload);
    $childOutput = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    core043Check(proc_close($child) === 0 && $childOutput === '126' && $concurrent['panel_user_id'] === '126'
        && count(core043Writes($fixture)) === 1, 'Concurrent workers share the durable claim and one POST.');

    $lease = ReservationStore::serviceKey('invoice-race', '', '');
    core043Check(ReservationStore::lockAcquireExisting($pdo, $lease, str_repeat('a', 32)), 'Existing-schema lease acquired.');
    core043Check(!ReservationStore::lockAcquireExisting($pdo, $lease, str_repeat('b', 32))
        && !ReservationStore::lockOwned($pdo, $lease, str_repeat('b', 32)), 'Other owners cannot renew or own the lease.');
    ReservationStore::lockRelease($pdo, $lease, str_repeat('b', 32));
    core043Check(ReservationStore::lockOwned($pdo, $lease, str_repeat('a', 32)), 'Unrelated release had no effect.');
    $pdo->prepare('UPDATE renewal_lock SET lease_expires_at=? WHERE service_key=?')->execute([time() - 1, $lease]);
    core043Check(!ReservationStore::lockOwned($pdo, $lease, str_repeat('a', 32))
        && ReservationStore::lockAcquireExisting($pdo, $lease, str_repeat('b', 32)), 'Expired owner is fenced and the lease can be reclaimed.');
    ReservationStore::lockRelease($pdo, $lease, str_repeat('a', 32));
    core043Check(ReservationStore::lockOwned($pdo, $lease, str_repeat('b', 32)), 'Expired owner cannot release the successor lease.');
    ReservationStore::lockRelease($pdo, $lease, str_repeat('b', 32));

    $pdo->denyDdl = false;
    $pdo->exec('ALTER TABLE rebecca_account_claim DROP INDEX uniq_rac_account');
    core044Denied(static fn () => Claims::available($pdo), 'Broken optional schema');
    printf("CORE-044 claim state, parallel writers, lossless ID and no-DDL lease passed. Confirmed fixture %.2f ms.\n", $elapsed);
} finally {
    $fixture->stop();
    $otherFixture->stop();
}
