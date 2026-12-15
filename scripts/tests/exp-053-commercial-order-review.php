<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\AdRedirect;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Orders\Checkout\Schema as CheckoutSchema;
use Faoxima\Payments\Fulfillment\Schema as FulfillmentSchema;
use Faoxima\Payments\Fulfillment\WalletSchema;
use Faoxima\Services\Fulfillment\Inventory;

const REVIEW_ROUTE = '/panel/commercial_overview.php';
const MIXED_ROUTE = REVIEW_ROUTE . '?owner=12001&checkout=fixture-mixed&invoice=invoice-mixed';

function reviewAssert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class OrderReviewFixtureDb extends PDO
{
    public int $reads = 0;
    public array $transaction = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->observe($query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $this->observe($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$args);
    }

    public function exec(string $statement): int|false
    {
        $this->observe($statement);
        return parent::exec($statement);
    }

    public function rollBack(): bool
    {
        $this->transaction[] = 'ROLLBACK';
        return parent::rollBack();
    }

    private function observe(string $sql): void
    {
        if (PHP_SAPI !== 'cli-server') {
            return;
        }
        if (in_array($sql, ['SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'START TRANSACTION READ ONLY'], true)) {
            $this->transaction[] = $sql;
            return;
        }
        reviewAssert(preg_match('/\A(?:SET STATEMENT max_statement_time=1 FOR )?(?:SELECT|WITH)\b/', trim($sql)) === 1,
            'Only native reads may reach an overview request');
        ++$this->reads;
    }
}

function reviewDb(): OrderReviewFixtureDb
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    reviewAssert(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=faoxima_exp_053_commercial_order_review(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn) === 1,
        'Use a fresh EXP-053 fixture database on loopback.');
    return new OrderReviewFixtureDb($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone='+00:00'"]);
}

final class OrderReviewAd
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    reviewAssert($_SERVER['REMOTE_ADDR'] === '127.0.0.1' && is_file("$root/.exp053"), 'Invalid fixture server');
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (preg_match('~\A/panel/(?:css|js|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) {
        return false;
    }
    $_SERVER['SCRIPT_NAME'] = $path;
    switch ($path) {
        case '/fixture-ready':
            http_response_code(204);
            break;
        case '/panel/login.php':
            echo 'Synthetic login destination';
            break;
        case '/fixture-login':
            require $root . '/src/bootstrap.php';
            Csrf::fx_session_start();
            $name = $_GET['role'] ?? '';
            reviewAssert(in_array($name, ['owner', 'admin', 'support', 'seller'], true), 'Invalid fixture role');
            PanelAccess::authenticate(WebAccess::findByUsername(reviewDb(), 'fixture-' . $name));
            http_response_code(204);
            break;
        case '/fixture-trace':
            readfile("$root/trace.json");
            break;
        case REVIEW_ROUTE:
            register_shutdown_function(static function () use ($root): void {
                $pdo = $GLOBALS['pdo'] ?? null;
                file_put_contents("$root/trace.json", json_encode([$pdo->reads ?? 0, $pdo->transaction ?? []], JSON_THROW_ON_ERROR));
            });
            require $root . $path;
            break;
        default:
            http_response_code(404);
    }
    return;
}

$repo = dirname(__DIR__, 2);
require $repo . '/src/bootstrap.php';
restore_exception_handler();

function reviewSeed(PDO $pdo): void
{
    reviewAssert($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must start empty');
    $engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    foreach ([
        'admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255), iplogin TEXT)',
        'marzban_panel (type VARCHAR(50))',
        'user (id VARCHAR(200) PRIMARY KEY, Balance INT NOT NULL DEFAULT 0)',
        'invoice (id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(200), Service_location VARCHAR(200), user_info TEXT, bottype VARCHAR(20))',
        'Payment_report (id INT UNSIGNED PRIMARY KEY, id_order VARCHAR(191), id_user VARCHAR(200), id_invoice VARCHAR(500),
            payment_Status VARCHAR(16), price VARCHAR(100), direct_payment_done TINYINT NOT NULL DEFAULT 0)',
    ] as $table) {
        $pdo->exec("CREATE TABLE $table $engine");
    }
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-owner','','synthetic',NULL),
        ('102','fixture-admin','administrator','synthetic',NULL), ('103','fixture-support','support','synthetic',NULL),
        ('104','fixture-seller','seller','synthetic',NULL)");
    ManualSales::install($pdo);
    ManualSalesPeople::install($pdo);
    reviewAssert(Inventory::nmStockEnsureSchema($pdo), 'Synthetic stock schema unavailable');
    $pdo->exec(CheckoutSchema::tableDdl());
    $pdo->exec(FulfillmentSchema::tableDdl());
    $pdo->exec(WalletSchema::walletDefinition()['table']);
    $pdo->exec("INSERT INTO user (id) VALUES ('12001'),('12002')");
    $pdo->exec("INSERT INTO invoice (id_invoice,id_user,Service_location,source_panel_code,user_info) VALUES
        ('invoice-mixed','12001','fixture-panel','fixture','private-fixture-delivery'),
        ('invoice-refund','12001','fixture-panel','fixture','private-fixture-refund'),
        ('invoice-other','12002','fixture-panel','fixture','private-fixture-other')");
    $pdo->exec("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,wallet_amount,external_amount,status,
        payment_order_id,settle_order_id,meta,created_at,updated_at) VALUES
        ('fixture-mixed','12001','getconfigafterpay','mixed-ref',9007199254741993,1000,9007199254740993,'completed',
          'payment-mixed',NULL,'{\"invoice_id\":\"invoice-mixed\",\"invoice_panel\":\"fixture-panel\"}',100,100),
        ('fixture-refund','12001','getconfigafterpay','refund-ref',1300,0,1300,'failed','payment-refund',NULL,
          '{\"invoice_id\":\"invoice-refund\",\"invoice_panel\":\"fixture-panel\"}',100,100),
        ('fixture-other','12002','getconfigafterpay','other-ref',3,3,0,'completed',NULL,'settle-other',
          '{\"invoice_id\":\"invoice-other\",\"invoice_panel\":\"fixture-panel\"}',100,100),
        ('fixture-many','12001','getconfigafterpay','many-ref',21,21,0,'completed',NULL,'settle-many',NULL,100,100)");
    $pdo->exec("INSERT INTO Payment_report VALUES
        (1,'payment-mixed','12001','mixed-ref','paid','9007199254740993.000000',1),
        (2,'payment-refund','12001','refund-ref','paid','1300',1)");
    $pdo->exec("INSERT INTO payment_fulfillment
        (id_order,payment_report_id,operation_type,state,target_state,last_error,created_at,updated_at) VALUES
        ('payment-mixed',1,'getconfigafterpay','completed',NULL,NULL,100,100),
        ('payment-refund',2,'getconfigafterpay','failed','{\"national_stock\":true,\"invoice_id\":\"invoice-refund\"}',
          'national_stock_empty',100,100)");
    $pdo->exec("INSERT INTO nm_config_stock (content, sub_link, status, assigned_invoice, assigned_user, delivered_at)
        VALUES ('private-fixture-delivery','https://fixture.invalid/private-fixture-link','delivered','invoice-mixed','12001',101)");
    $pdo->exec("INSERT INTO nm_config_stock_log (stock_id,id_user,id_invoice,action,payload,created_at)
        VALUES (1,'12001','invoice-mixed','delivered','private-fixture-log',101),(1,'','','released','private-fixture-log',102)");
    $pdo->exec("INSERT INTO wallet_ledger (id_user,direction,amount,balance_after,category,id_order,ref_table,ref_id,description,created_at)
        VALUES ('12001','debit',1000,400,'checkout','payment-mixed','checkout_order','fixture-mixed','private-fixture-note',NOW()-INTERVAL 1 HOUR),
               ('12001','credit',1300,1700,'refund','payment-refund','Payment_report','payment-refund','private-fixture-note',NOW()-INTERVAL 1 HOUR),
               ('12002','debit',7654321,0,'checkout','payment-mixed','checkout_order','fixture-mixed','private-fixture-note',NOW()-INTERVAL 1 HOUR),
               ('12001','debit',7654321,0,'checkout','payment-mixed','other_table','fixture-mixed','private-fixture-note',NOW()-INTERVAL 1 HOUR)");
    $row = $pdo->prepare("INSERT INTO wallet_ledger (id_user,direction,amount,balance_after,category,id_order,ref_table,ref_id,created_at)
        VALUES ('12001','debit',1,?,'checkout','settle-many','checkout_order','fixture-many',NOW()-INTERVAL 1 HOUR)");
    for ($i = 20; $i >= 0; --$i) {
        $row->execute([$i]);
    }
}

function reviewSnapshot(PDO $pdo): string
{
    $rows = [];
    foreach (['checkout_order', 'invoice', 'Payment_report', 'payment_fulfillment', 'wallet_ledger',
        'nm_config_stock', 'nm_config_stock_log', 'admin_manual_sale'] as $table) {
        $rows[] = $pdo->query("SELECT * FROM `$table` ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
    }
    return hash('sha256', serialize($rows));
}

function reviewRequest(string $base, string $path, string &$cookie, string $method = 'GET'): array
{
    $body = @file_get_contents($base . $path, false, stream_context_create(['http' => [
        'method' => $method, 'header' => $cookie === '' ? '' : "Cookie: $cookie\r\n",
        'timeout' => 3, 'ignore_errors' => true, 'follow_location' => 0,
    ]]));
    $headers = function_exists('http_get_last_response_headers') ? http_get_last_response_headers() : ($http_response_header ?? []);
    foreach ($headers ?: [] as $header) {
        if (preg_match('/\ASet-Cookie: (PHPSESSID=[^;]*)/i', $header, $session) === 1) {
            $cookie = $session[1];
        }
    }
    return [(int) substr($headers[0] ?? '', 9, 3), (string) $body, $headers ?: []];
}

function reviewTrace(string $base, string &$cookie): array
{
    [, $body] = reviewRequest($base, '/fixture-trace', $cookie);
    return json_decode($body, true, flags: JSON_THROW_ON_ERROR);
}

function reviewResponse(string $base, string $path, string &$cookie, int $code, string $state, array $expected = []): string
{
    [$status, $body, $headers] = reviewRequest($base, $path, $cookie);
    reviewAssert($status === $code && str_contains($body, 'data-order-review="' . $state . '"')
        && in_array('Cache-Control: no-store', $headers, true), "Unexpected status $status for $state");
    foreach ($expected as $token) {
        reviewAssert(str_contains($body, $token), "Missing reference or evidence: $token");
    }
    foreach (['private-fixture-', 'SQLSTATE', '۷٬۶۵۴٬۳۲۱', 'download=records'] as $token) {
        reviewAssert(!str_contains($body, $token), "Unexpected HTML evidence: $token");
    }
    if ($state !== 'available') {
        reviewAssert(!str_contains($body, 'data-order-commitment') && !str_contains($body, 'data-order-external')
            && !str_contains($body, 'data-order-stock') && !str_contains($body, 'data-order-refund'),
            'Unproven order must have no exact disclosure');
    }
    return $body;
}

$pdo = reviewDb();
reviewSeed($pdo);
$root = sys_get_temp_dir() . '/yasb-exp053-' . bin2hex(random_bytes(6));
$server = null;
try {
    reviewAssert(mkdir($root, 0700) && mkdir("$root/panel", 0700) && mkdir("$root/sessions", 0700), 'Cannot stage fixture');
    foreach (['src', 'jdf.php', 'vendor', 'panel/css', 'panel/js', 'panel/lib', 'panel/fonts'] as $entry) {
        reviewAssert(symlink("$repo/$entry", "$root/$entry"), 'Cannot stage fixture dependencies');
    }
    copy("$repo" . REVIEW_ROUTE, "$root" . REVIEW_ROUTE);
    file_put_contents("$root/config.php", '<?php $pdo=reviewDb(); $adminnumber="101";
class_alias(OrderReviewAd::class, ' . var_export(AdRedirect::class, true) . ');');
    touch("$root/.exp053");
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    reviewAssert(is_resource($socket), 'Cannot reserve loopback address');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', "session.save_path=$root/sessions", '-d', 'allow_url_fopen=0', '-d',
        'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect',
        '-S', $address, '-t', $root, __FILE__], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$root/server.log", 'a'],
            2 => ['file', "$root/server.log", 'a']], $pipes);
    reviewAssert(is_resource($server), 'Cannot start loopback fixture');
    $base = "http://$address";
    $cookie = '';
    for ($i = 0; $i < 50 && reviewRequest($base, '/fixture-ready', $cookie)[0] !== 204; ++$i) {
        usleep(50_000);
    }
    reviewAssert(reviewRequest($base, MIXED_ROUTE, $cookie)[0] === 303 && reviewTrace($base, $cookie) === [0, []], 'Anonymous request gate');
    foreach (['support', 'seller'] as $role) {
        $cookie = '';
        reviewAssert(reviewRequest($base, "/fixture-login?role=$role", $cookie)[0] === 204, 'Synthetic login failed');
        reviewAssert(reviewRequest($base, MIXED_ROUTE, $cookie)[0] === 403 && reviewTrace($base, $cookie) === [1, []], 'Staff must never read order projections');
    }
    $cookie = '';
    reviewAssert(reviewRequest($base, '/fixture-login?role=owner', $cookie)[0] === 204, 'Installation owner login failed');
    reviewResponse($base, REVIEW_ROUTE, $cookie, 200, 'idle', ['data-manual-state="empty"', 'data-wallet-state="available"']);
    reviewAssert(reviewTrace($base, $cookie) === [4, []], 'Idle dashboard keeps its original four reads');
    reviewResponse($base, REVIEW_ROUTE . '?review=order', $cookie, 200, 'select');
    reviewAssert(reviewTrace($base, $cookie) === [4, []], 'Chooser must not enumerate users or orders');

    $cookie = '';
    reviewAssert(reviewRequest($base, '/fixture-login?role=admin', $cookie)[0] === 204, 'Administrator login failed');
    $before = reviewSnapshot($pdo);
    $expect = ['data-order-payment="verified"', '۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۱٬۹۹۳', '۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۰٬۹۹۳٫۰۰۰۰۰۰',
        'data-order-stock="delivered"', 'data-order-debit><bdi dir="ltr">۱٬۰۰۰</bdi>', 'data-order-credit><bdi dir="ltr">۰</bdi>'];
    reviewResponse($base, MIXED_ROUTE, $cookie, 200, 'available', $expect);
    [$readCount, $transaction] = reviewTrace($base, $cookie);
    reviewAssert($readCount > 4 && $readCount <= 15 && $transaction === [
        'SET TRANSACTION ISOLATION LEVEL REPEATABLE READ', 'START TRANSACTION READ ONLY', 'ROLLBACK',
    ], 'Expected a bounded, closed read-only snapshot');
    $samples = [];
    for ($i = 0; $i < 15; ++$i) {
        $start = hrtime(true);
        reviewResponse($base, MIXED_ROUTE, $cookie, 200, 'available', $expect);
        $samples[] = (hrtime(true) - $start) / 1e6;
    }
    sort($samples, SORT_NUMERIC);
    printf("Local 15-GET median %.2f ms; %d SELECTs including overview.\n", $samples[7], $readCount);

    foreach (['owner=12002&checkout=fixture-mixed', 'owner=12001&checkout=fixture-mixed&invoice=invoice-other',
        'owner=12002&invoice=invoice-mixed', 'owner=12001&checkout=FIXTURE-MIXED', 'owner=12001&invoice=INVOICE-MIXED',
        'owner=12001&checkout=fixture-absent'] as $query) {
        reviewResponse($base, REVIEW_ROUTE . '?' . $query, $cookie, 404, 'absent');
    }
    foreach (['owner=12001', 'owner[]=12001&checkout=fixture-mixed', 'owner=12001&invoice=%00invalid', 'invoice=invoice-mixed'] as $query) {
        reviewResponse($base, REVIEW_ROUTE . '?' . $query, $cookie, 400, 'invalid');
        reviewAssert(reviewTrace($base, $cookie) === [4, []], 'Invalid input must not reach models');
    }
    $invoice = reviewResponse($base, REVIEW_ROUTE . '?owner=12001&invoice=invoice-mixed', $cookie, 200, 'available',
        ['data-order-stock="delivered"']);
    reviewAssert(!str_contains($invoice, 'data-order-commitment') && !str_contains($invoice, 'data-order-external'), 'Invoice alone must not infer checkout');
    reviewResponse($base, REVIEW_ROUTE . '?owner=12001&checkout=fixture-refund', $cookie, 200, 'available',
        ['data-order-stock="known_empty"', 'data-order-refund="verified"', 'data-order-refund-amount><bdi dir="ltr">۱٬۳۰۰</bdi>']);
    reviewResponse($base, REVIEW_ROUTE . '?owner=12001&checkout=fixture-many', $cookie, 200, 'available',
        ['data-order-payment="not_applicable"', 'data-order-debit><bdi dir="ltr">۲۰</bdi>', 'user.php?id=12001&amp;profile_view=wallet#activity-history']);
    [$status, $body] = reviewRequest($base, MIXED_ROUTE, $cookie, 'HEAD');
    reviewAssert($status === 200 && $body === '', 'Private HEAD response');
    $write = reviewRequest($base, MIXED_ROUTE, $cookie, 'POST');
    reviewAssert($write[0] === 405 && in_array('Allow: GET, HEAD', $write[2], true) && reviewTrace($base, $cookie) === [0, []], 'POST must not access the database');
    if (in_array('--browser', $argv, true)) {
        $browser = proc_open(['node', __DIR__ . '/exp-053-commercial-order-review.cjs', $base],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
        reviewAssert(is_resource($browser) && proc_close($browser) === 0, 'Chromium fixture failed');
    }
    reviewAssert(reviewSnapshot($pdo) === $before, 'Replayed reads, failures and HTTP methods must preserve all source rows');

    $pdo->exec("UPDATE Payment_report SET price='1300.123456' WHERE id=1");
    reviewResponse($base, MIXED_ROUTE, $cookie, 200, 'available', ['data-order-payment="conflict"', '۱٬۳۰۰٫۱۲۳۴۵۶']);
    $pdo->exec("UPDATE checkout_order SET payment_order_id='payment-mixed' WHERE checkout_id='fixture-many'");
    reviewResponse($base, MIXED_ROUTE, $cookie, 200, 'available', ['data-order-payment="unresolved"']);
    $pdo->exec("UPDATE checkout_order SET id_user='12002' WHERE checkout_id='fixture-mixed'");
    reviewResponse($base, MIXED_ROUTE, $cookie, 404, 'absent');
    $pdo->exec("RENAME TABLE wallet_ledger TO fixture_missing_wallet");
    reviewResponse($base, REVIEW_ROUTE . '?owner=12001&checkout=fixture-refund', $cookie, 200, 'available',
        ['data-order-wallet="unavailable"', 'data-order-refund="unavailable"', 'data-wallet-state="unavailable"']);
    $pdo->exec("RENAME TABLE Payment_report TO fixture_missing_payment");
    reviewResponse($base, REVIEW_ROUTE . '?owner=12001&checkout=fixture-refund', $cookie, 503, 'unavailable',
        ['data-manual-state="empty"']);
    printf("EXP-053 PHP %s / %s: exact owner and order, private read-only snapshot, evidence states and replay passed.\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
} catch (Throwable $failure) {
    if (is_file("$root/server.log")) {
        fwrite(STDERR, file_get_contents("$root/server.log"));
    }
    throw $failure;
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    if (is_dir($root)) {
        $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($root);
    }
}
