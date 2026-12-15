<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSalesPeople;
use Faoxima\Services\Renewal\ReservationRecovery;
use Faoxima\Services\Renewal\WalletRenewal;

const REL046_BUYER = '46000101';
const REL046_PANEL = 'workflow-panel';
const REL046_WALLET_ID = 9007199254740993;
const REL046_MANUAL_ID = 9007199254740994;
const REL046_EXTRA_MANUAL_ID = 9007199254740995;
const REL046_GIB = 1073741824;

final class Rel046Failure extends RuntimeException
{
}

function rel046Check(bool $valid, string $step): void
{
    if (!$valid) {
        throw new Rel046Failure($step);
    }
}

function rel046Boundary(): array
{
    $work = getenv('REL046_PRIVATE_WORK') ?: '';
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    $user = getenv('FAOXIMA_TEST_DB_USER') ?: '';
    $password = getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '';
    rel046Check(realpath($work) === $work && preg_match('~/rel045-[a-f0-9]{12}\z~D', $work) === 1
        && (fileperms($work) & 0777) === 0700 && dirname(__DIR__, 2) === "$work/source"
        && preg_match('/\Amysql:host=127\.0\.0\.1;dbname=(faoxima_rel_(?:045_v1_staging_rehearsal|046_installed_v1_workflow|047_installed_v1_rollback|048_installed_auth_workflow|052_installed_journey_rollback)_[a-f0-9]{10});charset=utf8mb4\z/', $dsn, $match) === 1
        && preg_match('/\Arel045_[a-f0-9]{12}\z/', $user) === 1
        && preg_match('/\A[a-f0-9]{48}\z/', $password) === 1, 'fixture_boundary');
    return [$work, $dsn, $match[1], $user, $password];
}

function rel046Db(): PDO
{
    [, $dsn, $schema, $username, $password] = rel046Boundary();
    $pdo = new PDO($dsn, $username, $password, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5, PDO::ATTR_EMULATE_PREPARES => false,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_STRINGIFY_FETCHES => true,
        PDO::MYSQL_ATTR_LOCAL_INFILE => false, PDO::MYSQL_ATTR_MULTI_STATEMENTS => false,
    ]);
    rel046Check($pdo->query('SELECT DATABASE()')->fetchColumn() === $schema, 'fixture_boundary');
    $pdo->exec("SET SESSION lock_wait_timeout=5, innodb_lock_wait_timeout=5, time_zone='+00:00'");
    return $pdo;
}

function rel046Mysqli(): mysqli
{
    [, , $schema, $username, $password] = rel046Boundary();
    $connect = mysqli_init();
    $connect->options(MYSQLI_OPT_CONNECT_TIMEOUT, 5);
    $connect->options(MYSQLI_OPT_LOCAL_INFILE, false);
    $connect->real_connect('127.0.0.1', $username, $password, $schema);
    $connect->set_charset('utf8mb4');
    $connect->query("SET SESSION lock_wait_timeout=5, innodb_lock_wait_timeout=5, time_zone='+00:00'");
    return $connect;
}

function rel046SnapshotDigest(PDO $pdo, bool $includeAuth = true): string
{
    $rows = [];
    $tables = [
        'user' => 'id', 'invoice' => 'id_invoice', 'invoice_sales_history' => 'id_invoice',
        'wallet_ledger' => 'id', 'checkout_order' => 'checkout_id', 'Payment_report' => 'id',
        'service_other' => 'id', 'sale_ledger' => 'id', 'renewal_operation' => 'op_id', 'renewal_lock' => 'service_key', 'admin_manual_sale' => 'id',
        'admin_manual_subscription' => 'id', 'admin_manual_sale_payment' => 'id',
        'admin_manual_sale_price' => 'sale_id,revision', 'admin_manual_person' => 'id',
        'admin_manual_subscription_person' => 'subscription_id', 'admin_manual_order_debtor' => 'order_id',
        'admin_manual_subscription_rename' => 'id', 'rebecca_account_claim' => 'owner_kind,owner_id',
    ];
    if ($includeAuth) {
        $tables += ['admin' => 'id_admin', 'admin_login_attempt' => 'client_key,window_started', 'miniapp_session' => 'token_hash'];
    }
    foreach ($tables as $table => $order) {
        $rows[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY $order")->fetchAll();
    }
    return hash('sha256', serialize($rows));
}

function rel046Json(int $status, array $data): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode($data, JSON_THROW_ON_ERROR);
}

/** Stateful HTTP contract double. Product drivers make the authenticated requests. */
function rel046Provider(string $work, string $method, string $path): void
{
    if (($_SERVER['HTTP_AUTHORIZATION'] ?? null) !== 'Bearer fixture-only') {
        rel046Json(401, ['detail' => 'Authentication required']);
        return;
    }
    $file = "$work/provider.json";
    $state = json_decode(file_get_contents($file), true, 12, JSON_THROW_ON_ERROR);
    $state['calls'][] = [$method, $path];
    $body = $method === 'GET' ? [] : json_decode(file_get_contents('php://input') ?: '{}', true, 12, JSON_THROW_ON_ERROR);
    $record = null;
    $code = 404;
    $ids = ['workflow-wallet' => REL046_WALLET_ID, 'workflow-manual' => REL046_MANUAL_ID,
        'workflow-manual-extra' => REL046_EXTRA_MANUAL_ID];
    if ($method === 'POST' && $path === '/api/v2/users') {
        $username = $body['username'] ?? '';
        if (!isset($ids[$username]) || ($body['service_id'] ?? null) !== 7
            || !is_int($body['expire'] ?? null) || !is_int($body['data_limit'] ?? null)) {
            $code = 422;
        } elseif (isset($state['accounts'][$username])) {
            $code = 409;
        } else {
            $record = [
                'id' => $ids[$username], 'username' => $username, 'status' => 'active', 'expire' => $body['expire'],
                'data_limit' => $body['data_limit'], 'used_traffic' => 1024, 'lifetime_used_traffic' => 1024,
                'subscription_url' => '/fixture-subscription/' . $username,
            ];
            $state['accounts'][$username] = $record;
            $state['writes'][] = ['create', $record['id'], $record['data_limit'], $record['expire']];
            $code = 201;
        }
    } elseif ($method === 'GET' && preg_match('~\A/api/user/(workflow-(?:wallet|manual|manual-extra))\z~', $path, $match)) {
        $record = $state['accounts'][$match[1]] ?? null;
        $code = $record === null ? 404 : 200;
    } elseif (preg_match('~\A/api/users/by-id/(900719925474099[345])(/reset)?\z~', $path, $match)) {
        $username = array_search((int) $match[1], $ids, true);
        $record = $state['accounts'][$username] ?? null;
        if ($record !== null && $method === 'GET' && !isset($match[2])) {
            $code = !empty($state['hide_interrupted_account']) && $record['id'] === REL046_WALLET_ID ? 503 : 200;
        } elseif ($record !== null && $method === 'PUT' && !isset($match[2])
            && is_int($body['expire'] ?? null) && is_int($body['data_limit'] ?? null)
            && ($body['status'] ?? 'active') === 'active') {
            $record = array_replace($record, array_intersect_key($body, array_flip(['expire', 'data_limit', 'status'])));
            $state['accounts'][$username] = $record;
            $state['writes'][] = ['update', $record['id'], $record['data_limit'], $record['expire']];
            $code = 200;
            if (($state['interrupt_update'] ?? false) === true && $record['id'] === REL046_WALLET_ID) {
                $state['interrupt_update'] = false;
                $state['hide_interrupted_account'] = true;
                $record = []; // The write reached Rebecca, but its acknowledgement was unusable.
            }
        } elseif ($record !== null && $method === 'POST' && ($match[2] ?? '') === '/reset') {
            $record['used_traffic'] = 0;
            $state['accounts'][$username] = $record;
            $state['writes'][] = ['reset', $record['id']];
            $code = 200;
        }
    }
    file_put_contents($file, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX);
    rel046Json($code, $code < 300 ? $record : ['detail' => $code === 404 ? 'User not found' : 'Invalid fixture request']);
}

function rel046Router(): bool
{
    [$work] = rel046Boundary();
    $method = $_SERVER['REQUEST_METHOD'] ?? '';
    $request = $_SERVER['REQUEST_URI'] ?? '';
    $path = str_starts_with($request, '/') ? parse_url($request, PHP_URL_PATH) : null;
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || !is_string($path)) {
        http_response_code(403);
        return true;
    }
    $key = getenv('REL046_HTTP_KEY');
    $trusted = is_string($key) && $key !== '' && hash_equals($key, $_SERVER['HTTP_X_REL046_FIXTURE'] ?? '');
    if ($path === '/ready' && $method === 'GET' && $trusted) {
        rel046Json(200, ['ready' => true]);
        return true;
    }
    if (getenv('REL046_ROLE') === 'provider') {
        rel046Provider($work, $method, $path);
        return true;
    }
    if (!$trusted || !in_array($method, ['GET', 'POST'], true)) {
        http_response_code(403);
        return true;
    }
    // Returning false lets PHP execute the real entry point at global scope with the native request and session.
    if (in_array($path, ['/api/verify.php', '/api/miniapp.php', '/panel/login.php', '/panel/logout.php',
        '/panel/manual_sales.php', '/panel/manual_sales_people.php'], true)) {
        return false;
    }
    http_response_code(404);
    return true;
}

final class Rel046Http
{
    private string $cookie = '';

    public function __construct(private readonly string $origin, private readonly string $key)
    {
    }

    public function request(string $path, ?array $payload = null, bool $json = false, bool $auth = true,
        ?string $bearer = null, ?string $cookie = null, ?string $origin = null): array
    {
        rel046Check(str_starts_with($path, '/') && !str_starts_with($path, '//'), 'fixture_local_route');
        $headers = ['Origin: ' . ($origin ?? $this->origin), 'Connection: close', 'Cookie: ' . ($cookie ?? $this->cookie)];
        if ($bearer !== null) {
            rel046Check(preg_match('/\A[a-f0-9]{64}\z/', $bearer) === 1, 'fixture_bearer_shape');
            $headers[] = 'Authorization: Bearer ' . $bearer;
        }
        if ($auth) {
            $headers[] = 'X-Rel046-Fixture: ' . $this->key;
        }
        if ($payload !== null) {
            $headers[] = 'Content-Type: ' . ($json ? 'application/json' : 'application/x-www-form-urlencoded');
        }
        $context = stream_context_create(['http' => [
            'method' => $payload === null ? 'GET' : 'POST', 'header' => implode("\r\n", $headers),
            'content' => $payload === null ? '' : ($json ? json_encode($payload, JSON_THROW_ON_ERROR) : http_build_query($payload)),
            'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 6,
        ]]);
        $body = @file_get_contents($this->origin . $path, false, $context, 0, 524288);
        $receivedHeaders = function_exists('http_get_last_response_headers')
            ? http_get_last_response_headers() : ($http_response_header ?? []);
        $status = (int) (explode(' ', $receivedHeaders[0] ?? '')[1] ?? 0);
        $location = '';
        foreach ($receivedHeaders ?? [] as $header) {
            if (preg_match('/\ASet-Cookie: ([^;]+)/i', $header, $match)) {
                $this->cookie = $match[1];
            } elseif (str_starts_with(strtolower($header), 'location: ')) {
                $location = substr($header, 10);
            }
        }
        return [$status, $body ?: '', $location];
    }

    public function sessionCookie(): string
    {
        return $this->cookie;
    }

    public function miniApp(string $action, array $fields, ?string $bearer): array
    {
        return $this->request('/api/miniapp.php', ['actions' => $action] + $fields, true, bearer: $bearer);
    }

    public function token(string $path): string
    {
        [$status, $html] = $this->request($path);
        rel046Check($status === 200 && preg_match('/name="_csrf"\s+value="([^"]+)"/', $html, $match) === 1, 'admin_csrf_form');
        return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
    }

    public function post(string $path, array $fields, string $step): array
    {
        [$status, , $location] = $this->request($path, $fields + ['_csrf' => $this->token($path)]);
        rel046Check($status === 303 && preg_match('~\Amanual_sales(?:_people)?\.php(?:\?|\z)~', $location) === 1, $step);
        parse_str(parse_url($location, PHP_URL_QUERY) ?? '', $query);
        return $query;
    }
}

function rel046Serve(string $work, string $role, string $key, array &$processes, ?string $proxy = null, ?string $address = null,
    string $sessionDir = 'sessions'): string
{
    if ($address === null) {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        rel046Check(is_resource($socket), 'fixture_socket');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
    }
    rel046Check(is_string($address) && preg_match('/\A127\.0\.0\.1:[1-9][0-9]{0,4}\z/', $address) === 1, 'fixture_address');
    $env = getenv();
    $env['REL046_ROLE'] = $role;
    $env['REL046_HTTP_KEY'] = $key;
    if ($proxy !== null) {
        // The fixture provider rejects proxy-form URLs and CONNECT. Only its exact loopback origin bypasses it.
        $env['http_proxy'] = $env['https_proxy'] = $env['all_proxy'] = $proxy;
        $env['no_proxy'] = '127.0.0.1';
    }
    $process = proc_open([PHP_BINARY, '-d', "session.save_path=$work/$sessionDir", '-d', 'allow_url_fopen=0',
        '-d', "open_basedir=$work", '-d', 'auto_prepend_file=', '-d', 'auto_append_file=', '-d',
        'disable_functions=exec,shell_exec,system,passthru,popen,proc_open,fsockopen,pfsockopen,stream_socket_client,socket_connect',
        '-S', $address, '-t', "$work/source", __FILE__], [
        0 => ['file', '/dev/null', 'r'], 1 => ['file', "$work/$role.log", 'a'], 2 => ['file', "$work/$role.log", 'a'],
    ], $pipes, "$work/source", $env);
    rel046Check(is_resource($process), 'fixture_http_process');
    $processes[] = $process;
    $origin = "http://$address";
    $http = new Rel046Http($origin, $key);
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if ($http->request('/ready')[0] === 200) {
            return $origin;
        }
        usleep(40_000);
    }
    throw new Rel046Failure('fixture_http_readiness');
}

function rel046Seed(PDO $pdo, string $origin, array $passwords): void
{
    rel046Check($pdo->query('SELECT COUNT(*) FROM channels')->fetchColumn() === '0'
        && empty($pdo->query('SELECT Channel_Report FROM setting')->fetchColumn()), 'auth_offline_settings');
    $pdo->exec("INSERT INTO user (id, username, Balance, agent, User_Status, affiliates, maxbuyagent)
        VALUES ('" . REL046_BUYER . "','workflow-buyer',20000,'f','Active','0','0')");
    $pdo->exec("INSERT INTO user (id, username, Balance, agent, User_Status, affiliates, maxbuyagent)
        VALUES ('" . REL048_FOREIGN_USER . "','workflow-foreign',20000,'f','Active','0','0')");
    $admin = $pdo->prepare("INSERT INTO admin (id_admin,username,rule,password,password_hash) VALUES (?,?,?,'',?)");
    $admin->execute(['46000102', 'workflow-admin', 'administrator', password_hash($passwords['admin'], PASSWORD_DEFAULT)]);
    $admin->execute(['46000103', 'workflow-support', 'support', password_hash($passwords['support'], PASSWORD_DEFAULT)]);
    $pdo->prepare("INSERT INTO marzban_panel
        (id,code_panel,name_panel,type,url_panel,api_key,rebecca_service_id,status,agent,MethodUsername,Methodextend,
         status_extend,conecton,subvip,config,sublink,limit_panel,on_hold_test)
        VALUES (46000104,'workflow-panel','Fixture Workflow','rebecca',?,'fixture-only','7','active','all','نام کاربری دلخواه',
            'ریست حجم و زمان','on_extend','offconecton','offsubvip','offconfig','onsublink','unlimited','0')")->execute([$origin]);
    $pdo->exec("INSERT INTO product (code_product,name_product,price_product,Volume_constraint,Service_time,Location,agent,one_buy_status,hide_panel)
        VALUES ('workflow-buy','Fixture Buy','1200','2','30','Fixture Workflow','all','0',''),
               ('workflow-renew','Fixture Renew','900','1','15','Fixture Workflow','all','0','')");
}

function rel046Workflow(string $work, bool $journey): array
{
    $pdo = rel046Db();
    $grants = $pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN);
    rel046Check(count($grants) === 2 && count(preg_grep('/\AGRANT SELECT, INSERT, UPDATE, DELETE ON /', $grants)) === 1
        && count(preg_grep('/\AGRANT USAGE ON \*\.\* TO /', $grants)) === 1, 'fixture_dml_only');
    rel046Check(count($pdo->query('SHOW FULL TABLES')->fetchAll()) === 94, 'missing_installed_profile');
    $source = "$work/source";
    require_once "$source/src/bootstrap.php";
    $config = "$source/config.php";
    $original = file_get_contents($config);
    rel046Check(is_string($original), 'fixture_config');
    require_once __DIR__ . '/rel-048-installed-auth-workflow.php';
    $bot = rel048Bot();
    $passwords = ['admin' => bin2hex(random_bytes(24)), 'support' => bin2hex(random_bytes(24))];
    $setup = rel048Config($bot);
    $key = bin2hex(random_bytes(24));
    $processes = [];
    try {
        rel046Check(mkdir("$work/sessions", 0700) && chmod($config, 0600) && file_put_contents($config, $setup) === strlen($setup)
            && file_put_contents("$work/provider.json", '{"accounts":{},"calls":[],"writes":[]}') !== false, 'fixture_stage');
        $provider = rel046Serve($work, 'provider', $key, $processes);
        rel046Seed($pdo, $provider, $passwords);
        $origin = rel046Serve($work, 'app', $key, $processes, $provider);
        $http = new Rel046Http($origin, $key);
        rel046Check($http->request('/api/miniapp.php', [], true, false)[0] === 403
            && (new Rel046Http($provider, $key))->request('/api/user/workflow-wallet')[0] === 401, 'fixture_auth_negative');

        $authStarted = hrtime(true);
        $beforeSessions = rel048Effects($pdo, $work);
        [$bearer, $foreign, $expired] = rel048MiniAppSessions($http, $pdo, $bot);
        rel046Check(rel048Effects($pdo, $work) === $beforeSessions, 'auth_session_financial_effects');
        $authNanos = hrtime(true) - $authStarted;

        $balance = static fn (): string => $pdo->query("SELECT Balance FROM user WHERE id='" . REL046_BUYER . "'")->fetchColumn();
        rel046Check($balance() === '20000', 'wallet_initial_balance');
        $started = time();
        $purchase = ['country_id' => REL046_PANEL, 'service_id' => 'workflow-buy', 'custom_username' => 'workflow-wallet',
            'operation_id' => 'workflow-purchase-001'];
        $beforeAuthFailure = rel048Effects($pdo, $work);
        foreach ([null, rel048Flip($bearer), $expired] as $rejected) {
            rel046Check($http->miniApp('purchase', $purchase, $rejected)[0] === 401, 'auth_bearer_denial');
        }
        rel046Check(rel048Effects($pdo, $work) === $beforeAuthFailure, 'auth_bearer_effects');
        [$status, $body] = $http->miniApp('purchase', $purchase, $bearer);
        $invoice = $pdo->query("SELECT id_invoice, username, Status, price_product, Volume, Service_time, user_info
            FROM invoice WHERE id_user='" . REL046_BUYER . "'")->fetchAll();
        $purchaseResponse = json_decode($body, true);
        rel046Check($status === 200 && ($purchaseResponse['status'] ?? false)
            && ($purchaseResponse['service']['panel_user_id'] ?? null) === (string) REL046_WALLET_ID, 'purchase_response_' . $status);
        rel046Check(count($invoice) === 1 && $invoice[0]['username'] === 'workflow-wallet' && $invoice[0]['Status'] === 'active'
            && $invoice[0]['price_product'] === '1200' && $balance() === '18800', 'purchase_projection');
        $invoiceId = $invoice[0]['id_invoice'];
        $history = $pdo->query("SELECT price_product, settled_at FROM invoice_sales_history WHERE id_user='" . REL046_BUYER . "'")->fetchAll();
        rel046Check(count($history) === 1 && $history[0]['price_product'] === '1200' && (int) $history[0]['settled_at'] > 0, 'purchase_settlement');
        $beforeReplay = rel048Effects($pdo, $work);
        [$replayStatus, $replayBody] = $http->miniApp('purchase', $purchase, $bearer);
        rel046Check($replayStatus === 409 && (json_decode($replayBody, true)['obj']['operation_id'] ?? null) === $invoiceId
            && rel048Effects($pdo, $work) === $beforeReplay, 'purchase_replay');

        $renew = ['username' => 'workflow-wallet', 'order_id' => $invoiceId, 'product_code' => 'workflow-renew',
            'operation_id' => 'workflow-renew-001'];
        $beforeForeign = rel048Effects($pdo, $work);
        rel046Check($http->miniApp('service_renew_confirm', $renew, $foreign)[0] === 404
            && rel048Effects($pdo, $work) === $beforeForeign, 'auth_foreign_owner');
        [$status, $body] = $http->miniApp('service_renew_confirm', $renew, $bearer);
        $renewal = json_decode($body, true);
        rel046Check($status === 200 && ($renewal['status'] ?? false) && ($renewal['obj']['state'] ?? null) === 'applied',
            'renew_response_' . $status);
        $renewed = $pdo->query("SELECT id_invoice,Status,name_product,price_product
            FROM invoice WHERE id_user='" . REL046_BUYER . "'")->fetchAll();
        $renewalSale = $pdo->query("SELECT id_invoice,amount FROM sale_ledger
            WHERE kind='renewal' AND id_user='" . REL046_BUYER . "'")->fetchAll();
        rel046Check($renewed === [['id_invoice' => $invoiceId, 'Status' => 'active', 'name_product' => 'Fixture Renew',
            'price_product' => '1200']] && $renewalSale === [['id_invoice' => $invoiceId, 'amount' => '900']]
            && $balance() === '17900', 'renew_projection');
        $beforeReplay = rel048Effects($pdo, $work);
        rel046Check($http->miniApp('service_renew_confirm', $renew, $bearer)[0] === 409
            && rel048Effects($pdo, $work) === $beforeReplay, 'renew_replay');

        $sale = '/panel/manual_sales.php?tab=sale';
        $people = '/panel/manual_sales_people.php';
        $draft = ['_action' => 'prepare', 'panel' => REL046_PANEL, 'username' => 'workflow-manual',
            'volume' => '4', 'days' => '10', 'price' => '34000', 'paid' => 'no'];
        $authStarted = hrtime(true);
        $http = rel048AdminSession($origin, $key, $pdo, $work, $passwords, $sale, $people, $draft);
        $authNanos += hrtime(true) - $authStarted;
        $preview = $http->post($sale, $draft, 'manual_prepare');
        rel046Check(preg_match('/\A[a-f0-9]{24}\z/', $preview['preview'] ?? '') === 1, 'manual_preview');
        $placed = $http->post($sale . '&preview=' . $preview['preview'], ['_action' => 'submit'], 'manual_submit');
        $order = $placed['from_order'] ?? '';
        $subscription = $placed['subscription'] ?? '';
        rel046Check($placed['delivery'] === '1' && preg_match('/\A[a-f0-9]{16}\z/', $order) === 1
            && preg_match('/\A[a-f0-9]{16}\z/', $subscription) === 1, 'manual_delivery');
        $manual = $pdo->query("SELECT subscription_id,state,amount,paid_at FROM admin_manual_sale WHERE id='$order'")->fetch();
        rel046Check($manual === ['subscription_id' => $subscription, 'state' => 'delivered', 'amount' => '34000', 'paid_at' => null],
            'manual_unpaid_projection');

        $peopleIds = [];
        foreach (['Fixture owner', 'Fixture debtor'] as $name) {
            $peopleIds[] = rel046Person($http, $people, ['kind' => 'create', 'name' => $name])['person'] ?? '';
        }
        [$owner, $debtor] = $peopleIds;
        rel046Check($owner !== $debtor && preg_match('/\A[a-f0-9]{16}\z/', $owner) === 1
            && preg_match('/\A[a-f0-9]{16}\z/', $debtor) === 1, 'people_created');
        rel046Person($http, "$people?assign=subscription&subscription=$subscription", ['kind' => 'subscription', 'person' => $owner]);
        rel046Person($http, "$people?assign=debtor&subscription=$subscription&order=$order", ['kind' => 'debtor', 'person' => $debtor]);
        rel046Check($pdo->query("SELECT person_id FROM admin_manual_subscription_person WHERE subscription_id='$subscription'")->fetchColumn() === $owner
            && $pdo->query("SELECT person_id FROM admin_manual_order_debtor WHERE order_id='$order' AND subscription_id='$subscription'")->fetchColumn() === $debtor,
            'people_projection');

        $beforePayment = ManualSalesPeople::dossier($pdo, $debtor, $subscription)['active'];
        rel046Check($beforePayment === ['orders' => 1, 'booked' => '34000', 'paid' => '0', 'outstanding' => '34000'],
            'manual_debt_before_payment');
        $paymentPath = "/panel/manual_sales.php?order=$order";
        $payment = ['_action' => 'payment', 'state' => 'paid', 'revision' => '0', 'reason' => 'Fixture receipt'];
        $http->post($paymentPath, $payment, 'manual_payment');
        $beforeReplay = rel048Effects($pdo, $work);
        [$replayStatus, $replayBody] = $http->request($paymentPath, $payment + ['_csrf' => $http->token($paymentPath)]);
        rel046Check($replayStatus === 200 && str_contains($replayBody, 'سفارش تغییر کرده است')
            && rel048Effects($pdo, $work) === $beforeReplay, 'manual_payment_replay');
        $receipts = $pdo->query("SELECT action,amount,revision FROM admin_manual_sale_payment WHERE sale_id='$order'")->fetchAll();
        $afterPayment = ManualSalesPeople::dossier($pdo, $debtor, $subscription)['active'];
        rel046Check($receipts === [['action' => 'received', 'amount' => '34000', 'revision' => '1']]
            && (int) $pdo->query("SELECT paid_at FROM admin_manual_sale WHERE id='$order'")->fetchColumn() > 0
            && $afterPayment === ['orders' => 1, 'booked' => '34000', 'paid' => '34000', 'outstanding' => '0']
            && ManualSalesPeople::dossier($pdo, $owner, $subscription)['active']['orders'] === 0, 'manual_receipt_projection');

        $debits = $pdo->query("SELECT direction,amount,balance_after FROM wallet_ledger WHERE id_user='" . REL046_BUYER . "' ORDER BY id")->fetchAll();
        rel046Check($debits === [
            ['direction' => 'debit', 'amount' => '1200', 'balance_after' => '18800'],
            ['direction' => 'debit', 'amount' => '900', 'balance_after' => '17900'],
        ] && $balance() === '17900', 'wallet_ledger_projection');
        $claims = $pdo->prepare("SELECT owner_kind,provider_id,state FROM rebecca_account_claim
            WHERE (owner_kind='invoice' AND owner_id=?) OR (owner_kind='manual' AND owner_id=?) ORDER BY owner_kind");
        $claims->execute([$invoiceId, $subscription]);
        rel046Check($claims->fetchAll() === [
            ['owner_kind' => 'invoice', 'provider_id' => (string) REL046_WALLET_ID, 'state' => 'confirmed'],
            ['owner_kind' => 'manual', 'provider_id' => (string) REL046_MANUAL_ID, 'state' => 'confirmed'],
        ] && $pdo->query("SELECT provider_id FROM admin_manual_subscription WHERE id='$subscription'")->fetchColumn() === (string) REL046_MANUAL_ID,
            'rebecca_claim_projection');
        $state = json_decode(file_get_contents("$work/provider.json"), true, 12, JSON_THROW_ON_ERROR);
        $writes = array_map(static fn (array $write): array => array_slice($write, 0, 3), $state['writes']);
        rel046Check($writes === [
            ['create', REL046_WALLET_ID, 2 * REL046_GIB],
            ['reset', REL046_WALLET_ID],
            ['update', REL046_WALLET_ID, REL046_GIB],
            ['create', REL046_MANUAL_ID, 4 * REL046_GIB],
        ] && $state['accounts']['workflow-wallet']['used_traffic'] === 0
            && $state['accounts']['workflow-wallet']['lifetime_used_traffic'] === 1024, 'provider_effects');
        foreach ([0 => 30, 2 => 15, 3 => 10] as $write => $days) {
            $expiry = $state['writes'][$write][3];
            rel046Check($expiry >= $started + $days * 86400 && $expiry <= time() + $days * 86400, 'provider_expiry');
        }
        $journeyEvidence = [];
        if ($journey) {
            require_once __DIR__ . '/rel-052-installed-journey-rollback.php';
            $journeyEvidence['journey'] = rel052Populate($http, $pdo, $work, $subscription, $owner);
        }
        rel048Logout($http, $pdo, $work, $paymentPath, $payment);
        if ($journey) {
            rel048SaveJourneySessions($http, $work, $passwords, $bearer, $foreign, $expired);
        }
        return ['status' => 'observed', 'paths' => ['wallet_purchase', 'wallet_renewal', 'manual_sale', 'person_assignment', 'manual_settlement'],
            'table_count' => 94, 'wallet_balances' => ['20000', '18800', '17900'], 'wallet_debits' => ['1200', '900'],
            'purchase_settlement' => '1200', 'manual_receipt' => '34000',
            'manual_outstanding' => [$beforePayment['outstanding'], $afterPayment['outstanding']], 'owner_debtor_distinct' => true,
            'provider_ids' => [(string) REL046_WALLET_ID, (string) REL046_MANUAL_ID],
            'provider_writes' => ['create' => 2, 'reset' => 1, 'update' => 1],
            'row_digest' => rel046SnapshotDigest($pdo),
            'authentication' => ['entrypoints' => ['/api/verify.php', '/api/miniapp.php', '/panel/login.php', '/panel/logout.php'],
                'init_data' => 'verified', 'bearer' => 'hashed_session_lookup', 'admin_session' => 'rotated_and_revoked',
                'denials' => ['tampered_init_data', 'expired_init_data', 'foreign_bot', 'missing_bearer', 'tampered_bearer',
                    'expired_bearer', 'foreign_owner', 'anonymous_admin', 'bad_password', 'login_csrf', 'old_session',
                    'wrong_role', 'invalid_csrf', 'cross_session_csrf', 'foreign_origin', 'logged_out'],
                'replays' => ['purchase', 'renewal', 'manual_receipt'], 'no_denied_effects' => true,
                'auth_ms' => round($authNanos / 1e6, 1)]] + $journeyEvidence;
    } finally {
        foreach (array_reverse($processes) as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }
        rel046Check(file_put_contents($config, $original) === strlen($original), 'fixture_config_restore');
    }
}

function rel046Person(Rel046Http $http, string $path, array $fields): array
{
    $preview = $http->post($path, ['_action' => 'preview'] + $fields, 'person_preview');
    rel046Check(preg_match('/\A[a-f0-9]{48}\z/', $preview['preview'] ?? '') === 1, 'person_preview_token');
    return $http->post('/panel/manual_sales_people.php?preview=' . $preview['preview'],
        ['_action' => 'confirm', 'intent' => $preview['preview']], 'person_confirm');
}

function rel046RollbackOperation(PDO $pdo): array
{
    $operations = $pdo->query("SELECT * FROM service_other WHERE id_user='" . REL046_BUYER . "'
        AND type='wallet_renewal' AND status='pending'")->fetchAll();
    rel046Check(count($operations) === 1, 'rollback_pending_wallet_operation');
    $intent = json_decode($operations[0]['value'], true, 12, JSON_THROW_ON_ERROR);
    rel046Check(($intent['wallet_state'] ?? null) === 'uncertain'
        && ($intent['_rebecca']['id'] ?? null) === (string) REL046_WALLET_ID, 'rollback_pending_identity');
    $query = $pdo->prepare("SELECT * FROM renewal_operation WHERE BINARY ref=? AND BINARY id_invoice=? AND state='uncertain'");
    $query->execute([$intent['operation_id'], $intent['invoice_id']]);
    $journal = $query->fetchAll();
    rel046Check(count($journal) === 1, 'rollback_pending_journal');
    return [$operations[0], $journal[0]];
}

function rel046RollbackBalance(PDO $pdo): array
{
    $balance = $pdo->query("SELECT Balance FROM user WHERE id='" . REL046_BUYER . "'")->fetchColumn();
    $ledger = $pdo->query("SELECT direction,amount,balance_after FROM wallet_ledger WHERE id_user='" . REL046_BUYER . "' ORDER BY id")->fetchAll();
    rel046Check($balance === '17200' && array_column($ledger, 'direction') === ['debit', 'debit', 'debit']
        && array_column($ledger, 'amount') === ['1200', '900', '700']
        && array_column($ledger, 'balance_after') === ['18800', '17900', '17200'], 'rollback_exact_balance');
    return [$balance, $ledger];
}

function rel046RollbackStage(string $mode): array
{
    global $pdo, $connect, $adminnumber;
    [$work, , $schema] = rel046Boundary();
    $journey = str_starts_with($schema, 'faoxima_rel_052_installed_journey_rollback_');
    rel046Check($journey || str_starts_with($schema, 'faoxima_rel_047_installed_v1_rollback_'), 'fixture_boundary');
    $pdo = rel046Db();
    $origin = $pdo->query("SELECT url_panel FROM marzban_panel WHERE id=46000104 AND code_panel='" . REL046_PANEL . "'")->fetchColumn();
    rel046Check(is_string($origin) && preg_match('~\Ahttp://(127\.0\.0\.1:[1-9][0-9]{0,4})\z~', $origin, $address) === 1, 'rollback_provider_origin');
    $source = $mode === '--resume-prior' ? "$work/prior" : "$work/source";
    $config = "$source/config.php";
    $original = file_get_contents($config);
    rel046Check(is_string($original) && hash('sha256', $original) === '6793240cc90a38636aeaaab84007640d2a3cea80a40ae6d89dc9d26e6d787994', 'fixture_config');
    require_once __DIR__ . '/rel-048-installed-auth-workflow.php';
    $bot = rel048Bot();
    $setup = rel048Config($bot);
    $key = bin2hex(random_bytes(24));
    $processes = [];
    $wire = "$work/provider.json";
    try {
        rel046Check(chmod($config, 0600) && file_put_contents($config, $setup) === strlen($setup), 'fixture_stage');
        if (in_array($mode, ['--verify-restored-journey', '--verify-resumed-acceptance'], true)) {
            $afterResume = $mode === '--verify-resumed-acceptance';
            $sessions = $afterResume ? 'resumed-sessions' : 'restored-sessions';
            rel046Check($journey && mkdir("$work/$sessions", 0700), 'rollback_journey_session_boundary');
            $app = rel046Serve($work, 'app', $key, $processes, $origin, sessionDir: $sessions);
            return ['state' => 'restored'] + rel048VerifyJourneySessions($app, $key, $pdo, $work, $afterResume);
        }
        $state = json_decode(file_get_contents($wire), true, 12, JSON_THROW_ON_ERROR);
        rel046Serve($work, 'provider', $key, $processes, null, $address[1]);
        if ($mode === '--prepare-rollback') {
            $pdo->exec("INSERT INTO product (code_product,name_product,price_product,Volume_constraint,Service_time,Location,agent,one_buy_status,hide_panel)
                VALUES ('workflow-rollback','Fixture Pending Renew','700','3','21','Fixture Workflow','all','0','')");
            $id = $pdo->query("SELECT id_invoice FROM invoice WHERE id_user='" . REL046_BUYER . "'")->fetchColumn();
            $state['interrupt_update'] = true;
            rel046Check(file_put_contents($wire, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) !== false, 'rollback_provider_fault');
            $app = new Rel046Http(rel046Serve($work, 'app', $key, $processes, $origin), $key);
            $bearer = $journey ? rel048JourneySessions($work)['bearer'] : rel048Issue($app, $pdo, $bot, REL046_BUYER);
            [$status, $body] = $app->miniApp('service_renew_confirm', ['username' => 'workflow-wallet', 'order_id' => $id,
                'product_code' => 'workflow-rollback', 'operation_id' => 'workflow-rollback-renew-001'], $bearer);
            rel046Check($status === 200 && (json_decode($body, true)['obj']['state'] ?? null) === 'pending_verification',
                'rollback_pending_response_' . $status);
            rel046RollbackOperation($pdo);
            rel046RollbackBalance($pdo);
            $after = json_decode(file_get_contents($wire), true, 12, JSON_THROW_ON_ERROR);
            $writes = $after['writes'];
            $priorWrites = $journey ? 7 : 4;
            rel046Check(count($state['writes']) === $priorWrites && count($writes) === $priorWrites + 1
                && array_slice($writes, 0, $priorWrites) === $state['writes'] && array_slice($writes[$priorWrites], 0, 3)
                === ['update', REL046_WALLET_ID, 3 * REL046_GIB] && $after['interrupt_update'] === false, 'rollback_single_uncertain_write');
            return ['state' => 'prepared', 'authenticated_entrypoint' => '/api/miniapp.php'];
        }

        [$wallet, $journal] = rel046RollbackOperation($pdo);
        rel046Check(($state['hide_interrupted_account'] ?? false) === true, 'rollback_interrupted_readback');
        $state['hide_interrupted_account'] = false;
        rel046Check(file_put_contents($wire, json_encode($state, JSON_THROW_ON_ERROR), LOCK_EX) !== false, 'rollback_provider_reconnect');
        $balances = rel046RollbackBalance($pdo);
        foreach (['http_proxy', 'https_proxy', 'all_proxy'] as $name) {
            putenv("$name=$origin");
        }
        putenv('no_proxy=127.0.0.1');
        require "$source/panels.php";
        $now = max(time(), (int) $journal['next_attempt_at']);
        rel046Check($now <= time() + 3600, 'rollback_retry_window');
        $result = ReservationRecovery::renewalOpsReconcile($pdo, new ManagePanel(), $now);
        rel046Check(count($result) === 1 && ($result[0]['outcome'] ?? null) === 'verified'
            && ($result[0]['op_id'] ?? null) === $journal['op_id'] && WalletRenewal::recover($pdo, $wallet), 'rollback_recovery');
        $completed = $pdo->prepare('SELECT * FROM service_other WHERE id=?');
        $completed->execute([$wallet['id']]);
        $row = $completed->fetch();
        $proof = json_decode($row['value'], true, 12, JSON_THROW_ON_ERROR);
        rel046Check($row['status'] === 'done' && ($proof['wallet_state'] ?? null) === 'applied'
            && ($proof['_rebecca']['id'] ?? null) === (string) REL046_WALLET_ID && !WalletRenewal::recover($pdo, $row)
            && rel046RollbackBalance($pdo) === $balances, 'rollback_replay_effects');
        $after = json_decode(file_get_contents($wire), true, 12, JSON_THROW_ON_ERROR);
        $reads = array_slice($after['calls'], count($state['calls']));
        $identity = ['GET', '/api/users/by-id/' . REL046_WALLET_ID];
        rel046Check(count($reads) > 0 && $reads === array_fill(0, count($reads), $identity)
            && $after['writes'] === $state['writes'], 'rollback_exact_provider_readback');
        $evidence = ['state' => 'resumed', 'provider_id' => (string) REL046_WALLET_ID, 'new_debits' => 0, 'new_provider_writes' => 0];
        if ($journey) {
            require_once __DIR__ . '/rel-052-installed-journey-rollback.php';
            $query = $pdo->prepare("SELECT * FROM renewal_operation WHERE BINARY op_id=? AND state='verified'");
            $query->execute([$journal['op_id']]);
            $applied = $query->fetch();
            rel046Check(is_array($applied) && rel052JournalIdentity($row, $applied) === rel052JournalIdentity($wallet, $journal),
                'rollback_journey_journal_identity');
            $evidence['journal_sha256'] = rel052JournalIdentity($row, $applied);
        }
        return $evidence;
    } finally {
        foreach (array_reverse($processes) as $process) {
            proc_terminate($process, 9);
            proc_close($process);
        }
        rel046Check(file_put_contents($config, $original) === strlen($original), 'fixture_config_restore');
    }
}

if (PHP_SAPI === 'cli-server') {
    return rel046Router();
}
if (PHP_SAPI !== 'cli' || realpath($argv[0] ?? '') !== __FILE__) {
    return;
}

try {
    if (count($argv) === 2 && in_array($argv[1], ['--prepare-rollback', '--resume-candidate', '--resume-prior',
        '--verify-restored-journey', '--verify-resumed-acceptance'], true)) {
        echo json_encode(rel046RollbackStage($argv[1]), JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    if (count($argv) === 2 && in_array($argv[1], ['--workflow', '--journey-workflow'], true)) {
        [$work, , $schema] = rel046Boundary();
        $journey = $argv[1] === '--journey-workflow';
        rel046Check($journey === str_starts_with($schema, 'faoxima_rel_052_installed_journey_rollback_'), 'fixture_boundary');
        echo json_encode(rel046Workflow($work, $journey), JSON_THROW_ON_ERROR), PHP_EOL;
        exit(0);
    }
    require_once __DIR__ . '/../v1-staging-rehearsal.php';
    rel046Check(count($argv) === 1 && getenv('FAOXIMA_TEST_DSN') === rehearsalDsn(V1_WORKFLOW_ANCHOR), 'fixture_anchor');
    $root = dirname(__DIR__, 2);
    $env = rehearsalEnv(sys_get_temp_dir());
    $head = rehearsalProcess(['/usr/bin/git', 'rev-parse', 'HEAD'], $root, $env, 10);
    $env += ['FAOXIMA_TEST_DSN' => getenv('FAOXIMA_TEST_DSN'), 'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER'),
        'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD')];
    $run = rehearsalProcess([PHP_BINARY, "$root/scripts/v1-staging-rehearsal.php", '--execute', '--installed-only',
        '--schema=' . V1_WORKFLOW_ANCHOR, '--candidate=' . trim($head['stdout'])], $root, $env, 110);
    echo $run['stdout'];
    $report = json_decode($run['stdout'], true, 20);
    rel046Check($run['exit'] === 1 && ($report['status'] ?? null) === 'incomplete'
        && ($report['checks']['installed_workflow']['state'] ?? null) === 'passed'
        && ($report['installed_workflow']['upgrade_parity'] ?? false)
        && ($report['cleanup'] ?? null) === ['status' => 'complete', 'databases_removed' => 1, 'accounts_removed' => 2],
        'installed_rehearsal');
    exit(0);
} catch (Throwable $failure) {
    echo json_encode(['status' => 'failed', 'code' => $failure instanceof Rel046Failure
        ? $failure->getMessage() : 'fixture_runtime_error'], JSON_THROW_ON_ERROR), PHP_EOL;
    exit(1);
}
