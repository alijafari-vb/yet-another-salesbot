<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\SalesReadinessView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function readinessSame(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

final class ReadinessFixturePdo extends PDO
{
    public array $queries = [];

    public function __construct(private readonly bool $readError)
    {
        parent::__construct('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->sqliteCreateFunction('FIND_IN_SET', static function (string $value, string $csv): int {
            $index = array_search($value, explode(',', $csv), true);
            return $index === false ? 0 : $index + 1;
        }, 2);
        $this->exec(<<<'SQL'
            CREATE TABLE admin (id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER);
            INSERT INTO admin VALUES ('101','fixture-admin','administrator','fixture-hash',NULL,0),
                                     ('102','fixture-staff','support','fixture-hash',NULL,0);
            CREATE TABLE setting (redis_enabled TEXT, Bot_Status TEXT, keyboardmain TEXT, get_number TEXT, iran_number TEXT);
            INSERT INTO setting VALUES ('0','botstatuson','{"keyboard":[[{"text":"text_sell"}]]}','','');
            CREATE TABLE user (id TEXT, step TEXT, nav_state TEXT);
            INSERT INTO user VALUES ('101','home','');
            CREATE TABLE support_message (id INTEGER, Tracking TEXT, status TEXT);
            INSERT INTO support_message VALUES (7,'fixture-ticket','Unseen');
            CREATE TABLE invoice (Status TEXT, Service_location TEXT, time_sell INTEGER, name_product TEXT);
            CREATE TABLE PaySetting (NamePay TEXT, ValuePay TEXT);
            INSERT INTO PaySetting VALUES ('statusstar','1');
            CREATE TABLE marzban_panel (id INTEGER, code_panel TEXT, name_panel TEXT, type TEXT, status TEXT, sublink TEXT, rebecca_service_id TEXT);
            INSERT INTO marzban_panel VALUES (1,'local','Atlas <نمونه>','rebecca','active','onsublink','fixture-service');
            CREATE TABLE product (Location TEXT, agent TEXT, name_product TEXT, price_product TEXT, Volume_constraint TEXT, Service_time TEXT);
            INSERT INTO product VALUES ('/all','f','Fixture product','1000','5','30');
            SQL);
    }

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        if ($this->readError && $query === 'SELECT * FROM marzban_panel ORDER BY id ASC') {
            throw new PDOException('synthetic readiness read error');
        }
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

final class ReadinessFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function readinessRecorded(int $time, int $count = 2): array
{
    $stage = static fn (string $s, string $m): array => compact('s', 'm');
    $checks = [
        1 => ['label' => 'پنل فروش'] + $stage('ok', 'پنل ثبت شد.'),
        2 => ['label' => 'اتصال پنل'] + $stage('fail', 'اتصال موقعیت آزمایشی تأیید نشد.'),
        3 => ['label' => 'پلن و قیمت'] + $stage('pending', 'در انتظار بررسی پلن.'),
        4 => ['label' => 'تنظیمات تحویل'] + $stage('fail', 'تنظیمات تحویل کامل نیست.'),
        5 => ['label' => 'دریافت پرداخت', 'lines' => ['فقط تنظیمات پرداخت ثبت شده است.']] + $stage('ok', 'روش پرداخت تنظیم است.'),
        6 => ['label' => 'دسترسی مشتری'] + $stage('pending', 'دسترسی هنوز تأیید نشده است.'),
    ];
    $stages = [
        1 => $stage('ok', 'موقعیت فعال است.'),
        2 => $stage('fail', 'نتیجهٔ ثبت‌شدهٔ اتصال ناموفق است.'),
        3 => $stage('pending', 'در انتظار بررسی پیشنهاد.'),
        4 => $stage('fail', 'تنظیمات تحویل کامل نیست.'),
    ];
    $paths = [];
    for ($i = 0; $i < $count; $i++) {
        $panel = $i === 0 ? 'Atlas <نمونه>' : "Location $i";
        $paths[] = ['panel' => $panel, 'type' => 'rebecca', 'stages' => $stages];
    }
    return ['time' => $time, 'live' => true, 'checks' => $checks, 'paths' => $paths,
        'ready_paths' => 0, 'active' => $count, 'verdict' => 'not_ready'];
}

function readinessFixtureSession(string $role, string $scenario): void
{
    Csrf::fx_session_start();
    PanelAccess::authenticate([
        'id_admin' => $role === 'admin' ? '101' : '102',
        'username' => $role === 'admin' ? 'fixture-admin' : 'fixture-staff',
        'rule' => $role === 'admin' ? 'administrator' : 'support',
        'password_hash' => 'fixture-hash',
    ]);
    $_SESSION['__faoxima_schema_ok'] = 1;
    // Every fixture POST is already throttled. The live evaluator must never run.
    $_SESSION['panel_readiness_request'] = time() + 3600;
    $result = readinessRecorded(time() - 180, $scenario === 'many' ? 200 : 2);
    switch ($scenario) {
        case 'missing':
            unset($result['time']);
            break;
        case 'stale':
            $result['time'] = time() - 900;
            break;
        case 'unknown':
            unset($result['live'], $result['verdict'], $result['checks'][2]['s'], $result['checks'][3]);
            $result['checks'][4]['s'] = 'future-state';
            $result['paths'][0]['stages'][2]['s'] = 'future-state';
            break;
        case 'empty':
            $result['checks'] = $result['paths'] = [];
            $result['active'] = 0;
            $result['verdict'] = 'unknown';
            break;
        case 'flash':
            $_SESSION['panel_readiness_error'] = 'بررسی زنده تکمیل نشد.';
            break;
    }
    if (!in_array($scenario, ['config', 'error'], true)) {
        $_SESSION['panel_readiness_result'] = $result;
    }
}

function readinessPrepare(string $root, ?string $before = null): void
{
    $repo = dirname(__DIR__, 2);
    if (!mkdir($root, 0700) || !mkdir("$root/panel", 0700) || !mkdir("$root/sessions", 0700)) {
        throw new RuntimeException('Use a new fixture directory.');
    }
    foreach (['src', 'jdf.php', 'version'] as $name) {
        symlink("$repo/$name", "$root/$name");
    }
    foreach (['lib', 'css', 'js', 'fonts', 'logo'] as $name) {
        symlink("$repo/panel/$name", "$root/panel/$name");
    }
    copy("$repo/panel/header.php", "$root/panel/header.php");
    copy($before ?? "$repo/panel/readiness.php", "$root/panel/readiness.php");
    file_put_contents("$root/config.php", '<?php $pdo = $GLOBALS["pdo"] = new ReadinessFixturePdo($GLOBALS["rel019ReadError"]); $adminnumber = "101";');
    file_put_contents("$root/panels.php", '<?php file_put_contents(__DIR__ . "/live-entered", "1"); throw new LogicException("Live evaluation forbidden in this fixture");');
    touch("$root/.rel019-fixture");
}

function readinessPage(string $root, bool $readError): void
{
    if (!is_file("$root/.rel019-fixture")) {
        throw new RuntimeException('Run against the prepared disposable readiness fixture.');
    }
    class_alias(ReadinessFixtureAdGate::class, Faoxima\Admin\Web\Support\AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/readiness.php';
    $GLOBALS['rel019ReadError'] = $readError;
    require "$root/panel/readiness.php";
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $method = $_SERVER['REQUEST_METHOD'];
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || !is_file("$root/.rel019-fixture")) {
        http_response_code(404);
        return true;
    }
    session_save_path("$root/sessions");
    if ($path === '/fixture-session' && $method === 'GET') {
        $scenario = $_GET['case'] ?? 'config';
        readinessFixtureSession(($_GET['role'] ?? '') === 'staff' ? 'staff' : 'admin', is_string($scenario) ? $scenario : 'config');
        $time = $_SESSION['panel_readiness_result']['time'] ?? null;
        if ($time !== null) {
            header('X-Fixture-Observation: ' . gmdate('Y-m-d\TH:i:s\Z', $time));
        }
        http_response_code(204);
    } elseif ($path === '/panel/readiness.php' && in_array($method, ['GET', 'POST'], true)) {
        if ($method === 'POST') {
            Csrf::fx_session_start();
            if ((int) ($_SESSION['panel_readiness_request'] ?? 0) <= time() - 30) {
                http_response_code(422);
                return true;
            }
        }
        readinessPage($root, ($_GET['case'] ?? '') === 'error');
    } elseif ($path === '/panel/ad_api.php' && $method === 'GET' && ($_GET['action'] ?? '') === 'modal') {
        header('Content-Type: application/json');
        echo '{"ok":false}';
    } elseif ($method === 'GET' && preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._/-]+\z~', $path) && !str_contains($path, '..')) {
        return false;
    } else {
        http_response_code(404);
    }
    return true;
}
if (PHP_SAPI !== 'cli') {
    exit(2);
}
if (($argv[1] ?? '') === '--prepare-web') {
    readinessPrepare($argv[2], $argv[3] ?? null);
    exit;
}
if (($argv[1] ?? '') === '--inspect-page') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    session_save_path($argv[2] . '/sessions');
    ob_start();
    register_shutdown_function(static function (): void {
        $html = ob_get_clean();
        echo json_encode(['status' => http_response_code() ?: 200, 'html' => $html,
            'queries' => $GLOBALS['pdo']->queries ?? []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    });
    if ($argv[4] !== 'anonymous') {
        readinessFixtureSession($argv[4], $argv[3]);
    }
    readinessPage($argv[2], $argv[3] === 'error');
    exit;
}

function readinessInspect(string $root, string $scenario, string $role = 'admin'): array
{
    $proc = proc_open([PHP_BINARY, __FILE__, '--inspect-page', $root, $scenario, $role], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Unable to capture readiness page');
    }
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    readinessSame(0, proc_close($proc), "Page capture $scenario/$role");
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

$recorded = readinessRecorded(1700000000);
$view = SalesReadinessView::present($recorded);
readinessSame('recorded', $view['source'], 'Recorded outcome origin');
readinessSame(1700000000, $view['time'], 'Recorded observation preserved');
readinessSame(['fail', 'pending', 'pending', 'ok', 'ok', 'ok'], array_column(SalesReadinessView::present([
    'checks' => [['s' => 'ok'], ['s' => 'pending'], ['s' => 'ok'], ['s' => 'fail'], ['s' => 'pending'], ['s' => 'ok']],
])['checks'], 'state'), 'Priority with stable ties');
readinessSame([1, 3, 2, 5, 0, 4], array_column($view['checks'], 'position'), 'Stable overall ordering');
readinessSame([1, 3, 2, 0], array_column($view['paths'][0]['stages'], 'position'), 'Stable ordering for each path');
readinessSame(['fail', 'مسیر فروش کامل نیست'], $view['verdict'], 'Unchanged verdict');
readinessSame(false, array_key_exists('position', $recorded['checks'][1]), 'Input remains unchanged');
$unknown = SalesReadinessView::present(['live' => 'true', 'time' => true, 'checks' => [2 => ['s' => 'new']]]);
readinessSame(['unknown', null, 'نامشخص'], [$unknown['source'], $unknown['time'], $unknown['checks'][0]['status']], 'Missing/unknown input semantics');
readinessSame(['configuration', 1700000000], array_values(array_intersect_key(
    SalesReadinessView::present(['live' => false, 'time' => '1700000000']), array_flip(['source', 'time'])
)), 'Configuration-only and numeric timestamp');

$root = sys_get_temp_dir() . '/rel019-' . bin2hex(random_bytes(6));
readinessPrepare($root);
try {
    foreach ([
        'config' => ['بررسی تنظیمات بدون اتصال زنده', 'بررسی زنده انجام نشد.', 'به وقت تهران'],
        'recorded' => ['نتیجهٔ ثبت‌شدهٔ بررسی زنده', 'Atlas &lt;نمونه&gt;', 'مسیر فروش کامل نیست'],
        'stale' => ['بررسی تنظیمات بدون اتصال زنده'],
        'missing' => ['بررسی تنظیمات بدون اتصال زنده'],
        'unknown' => ['منشأ نتیجه نامشخص است.', 'نامشخص', 'مرحلهٔ نامشخص'],
        'empty' => ['هیچ مرحله‌ای در این نتیجه ثبت نشده است.', 'در انتظار تأیید'],
        'error' => ['دریافت وضعیت آمادگی فروش ممکن نشد.'],
    ] as $scenario => $texts) {
        $response = readinessInspect($root, $scenario);
        readinessSame(200, $response['status'], "Page status $scenario");
        foreach ($texts as $expected) {
            readinessSame(true, str_contains($response['html'], $expected), "Page copy $scenario/$expected");
        }
        readinessSame($scenario !== 'error', str_contains($response['html'], '<time datetime='), "Source time $scenario");
        $evaluations = array_count_values($response['queries'])['SELECT * FROM marzban_panel ORDER BY id ASC'] ?? 0;
        readinessSame((int) in_array($scenario, ['config', 'stale', 'missing', 'error'], true), $evaluations, "Existing read path $scenario");
        foreach ($response['queries'] as $query) {
            readinessSame('SELECT', strtoupper((string) strtok(ltrim($query), " \r\n\t")), "Read-only SQL $scenario");
        }
    }
    readinessSame(303, readinessInspect($root, 'config', 'anonymous')['status'], 'Anonymous gate');
    readinessSame(403, readinessInspect($root, 'config', 'staff')['status'], 'Staff gate');
    readinessSame(false, is_file("$root/live-entered"), 'Live path not entered');
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $item) {
        $name = $item->getPathname();
        $item->isDir() && !$item->isLink() ? rmdir($name) : unlink($name);
    }
    rmdir($root);
}
printf("REL-019 presenter and real readiness page scenarios passed on PHP %s.\n", PHP_VERSION);

if (($argv[1] ?? '') === '--benchmark') {
    $sample = readinessRecorded(1700000000, 200);
    SalesReadinessView::present($sample);
    memory_reset_peak_usage();
    $before = memory_get_usage();
    $times = [];
    for ($i = 0; $i < 21; $i++) {
        $start = hrtime(true);
        $output = SalesReadinessView::present($sample);
        $times[] = (hrtime(true) - $start) / 1000000;
        unset($output);
    }
    sort($times);
    printf("200 paths / 806 stages: presenter median %.3f ms, peak allocation delta %d bytes.\n",
        $times[10], memory_get_peak_usage() - $before);
}
