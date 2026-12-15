<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesPeople as People;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

const PERSON_A = 'aaaaaaaaaaaaaaaa';
const PERSON_B = 'bbbbbbbbbbbbbbbb';
const PERSON_ARCHIVE = 'cccccccccccccccc';
const SUB_ARCHIVE = 'abababababababab';
const ORDER_ARCHIVE = 'acacacacacacacac';
const SUB_A = '1111111111111111';
const SUB_B = '2222222222222222';
const ORDER_A = '3333333333333333';
const ORDER_B = '4444444444444444';
const ORDER_FREE = '5555555555555555';
const PEOPLE_PATH = '/panel/manual_sales_people.php';

function checkPeople(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

final class PeopleWebPdo extends PDO
{
    public array $queries = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        if (($_SERVER['HTTP_X_FIXTURE_FAULT'] ?? '') === 'directory' && str_contains($query, 'AS active_outstanding')) {
            throw new PDOException('synthetic private SQL fault');
        }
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

function peopleDb(): PeopleWebPdo
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    checkPeople(preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=\d+;)?dbname=faoxima_exp_042_manual_people_workspace(?:_[a-z0-9]+)?;charset=utf8mb4\z/', $dsn) === 1,
        'Use an empty loopback schema named faoxima_exp_042_manual_people_workspace (optional lowercase suffix)');
    return new PeopleWebPdo($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    checkPeople($_SERVER['REMOTE_ADDR'] === '127.0.0.1' && is_file($root . '/fixture'), 'Invalid fixture server');
    if (preg_match('~\A/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) {
        return false;
    }
    $_SERVER['SCRIPT_NAME'] = $path;
    switch ($path) {
        case PEOPLE_PATH:
        case '/panel/manual_sales.php':
            register_shutdown_function(static function () use ($root): void {
                file_put_contents($root . '/trace', json_encode($GLOBALS['pdo']->queries ?? [], JSON_THROW_ON_ERROR));
            });
            require $root . $path;
            break;
        case '/panel/fixture-login.php':
            require $root . '/src/bootstrap.php';
            require $root . '/config.php';
            Csrf::fx_session_start();
            $role = $_GET['role'] ?? '';
            checkPeople(in_array($role, ['owner', 'admin', 'seller', 'support'], true), 'Unexpected role');
            PanelAccess::authenticate(WebAccess::findByUsername($pdo, 'fixture-' . $role));
            $_SESSION['__faoxima_schema_ok'] = true;
            http_response_code(204);
            break;
        case '/fixture-trace':
            header('Content-Type: application/json');
            readfile($root . '/trace');
            break;
        case '/panel/fixture-expire.php':
            require $root . '/src/bootstrap.php';
            Csrf::fx_session_start();
            $token = $_POST['intent'] ?? '';
            checkPeople($_SERVER['REQUEST_METHOD'] === 'POST' && is_string($token)
                && isset($_SESSION['fx_people_intents'][$token]), 'No current fixture intent to expire');
            $_SESSION['fx_people_intents'][$token]['expires'] = time() - 1;
            http_response_code(204);
            break;
        case '/panel/ad_api.php':
            header('Content-Type: application/json');
            echo '{"ok":true,"ad":null}';
            break;
        case '/fixture-ready':
        case '/panel/login.php':
            http_response_code(204);
            break;
        default:
            http_response_code(404);
    }
    return;
}

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function peopleLegacy(PDO $pdo): void
{
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) $charset");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-owner','','synthetic',NULL,0,0),
        ('102','fixture-admin','administrator','synthetic',NULL,0,0), ('103','fixture-seller','seller','synthetic',NULL,0,0),
        ('104','fixture-support','support','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, username VARCHAR(70), Service_location VARCHAR(70),
        id_user VARCHAR(40), time_sell VARCHAR(30), name_product VARCHAR(70), Status VARCHAR(20), bottype VARCHAR(20), user_info TEXT) $charset");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30)) $charset");
    $pdo->exec("CREATE TABLE marzban_panel (type VARCHAR(50)) $charset");
    ManualSales::install($pdo);
}

function peopleSeed(PDO $pdo): void
{
    People::install($pdo);
    $p = $pdo->prepare('INSERT INTO admin_manual_person VALUES (?,?,1)');
    $p->execute([PERSON_A, 'هم‌نام <img>']);
    $p->execute([PERSON_B, 'هم‌نام <img>']);
    $p->execute([PERSON_ARCHIVE, 'شخص بایگانی']);
    for ($i = 1; $i <= 24; $i++) {
        $p->execute([sprintf('ab%014x', $i), 'صفحه‌بندی ' . $i]);
    }
    $sub = $pdo->prepare("INSERT INTO admin_manual_subscription (id, panel_code, panel_name, username, provider_id, created_at)
        VALUES (?,'synthetic','پنل آزمایشی',?,?,1)");
    foreach ([[SUB_A, 'fixture-first', '9223372036854775999'], [SUB_B, 'fixture-second', null],
        ['6666666666666666', 'fixture-third', null], ['7777777777777777', 'fixture-stale', null], [SUB_ARCHIVE, 'fixture-archive', null]] as $row) {
        $sub->execute($row);
    }
    $order = $pdo->prepare("INSERT INTO admin_manual_sale
        (id, subscription_id, admin_id, panel_code, panel_name, username, gigabytes, days, amount, ip_limit, state, created_at, delivery_at, paid_at)
        VALUES (?,?,'101','synthetic','پنل آزمایشی','fixture-first',1,30,?,2,?,1,1,?)");
    foreach ([
        [ORDER_A, SUB_A, '18446744073709551615', 'delivered', null],
        [ORDER_B, SUB_A, '18446744073709551615', 'delivered', null],
        [ORDER_FREE, SUB_A, '0', 'delivered', 1],
        [ORDER_ARCHIVE, SUB_ARCHIVE, '40', 'delivered', null],
        ['6666666666666666', SUB_A, '17', 'review', null],
        ['7777777777777777', SUB_A, '11', 'failed', null],
        ['8888888888888888', SUB_A, '9', 'deleted', null],
        ['9999999999999999', '9999999999999999', '21', 'delivered', null],
        ['eeeeeeeeeeeeeeee', SUB_A, '13', 'delivered', null],
    ] as $row) {
        $order->execute($row);
    }
    People::linkSubscription($pdo, SUB_A, PERSON_A, '101');
    foreach ([ORDER_A, ORDER_B] as $orderId) {
        People::linkOrderDebtor($pdo, $orderId, SUB_A, PERSON_B, '101');
    }
    People::linkOrderDebtor($pdo, ORDER_FREE, SUB_A, PERSON_A, '101');
    People::linkOrderDebtor($pdo, ORDER_ARCHIVE, SUB_ARCHIVE, PERSON_ARCHIVE, '101');
    ManualSales::changeAmount($pdo, ORDER_ARCHIVE, '101', 0, 45, 'اصلاح آزمایشی بایگانی');
    ManualSales::changeAmount($pdo, ORDER_ARCHIVE, '101', 1, 40, 'بازنشانی آزمایشی مبلغ');
    ManualSales::changePayment($pdo, ORDER_ARCHIVE, '101', 2, true, 'دریافت آزمایشی بایگانی');
    ManualSales::changePayment($pdo, ORDER_ARCHIVE, '101', 3, false, 'ابطال آزمایشی بایگانی');
    ManualSales::removeSubscription($pdo, SUB_ARCHIVE, null);
    $pdo->exec("INSERT INTO admin_manual_order_debtor VALUES ('dddddddddddddddd','1111111111111111','aaaaaaaaaaaaaaaa','101',1)");
}

function peopleServe(string $root, ?string $source = null): array
{
    $source ??= dirname(__DIR__, 2);
    mkdir($root, 0700);
    mkdir($root . '/panel', 0700);
    mkdir($root . '/sessions', 0700);
    foreach (['src', 'jdf.php', 'version'] as $entry) {
        checkPeople(symlink($source . '/' . $entry, $root . '/' . $entry), 'Cannot stage ' . $entry);
    }
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) {
        checkPeople(symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry), 'Cannot stage panel/' . $entry);
    }
    foreach (['header.php', 'manual_sales.php', 'manual_sales_people.php'] as $entry) {
        checkPeople(copy($source . '/panel/' . $entry, $root . '/panel/' . $entry), 'Cannot stage panel/' . $entry);
    }
    file_put_contents($root . '/config.php', "<?php\n\$pdo = peopleDb();\n\$adminnumber = '101';\n");
    file_put_contents($root . '/panels.php', "<?php\nfile_put_contents(__DIR__ . '/provider-request', 'unexpected');\nthrow new RuntimeException('Unexpected fixture provider call');\n");
    touch($root . '/fixture');
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    checkPeople(is_resource($socket), 'Cannot reserve test port');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-d', 'allow_url_fopen=0', '-d',
        'disable_functions=curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect',
        '-S', $address, '-t', $root, __FILE__], [0 => ['file', '/dev/null', 'r'], 1 => ['file', $root . '/server.log', 'a'],
            2 => ['file', $root . '/server.log', 'a']], $pipes);
    checkPeople(is_resource($server), 'Cannot start synthetic PHP server');
    $origin = 'http://' . $address;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (@file_get_contents($origin . '/fixture-ready') !== false) {
            return [$server, $origin];
        }
        usleep(50_000);
    }
    proc_terminate($server);
    proc_close($server);
    throw new RuntimeException('Synthetic PHP server unavailable');
}

function peopleRequest(string $origin, string $path, string &$cookie, ?array $post = null, string $fault = ''): array
{
    $headers = ['Cookie: ' . $cookie, 'Origin: ' . $origin];
    if ($fault !== '') $headers[] = 'X-Fixture-Fault: ' . $fault;
    if ($post !== null) $headers[] = 'Content-Type: application/x-www-form-urlencoded';
    $options = ['method' => $post === null ? 'GET' : 'POST', 'content' => http_build_query($post ?? []),
        'header' => $headers, 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 8];
    $body = file_get_contents($origin . $path, false, stream_context_create(['http' => $options]));
    $location = '';
    foreach ($http_response_header as $header) {
        if (str_starts_with($header, 'Set-Cookie: ')) $cookie = explode(';', substr($header, 12))[0];
        if (str_starts_with($header, 'Location: ')) $location = substr($header, 10);
    }
    return [(int) explode(' ', $http_response_header[0])[1], $body, $location];
}

function peopleTrace(string $origin): array
{
    $trace = json_decode(file_get_contents($origin . '/fixture-trace'), true, flags: JSON_THROW_ON_ERROR);
    return array_values(array_filter($trace, static fn (string $sql): bool => preg_match('/admin_manual_(person|subscription_person|order_debtor)\b/', $sql) === 1));
}

function peopleNative(string $origin, PDO $pdo): void
{
    $cookie = '';
    [$status] = peopleRequest($origin, PEOPLE_PATH, $cookie);
    checkPeople($status === 303 && peopleTrace($origin) === [], 'Anonymous request touched person ledger');
    foreach (['owner' => 200, 'admin' => 200, 'seller' => 403, 'support' => 403] as $role => $expected) {
        $cookie = '';
        peopleRequest($origin, '/panel/fixture-login.php?role=' . $role, $cookie);
        checkPeople(peopleRequest($origin, PEOPLE_PATH, $cookie)[0] === $expected, 'Wrong role access: ' . $role);
        $trace = peopleTrace($origin);
        checkPeople(count($trace) === ($expected === 200 ? 3 : 0), 'Unexpected or unauthorized person read count');
        foreach ($trace as $sql) checkPeople(preg_match('/\A(?:SELECT |WITH people AS \(SELECT )/', $sql) === 1,
            'Write occurred on directory GET');
        checkPeople(peopleRequest($origin, PEOPLE_PATH, $cookie, ['_action' => 'preview', 'kind' => 'create', 'name' => 'blocked'])[0] === 403
            && peopleTrace($origin) === [], 'Denied POST touched person ledger');
    }
    $cookie = '';
    peopleRequest($origin, '/panel/fixture-login.php?role=admin', $cookie);
    [$status, $body] = peopleRequest($origin, PEOPLE_PATH . '?person=' . PERSON_B, $cookie);
    checkPeople($status === 200 && count(peopleTrace($origin)) === 4
        && str_contains(strip_tags($body), '۳۶٬۸۹۳٬۴۸۸٬۱۴۷٬۴۱۹٬۱۰۳٬۲۳۰')
        && str_contains($body, '&lt;img&gt;'), 'Dossier must use exact decimal sums, bounded reads and escaped display name');
    [$status, $body] = peopleRequest($origin, PEOPLE_PATH . '?status=debtor', $cookie);
    checkPeople($status === 200 && count(peopleTrace($origin)) === 3
        && str_contains($body, 'person=' . PERSON_B . '&amp;status=debtor')
        && strpos($body, 'id="directory-title"') < strpos($body, 'id="evidence-title"'),
        'Directory prioritizes search and preserves the active filter with three reads');
    $archivedSearch = '&q=' . rawurlencode(PERSON_ARCHIVE);
    [, $activeHtml] = peopleRequest($origin, PEOPLE_PATH . '?status=debtor' . $archivedSearch, $cookie);
    checkPeople(!str_contains($activeHtml, 'person=' . PERSON_ARCHIVE), 'Archived-only debtor must be excluded from active filter');
    [, $retainedHtml] = peopleRequest($origin, PEOPLE_PATH . '?status=debtor&ledger=retained' . $archivedSearch, $cookie);
    checkPeople(str_contains($retainedHtml, 'person=' . PERSON_ARCHIVE) && count(peopleTrace($origin)) === 3
        && People::dossier($pdo, PERSON_ARCHIVE)['ledger']['outstanding'] === '40'
        && People::dossier($pdo, PERSON_ARCHIVE)['active']['outstanding'] === '0',
        'Retained filter includes archived debt with exact balance and unchanged directory read budget');
    [$status, $subscriptionHtml] = peopleRequest($origin, PEOPLE_PATH . '?person=' . PERSON_ARCHIVE . '&ledger=retained', $cookie);
    checkPeople($status === 200 && count(peopleTrace($origin)) === 5 && str_contains($subscriptionHtml, SUB_ARCHIVE)
        && str_contains($subscriptionHtml, 'ماندهٔ منتسب به این شخص'), 'Retained subscription references require one bounded additional read');
    [, $retainedSettled] = peopleRequest($origin, PEOPLE_PATH . '?status=settled&ledger=retained' . $archivedSearch, $cookie);
    checkPeople(!str_contains($retainedSettled, 'person=' . PERSON_ARCHIVE), 'Archived debt excludes the person from retained settled results');
    [$status, $archiveHtml] = peopleRequest($origin, PEOPLE_PATH . '?person=' . PERSON_ARCHIVE . '&order=' . ORDER_ARCHIVE, $cookie);
    checkPeople($status === 200 && str_contains($archiveHtml, 'ماندهٔ بایگانی') && str_contains($archiveHtml, 'ابطال آزمایشی بایگانی')
        && str_contains($archiveHtml, 'اصلاح آزمایشی بایگانی')
        && !str_contains($archiveHtml, 'مشاهدهٔ سفارش و سوابق مالی'), 'Exact archive has history without active write navigation');
    [$status, $body] = peopleRequest($origin, PEOPLE_PATH . '?person=' . PERSON_B . '&order=' . ORDER_A, $cookie);
    checkPeople($status === 200 && str_contains($body, 'شواهد تطبیق هویت در دسترس نیست')
        && str_contains($body, 'مشاهدهٔ سفارش و سوابق مالی'), 'Missing optional inventory columns do not hide the dossier order');
    [$status, $body] = peopleRequest($origin, '/panel/manual_sales.php?order=' . ORDER_A . '&from_person=' . PERSON_B, $cookie);
    checkPeople($status === 200 && count(peopleTrace($origin)) === 1
        && str_contains($body, 'person=' . PERSON_B . '&amp;order=' . ORDER_A),
        'Order uses the existing relationship read to link back to its historical debtor');
    [, $body] = peopleRequest($origin, '/panel/manual_sales.php?order=' . ORDER_A . '&from_person=ffffffffffffffff', $cookie);
    checkPeople(!str_contains($body, 'بازگشت به پروندهٔ شخص'), 'Unrelated navigation hint must not create a dossier link');
    checkPeople(peopleRequest($origin, PEOPLE_PATH . '?person=' . PERSON_A . '&order=' . ORDER_B, $cookie)[0] === 404,
        'Foreign debtor context succeeded');
    checkPeople(peopleRequest($origin, PEOPLE_PATH . '?person=' . strtoupper(PERSON_A), $cookie)[0] === 400, 'Noncanonical ID succeeded');
    [$status, $body] = peopleRequest($origin, PEOPLE_PATH, $cookie, fault: 'directory');
    checkPeople($status === 503 && !str_contains($body, 'synthetic private') && !str_contains($body, 'کل دفتر فعال'), 'Read fault exposed SQL or zero totals');
    [, $body] = peopleRequest($origin, PEOPLE_PATH, $cookie);
    preg_match('/name="_csrf" value="([^"]+)"/', $body, $token);
    checkPeople(isset($token[1]), 'Missing CSRF control');
    $csrf = ['_csrf' => $token[1]];
    [$status, , $location] = peopleRequest($origin, PEOPLE_PATH, $cookie,
        $csrf + ['_action' => 'preview', 'kind' => 'create', 'name' => 'شخص بومی']);
    checkPeople($status === 303 && str_contains($location, 'preview=') && People::directoryLedger($pdo, 'شخص بومی') === [], 'Preview stored a record');
    parse_str(parse_url($location, PHP_URL_QUERY), $preview);
    [$status] = peopleRequest($origin, PEOPLE_PATH, $cookie, $csrf + ['_action' => 'confirm', 'intent' => $preview['preview']]);
    checkPeople($status === 303 && count(People::directoryLedger($pdo, 'شخص بومی')) === 1, 'Confirmation did not create person');
    peopleRequest($origin, PEOPLE_PATH, $cookie, $csrf + ['_action' => 'confirm', 'intent' => $preview['preview']]);
    checkPeople(count(People::directoryLedger($pdo, 'شخص بومی')) === 1, 'Replay created another person');
    printf("EXP-042 native PHP %s / %s: 5 access contexts, read counts, exact decimal sum, malformed/foreign context, SQL fault and create preview/replay and archived ledger/history passed.\n",
        PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
}

$pdo = peopleDb();
checkPeople($pdo->query('SHOW TABLES')->fetchColumn() === false, 'Use an empty fixture schema');
peopleLegacy($pdo);
$root = sys_get_temp_dir() . '/yasb-exp042-' . bin2hex(random_bytes(6));
$server = $baselineServer = null;
try {
    [$server, $origin] = peopleServe($root);
    $cookie = '';
    peopleRequest($origin, '/panel/fixture-login.php?role=owner', $cookie);
    [$status, $body] = peopleRequest($origin, PEOPLE_PATH, $cookie);
    checkPeople($status === 503 && !str_contains($body, 'کل دفتر فعال') && !str_contains($body, 'admin_manual_person')
        && count(peopleTrace($origin)) === 1 && count($pdo->query("SHOW TABLES LIKE 'admin_manual_person'")->fetchAll()) === 0,
        'Missing schema must be unavailable without installing tables or leaking a name');
    peopleSeed($pdo);
    peopleNative($origin, $pdo);
    if (in_array('--benchmark', $argv, true)) {
        $base = getenv('FAOXIMA_MANUAL_BASE') ?: throw new RuntimeException('Set the admitted baseline checkout');
        [$baselineServer, $baselineOrigin] = peopleServe($root . '/baseline', $base);
        $origins = ['base' => $baselineOrigin, 'candidate' => $origin];
        $cookies = ['base' => '', 'candidate' => ''];
        $samples = ['base' => [], 'candidate' => []];
        $measure = PEOPLE_PATH . '?status=debtor&q=' . rawurlencode('هم‌نام');
        foreach ($origins as $side => $endpoint) {
            peopleRequest($endpoint, '/panel/fixture-login.php?role=admin', $cookies[$side]);
        }
        for ($i = 0; $i < 25; $i++) {
            foreach ($origins as $side => $endpoint) {
                $start = hrtime(true);
                [$status, $html] = peopleRequest($endpoint, $measure, $cookies[$side]);
                $samples[$side][] = (hrtime(true) - $start) / 1e6;
                checkPeople($status === 200 && str_contains($html, PERSON_B) && !str_contains($html, PERSON_A),
                    'Baseline and candidate return the same filtered directory result');
            }
        }
        foreach ($origins as $side => $endpoint) {
            sort($samples[$side]);
            [, $html] = peopleRequest($endpoint, $measure, $cookies[$side]);
            printf("EXP-050 %s directory: median %.3f ms, %d HTML bytes, %d person reads (25 local reads).\n",
                $side, $samples[$side][12], strlen($html), count(peopleTrace($endpoint)));
        }
    }
    if (in_array('--serve', $argv, true)) {
        printf("PLAT033_PEOPLE_URL=%s\n", $origin);
        fflush(STDOUT);
        for ($i = 0; $i < 3000; $i++) usleep(100000);
        return;
    }
    if (in_array('--browser', $argv, true)) {
        $source = $pdo->query('SELECT * FROM admin_manual_sale ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        $browser = proc_open(['node', __DIR__ . '/exp-042-manual-people-workspace.cjs', $origin],
            [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
        checkPeople(is_resource($browser) && proc_close($browser) === 0, 'Browser suite failed');
        checkPeople($source === $pdo->query('SELECT * FROM admin_manual_sale ORDER BY id')->fetchAll(PDO::FETCH_ASSOC)
            && People::reconcile($pdo)['active']['booked'] === '36893488147419103264', 'Person operations changed legacy order facts');
    }
    checkPeople(!is_file($root . '/provider-request'), 'The people page loaded the provider boundary');
} catch (Throwable $failure) {
    if (is_file($root . '/server.log')) {
        fwrite(STDERR, substr(file_get_contents($root . '/server.log'), -7000));
    }
    throw $failure;
} finally {
    foreach ([$server, $baselineServer] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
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
