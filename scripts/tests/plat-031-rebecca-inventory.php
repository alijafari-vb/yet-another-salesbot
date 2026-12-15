<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\RebeccaInventory as Inventory;
use Faoxima\Admin\Reporting\RebeccaInventoryAdoption as Adoption;
use Faoxima\Services\Panels\Drivers\Rebecca;

require_once __DIR__ . '/core-041-rebecca-id-read.php';

const INVENTORY_BIG_ID = '9007199254740993';
const INVENTORY_PAGE = '/api/users?limit=25&offset=0&links=false&sort=username';
const INVENTORY_LOCAL = '1000000000000001';
const INVENTORY_STAGED = '1000000000000090';

final class InventoryFixturePdo extends PDO
{
    public ?array $sql = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->sql !== null) $this->sql[] = $query;
        if (($_SERVER['HTTP_X_INVENTORY_FAULT'] ?? '') === 'local' && str_contains($query, 'JSON_EXTRACT')) {
            throw new PDOException('synthetic private SQL detail');
        }
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->sql !== null) $this->sql[] = $query;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        if ($this->sql !== null) $this->sql[] = $statement;
        return parent::exec($statement);
    }
}

function inventorySame(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function inventoryDb(): InventoryFixturePdo
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    if (!preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=faoxima_plat_(?:031_rebecca_inventory|032_rebecca_claim_review|036_rebecca_effect_review)(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn)) {
        throw new RuntimeException('Use an empty disposable loopback inventory fixture database.');
    }
    return new InventoryFixturePdo($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

function inventoryRows(): array
{
    $named = [
        [9007199254740993, 'alpha-manual', 'active'], [2, 'beta-bot', 'active'], [3, 'gamma-both', 'active'],
        [4, 'delta-conflict', 'active'], [5, 'echo-legacy', 'limited'], [6, 'foxtrot-retired', 'deleted'],
        [7, 'golf-unbound', 'on_hold'], [8, 'Hotel-case', 'active'], [9, 'hotel-case', 'active'],
        [10, 'india-a', 'active'], [10, 'india-b', 'active'], [11, 'juliet-retired-local', 'active'],
        [12, 'kilo-malformed', 'active'], [13, 'lima-name-unknown', 'active'], [14, 'mike-mirror', 'active'],
        [90, 'zulu-staged', 'active'],
    ];
    for ($i = 20; $i <= 30; $i++) $named[] = [$i, 'sample-' . $i, 'expired'];
    $rows = array_map(static fn (array $row): array => ['id' => $row[0], 'username' => $row[1], 'status' => $row[2],
        'subscription_url' => 'https://private-fixture.invalid/synthetic-token', 'proxy' => 'synthetic-private-config'], $named);
    usort($rows, static fn (array $first, array $second): int => strcasecmp($first['username'], $second['username']));
    return $rows;
}

function inventoryBody(array $rows, ?int $total = null): string
{
    return json_encode(['users' => $rows, 'total' => $total ?? count($rows),
        'link_templates' => ['private' => ['https://private-fixture.invalid']]], JSON_THROW_ON_ERROR);
}

function inventoryRoutes(): array
{
    $rows = inventoryRows();
    return [
        '/main' . INVENTORY_PAGE => [200, inventoryBody(array_slice($rows, 0, 25), count($rows))],
        '/main' . str_replace('offset=0', 'offset=25', INVENTORY_PAGE) => [200, inventoryBody(array_slice($rows, 25), count($rows))],
        '/main' . str_replace('offset=0', 'offset=50', INVENTORY_PAGE) => [200, inventoryBody([], count($rows))],
        '/other' . INVENTORY_PAGE => [200, inventoryBody([['id' => 9007199254740993, 'username' => 'other-account', 'status' => 'active']])],
        '/empty' . INVENTORY_PAGE => [200, inventoryBody([])],
        '/unavailable' . INVENTORY_PAGE => [503, '{"message":"synthetic-private-provider-error"}'],
        '/main/api/users/by-id/7' => [200, '{"id":7,"username":"golf-unbound","status":"on_hold","telegram_id":"synthetic-private-person"}'],
        '/main/api/users/by-id/' . INVENTORY_BIG_ID => [200, '{"id":9007199254740993,"username":"alpha-manual","status":"active","subscription_url":"synthetic-private-delivery"}'],
        '/other/api/users/by-id/' . INVENTORY_BIG_ID => [200, '{"id":"9007199254740993","username":"other-account","status":"active"}'],
        '/main/api/users/by-id/900' => [404, '{"detail":"User not found"}'],
        '/main/api/users/by-id/901' => [404, '{"detail":"Not Found"}'],
    ];
}

function inventorySeed(PDO $pdo, string $origin): void
{
    inventorySame($pdo->query('SHOW TABLES')->fetchAll(), [], 'Use a fresh disposable schema.');
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, code_panel VARCHAR(200), name_panel VARCHAR(255) COLLATE utf8mb4_bin,
        type VARCHAR(20), status VARCHAR(16), url_panel VARCHAR(300), api_key VARCHAR(60), KEY idx_inv_code (code_panel)) $charset");
    $panel = $pdo->prepare("INSERT INTO marzban_panel VALUES (?, ?, ?, 'rebecca','active', ?, 'fixture-only')");
    $id = 0;
    foreach (['main' => 'ربکای آزمایشی', 'other' => 'موقعیت مستقل', 'empty' => 'موقعیت خالی', 'unavailable' => 'موقعیت ناموجود'] as $code => $name) {
        $panel->execute([++$id, $code, $name, $origin . '/' . $code . '/']);
    }
    $pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, Service_location VARCHAR(255), username VARCHAR(70),
        Status VARCHAR(20), bottype VARCHAR(20), user_info TEXT, name_product VARCHAR(70), time_sell VARCHAR(30), price_product VARCHAR(200),
        id_user VARCHAR(40) DEFAULT '1010', notifctions TEXT,
        KEY idx_invoice_location (Service_location)) $charset");
    $invoice = $pdo->prepare('INSERT INTO invoice (id_invoice,Service_location,username,Status,bottype,user_info)
        VALUES (?, ?, ?, ?, ?, ?)');
    foreach ([
        ['bot-2', 'beta-bot', 'active', 'normal', '{"panel_user_id":2,"username":"beta-bot","subscription_url":"synthetic-private-invoice-link"}'],
        ['bot-3', 'gamma-old', 'active', 'normal', '{"panel_user_id":"3","username":"gamma-old"}'],
        ['bot-4', 'delta-conflict', 'active', 'normal', '{"panel_user_id":4}'],
        ['bot-5', 'echo-legacy', 'active', 'normal', '{"username":"echo-legacy"}'],
        ['bot-11', 'juliet-retired-local', 'removebyadmin', 'normal', '{"panel_user_id":"11"}'],
        ['bot-12', 'kilo-malformed', 'active', 'normal', 'bad-json'],
        ['bot-13', 'lima-name-unknown', 'processing', 'normal', '{"panel_user_id":13}'],
        ['mirror-14', 'mike-mirror', 'active', ManualSales::INVOICE_TYPE, '{"panel_user_id":14}'],
    ] as [$id, $username, $status, $type, $cache]) {
        $invoice->execute([$id, 'ربکای آزمایشی', $username, $status, $type, $cache]);
    }
    for ($i = 1; $i <= 24; $i++) {
        $invoice->execute([sprintf('old-%02d', $i), 'ربکای آزمایشی', 'not-listed-' . $i, 'active', 'normal', null]);
    }
    ManualSales::install($pdo);
    $sub = $pdo->prepare('INSERT INTO admin_manual_subscription
        (id,panel_code,panel_name,username,source_invoice,provider_id,created_at) VALUES (?, ?, ?, ?, ?, ?, 100)');
    foreach ([
        [INVENTORY_LOCAL, 'alpha-manual', null, INVENTORY_BIG_ID],
        ['1000000000000003', 'gamma-both', 'bot-3', '3'],
        ['1000000000000004', 'delta-conflict', null, '4'],
        ['1000000000000014', 'mike-mirror', 'mirror-14', '14'],
        [INVENTORY_STAGED, 'zulu-staged', null, '90'],
        ['1000000000000091', 'invalid-stage', null, '91'],
    ] as [$id, $username, $invoiceId, $providerId]) {
        $sub->execute([$id, 'main', 'ربکای آزمایشی', $username, $invoiceId, $providerId]);
    }
    $pdo->prepare("INSERT INTO admin_manual_sale
        (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at)
        VALUES (?,?,'101','main','ربکای آزمایشی','alpha-manual',1,30,1200,1,'delivered',100,100)")
        ->execute(['2000000000000001', INVENTORY_LOCAL]);
    $pdo->exec("CREATE TABLE wallet_ledger (id BIGINT PRIMARY KEY, amount BIGINT) $charset");
    $pdo->exec("INSERT INTO wallet_ledger VALUES (1,888)");
    $pdo->exec("CREATE TABLE Payment_report (id BIGINT PRIMARY KEY, payment_Status VARCHAR(30)) $charset");
    $pdo->exec("INSERT INTO Payment_report VALUES (1,'synthetic')");
}

function inventorySnapshot(PDO $pdo): array
{
    $result = [];
    foreach (['marzban_panel' => 'id', 'admin_manual_subscription' => 'id', 'admin_manual_sale' => 'id',
        'admin_manual_sale_payment' => 'id', 'admin_manual_sale_price' => 'sale_id,revision',
        'invoice' => 'id_invoice', 'wallet_ledger' => 'id', 'Payment_report' => 'id'] as $table => $order) {
        $result[$table] = serialize($pdo->query("SELECT * FROM $table ORDER BY $order")->fetchAll(PDO::FETCH_ASSOC));
    }
    return $result;
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) return;
require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

$fixture = new Core041RebeccaFixture();
try {
    $fixture->set(inventoryRoutes());
    $pdo = inventoryDb();
    inventorySeed($pdo, $fixture->origin);
    $source = inventorySnapshot($pdo);
    $pdo->sql = [];
    $page = Inventory::page($pdo, 'main');
    inventorySame($page['ok'], true, 'Fetch one supported page');
    inventorySame([$page['total'], count($page['accounts']), count($pdo->sql)], [27, 25, 4], 'Bounded page and constant batch reads');
    inventorySame($fixture->calls(), [['GET', '/main' . INVENTORY_PAGE]], 'One authenticated GET');
    $classified = array_column($page['accounts'], 'classification', 'username');
    foreach ([
        'alpha-manual' => 'manual', 'beta-bot' => 'bot', 'gamma-both' => 'both', 'delta-conflict' => 'conflict',
        'echo-legacy' => 'conflict', 'foxtrot-retired' => 'retired', 'golf-unbound' => 'unbound',
        'Hotel-case' => 'conflict', 'hotel-case' => 'conflict', 'india-a' => 'conflict', 'india-b' => 'conflict',
        'juliet-retired-local' => 'retired', 'kilo-malformed' => 'conflict', 'lima-name-unknown' => 'conflict', 'mike-mirror' => 'manual',
    ] as $username => $expected) {
        inventorySame($classified[$username], $expected, 'Classification of ' . $username);
    }
    $serialized = json_encode($page, JSON_THROW_ON_ERROR);
    inventorySame(str_contains($serialized, INVENTORY_BIG_ID), true, 'Stable provider ID beyond JavaScript safe integer range');
    inventorySame(preg_match('/fixture-only|private-fixture|synthetic-private|user_info|subscription_url|proxy|api_key|url_panel/', $serialized), 0,
        'Only projected metadata in the inventory');
    inventorySame(Inventory::page($pdo, 'other')['accounts'][0]['classification'], 'unbound', 'Provider ID does not bind across panels');
    $pdo->sql = [];
    $fixture->clearCalls();
    $detail = Inventory::account($pdo, 'main', INVENTORY_BIG_ID);
    inventorySame([$detail['accounts'][0]['classification'], $detail['accounts'][0]['manual_id'], count($pdo->sql)],
        ['manual', INVENTORY_LOCAL, 4], 'Exact detail verifies a single manual association');
    inventorySame($fixture->calls(), [['GET', '/main/api/users/by-id/' . INVENTORY_BIG_ID]], 'Detail uses one exact GET, no list fallback');
    inventorySame(str_contains(json_encode($detail, JSON_THROW_ON_ERROR), 'synthetic-private-delivery'), false, 'Detail removes raw delivery fields');
    inventorySame(Inventory::account($pdo, 'other', INVENTORY_BIG_ID)['accounts'][0]['classification'], 'unbound', 'Exact detail uses the requested panel scope');
    inventorySame(Inventory::account($pdo, 'main', '900'), ['ok' => false, 'reason' => 'account_missing'], 'Typed provider absence');
    inventorySame(Inventory::account($pdo, 'main', '901'), ['ok' => false, 'reason' => 'provider_unavailable'], 'Ambiguous provider 404');
    $pdo->sql = [];
    $fixture->clearCalls();
    $local = Inventory::localPage($pdo, 'main', 'invoice');
    inventorySame([$local['more'], count($local['records']), count($pdo->sql)], [true, 25, 5], 'Bounded source page plus batch evidence');
    $states = array_column($local['records'], 'state', 'reference');
    inventorySame([$states['bot-2'], $states['bot-4'], $states['bot-5'], $states['bot-11'], $states['old-01']],
        ['recorded', 'conflict', 'unverified', 'retired', 'unverified'], 'Local-only page finds legacy records absent from provider page');
    $tail = Inventory::localPage($pdo, 'main', 'invoice', 25);
    inventorySame([$tail['more'], count($tail['records'])], [false, 7], 'Deterministic local tail');
    inventorySame(array_intersect(array_column($local['records'], 'reference'), array_column($tail['records'], 'reference')), [],
        'Local pages do not repeat or skip the retained position');
    $manualReview = array_column(Inventory::localPage($pdo, 'main', 'manual')['records'], 'state', 'reference');
    inventorySame([$manualReview[INVENTORY_LOCAL], $manualReview['1000000000000004']], ['recorded', 'conflict'], 'Manual and bot local associations cross-check');
    inventorySame(Inventory::localPage($pdo, 'other', 'invoice')['records'], [], 'Local review cannot cross panel scope');
    inventorySame(Inventory::localPage($pdo, 'main', 'all'), ['ok' => false, 'reason' => 'invalid_page'], 'No unscoped source');
    $orders = Inventory::accountOrders($pdo, 'main', 'ربکای آزمایشی', INVENTORY_LOCAL);
    inventorySame([$orders['more'], $orders['rows'][0]['reference'], $orders['rows'][0]['ledger']],
        [false, '2000000000000001', ['basis' => 'active', 'settlement' => 'outstanding',
            'booked' => '1200', 'paid' => '0', 'outstanding' => '1200']], 'Exact local account order shows its read-only balance');
    inventorySame(Inventory::accountOrders($pdo, 'MAIN', 'ربکای آزمایشی', INVENTORY_LOCAL), ['rows' => [], 'more' => false],
        'Account order page applies literal panel scope');
    inventorySame(Inventory::accountOrders($pdo, 'main', 'ربکای آزمایشی', INVENTORY_LOCAL, 1)['rows'], [], 'Account order offset is bounded');
    inventorySame($fixture->calls(), [], 'Local reconciliation never calls the provider');
    inventorySame(count(Inventory::page($pdo, 'main', 25)['accounts']), 2, 'Last page has exact size');
    inventorySame(Inventory::page($pdo, 'main', 50)['accounts'], [], 'Out-of-range offset has valid empty result');
    inventorySame(Inventory::page($pdo, 'empty')['accounts'], [], 'Valid empty provider location');
    inventorySame(Adoption::preview($pdo, 'main', '7', 'old-golf')['reason'], 'stale_selection', 'Re-read by ID does not trust stale username');
    inventorySame(Adoption::preview($pdo, 'main', '7', 'golf-unbound')['reason'], 'exclusive_boundary_unverified',
        'No known binding does not authorize an insertion');
    $pdo->beginTransaction();
    try {
        $crowded = $pdo->prepare("INSERT INTO invoice (id_invoice,Service_location,username,Status)
            VALUES (?, 'ربکای آزمایشی', 'golf-unbound', 'active')");
        for ($i = 0; $i < 251; $i++) $crowded->execute(['synthetic-candidate-' . $i]);
        inventorySame(Inventory::page($pdo, 'main'), ['ok' => false, 'reason' => 'local_evidence_limit'],
            'Truncated local evidence cannot yield positive or no-known-binding conclusions');
    } finally {
        $pdo->rollBack();
    }

    foreach ([
        'missing list' => [200, '{}'], 'wrong list type' => [200, '{"total":0,"users":{}}'],
        'string total' => [200, '{"total":"0","users":[]}'], 'negative total' => [200, '{"total":-1,"users":[]}'],
        'short page' => [200, inventoryBody([inventoryRows()[0]], 2)],
        'oversized page' => [200, inventoryBody(inventoryRows())],
        'unknown status' => [200, inventoryBody([['id' => 1, 'username' => 'test-name', 'status' => 'invented']])],
        'bad username' => [200, inventoryBody([['id' => 1, 'username' => 'name/test', 'status' => 'active']])],
        'invalid ID' => [200, inventoryBody([['id' => '01', 'username' => 'test-name', 'status' => 'active']])],
        'oversized data' => [200, '{"total":0,"users":[],"extra":"' . str_repeat('z', 1048576) . '"}'],
        'redirect' => [302, '{}', 0, '/other' . INVENTORY_PAGE],
        'timeout' => [200, inventoryBody([]), 2200000],
    ] as $test => $wire) {
        $fixture->set(['/main' . INVENTORY_PAGE => $wire]);
        $fixture->clearCalls();
        inventorySame(Inventory::page($pdo, 'main'), ['ok' => false, 'reason' => 'provider_unavailable'], $test);
        inventorySame($fixture->calls(), [['GET', '/main' . INVENTORY_PAGE]], $test . ' does not redirect or retry');
    }
    $fixture->set(inventoryRoutes());
    $fixture->clearCalls();
    inventorySame(Rebecca::rebeccaInventoryPage($pdo, 'main', 9976), ['ok' => false, 'reason' => 'invalid_page'], 'Offset rejected before HTTP');
    inventorySame(Rebecca::rebeccaInventoryPage($pdo, 'main', 0, 26), ['ok' => false, 'reason' => 'invalid_page'], 'Limit rejected before HTTP');
    inventorySame(Inventory::page($pdo, 'MAIN'), ['ok' => false, 'reason' => 'panel_unavailable'], 'Case alias of panel code');
    foreach ([
        ['MAIN', 'Duplicated code', $fixture->origin . '/new'],
        ['alias', 'ربکای آزمایشی', $fixture->origin . '/new'],
        ['alias', 'Duplicate URL', $fixture->origin . '/main/'],
    ] as [$code, $name, $origin]) {
        $pdo->prepare("INSERT INTO marzban_panel VALUES (100,?,?, 'rebecca','active',?,'fixture-only')")->execute([$code, $name, $origin]);
        inventorySame(Inventory::page($pdo, 'main'), ['ok' => false, 'reason' => 'panel_unavailable'], 'Duplicate config before HTTP');
        $pdo->exec('DELETE FROM marzban_panel WHERE id=100');
    }
    inventorySame($fixture->calls(), [], 'No provider traffic for rejected input or binding');

    $legacy = array_column(ManualSales::subscriptions($pdo, '', 'recent', 0), 'id');
    inventorySame($legacy, [INVENTORY_LOCAL], 'Only delivered legacy order visible before optional schema');
    $pdo->exec('CREATE TABLE admin_manual_rebecca_adoption (malformed INT)');
    inventorySame(array_column(ManualSales::subscriptions($pdo, '', 'recent', 0), 'id'), $legacy, 'Incompatible metadata cannot expand visibility');
    $pdo->exec('DROP TABLE admin_manual_rebecca_adoption');
    Adoption::install($pdo);
    Adoption::install($pdo);
    $insert = $pdo->prepare("INSERT INTO admin_manual_rebecca_adoption VALUES (?, 'main', ?, 'fixture', 100)");
    $insert->execute([INVENTORY_STAGED, '90']);
    $insert->execute(['1000000000000091', '9999']);
    inventorySame(array_column(ManualSales::subscriptions($pdo, '', 'recent', 0), 'id'), [INVENTORY_STAGED, INVENTORY_LOCAL],
        'Staged stable marker reveals zero-order row only when it matches the local identity');
    inventorySame(ManualSales::subscriptionCount($pdo, ''), 2, 'Count uses same visibility');
    inventorySame(array_column(ManualSales::subscriptions($pdo, '', 'recent', 0, true), 'id'), [INVENTORY_LOCAL],
        'Zero-order marker never creates debt');
    inventorySame((int) ManualSales::subscription($pdo, INVENTORY_STAGED)['orders'], 0, 'Existing detail reads zero-order row');
    inventorySame(ManualSales::listing($pdo, 'all', 0, subscription: INVENTORY_STAGED), [], 'No fabricated order');
    inventorySame(inventorySnapshot($pdo), $source, 'Inventory and marker compatibility left all source table bytes unchanged');

    $pdo->sql = null;
    $reads = [
        'page' => static fn (): array => Inventory::page($pdo, 'main'),
        'exact detail' => static fn (): array => Inventory::account($pdo, 'main', INVENTORY_BIG_ID),
        'local review' => static fn (): array => Inventory::localPage($pdo, 'main', 'invoice'),
    ];
    $times = [];
    for ($i = 0; $i < 25; $i++) {
        foreach ($reads as $label => $read) {
            $start = hrtime(true);
            inventorySame($read()['ok'], true, 'Bounded loopback timing');
            if ($i >= 5) $times[$label][] = (hrtime(true) - $start) / 1000000;
        }
    }
    foreach ($times as $label => $samples) {
        sort($samples);
        printf("%s median=%.3f ms p95=%.3f ms (20 samples)\n", $label, ($samples[9] + $samples[10]) / 2, $samples[18]);
    }
    echo "PLAT-031 native inventory, exact detail, local reconciliation, refusal and marker visibility passed.\n";
} finally {
    $fixture->stop();
}
