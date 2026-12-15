<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Services\Renewal\ReservationStore;

const MANUAL_KNOWN = '1111111111111111';
const MANUAL_UNKNOWN = '2222222222222222';
const MANUAL_REVIEW = '3333333333333333';
const MANUAL_FREE = '4444444444444444';
const MANUAL_PROVIDER = '9223372036854775999';

final class WorkspaceFixtureDb extends PDO
{
    public array $sql = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->record($query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->record($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->record($statement);
        return parent::exec($statement);
    }

    private function record(string $sql): void
    {
        $this->sql[] = $sql;
        $fault = $_SERVER['HTTP_X_MANUAL_FIXTURE_FAULT'] ?? '';
        if (($fault === 'history' && str_contains($sql, 'ORDER BY revision DESC'))
            || ($fault === 'list' && str_contains($sql, 'ORDER BY') && str_contains($sql, 'FROM admin_manual_subscription x'))
            || ($fault === 'write' && str_starts_with($sql, 'UPDATE admin_manual_sale SET paid_at='))) {
            throw new PDOException('synthetic unavailable query');
        }
    }
}

final class WorkspaceFixtureProvider
{
    public function DataUser(string $panel, string $username): array
    {
        $this->assertPanel($panel);
        $GLOBALS['fixtureProviderCalls'][] = ['read', $username];
        if (($_SERVER['HTTP_X_MANUAL_FIXTURE_FAULT'] ?? '') === 'delivery' && $username === 'known-fixture') {
            return ['status' => 'Unsuccessful', 'msg' => 'Synthetic unavailable panel', 'http_code' => 503];
        }
        return $this->accounts()[$username] ?? ['status' => 'Unsuccessful', 'msg' => 'User not found', 'http_code' => 404];
    }

    public function createUser(string $panel, string $plan, string $username, array $options, bool $rename): array
    {
        $this->assertPanel($panel);
        workspaceCheck($plan === 'customvolume' && $options['manual_management'] === true && !$rename, 'Unexpected sale provider call');
        $GLOBALS['fixtureProviderCalls'][] = ['create', $username];
        $accounts = $this->accounts();
        $accounts[$username] = [
            'status' => 'active', 'username' => $username, 'panel_user_id' => '8346180348305058155',
            'data_limit' => $options['data_limit'], 'used_traffic' => 0, 'expire' => $options['expire'],
            'subscription_url' => 'https://manual-fixture.invalid/' . $username,
        ];
        $this->save($accounts);
        return ['status' => 'successful'] + $accounts[$username];
    }

    public function applyRenewalPlan(array $panel, array $user, array $invoice, array $product, array $plan, array $options): array
    {
        $this->assertPanel($panel['name_panel']);
        $username = $user['username'];
        workspaceCheck($options['source'] === 'manual_management' && $plan['reset_usage'] === true, 'Unexpected renewal provider call');
        $GLOBALS['fixtureProviderCalls'][] = ['renew', $username];
        $accounts = $this->accounts();
        $accounts[$username] = array_replace($accounts[$username], [
            'data_limit' => $plan['data_limit'], 'expire' => $plan['expire'], 'used_traffic' => 0,
        ]);
        $this->save($accounts);
        return ['rx_renewal' => ['verified' => true]];
    }

    public function RemoveUser(string $panel, string $username): array
    {
        $this->assertPanel($panel);
        $GLOBALS['fixtureProviderCalls'][] = ['remove', $username];
        $accounts = $this->accounts();
        unset($accounts[$username]);
        $this->save($accounts);
        return ['status' => 'successful'];
    }

    private function assertPanel(string $panel): void
    {
        workspaceCheck($panel === 'موقعیت آزمایشی', 'Unexpected panel');
    }

    private function accounts(): array
    {
        return json_decode(file_get_contents($_SERVER['DOCUMENT_ROOT'] . '/fixture-accounts.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    private function save(array $accounts): void
    {
        file_put_contents($_SERVER['DOCUMENT_ROOT'] . '/fixture-accounts.json', json_encode($accounts, JSON_THROW_ON_ERROR));
    }
}

function workspaceCheck(bool $valid, string $message): void
{
    if (!$valid) {
        throw new RuntimeException($message);
    }
}

function workspaceDb(): WorkspaceFixtureDb
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    workspaceCheck(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=\d+;)?dbname=faoxima_(?:exp_041_manual_sales_workspace|plat_033_person_order_workflow)(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn) === 1,
        'Use an isolated, empty loopback manual sales or PLAT-033 fixture database');
    return new WorkspaceFixtureDb($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    workspaceCheck($_SERVER['REMOTE_ADDR'] === '127.0.0.1' && is_file($root . '/fixture-accounts.json'), 'Invalid fixture server');
    if (preg_match('~\A/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) {
        return false;
    }
    $_SERVER['SCRIPT_NAME'] = $path;
    switch ($path) {
        case '/panel/fixture-login.php':
            require $root . '/src/bootstrap.php';
            require $root . '/config.php';
            Csrf::fx_session_start();
            $role = $_GET['role'] ?? '';
            workspaceCheck(in_array($role, ['owner', 'admin', 'support', 'seller'], true), 'Unexpected fixture role');
            PanelAccess::authenticate(WebAccess::findByUsername($pdo, 'fixture-' . $role));
            $_SESSION['__faoxima_schema_ok'] = true;
            http_response_code(204);
            break;
        case '/panel/manual_sales.php':
        case '/panel/manual_sales_people.php':
            $GLOBALS['fixtureProviderCalls'] = [];
            $started = hrtime(true);
            register_shutdown_function(static function () use ($root, $started): void {
                $sql = $GLOBALS['pdo']->sql ?? [];
                $identityReads = array_filter($sql, static fn (string $query): bool => str_contains($query, 'AS debtor_state'));
                $sql = array_values(array_diff_key($sql, $identityReads));
                $schemaWrites = array_filter($sql, static fn (string $query): bool => preg_match('/\A(?:CREATE|ALTER|DROP)\b/i', trim($query)) === 1);
                file_put_contents($root . '/fixture-last.json', json_encode([
                    'sql' => array_map('sha1', $sql),
                    'reads' => count(array_filter($sql, static fn (string $query): bool => str_starts_with($query, 'SELECT '))),
                    'identityReads' => count($identityReads), 'schemaWrites' => count($schemaWrites),
                    'provider' => $GLOBALS['fixtureProviderCalls'], 'milliseconds' => (hrtime(true) - $started) / 1e6,
                ], JSON_THROW_ON_ERROR));
            });
            require $root . $path;
            break;
        case '/fixture-last.json':
            header('Content-Type: application/json');
            readfile($root . '/fixture-last.json');
            break;
        case '/fixture-ready':
        case '/panel/login.php':
            http_response_code(204);
            break;
        case '/panel/ad_api.php':
            header('Content-Type: application/json');
            echo '{"ok":true,"ad":null}';
            break;
        default:
            http_response_code(404);
    }
    return;
}

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function workspaceSeed(PDO $pdo): array
{
    workspaceCheck($pdo->query('SHOW TABLES')->fetchAll() === [], 'Fixture database must be empty');
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) $charset");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-owner','administrator','synthetic',NULL,0,0),
        ('102','fixture-admin','administrator','synthetic',NULL,0,0), ('103','fixture-support','support','synthetic',NULL,0,0),
        ('104','fixture-seller','seller','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, username VARCHAR(70), Service_location VARCHAR(70),
        id_user VARCHAR(40), time_sell VARCHAR(30), name_product VARCHAR(70), Status VARCHAR(20), bottype VARCHAR(20),
        user_info TEXT, ip_limit VARCHAR(20)) $charset");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30)) $charset");
    $pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, code_panel VARCHAR(20), name_panel VARCHAR(70), type VARCHAR(20),
        limit_panel VARCHAR(20), position INT, status VARCHAR(16), shop_features TEXT, conecton VARCHAR(20)) $charset");
    $pdo->exec("INSERT INTO marzban_panel VALUES (1,'w1','موقعیت آزمایشی','marzban','unlimited',1,'active',NULL,NULL)");
    $pdo->exec("INSERT INTO invoice (id_invoice, username, Service_location, id_user, time_sell, name_product, Status, bottype)
        VALUES ('old-fixture-ledger','old-fixture','موقعیت آزمایشی','171','1721380000','fixture','active','normal')");
    ManualSales::install($pdo);
    workspaceCheck(ReservationStore::ensureSchema($pdo), 'Renewal fixture setup failed');
    $accounts = [];
    $now = time();
    $sub = $pdo->prepare("INSERT INTO admin_manual_subscription
        (id,panel_code,panel_name,username,provider_id,source_invoice,link,link_hash,snapshot,created_at)
        VALUES (?,'w1','موقعیت آزمایشی',?,?,?,?,?,?,?)");
    $order = $pdo->prepare("INSERT INTO admin_manual_sale
        (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at,paid_at,paid_requested)
        VALUES (?,?,'101','w1','موقعیت آزمایشی',?,5,30,?,2,?,?,?,?,?)");
    foreach ([
        [MANUAL_KNOWN, 'known-fixture', MANUAL_PROVIDER, null, 'delivered', 120000, false],
        [MANUAL_UNKNOWN, 'old-fixture', null, 'old-fixture-ledger', 'delivered', 7000, true],
        [MANUAL_REVIEW, 'review-fixture', null, null, 'review', 500000, true],
        [MANUAL_FREE, 'free-fixture', '8446180348305058155', null, 'delivered', 0, true],
    ] as [$id, $name, $providerId, $invoice, $state, $amount, $paid]) {
        $link = 'https://manual-fixture.invalid/' . $name;
        $snapshot = ['data_limit' => 5 * RX_PF_GIB, 'used_traffic' => RX_PF_GIB, 'expire' => $now + 86400 * 12];
        $sub->execute([$id, $name, $providerId, $invoice, $link, ManualSales::linkHash($link),
            $id === MANUAL_REVIEW ? null : json_encode($snapshot + ['observed_at' => $now], JSON_THROW_ON_ERROR), $now]);
        $order->execute([$id, $id, $name, $amount, $state, $now, $state === 'delivered' ? $now : null,
            $paid && $state === 'delivered' ? $now : null, (int) $paid]);
        if ($id !== MANUAL_REVIEW) {
            $accounts[$name] = $snapshot + ['status' => 'active', 'username' => $name, 'panel_user_id' => $providerId, 'subscription_url' => $link];
        }
    }
    // Same username on two distinct local records. The browser has to keep the selected record, even on a retry.
    $sub->execute(['5555555555555555', 'known-fixture', null, null, null, null, null, $now]);
    $order->execute(['5555555555555555', '5555555555555555', 'known-fixture', 0, 'delivered', $now, $now, $now, 1]);
    ManualSales::changePayment($pdo, MANUAL_KNOWN, '101', 0, true, 'سند آزمایشی <img>');
    ManualSales::changePayment($pdo, MANUAL_KNOWN, '101', 1, false, 'ابطال آزمایشی');
    return $accounts;
}

function workspaceServe(string $root, string $source, array $accounts): array
{
    workspaceCheck(mkdir($root, 0700) && mkdir($root . '/panel', 0700) && mkdir($root . '/sessions', 0700), 'Could not stage fixture');
    foreach (['src', 'jdf.php', 'version'] as $entry) {
        workspaceCheck(symlink($source . '/' . $entry, $root . '/' . $entry), 'Cannot stage ' . $entry);
    }
    workspaceCheck(symlink(dirname(__DIR__, 2) . '/vendor', $root . '/vendor'), 'Cannot stage Composer dependencies');
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) {
        workspaceCheck(symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry), 'Cannot stage panel/' . $entry);
    }
    foreach (['manual_sales.php', 'manual_sales_people.php', 'header.php'] as $entry) {
        workspaceCheck(copy($source . '/panel/' . $entry, $root . '/panel/' . $entry), 'Cannot stage panel/' . $entry);
    }
    file_put_contents($root . '/config.php', "<?php\n\$pdo = workspaceDb();\n\$adminnumber = '101';\n");
    file_put_contents($root . '/panels.php', "<?php\nclass_alias(WorkspaceFixtureProvider::class, 'ManagePanel');\n");
    file_put_contents($root . '/fixture-accounts.json', json_encode($accounts, JSON_THROW_ON_ERROR));
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    workspaceCheck(is_resource($probe), 'Could not reserve loopback port');
    $address = stream_socket_get_name($probe, false);
    fclose($probe);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-d', 'allow_url_fopen=0', '-d',
        'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect',
        '-S', $address, '-t', $root, __FILE__], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'],
            2 => ['file', $root . '/server.log', 'a']], $pipes);
    workspaceCheck(is_resource($server), 'Could not start fixture server');
    $url = 'http://' . $address;
    for ($i = 0; $i < 60; $i++) {
        $response = @file_get_contents($url . '/fixture-ready');
        if ($response !== false) {
            return [$server, $url];
        }
        usleep(50_000);
    }
    proc_terminate($server);
    proc_close($server);
    throw new RuntimeException(file_get_contents($root . '/server.log'));
}

function workspaceRequest(string $origin, string $path, string &$cookie, ?array $post = null, string $fault = ''): array
{
    $headers = ['Cookie: ' . $cookie, 'Origin: ' . $origin];
    if ($post !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    }
    if ($fault !== '') {
        $headers[] = 'X-Manual-Fixture-Fault: ' . $fault;
    }
    $context = stream_context_create(['http' => ['method' => $post === null ? 'GET' : 'POST',
        'header' => $headers, 'content' => http_build_query($post ?? []), 'follow_location' => 0, 'ignore_errors' => true, 'timeout' => 8]]);
    $body = file_get_contents($origin . $path, false, $context);
    workspaceCheck(is_string($body), 'No HTTP response for ' . $path);
    $status = (int) explode(' ', $http_response_header[0])[1];
    $location = '';
    foreach ($http_response_header as $header) {
        if (str_starts_with($header, 'Set-Cookie: ')) {
            $cookie = explode(';', substr($header, 12))[0];
        }
        if (str_starts_with($header, 'Location: ')) {
            $location = substr($header, 10);
        }
    }
    return [$status, $body, $location];
}

function workspaceNative(string $url, PDO $pdo): void
{
    $path = '/panel/manual_sales.php';
    $cookie = '';
    workspaceCheck(workspaceRequest($url, $path, $cookie)[0] === 303, 'Anonymous must be redirected');
    foreach (['owner' => 200, 'admin' => 200, 'seller' => 403, 'support' => 403] as $role => $expected) {
        $cookie = '';
        workspaceRequest($url, '/panel/fixture-login.php?role=' . $role, $cookie);
        workspaceCheck(workspaceRequest($url, $path, $cookie)[0] === $expected, 'Wrong access for ' . $role);
        workspaceCheck(workspaceRequest($url, $path, $cookie, ['_action' => 'lookup', 'q' => 'fixture'])[0] === 403,
            'POST without CSRF must fail for ' . $role);
    }
    $cookie = '';
    workspaceRequest($url, '/panel/fixture-login.php?role=admin', $cookie);
    [$status, $body] = workspaceRequest($url, $path . '?order=' . MANUAL_KNOWN, $cookie);
    workspaceCheck($status === 200 && str_contains($body, MANUAL_PROVIDER) && str_contains($body, '&lt;img&gt;'), 'Known ID or escaped financial note missing');
    workspaceCheck(str_contains($body, 'پرداخت‌نشده') && str_contains($body, 'تحویل تأییدشده'), 'Financial and operation states must be distinct');
    workspaceCheck(str_contains($body, 'شواهد دفتر اشخاص در دسترس نیست') && !str_contains($body, 'assign=debtor'),
        'The optional person ledger cannot remove existing order controls or offer unready assignment');
    preg_match('/name="_csrf" value="([^"]+)"/', $body, $csrf);
    workspaceCheck(isset($csrf[1]), 'Missing CSRF field');
    [$status, $body] = workspaceRequest($url, $path . '?order=' . MANUAL_KNOWN . '&events=1', $cookie, fault: 'history');
    workspaceCheck($status === 200 && str_contains($body, 'سوابق مالی در دسترس نیست') && !str_contains($body, 'سابقه‌ای ثبت نشده است'), 'History error shown as an empty result');
    [$status, $body] = workspaceRequest($url, $path . '?order=' . MANUAL_KNOWN, $cookie,
        ['_csrf' => $csrf[1], '_action' => 'payment', 'state' => 'paid', 'revision' => '2', 'reason' => 'synthetic rollback'], 'write');
    workspaceCheck($status === 200 && str_contains($body, 'نتیجهٔ درخواست مشخص نیست')
        && ManualSales::find($pdo, MANUAL_KNOWN)['paid_at'] === null && count(ManualSales::history($pdo, MANUAL_KNOWN, 0)) === 2,
        'Ambiguous POST must display recovery and roll back the test receipt');
    [$status, $body] = workspaceRequest($url, $path . '?order=' . MANUAL_REVIEW, $cookie);
    workspaceCheck($status === 200 && str_contains($body, 'هنوز قطعی نیست') && !str_contains($body, 'name="state"'), 'Pending order leaked a payment control');
    [$status, $body] = workspaceRequest($url, $path . '?order=' . MANUAL_FREE, $cookie);
    workspaceCheck($status === 200 && str_contains($body, 'رایگان') && !str_contains($body, 'زمان ثبت دریافت'), 'Free order presented as a cash receipt');
    [$status, $body] = workspaceRequest($url, $path . '?subscription=' . MANUAL_UNKNOWN, $cookie);
    workspaceCheck($status === 200 && str_contains($body, 'شناسهٔ حساب در پنل سرویس</dt><dd>نامشخص'), 'Invoice ID must not impersonate provider ID');
    [$status, $body] = workspaceRequest($url, $path . '?page=1', $cookie, fault: 'list');
    workspaceCheck($status === 200 && str_contains($body, 'فهرست در دسترس نیست') && !str_contains($body, 'موردی پیدا نشد'), 'List error shown as empty');
    [$status, $body] = workspaceRequest($url, $path . '?subscription=' . MANUAL_KNOWN . '&delivery=1', $cookie, fault: 'delivery');
    workspaceCheck($status === 200 && str_contains($body, 'id="subscription-url"')
        && str_contains($body, 'https://manual-fixture.invalid/known-fixture'), 'Ordinary panel retains the supported saved delivery link');
    printf("EXP-041 PHP %s / %s: real page, five access contexts, CSRF, known/unknown provider ID, zero and pending state, read faults and payment rollback passed.\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
}

function workspaceLedgerDelete(string $url, PDO $pdo, string $fixture): void
{
    $cookie = '';
    workspaceRequest($url, '/panel/fixture-login.php?role=owner', $cookie);
    [$navigationStatus, $navigationHtml] = workspaceRequest($url, '/panel/manual_sales.php', $cookie);
    workspaceCheck($navigationStatus === 200 && str_contains($navigationHtml, 'href="manual_sales_people.php"'),
        'Existing manual sales index links to the searchable people directory');
    $path = '/panel/manual_sales.php?subscription=' . MANUAL_UNKNOWN . '&remove=ledger';
    [$status, $before] = workspaceRequest($url, $path, $cookie);
    preg_match('/name="_csrf" value="([^"]+)"/', $before, $csrf);
    workspaceCheck($status === 200 && isset($csrf[1]) && str_contains($before, 'سرویس و لینک در پنل باقی می‌مانند')
        && ManualSales::subscription($pdo, MANUAL_UNKNOWN) !== null, 'Ledger removal must show an explicit confirmation');
    [, $body] = workspaceRequest($url, str_replace('ledger', 'full', $path), $cookie);
    workspaceCheck(!str_contains($body, 'value="delete_subscription"'), 'Normal invoice must not offer full deletion');
    [$status] = workspaceRequest($url, $path, $cookie, ['_csrf' => $csrf[1], '_action' => 'delete_subscription']);
    $provider = json_decode(file_get_contents($fixture . '/fixture-accounts.json'), true, flags: JSON_THROW_ON_ERROR);
    $invoice = $pdo->query("SELECT Status FROM invoice WHERE id_invoice='old-fixture-ledger'")->fetchColumn();
    workspaceCheck($status === 303 && ManualSales::subscription($pdo, MANUAL_UNKNOWN) === null
        && ManualSales::find($pdo, MANUAL_UNKNOWN, includeDeleted: true)['state'] === 'deleted'
        && isset($provider['old-fixture']) && $invoice === 'active', 'Ledger deletion must retire only the manual records');
    echo "Ledger-only deletion preserved the fixture provider account and its ordinary invoice.\n";
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) return;
$pdo = workspaceDb();
$accounts = workspaceSeed($pdo);
$root = sys_get_temp_dir() . '/yasb-exp041-' . bin2hex(random_bytes(6));
workspaceCheck(mkdir($root, 0700), 'Cannot create private fixture root');
$servers = [];
try {
    [$servers[], $url] = workspaceServe($root . '/candidate', dirname(__DIR__, 2), $accounts);
    workspaceNative($url, $pdo);
    if (in_array('--browser', $argv, true) || in_array('--serve', $argv, true)) {
        $base = getenv('FAOXIMA_MANUAL_BASE') ?: throw new RuntimeException('Set FAOXIMA_MANUAL_BASE to the pinned base checkout');
        [$servers[], $baseUrl] = workspaceServe($root . '/base', $base, $accounts);
        People::install($pdo);
        if (in_array('--serve', $argv, true)) {
            printf("PLAT033_MANUAL_URL=%s\nPLAT033_BASE_URL=%s\n", $url, $baseUrl);
            fflush(STDOUT);
            for ($i = 0; $i < 3000; $i++) usleep(100000);
            return;
        }
        $browser = proc_open(['node', __DIR__ . '/exp-041-manual-sales-workspace.cjs', $url, $baseUrl],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
        workspaceCheck(is_resource($browser) && proc_close($browser) === 0, 'Browser suite failed');
        foreach (['base' => 'workspace-baseline', 'candidate' => 'workspace-candidate'] as $side => $name) {
            $provider = json_decode(file_get_contents($root . '/' . $side . '/fixture-accounts.json'), true, flags: JSON_THROW_ON_ERROR);
            $orders = $pdo->prepare('SELECT order_kind, state, amount FROM admin_manual_sale WHERE username=? ORDER BY order_kind');
            $orders->execute([$name]);
            workspaceCheck(!isset($provider[$name]) && $orders->fetchAll(PDO::FETCH_NUM) === [
                ['debt', 'deleted', 9000], ['renew', 'deleted', 0], ['sale', 'deleted', 34000],
            ], 'Full removal and actual recorded amounts must match on ' . $side);
        }
    }
    workspaceLedgerDelete($url, $pdo, $root . '/candidate');
} catch (Throwable $failure) {
    foreach (glob($root . '/*/server.log') as $log) {
        fwrite(STDERR, file_get_contents($log));
    }
    throw $failure;
} finally {
    foreach ($servers as $server) {
        proc_terminate($server);
        proc_close($server);
    }
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $entry) {
        $entry->isDir() && !$entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}
