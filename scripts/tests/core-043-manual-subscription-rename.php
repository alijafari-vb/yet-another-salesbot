<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Admin\Reporting\ManualSubscriptionRename as Rename;
use Faoxima\Services\Renewal\ReservationStore;

if (PHP_SAPI === 'cli') {
    require_once __DIR__ . '/core-041-rebecca-id-read.php';
}
require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

final class Core043FixtureDb extends PDO
{
    public bool $failProjection = false;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->failProjection && str_starts_with($query, 'UPDATE admin_manual_subscription SET username=')) {
            throw new PDOException('synthetic projection failure');
        }
        return parent::prepare($query, $options);
    }
}

function core043Check(bool $valid, string $test): void
{
    if (!$valid) {
        throw new RuntimeException($test);
    }
}

function core043Pdo(string $database): Core043FixtureDb
{
    $dsn = (string) getenv('FAOXIMA_TEST_DSN');
    core043Check(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=' . $database . ';charset=utf8mb4\z/', $dsn) === 1,
        'Use the exact isolated loopback database for this fixture.');
    return new Core043FixtureDb($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

function core043Setup(PDO $pdo, string $provider): array
{
    core043Check($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must be empty.');
    $pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, code_panel VARCHAR(64), name_panel VARCHAR(300), type VARCHAR(20),
        status VARCHAR(16), url_panel VARCHAR(250), api_key VARCHAR(60), national_net_status VARCHAR(24), reservation_settings TEXT)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, Service_location VARCHAR(300), username VARCHAR(300),
        user_info TEXT, uuid TEXT, bottype VARCHAR(200), KEY location (Service_location(191)), KEY invoice_name (username(191)))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE service_other (id INT PRIMARY KEY, username VARCHAR(300), KEY name_key(username(191)))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->prepare("INSERT INTO marzban_panel VALUES (1,'r1','staged Rebecca','rebecca','active',?,'fixture-only',NULL,NULL)")
        ->execute([$provider]);
    ManualSales::install($pdo);
    core043Check(ReservationStore::ensureSchema($pdo), 'Install existing renewal fixture schema explicitly.');
    core043Check(!Rename::available($pdo), 'Rename schema optional before explicit install.');
    Rename::assertIdle($pdo, '1111111111111111');
    Rename::install($pdo);
    Rename::install($pdo);
    $panel = $pdo->query('SELECT * FROM marzban_panel WHERE id=1')->fetch(PDO::FETCH_ASSOC);
    putenv('FAOXIMA_REBECCA_RENAME_ATTESTATIONS=' . core043Attestation($panel));
    $GLOBALS['setting'] = ['panel_curl_timeout' => 5];
    return $panel;
}

function core043Attestation(array $panel): string
{
    return json_encode([Rename::attestationKey($panel) => [
        'contract' => '9a12b9fa143fb753ca1a2fb15c32606c396c2c9f', 'principal' => '7', 'expires' => time() + 300,
    ]], JSON_THROW_ON_ERROR);
}

function core043Seed(PDO $pdo, string $id, string $providerId, string $name): void
{
    $link = 'https://links.invalid/fixture-' . $name;
    $pdo->prepare("INSERT INTO admin_manual_subscription
        (id,panel_code,panel_name,username,source_invoice,provider_id,identity_hash,link,link_hash,snapshot,created_at)
        VALUES (?,'r1','staged Rebecca',?,NULL,?,?,?,?,?,1000)")
        ->execute([$id, $name, $providerId, hash('sha256', 'provider:' . $providerId), $link, hash('sha256', $link), '{"observed_at":1000}']);
    $pdo->prepare("INSERT INTO admin_manual_sale
        (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at)
        VALUES (?,?,'101','r1','staged Rebecca',?,5,30,123,0,'delivered',1000,1000)")
        ->execute([$id, $id, $name]);
}

function core043Row(int $id, string $username, ?string $link = null): array
{
    return [200, json_encode(array_filter(['id' => $id, 'username' => $username, 'status' => 'active', 'subscription_url' => $link],
        static fn ($value): bool => $value !== null), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)];
}

function core043Admin(string $role = 'full_access'): array
{
    return [200, json_encode(['id' => 7, 'role' => $role, 'status' => 'active'], JSON_THROW_ON_ERROR)];
}

function core043Denied(callable $action, string $test): void
{
    try {
        $action();
    } catch (InvalidArgumentException|RuntimeException $error) {
        core043Check(str_starts_with($error->getMessage(), 'rename_')
            || $error->getMessage() === 'ابتدا وضعیت تغییر نام این اشتراک را تعیین تکلیف کنید.', "$test unexpected error: " . $error->getMessage());
        return;
    }
    throw new RuntimeException("$test unexpectedly succeeded.");
}

function core043Writes(Core041RebeccaFixture $fixture): array
{
    return array_values(array_filter($fixture->calls(), static fn (array $call): bool => $call[0] !== 'GET'));
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$pdo = core043Pdo('faoxima_core_043_manual_subscription_rename');
if (($argv[1] ?? '') === '--apply') {
    $intent = json_decode(file_get_contents($argv[2]), true, flags: JSON_THROW_ON_ERROR);
    $GLOBALS['setting'] = ['panel_curl_timeout' => 5];
    try {
        echo Rename::apply($pdo, $intent);
    } catch (InvalidArgumentException $error) {
        echo $error->getMessage();
    }
    exit;
}
$fixture = new Core041RebeccaFixture();
try {
    $panel = core043Setup($pdo, $fixture->origin);
    $sub = '1111111111111111';
    $path = '/api/users/by-id/42';
    $old = core043Row(42, 'first_old');
    $freshLink = 'https://links.invalid/fresh';
    $new = core043Row(42, 'first_new', $freshLink);
    core043Seed($pdo, $sub, '42', 'first_old');
    ManualSalesPeople::install($pdo);
    $person = ManualSalesPeople::createPerson($pdo, 'Fixture debtor');
    ManualSalesPeople::linkSubscription($pdo, $sub, $person, '101');
    ManualSalesPeople::linkOrderDebtor($pdo, $sub, $sub, $person, '101');
    ManualSales::writePayment($pdo, $sub, '101', 1, 123, 1001, true, 'fixture received');
    $pdo->prepare("INSERT INTO admin_manual_sale_price VALUES (?,1,'101',1001,122,123,'fixture price correction')")->execute([$sub]);
    $ledger = static fn (): array => array_map(static fn (string $table): array => $pdo->query('SELECT * FROM ' . $table)->fetchAll(PDO::FETCH_ASSOC),
        ['admin_manual_sale', 'admin_manual_sale_payment', 'admin_manual_sale_price', 'admin_manual_subscription_person', 'admin_manual_order_debtor']);
    $history = $ledger();

    $fixture->set(['/api/admin' => core043Admin('standard'), $path => $old]);
    core043Denied(static fn () => Rename::preview($pdo, $sub, '101', 'first_new'), 'Untrusted role');
    core043Check($fixture->calls() === [['GET', '/api/admin']], 'Live permission must be checked before account reads.');
    $fixture->set(['/api/admin' => core043Admin(), $path => $old]);
    $fixture->clearCalls();
    $attested = core043Attestation($panel);
    putenv('FAOXIMA_REBECCA_RENAME_ATTESTATIONS={}');
    core043Denied(static fn () => Rename::preview($pdo, $sub, '101', 'first_new'), 'Unattested binding');
    putenv('FAOXIMA_REBECCA_RENAME_ATTESTATIONS=' . $attested);
    core043Check($fixture->calls() === [], 'No provider request on missing attestation.');

    $pdo->exec("INSERT INTO invoice (id_invoice,Service_location,username,user_info,uuid) VALUES ('bot-invoice','staged Rebecca','other_alias',
        '{\"username\":\"other_alias\",\"panel_user_id\":42}',NULL)");
    core043Denied(static fn () => Rename::preview($pdo, $sub, '101', 'first_new'), 'Invoice ID alias');
    $pdo->exec("UPDATE invoice SET user_info=NULL");
    core043Denied(static fn () => Rename::preview($pdo, $sub, '101', 'first_new'), 'Ambiguous legacy invoice');
    $pdo->exec("UPDATE invoice SET user_info='{\"username\":\"other_alias\",\"panel_user_id\":43}'");
    $pdo->exec("INSERT INTO service_other VALUES (1,'FIRST_NEW')");
    core043Denied(static fn () => Rename::preview($pdo, $sub, '101', 'first_new'), 'Unscoped add-on alias');
    $pdo->exec('DELETE FROM service_other WHERE id=1');
    core043Seed($pdo, '5555555555555555', '42', 'other_alias');
    core043Denied(static fn () => Rename::preview($pdo, $sub, '101', 'first_new'), 'Local ID alias');
    $pdo->exec("DELETE FROM admin_manual_subscription WHERE id='5555555555555555'");
    $pdo->exec("DELETE FROM admin_manual_sale WHERE id='5555555555555555'");
    $pdo->exec("UPDATE admin_manual_subscription SET source_invoice='bot-invoice' WHERE id='$sub'");
    core043Denied(static fn () => Rename::preview($pdo, $sub, '101', 'first_new'), 'Invoice attachment');
    $pdo->exec("UPDATE admin_manual_subscription SET source_invoice=NULL WHERE id='$sub'");
    core043Check($fixture->calls() === [], 'Ambiguous local references must prevent HTTP.');

    $intent = Rename::preview($pdo, $sub, '101', 'first_new');
    $stale = Rename::preview($pdo, $sub, '101', 'other_new');
    $key = ReservationStore::serviceKey($sub, '', '');
    $other = core043Pdo('faoxima_core_043_manual_subscription_rename');
    core043Check(ReservationStore::lockAcquire($other, $key, 'different-owner'), 'Simulate another shared writer.');
    core043Denied(static fn () => Rename::apply($pdo, $intent), 'Competing lease');
    core043Check($other->query("SELECT owner FROM renewal_lock WHERE service_key='inv:$sub'")->fetchColumn() === 'different-owner',
        'Rename cannot release a competing owner.');
    ReservationStore::lockRelease($other, $key, 'different-owner');

    $fixture->set(['/api/admin' => core043Admin(), "GET $path" => [$old, $old, $new], "PATCH $path" => $new]);
    $fixture->clearCalls();
    $start = hrtime(true);
    core043Check(Rename::apply($pdo, $intent) === 'confirmed', 'Rename must project a confirmed result.');
    $elapsed = (hrtime(true) - $start) / 1e6;
    core043Check(Rename::apply($pdo, $intent) === 'confirmed', 'Replay returns recorded outcome.');
    core043Check(ReservationStore::lockAcquire($other, $key, 'later-writer'), 'A later operation owns the service lease.');
    try {
        core043Check(Rename::apply($pdo, $intent) === 'confirmed' && Rename::recover($pdo, $sub, $intent['id'], '102') === 'confirmed'
            && ReservationStore::lockOwned($other, $key, 'later-writer'),
            'Terminal replays report the stored result without borrowing a later writer lease.');
    } finally {
        ReservationStore::lockRelease($other, $key, 'later-writer');
    }
    core043Denied(static fn () => Rename::apply($pdo, array_replace($intent, ['new_name' => 'other_new'])), 'Same ID another intent');
    core043Denied(static fn () => Rename::apply($pdo, $stale), 'Stale independent preview');
    core043Check($fixture->calls() === [
        ['GET', '/api/admin'], ['GET', $path], ['GET', '/api/admin'], ['GET', $path], ['PATCH', $path, '{"username":"first_new"}', 'application/json'], ['GET', $path],
    ], 'Successful flow, exact binding/method/body, no replay writes.');
    $projected = ManualSales::subscription($pdo, $sub);
    core043Check($projected['username'] === 'first_new' && $projected['provider_id'] === '42' && $projected['link'] === $freshLink
        && $projected['link_hash'] === hash('sha256', $freshLink) && $projected['snapshot'] === '{"observed_at":1000}', 'Only current identity/link are projected.');
    core043Check($ledger() === $history, 'Historical order, payment, price, person binding and debtor bytes intact.');
    $audit = $pdo->query('SELECT * FROM admin_manual_subscription_rename')->fetchAll(PDO::FETCH_ASSOC);
    core043Check(!str_contains(json_encode($audit), 'fixture-only') && !str_contains(json_encode($audit), 'links.invalid'), 'No secrets or links in operation audit.');

    $second = '2222222222222222';
    $path = '/api/users/by-id/99';
    $old = core043Row(99, 'second_old');
    $new = core043Row(99, 'second_new');
    core043Seed($pdo, $second, '99', 'second_old');
    $fixture->set(['/api/admin' => core043Admin(), $path => $old]);
    $intent = Rename::preview($pdo, $second, '101', 'second_new');

    $fixture->set(['/api/admin' => core043Admin(), "GET $path" => [$old, $old, $old, $new], "PATCH $path" => [200, $new[1], 5_200_000]]);
    $fixture->clearCalls();
    core043Check(Rename::apply($pdo, $intent) === 'review', 'Uncertain remote commit remains in review.');
    core043Denied(static fn () => Rename::assertIdle($pdo, $second), 'Pending subscription');
    core043Denied(static fn () => Rename::assertAliasIdle($pdo, $panel, 'SECOND_NEW'), 'Reserved intended alias');
    core043Check(Rename::recover($pdo, $second, $intent['id'], '102') === 'review', 'Old provider state during recovery remains reviewable.');
    core043Check(Rename::apply($pdo, $intent) === 'review', 'Uncertain intent replay never retries.');
    core043Check(Rename::recover($pdo, $second, $intent['id'], '102') === 'confirmed', 'Recovery can project the intended same-ID name.');
    $audit = $pdo->query("SELECT actor_id,updated_by FROM admin_manual_subscription_rename WHERE subscription_id='$second'")->fetch(PDO::FETCH_NUM);
    core043Check($audit === ['101', '102'], 'Original actor and recovery actor remain distinct.');
    $projected = ManualSales::subscription($pdo, $second);
    core043Check($projected['username'] === 'second_new' && $projected['link'] === null && $projected['link_hash'] === null,
        'Missing post-rename link clears stale delivery evidence.');
    core043Check(count(core043Writes($fixture)) === 1, 'Partial remote commit and multiple recovery reads still produce one write.');

    $third = '3333333333333333';
    $path = '/api/users/by-id/100';
    core043Seed($pdo, $third, '100', 'crash_old');
    $old = core043Row(100, 'crash_old');
    $new = core043Row(100, 'crash_new');
    $fixture->set(['/api/admin' => core043Admin(), $path => $old]);
    $intent = Rename::preview($pdo, $third, '101', 'crash_new');
    $pdo->failProjection = true;
    $fixture->set(['/api/admin' => core043Admin(), "GET $path" => [$old, $old, $new, $new], "PATCH $path" => $new]);
    $fixture->clearCalls();
    core043Check(Rename::apply($pdo, $intent) === 'review' && ManualSales::subscription($pdo, $third)['username'] === 'crash_old',
        'Remote commit with failed local projection is durable and blocks further writes.');
    $pdo->failProjection = false;
    $pdo->prepare("UPDATE admin_manual_subscription_rename SET state='attempted', outcome='pending' WHERE id=?")->execute([$intent['id']]);
    core043Check(Rename::apply($pdo, $intent) === 'attempted', 'Crash-state replay cannot resend.');
    core043Check(Rename::recover($pdo, $third, $intent['id'], '101') === 'confirmed' && count(core043Writes($fixture)) === 1,
        'Projection can recover from crash state without resending.');

    $parallel = '4444444444444444';
    $path = '/api/users/by-id/101';
    core043Seed($pdo, $parallel, '101', 'parallel_old');
    $old = core043Row(101, 'parallel_old');
    $new = core043Row(101, 'parallel_new');
    $fixture->set(['/api/admin' => core043Admin(), $path => $old]);
    $winner = Rename::preview($pdo, $parallel, '101', 'parallel_new');
    $contender = Rename::preview($pdo, $parallel, '102', 'parallel_other');
    $fixture->set(['/api/admin' => core043Admin(), "GET $path" => [$old, $old, $new],
        "PATCH $path" => [200, $new[1], 750_000]]);
    $fixture->clearCalls();
    $spec = tempnam(sys_get_temp_dir(), 'core043-intent-');
    core043Check(is_string($spec), 'Cannot stage competing intent.');
    $process = null;
    try {
        file_put_contents($spec, json_encode($winner, JSON_THROW_ON_ERROR));
        $process = proc_open([PHP_BINARY, __FILE__, '--apply', $spec],
            [['file', '/dev/null', 'r'], ['pipe', 'w'], STDERR], $pipes);
        core043Check(is_resource($process), 'Cannot launch another writer.');
        $deadline = hrtime(true) + 3_000_000_000;
        while (core043Writes($fixture) === [] && hrtime(true) < $deadline) {
            usleep(10_000);
        }
        core043Check(count(core043Writes($fixture)) === 1, 'Winning write must be in flight before contention.');
        core043Denied(static fn () => Rename::apply($pdo, $contender), 'Competing intent on same account');
        $winnerState = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        core043Check(proc_close($process) === 0 && $winnerState === 'confirmed'
            && count(core043Writes($fixture)) === 1 && ManualSales::subscription($pdo, $parallel)['username'] === 'parallel_new',
            'Concurrent competing processes cannot send a second PATCH.');
    } finally {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
        unlink($spec);
    }

    $pdo->exec('ALTER TABLE admin_manual_subscription_rename DROP COLUMN outcome');
    core043Denied(static fn () => Rename::assertIdle($pdo, $third), 'Partial installed schema fails closed');
    printf("CORE-043 native verified scope, operation recovery and historical parity; full confirmed fixture %.2f ms.\n", $elapsed);
} finally {
    $fixture->stop();
}
