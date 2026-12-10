<?php

declare(strict_types=1);

use Faoxima\Api\Handlers\ConfigFileHandler;
use Faoxima\Api\Runtime\Auth;
use Faoxima\Api\Runtime\Input;
use Faoxima\Api\Runtime\MiniApp;
use Faoxima\Services\Renewal\ReservationStore;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

// The API bootstrap normally loads this formatter from botapi.php.
function normalizeConfigFilename(string $filename, string $prefix = '', bool $wireguard = false): string
{
    return $filename;
}

// Renewal metadata is unrelated to selection. Keep the fixture schema temporary.
final class FixtureReservationOrders
{
    public static function reservationSummaryForService(PDO $pdo, string $username, string $panel, string $order): ?array
    {
        return null;
    }
}
class_alias(FixtureReservationOrders::class, Faoxima\Services\Renewal\ReservationOrders::class);

// ServiceHandler uses this legacy provider facade. Real dispatch, auth,
// invoice ownership, output construction and downloads remain in the test.
final class ManagePanel
{
    public static array $calls = [];

    public function DataUser(string $panel, string $username, string $clientType, string $order): array
    {
        self::$calls[] = [$panel, $username, $clientType, $order];
        if (!$GLOBALS['plat008ProviderExpected']) {
            return [];
        }
        $data = ['username' => $username, 'status' => 'active', 'data_limit' => 1000, 'used_traffic' => 100];
        if ($panel === 'fixture-files') {
            return $data + ['manual_items' => [
                ['name' => 'first', 'file_ext' => 'conf', 'content' => 'fixture file zero'],
                ['name' => 'second', 'file_ext' => 'conf', 'content' => 'fixture file one'],
            ]];
        }
        if ($panel === 'fixture-mixed') {
            return $data + [
                'single_config_file' => ['filename' => 'mixed.conf', 'value' => 'fixture mixed file'],
                'links' => ['wireguard://fixture-unused@fixture.test:51820', 'wireguard://fixture-zero@fixture.test:51820',
                    'wireguard://fixture-one@fixture.test:51820'],
            ];
        }
        if (in_array($clientType, ['xray', 'sing_box'], true)) {
            return $data + ['client_type' => $clientType, 'links' => [
                '{"outbounds":[{"tag":"fixture-zero"}]}',
                '{"outbounds":[{"tag":"fixture-one"}]}',
            ]];
        }
        if ($clientType === 'clash_meta') {
            return $data + ['client_type' => $clientType, 'links' => ["proxies:\n  - name: fixture-clash\n"]];
        }
        return $data + ['links' => [
            'wireguard://fixture-zero@fixture.test:51820#first',
            'wireguard://fixture-one@fixture.test:51820#second',
        ]];
    }
}

$cases = [
    'negative index' => [['i' => '-1'], 400, null, 'Invalid download index'],
    'index array' => [['i' => ['0']], 400, null, 'Invalid download index'],
    'empty index' => [['i' => ''], 400, null, 'Invalid download index'],
    'null index' => [['i' => null], 400, null, 'Invalid download index'],
    'boolean index' => [['i' => true], 400, null, 'Invalid download index'],
    'decimal index' => [['i' => '1.0'], 400, null, 'Invalid download index'],
    'signed index' => [['i' => '+1'], 400, null, 'Invalid download index'],
    'numeric prefix' => [['i' => '1junk'], 400, null, 'Invalid download index'],
    'overflow index' => [['i' => substr_replace((string) PHP_INT_MAX, '8', -1)], 400, null, 'Invalid download index'],
    'long overflow index' => [['i' => str_repeat('9', 90)], 400, null, 'Invalid download index'],
    'unknown download type' => [['download_type' => 'other'], 400, null, 'Invalid download type'],
    'nullable download type' => [['download_type' => null], 400, null, 'Invalid download type'],
    'array download type' => [['download_type' => ['file']], 400, null, 'Invalid download type'],
    'unknown client type' => [['client_type' => 'other'], 400, null, 'Invalid client type'],
    'array client type' => [['client_type' => ['xray']], 400, null, 'Invalid client type'],
    'foreign order' => [['username' => 'foreign', 'order_id' => 'order-foreign', 'i' => '0'], 404, null],
    'unauthenticated' => [[], 401, null],
    'omitted selectors' => [[], 200, 'links', 'fixture file zero'],
    'file index' => [['i' => '1', 'download_type' => 'file'], 200, 'links', 'fixture file one'],
    'explicit zero and empty legacy type' => [['i' => '0', 'download_type' => ''], 200, 'links', 'fixture file zero'],
    'legacy type with index' => [['i' => '01'], 200, 'links', 'fixture file one'],
    'index out of range' => [['i' => '2'], 404, 'links'],
    'maximum index' => [['i' => (string) PHP_INT_MAX, 'download_type' => 'file'], 404, 'links'],
    'legacy mixed file priority' => [['username' => 'mixed', 'order_id' => 'order-mixed'], 200, 'links', 'fixture mixed file'],
    'mixed selection cannot fall through to config' => [['username' => 'mixed', 'order_id' => 'order-mixed', 'i' => '1'], 404, 'links'],
    'wireguard through signed grant' => [['username' => 'configs', 'order_id' => 'order-configs', 'i' => '1', 'download_type' => 'config'], 200, 'links',
        "[Interface]\nPrivateKey = fixture-one\n\n[Peer]\nEndpoint = fixture.test:51820\n"],
    'xray client document' => [['username' => 'configs', 'order_id' => 'order-configs', 'i' => '1', 'client_type' => 'xray', 'download_type' => 'config'], 200, 'xray',
        '{"outbounds":[{"tag":"fixture-one"}]}'],
    'xray unavailable index' => [['username' => 'configs', 'order_id' => 'order-configs', 'i' => '2', 'client_type' => 'xray'], 404, 'xray'],
    'sing box client document' => [['username' => 'configs', 'order_id' => 'order-configs', 'client_type' => 'SING_BOX'], 200, 'sing_box',
        '{"outbounds":[{"tag":"fixture-zero"}]}'],
    'clash client document' => [['username' => 'configs', 'order_id' => 'order-configs', 'client_type' => 'clash_meta'], 200, 'clash_meta',
        "proxies:\n  - name: fixture-clash\n"],
];

if (!isset($argv[1])) {
    foreach ($cases as $name => $case) {
        [$selection, $status, $providerType] = $case;
        $process = proc_open([PHP_BINARY, __FILE__, $name], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException("Could not run $name");
        }
        $body = stream_get_contents($pipes[1]);
        $diagnostic = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        $trace = json_decode($diagnostic, true);
        $expectedCalls = [];
        if ($providerType !== null) {
            $username = $selection['username'] ?? 'files';
            $expectedCalls[] = ['fixture-' . $username, $username, $providerType, 'order-' . $username];
        }
        if ($exit !== 0 || $trace !== ['status' => $status, 'provider' => $expectedCalls]) {
            $failure = $exit !== 0 ? $body : '';
            throw new RuntimeException("$name failed (exit $exit). Trace: $diagnostic $failure");
        }
        if ($status === 200) {
            if ($body !== $case[3]) {
                throw new RuntimeException("$name selected the wrong content");
            }
        } else {
            $response = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
            if ($response['status'] !== false || (isset($case[3]) && $response['msg'] !== $case[3])) {
                throw new RuntimeException("$name returned the wrong API error");
            }
        }
    }
    echo "PLAT-008 config selection endpoint passed " . count($cases) . " scenarios.\n";
    exit;
}

$scenario = $argv[1];
[$selection, , $providerType] = $cases[$scenario];
$GLOBALS['plat008ProviderExpected'] = $providerType !== null;
$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MariaDB/MySQL database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

$pdo->exec("CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(10), config_file_custom_status VARCHAR(10))");
$pdo->exec("INSERT INTO setting VALUES ('off', 'off')");
$pdo->exec("CREATE TEMPORARY TABLE admin (id_admin VARCHAR(40))");
$pdo->exec("CREATE TEMPORARY TABLE channels (link VARCHAR(100))");
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40), User_Status VARCHAR(30)) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO user VALUES ('10', 'Active'), ('20', 'Active')");
$pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', Auth::sessionTableDefinition()));
$pdo->exec("CREATE TEMPORARY TABLE invoice (
    id_invoice VARCHAR(40) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(40), Service_location VARCHAR(40),
    Status VARCHAR(40), name_product VARCHAR(40), user_info TEXT, Service_time INT
)");
$pdo->exec("INSERT INTO invoice VALUES ('order-files', '10', 'files', 'fixture-files', 'active', 'test', '', 30),
    ('order-configs', '10', 'configs', 'fixture-configs', 'active', 'test', '', 30),
    ('order-mixed', '10', 'mixed', 'fixture-mixed', 'active', 'test', '', 30),
    ('order-foreign', '20', 'foreign', 'fixture-configs', 'active', 'test', '', 30)");
$pdo->exec("CREATE TEMPORARY TABLE marzban_panel (
    name_panel VARCHAR(40), type VARCHAR(40), config VARCHAR(40), status VARCHAR(40), shop_features TEXT
)");
$features = '{"configbtn":1,"timeextra":0,"extravolume":0,"disorder":0,"changeservice":0,"refund":0}';
$panel = $pdo->prepare("INSERT INTO marzban_panel VALUES (?, ?, 'onconfig', 'active', ?)");
$panel->execute(['fixture-files', 'Manualsale', $features]);
$panel->execute(['fixture-configs', 'pasarguard', $features]);
$panel->execute(['fixture-mixed', 'x-ui_single', $features]);
$pdo->exec("CREATE TEMPORARY TABLE product (id INT, code_product VARCHAR(40), name_product VARCHAR(40))");
$pdo->exec("CREATE TEMPORARY TABLE service_other (id INT, username VARCHAR(40), value TEXT, output TEXT,
    time VARCHAR(40), id_user VARCHAR(40), type VARCHAR(40), status VARCHAR(40))");
$pdo->exec("CREATE TEMPORARY TABLE renewal_operation (op_id VARCHAR(40), id_invoice VARCHAR(40), username VARCHAR(40),
    updated_at INT, source VARCHAR(40), ref VARCHAR(40), state VARCHAR(40))");
$pdo->exec("CREATE TEMPORARY TABLE Payment_report (id_order VARCHAR(40), id_invoice VARCHAR(40), id_user VARCHAR(40))");
$pdo->exec(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', ReservationStore::queuedTableDdl()));

$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = $selection + ['actions' => 'config_file', 'username' => 'files', 'order_id' => 'order-files'];
if ($scenario === 'wireguard through signed grant') {
    $GLOBALS['APIKEY'] = '123456789:' . str_repeat('Ab1_-', 7);
    $_GET['dl_token'] = ConfigFileHandler::signDownloadToken(10);
} elseif ($scenario !== 'unauthenticated') {
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . Auth::issueToken(10);
}
http_response_code(200);
register_shutdown_function(static function (): void {
    fwrite(STDERR, json_encode(['status' => http_response_code(), 'provider' => ManagePanel::$calls], JSON_THROW_ON_ERROR));
});
MiniApp::dispatch(Input::payload(), [MiniApp::class, 'rx_miniapp_user']);
