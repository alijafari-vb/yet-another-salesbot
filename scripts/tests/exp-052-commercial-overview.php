<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\AdRedirect;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Payments\Fulfillment\WalletSchema;

const OVERVIEW = '/panel/commercial_overview.php';
const WALLET_REPORT = '/panel/reports.php?tab=wallet_accounting&period=30';

function commercialCheck(bool $value, string $message): void
{
    if (!$value) {
        throw new RuntimeException($message);
    }
}

final class CommercialFixturePdo extends PDO
{
    public array $queries = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $this->queries[] = $query;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$args);
    }

    public function exec(string $statement): int|false
    {
        $this->queries[] = $statement;
        return parent::exec($statement);
    }
}

final class CommercialFixtureAd
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function commercialDb(): CommercialFixturePdo
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    commercialCheck(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]+;)?dbname=faoxima_exp_052_commercial_overview(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn) === 1,
        'Use a new empty EXP-052 loopback fixture schema.');
    return new CommercialFixturePdo($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET time_zone='+00:00'"]);
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    commercialCheck($_SERVER['REMOTE_ADDR'] === '127.0.0.1' && is_file($root . '/.commercial-fixture'), 'Invalid fixture server');
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._/-]+\z~', $path)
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
        case '/panel/ad_api.php':
            header('Content-Type: application/json');
            echo '{"ok":true,"ad":null}';
            break;
        case '/fixture-login':
            require $root . '/src/bootstrap.php';
            Csrf::fx_session_start();
            $name = $_GET['role'] ?? '';
            commercialCheck(in_array($name, ['owner', 'admin', 'support', 'seller'], true), 'Invalid fixture role');
            PanelAccess::authenticate(WebAccess::findByUsername(commercialDb(), 'fixture-' . $name));
            // The common report shell performs legacy schema maintenance. The fresh overview session must not.
            if (isset($_GET['reports'])) {
                $_SESSION['__faoxima_schema_ok'] = true;
            }
            http_response_code(204);
            break;
        case '/fixture-read-trace':
            header('Content-Type: application/json');
            readfile($root . '/trace.json');
            break;
        case OVERVIEW:
            register_shutdown_function(static function () use ($root): void {
                $queries = $GLOBALS['pdo']->queries ?? [];
                $sources = array_map(static fn (string $sql): string => match (true) {
                    preg_match('/\A(?:SET STATEMENT max_statement_time=1 FOR )?SELECT\b/', trim($sql)) !== 1 => 'unexpected_write',
                    str_contains($sql, 'SELECT * FROM admin') => 'identity',
                    str_contains($sql, 'evidence_groups') => 'manual',
                    str_contains($sql, 'information_schema.COLUMNS') => 'wallet_schema',
                    str_contains($sql, 'FROM wallet_ledger') => 'wallet_aggregate',
                    default => 'unexpected',
                }, $queries);
                file_put_contents($root . '/trace.json', json_encode($sources, JSON_THROW_ON_ERROR));
            });
            require $root . $path;
            break;
        case '/panel/reports.php':
        case '/panel/manual_sales_people.php':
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

function commercialSchema(PDO $pdo): void
{
    commercialCheck($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture schema must start empty');
    $engine = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    foreach ([
        'admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
            iplogin TEXT, last_ticket_seen INT)',
        'marzban_panel (type VARCHAR(50))',
        'support_message (id INT, Tracking VARCHAR(30), status VARCHAR(30))',
        'user (id VARCHAR(200) PRIMARY KEY, Balance INT NOT NULL DEFAULT 0)',
        'invoice (id_invoice VARCHAR(200) PRIMARY KEY, time_sell VARCHAR(200), Status VARCHAR(50), name_product VARCHAR(200),
            user_info TEXT, bottype VARCHAR(20))',
    ] as $table) {
        $pdo->exec("CREATE TABLE $table $engine");
    }
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-owner','','synthetic',NULL,0),
        ('102','fixture-admin','administrator','synthetic',NULL,0), ('103','fixture-support','support','synthetic',NULL,0),
        ('104','fixture-seller','seller','synthetic',NULL,0)");
    ManualSales::install($pdo);
    ManualSalesPeople::install($pdo);
    $pdo->exec(WalletSchema::walletDefinition()['table']);
}

function commercialSeed(PDO $pdo): void
{
    $pdo->exec("INSERT INTO admin_manual_person VALUES ('1000000000000000','Synthetic debtor EXP052',UNIX_TIMESTAMP())");
    $pdo->exec("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at)
        VALUES ('1111111111111111','test','Fixture panel','private-fixture-subscription',UNIX_TIMESTAMP())");
    $pdo->exec("INSERT INTO admin_manual_sale
        (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at)
        VALUES ('1111111111111112','1111111111111111','102','test','Fixture panel','private-fixture-subscription',1,30,
                 9007199254740993,0,'delivered',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
               ('1111111111111113','1111111111111111','102','test','Fixture panel','private-fixture-subscription',1,30,
                 17,0,'delivered',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
               ('1111111111111114','1111111111111111','102','test','Fixture panel','private-fixture-subscription',1,30,
                 40,0,'deleted',UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
               ('1111111111111116','1111111111111111','102','test','Fixture panel','private-fixture-subscription',1,30,
                 5000,0,'review',UNIX_TIMESTAMP(),NULL)");
    $pdo->exec("INSERT INTO admin_manual_order_debtor VALUES
        ('1111111111111112','1111111111111111','1000000000000000','102',UNIX_TIMESTAMP()),
        ('1111111111111114','1111111111111111','1000000000000000','102',UNIX_TIMESTAMP()),
        ('1111111111111115','1111111111111111','1000000000000000','102',UNIX_TIMESTAMP())");
    $pdo->exec("INSERT INTO wallet_ledger (id_user,direction,amount,balance_after,category,description,created_at)
        VALUES ('private-fixture-user','credit',9007199254741000,400,'checkout_credit','private-fixture-note',NOW()-INTERVAL 1 HOUR),
               ('private-fixture-user','debit',7,393,'checkout','private-fixture-note',NOW()-INTERVAL 1 HOUR),
               ('private-fixture-user','credit',123,516,'topup_gateway','private-fixture-note',NOW()-INTERVAL 31 DAY),
               ('private-fixture-user','credit',321,837,'topup_gateway','private-fixture-note',NOW()+INTERVAL 15 MINUTE)");
}

function commercialServe(string $root, string $repo): array
{
    commercialCheck(mkdir($root, 0700) && mkdir("$root/panel", 0700) && mkdir("$root/sessions", 0700), 'Cannot stage fixture');
    foreach (['src', 'jdf.php', 'version', 'vendor'] as $entry) {
        commercialCheck(symlink("$repo/$entry", "$root/$entry"), 'Cannot stage fixture dependency');
    }
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) {
        commercialCheck(symlink("$repo/panel/$entry", "$root/panel/$entry"), 'Cannot stage panel assets');
    }
    foreach (['commercial_overview.php', 'reports.php', 'header.php', 'manual_sales_people.php'] as $entry) {
        commercialCheck(copy("$repo/panel/$entry", "$root/panel/$entry"), 'Cannot stage panel routes');
    }
    file_put_contents("$root/config.php", '<?php $pdo = commercialDb(); $adminnumber = "101";
class_alias(CommercialFixtureAd::class, ' . var_export(AdRedirect::class, true) . ');');
    touch("$root/.commercial-fixture");
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    commercialCheck(is_resource($socket), 'Cannot reserve loopback address');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', "session.save_path=$root/sessions", '-d', 'allow_url_fopen=0', '-d',
        'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect',
        '-S', $address, '-t', $root, __FILE__], [0 => ['file', '/dev/null', 'r'], 1 => ['file', "$root/server.log", 'a'],
            2 => ['file', "$root/server.log", 'a']], $pipes);
    commercialCheck(is_resource($server), 'Cannot start loopback fixture');
    return [$server, "http://$address"];
}

function commercialRequest(string $url, string $path, string &$cookie, string $method = 'GET'): array
{
    $body = @file_get_contents($url . $path, false, stream_context_create(['http' => [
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

function commercialStates(string $body, string $manual, string $wallet): void
{
    commercialCheck(str_contains($body, "data-manual-state=\"$manual\"") && str_contains($body, "data-wallet-state=\"$wallet\""),
        "Expected manual $manual and wallet $wallet");
    foreach (['private-fixture-', 'Synthetic debtor EXP052', 'SQLSTATE', 'name="_csrf"', 'download='] as $private) {
        commercialCheck(!str_contains($body, $private), "Unexpected overview content: $private");
    }
}

function commercialTrace(string $url, string &$cookie, array $expected): void
{
    [, $body] = commercialRequest($url, '/fixture-read-trace', $cookie);
    commercialCheck(json_decode($body, true, flags: JSON_THROW_ON_ERROR) === $expected, 'Unexpected route SQL trace');
}

function commercialBrowser(string $url, string $phase): void
{
    $browser = proc_open(['node', __DIR__ . '/exp-052-commercial-overview.cjs', $url, $phase], [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    commercialCheck(is_resource($browser) && proc_close($browser) === 0, "Chromium fixture failed in $phase");
}

$pdo = commercialDb();
commercialSchema($pdo);
$root = sys_get_temp_dir() . '/yasb-exp052-' . bin2hex(random_bytes(6));
$browser = in_array('--browser', $argv, true);
$server = null;
try {
    [$server, $url] = commercialServe($root, $repo);
    $cookie = '';
    for ($i = 0; $i < 50 && commercialRequest($url, '/fixture-ready', $cookie)[0] !== 204; ++$i) {
        usleep(50_000);
    }
    commercialCheck(commercialRequest($url, '/fixture-ready', $cookie)[0] === 204, 'Fixture did not start');
    commercialCheck(commercialRequest($url, OVERVIEW, $cookie)[0] === 303, 'Anonymous overview must go through login');
    commercialTrace($url, $cookie, []);
    foreach (['support', 'seller'] as $role) {
        $cookie = '';
        commercialCheck(commercialRequest($url, "/fixture-login?role=$role", $cookie)[0] === 204, 'Fixture login failed');
        commercialCheck(commercialRequest($url, OVERVIEW, $cookie)[0] === 403, "$role must not see the overview");
        commercialTrace($url, $cookie, ['identity']);
    }
    $cookie = '';
    commercialCheck(commercialRequest($url, '/fixture-login?role=owner', $cookie)[0] === 204, 'Installation owner fixture');
    [$status, $body, $headers] = commercialRequest($url, OVERVIEW, $cookie);
    commercialCheck($status === 200 && in_array('Cache-Control: no-store', $headers, true), 'Private owner response');
    commercialStates($body, 'empty', 'empty');
    $reads = ['identity', 'manual', 'wallet_schema', 'wallet_aggregate'];
    commercialTrace($url, $cookie, $reads);
    [$status, $body] = commercialRequest($url, OVERVIEW, $cookie, 'HEAD');
    commercialCheck($status === 200 && $body === '', 'HEAD contract');
    commercialTrace($url, $cookie, $reads);
    foreach (['POST', 'PUT', 'OPTIONS'] as $method) {
        [$status, $body, $headers] = commercialRequest($url, OVERVIEW, $cookie, $method);
        commercialCheck($status === 405 && $body === '' && in_array('Allow: GET, HEAD', $headers, true), "$method must not enter the route");
        commercialTrace($url, $cookie, []);
    }
    if ($browser) {
        commercialBrowser($url, 'empty');
    }

    commercialSeed($pdo);
    $cookie = '';
    commercialCheck(commercialRequest($url, '/fixture-login?role=admin&reports=1', $cookie)[0] === 204, 'Administrator fixture');
    [$status, $body] = commercialRequest($url, OVERVIEW . '?download=records&tab=unknown', $cookie);
    commercialCheck($status === 200, 'Overview must stay HTML with legacy export parameters');
    commercialStates($body, 'available', 'available');
    foreach (['۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۱٬۰۱۰', '۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۱٬۰۵۰', '۱۷', '۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۱٬۰۰۰', '۹٬۰۰۷٬۱۹۹٬۲۵۴٬۷۴۰٬۹۹۳'] as $amount) {
        commercialCheck(str_contains($body, $amount), "Missing exact displayed amount $amount");
    }
    commercialCheck(str_contains($body, 'href="manual_sales_people.php?review=uncertain"')
        && !str_contains($body, '۵٬۰۰۰'), 'Unknown delivery belongs to review and stays outside recognized balances');
    commercialTrace($url, $cookie, $reads);
    $durations = [];
    for ($i = 0; $i < 20; ++$i) {
        $start = hrtime(true);
        commercialCheck(commercialRequest($url, OVERVIEW, $cookie)[0] === 200, 'Warm GET failed');
        $durations[] = (hrtime(true) - $start) / 1e6;
    }
    sort($durations, SORT_NUMERIC);
    printf("Local 20-GET median %.2f ms; %d HTML bytes; 4 read statements.\n",
        ($durations[9] + $durations[10]) / 2, strlen($body));
    [$status, $report] = commercialRequest($url, WALLET_REPORT, $cookie);
    commercialCheck($status === 200 && str_contains($report, 'href="commercial_overview.php"') && str_contains($report, 'data-wallet-metric="net"'),
        'Reports navigation and existing wallet evidence');
    [$status, $directory] = commercialRequest($url, '/panel/manual_sales_people.php?ledger=retained&status=debtor', $cookie);
    commercialCheck($status === 200 && str_contains($directory, 'Synthetic debtor EXP052'), 'Real debtor detail destination');
    [$status, $missing] = commercialRequest($url, '/panel/manual_sales_people.php?review=missing', $cookie);
    commercialCheck($status === 200 && str_contains($missing, '1111111111111115'), 'Exact missing-source destination');

    $pdo->exec('UPDATE admin_manual_sale SET paid_at=UNIX_TIMESTAMP()');
    [, $body] = commercialRequest($url, OVERVIEW, $cookie);
    commercialStates($body, 'available', 'available');
    commercialCheck(str_contains($body, 'data-metric="retained-outstanding">۰</bdi>'), 'A settled ledger must display zero');
    $pdo->exec('UPDATE admin_manual_sale SET paid_at=NULL');

    $pdo->exec("UPDATE wallet_ledger SET balance_after=NULL WHERE category='checkout'");
    [, $body] = commercialRequest($url, OVERVIEW, $cookie);
    commercialStates($body, 'available', 'partial');
    commercialTrace($url, $cookie, $reads);
    if ($browser) {
        commercialBrowser($url, 'populated');
    }

    $pdo->exec("RENAME TABLE admin_manual_order_debtor TO missing_manual_fixture");
    [, $body] = commercialRequest($url, OVERVIEW, $cookie);
    commercialStates($body, 'unavailable', 'partial');
    commercialCheck(!str_contains($body, 'data-metric="active-outstanding"'), 'Missing manual evidence must suppress amounts');
    commercialTrace($url, $cookie, $reads);
    $pdo->exec("RENAME TABLE missing_manual_fixture TO admin_manual_order_debtor, wallet_ledger TO missing_wallet_fixture");
    [, $body] = commercialRequest($url, OVERVIEW, $cookie);
    commercialStates($body, 'available', 'unavailable');
    commercialCheck(!str_contains($body, 'data-metric="wallet-net"'), 'Missing wallet evidence must suppress amounts');
    commercialTrace($url, $cookie, ['identity', 'manual', 'wallet_schema']);
    if ($browser) {
        commercialBrowser($url, 'unavailable');
    }
    printf("EXP-052 PHP %s / %s: real routes, exact legacy units, independent evidence states, access and SQL read budget passed.\n",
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
