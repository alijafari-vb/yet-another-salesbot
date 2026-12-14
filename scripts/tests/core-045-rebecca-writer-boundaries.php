<?php

declare(strict_types=1);

namespace Faoxima\Services\Panels\Drivers {
    // Freeze only the driver's legacy ten-year expiry calculation for the loopback fixtures.
    function time(): int
    {
        return 1797236893;
    }
}

namespace {

use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Api\Management\InvoiceManagement;
use Faoxima\Services\Fulfillment\InventoryProvisioning;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;
use Faoxima\Services\Subscriptions\SubscriptionRelocation;
use Faoxima\Services\TestAccounts\TestAccountPolicy as Trials;

require_once __DIR__ . '/core-044-rebecca-account-claims.php';
require_once dirname(__DIR__, 2) . '/jdf.php';

class_alias(ManagePanel::class, 'ManagePanel');

function sendmessage(...$args): array
{
    return ['ok' => true];
}

function core045Db(string $suffix, string $task = '045'): Core044Db
{
    $dsn = (string) getenv('FAOXIMA_TEST_DSN');
    core043Check(in_array($task, ['045','046'], true)
        && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_' . $task . '_rebecca_' . preg_quote($suffix, '/') . ';charset=utf8mb4\z/', $dsn) === 1,
        'Use the exact isolated CORE-045 loopback database.');
    return new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

function core045Setup(PDO $pdo, string $origin): array
{
    core044Setup($pdo, $origin);
    $pdo->exec("ALTER TABLE marzban_panel ADD on_hold_test VARCHAR(10) DEFAULT '0', ADD Methodextend VARCHAR(80),
        ADD config VARCHAR(16) DEFAULT 'offconfig', ADD sublink VARCHAR(16) DEFAULT 'offsublink'");
    $pdo->exec("UPDATE marzban_panel SET subvip='offsubvip',conecton='offconecton',Methodextend='ریست حجم و زمان'");
    $pdo->exec("ALTER TABLE invoice ADD id_user VARCHAR(40), ADD Status VARCHAR(24), ADD name_product VARCHAR(70),
        ADD price_product VARCHAR(24), ADD time_sell VARCHAR(30), ADD Volume VARCHAR(16), ADD Service_time VARCHAR(16),
        ADD Volume_unit VARCHAR(10) DEFAULT 'GB', ADD discount_amount VARCHAR(20), ADD discount_code VARCHAR(20),
        ADD notifctions TEXT, ADD subscription_token VARCHAR(64), ADD inboundid VARCHAR(64), ADD source_panel_code VARCHAR(64)");
    $pdo->exec("ALTER TABLE service_other MODIFY id INT NOT NULL AUTO_INCREMENT,
        ADD id_user VARCHAR(40), ADD value TEXT, ADD type VARCHAR(50), ADD time VARCHAR(30),
        ADD price VARCHAR(30), ADD status VARCHAR(30), ADD output MEDIUMTEXT");
    $pdo->exec("CREATE TABLE product (code_product VARCHAR(64), name_product VARCHAR(64), Service_time VARCHAR(16),
        Volume_constraint VARCHAR(16), price_product VARCHAR(16)) ENGINE=InnoDB");
    $pdo->exec("INSERT INTO product VALUES ('fixture-plan','Fixture',0,1,1)");
    $pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, Balance BIGINT NOT NULL, agent VARCHAR(5),
        maxbuyagent VARCHAR(20), User_Status VARCHAR(24), status_cron INT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("INSERT INTO user VALUES ('101',100000,'f','0',NULL,0),('102',0,'f','0',NULL,0)");
    $pdo->exec("CREATE TABLE wallet_ledger (id_user VARCHAR(40), direction VARCHAR(10), amount BIGINT, balance_after BIGINT,
        category VARCHAR(40), description TEXT, id_order VARCHAR(40), ref_table VARCHAR(40), ref_id VARCHAR(40))
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $pdo->exec("CREATE TABLE Payment_report (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_order VARCHAR(191),
        id_user VARCHAR(40), id_invoice VARCHAR(200), payment_Status VARCHAR(30)) ENGINE=InnoDB");
    $pdo->exec("CREATE TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_invoice VARCHAR(200), id_user VARCHAR(40),
        username VARCHAR(200), status VARCHAR(24), reason VARCHAR(250)) ENGINE=InnoDB");
    SubscriptionRefunds::ensureSchema($pdo);
    $pdo->exec(Statistics::rx_stats_sales_history_schema());
    $pdo->exec("CREATE TABLE nm_config_stock (assigned_invoice VARCHAR(200)) ENGINE=InnoDB");
    Trials::rx_test_ensure_schema();
    return $pdo->query('SELECT * FROM marzban_panel WHERE id=1')->fetch(PDO::FETCH_ASSOC);
}

function core045Invoice(PDO $pdo, string $invoice): array
{
    return SubscriptionRefunds::invoice($pdo, $invoice) ?? throw new RuntimeException("Fixture invoice $invoice missing.");
}

function core045Seed(PDO $pdo, array $panel, Core041RebeccaFixture $fixture, string $invoice, string $name, int $id,
    string $status = 'active'): array
{
    $fixture->set(core044FixtureRoutes($name, $id));
    $claim = Claims::forPanel($pdo, $panel);
    $out = $claim->createInvoice($invoice, '101', $name, [], core044Payload(), static function (string $initial) use ($pdo, $invoice, $name, $panel): void {
        $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Service_location,Status,name_product,price_product,
            time_sell,Volume,Service_time,discount_amount,notifctions) VALUES (?,'101',?,?,?,'Fixture',1200,?,1,30,0,'{}')")
            ->execute([$invoice, $name, $panel['name_panel'], $initial, time()]);
    });
    core043Check(($out['panel_user_id'] ?? null) === (string) $id, 'Fixture must acquire a confirmed exact claim.');
    $pdo->prepare('UPDATE invoice SET Status=? WHERE id_invoice=?')->execute([$status, $invoice]);
    $fixture->clearCalls();
    return core045Invoice($pdo, $invoice);
}

function core045Api(array $request): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--api', json_encode($request, JSON_THROW_ON_ERROR)],
        [['file', '/dev/null', 'r'], ['pipe', 'w'], ['file', 'php://stderr', 'a']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Cannot start management request.');
    }
    $body = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    core043Check(proc_close($process) === 0, 'Management process failed.');
    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$pdo = core045Db('writer_boundaries');
$provider = new ManagePanel();
if (($argv[1] ?? '') === '--api') {
    $pdo->denyDdl = true;
    $GLOBALS['setting'] = ['panel_curl_timeout' => 5];
    InvoiceManagement::dispatch($pdo, 'POST', json_decode($argv[2], true, flags: JSON_THROW_ON_ERROR), $provider, [], null);
    exit;
}
$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    $location = $panel['name_panel'];
    $fixture->set(['DELETE /api/user/legacy' => [200, '{}']]);
    core043Check(($provider->RemoveUser($location, 'legacy')['status'] ?? '') === 'successful', 'Legacy Rebecca deletion without schema still works.');
    core043Check(count(core043Writes($fixture)) === 1, 'Legacy alias mutation path exercised.');
    $fixture->clearCalls();
    Claims::install($pdo);
    $pdo->denyDdl = true;
    foreach ([
        $provider->createUser($location, 'usertest', 'unclaimed', core044Payload(), true),
        $provider->RemoveUser($location, 'unclaimed'),
        $provider->Modifyuser('unclaimed', $location, ['status' => 'disabled']),
        $provider->Change_status('unclaimed', $location, false),
        $provider->ResetUserDataUsage('unclaimed', $location),
        $provider->Revoke_sub($location, 'unclaimed'),
        $provider->extra_volume('unclaimed', $panel['code_panel'], 1),
        $provider->extra_time('unclaimed', $panel['code_panel'], 1),
        $provider->extend($panel['Methodextend'], 1, 2, 'unclaimed', 'custom_volume', $panel['code_panel']),
    ] as $denial) {
        core043Check(($denial['code'] ?? null) === 'rebecca_claim_unverified' && !empty($denial['no_mutation']), 'Alias-only writer must refuse.');
    }
    core043Check($fixture->calls() === [], 'Denials precede all provider interactions.');

    $trial = ['id' => 0, 'state' => 'reserved'];
    $name = 'fixture-trial';
    $id = 9007199254740993;
    $fixture->set(core044FixtureRoutes($name, $id, ['data_limit' => null, 'expire' => 2112596893]));
    $out = Trials::rx_test_provision(['id' => '101'], $panel, ['time_unlimited' => true, 'volume_unlimited' => true],
        $trial, $name, 'trial-1');
    $row = core045Invoice($pdo, 'trial-1');
    core043Check($out['ok'] && $trial['state'] === 'created' && $row['Status'] === 'active'
        && $row['Volume_unit'] === 'MB' && json_decode($row['user_info'], true)['panel_user_id'] === (string) $id, 'Trial quota state, units and exact provider ID survive projection. ' . json_encode([$out, $row, $fixture->calls()]));
    core043Check(count(core043Writes($fixture)) === 1, 'Trial created once.');
    $fixture->clearCalls();

    $same = $provider->createUser($location, 'usertest', $name, core044Payload() + ['id_invoice' => 'trial-1'], true);
    core043Check(!empty($same['no_mutation']) && $fixture->calls() === [], 'An invoice parameter alone gives no authority to the raw writer.');
    $lease = bin2hex(random_bytes(16));
    $key = ReservationStore::serviceKey('trial-1', '', '');
    core043Check(ReservationStore::lockAcquireExisting($pdo, $key, $lease), 'Competing writer holds the shared lease.');
    core044Denied(fn () => Claims::forPanel($pdo, $panel)->withInvoiceWriter($row, fn () => throw new LogicException('contended callback ran')), 'Contended invoice writer');
    ReservationStore::lockRelease($pdo, $key, $lease);
    core043Check($fixture->calls() === [], 'Lease denial has no provider effects.');

    $stock = InventoryProvisioning::nmStockConvertInvoiceToPanelService($provider, null, null, $pdo, [], '101',
        ['Balance' => 100000], $row, $panel, ['price_product' => 999]);
    $move = SubscriptionRelocation::move($pdo, $provider, $row, ['id' => '101'], $panel,
        ['name_panel' => 'elsewhere', 'url_panel' => 'http://127.0.0.1:9'], [], 999);
    core043Check($stock === false && isset($move['error']) && $fixture->calls() === []
        && (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === 100000, 'Stock conversion and relocation refuse before debit or provider mutation.');

    foreach (['trial-rejected' => [400, '{"detail":"invalid request body"}'], 'trial-uncertain' => [200, '{}']] as $trialName => $reply) {
        $pdo->exec("INSERT INTO test_account_reservation (user_id,code_panel,quota_mode,quota_generation,state)
            VALUES ('101','r1','legacy',1,'reserved')");
        $reservation = ['id' => (int) $pdo->lastInsertId(), 'state' => 'reserved'];
        $fixture->set(['/api/user/' . $trialName => [404, '{"detail":"User not found"}'], 'POST /api/v2/users' => $reply]);
        $fixture->clearCalls();
        $result = Trials::rx_test_provision(['id' => '101'], $panel, ['time_unlimited' => true, 'volume_unlimited' => true],
            $reservation, $trialName, $trialName);
        $definite = $trialName === 'trial-rejected';
        $expectedState = $definite ? 'released' : 'reserved';
        $databaseState = $pdo->query('SELECT state FROM test_account_reservation WHERE id=' . $reservation['id'])->fetchColumn();
        core043Check(!$result['ok'] && $reservation['state'] === $expectedState && $databaseState === $expectedState
            && core045Invoice($pdo, $trialName)['Status'] === ($definite ? 'Unsuccessful' : 'manual_review')
            && count(core043Writes($fixture)) === 1, 'Trial quota releases on typed rejection and stays held on uncertain create.');
    }
    $fixture->clearCalls();

    $mgmt = 'managed-fixture';
    $managedId = 9007199254740995;
    $fixture->set(core044FixtureRoutes($mgmt, $managedId, ['expire' => 2112596893, 'data_limit' => 1073741824]));
    $request = ['actions' => 'invoice_add', 'chat_id' => '101', 'username' => $mgmt, 'code_product' => 'fixture-plan',
        'location_code' => $panel['code_panel']];
    $result = core045Api($request);
    core043Check($result['status'] && count(core043Writes($fixture)) === 1, 'Management create crosses the authenticated exact-ID boundary once.');
    $managed = $pdo->query("SELECT * FROM invoice WHERE username='managed-fixture'")->fetch(PDO::FETCH_ASSOC);
    core043Check($managed['Status'] === 'active' && json_decode($managed['user_info'], true)['panel_user_id'] === (string) $managedId, 'Management invoice activated after claim confirmation.');
    $fixture->clearCalls();

    $existing = 'existing-alias';
    $fixture->set(['/api/user/' . $existing => core044Json(200, ['id' => 8, 'username' => $existing, 'status' => 'active'])]);
    $request['username'] = $existing;
    $result = core045Api($request);
    $record = $pdo->query("SELECT Status,user_info FROM invoice WHERE username='existing-alias'")->fetch(PDO::FETCH_ASSOC);
    core043Check(!$result['status'] && core043Writes($fixture) === [] && $record['Status'] === 'manual_review'
        && $record['user_info'] === null, 'Management cannot adopt an existing account by alias.');

    $fixture->clearCalls();
    $path = '/api/users/by-id/' . $managedId;
    $live = ['id' => $managedId, 'username' => $mgmt, 'status' => 'active', 'expire' => 2112596893,
        'data_limit' => 1073741824, 'used_traffic' => 5];
    $disabled = core044Json(200, array_replace($live, ['status' => 'disabled']));
    $current = core044Json(200, $live);
    $fixture->set([$path => [$current, $current, $disabled], 'PUT ' . $path => $disabled]);
    $result = core045Api(['actions' => 'change_status_config', 'id_invoice' => $managed['id_invoice'], 'desired_status' => 'disabled']);
    $writes = core043Writes($fixture);
    core043Check($result['status'] && count($writes) === 1 && $writes[0][1] === $path
        && core045Invoice($pdo, $managed['id_invoice'])['Status'] === 'disablebyadmin', 'Management status confirms the original ID before local projection.');
    $audit = $pdo->query("SELECT value,status FROM service_other WHERE type='subscription_status' AND username='managed-fixture'")
        ->fetch(PDO::FETCH_ASSOC);
    core043Check(($audit['status'] ?? '') === 'done'
        && (json_decode($audit['value'], true)['identity']['id'] ?? '') === (string) $managedId,
        'Management uses the durable same-ID subscription status journal.');
    $fixture->clearCalls();

    $fixture->set([$path => [$disabled, [404, '{"detail":"User not found"}']], 'DELETE ' . $path => [200, '{}']]);
    $result = core045Api(['actions' => 'remove_service', 'type' => 'one', 'id_invoice' => $managed['id_invoice']]);
    $writes = core043Writes($fixture);
    core043Check($result['status'] && count($writes) === 1 && $writes[0][0] === 'DELETE' && $writes[0][1] === $path
        && core045Invoice($pdo, $managed['id_invoice'])['Status'] === 'removebyadmin', 'Management archive requires typed absence of the provider ID.');

    echo "CORE-045 writer boundaries passed\n";
} finally {
    $fixture->stop();
}
}
