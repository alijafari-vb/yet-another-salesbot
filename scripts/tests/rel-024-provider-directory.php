<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\ProviderDirectoryView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function providerSame(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

final class ProviderFixturePdo extends PDO
{
    public array $queries = [];

    public function __construct(string $scenario)
    {
        parent::__construct('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $this->exec(<<<'SQL'
            CREATE TABLE admin (id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER);
            INSERT INTO admin VALUES ('101','fixture-admin','administrator','fixture-hash',NULL,0),
                                     ('102','fixture-staff','support','fixture-hash',NULL,0);
            CREATE TABLE setting (redis_enabled TEXT);
            INSERT INTO setting VALUES ('0');
            CREATE TABLE user (id TEXT, step TEXT, nav_state TEXT);
            INSERT INTO user VALUES ('101','home','');
            CREATE TABLE support_message (id INTEGER, Tracking TEXT, status TEXT);
            INSERT INTO support_message VALUES (7,'fixture-ticket','Unseen');
            CREATE TABLE invoice (Status TEXT, Service_location TEXT, time_sell INTEGER, name_product TEXT);
            CREATE TABLE marzban_panel (
                id INTEGER, position INTEGER, code_panel TEXT, name_panel TEXT, status TEXT, type TEXT,
                limit_panel TEXT, rebecca_service_id TEXT, shop_features TEXT, ip_limit_guard TEXT,
                url_panel TEXT, api_key TEXT, username_panel TEXT, password_panel TEXT, pricecustomtime TEXT
            );
            SQL);
        if ($scenario === 'empty') {
            return;
        }
        $rows = [
            [42, 5, 'West & North', 'disable', 'rebecca'],
            [7, 3, 'تهران‌غرب <نمونه>', 'active', 'rebecca'],
            [5, 1, 'East 1', 'legacy-opaque-state', 'marzban'],
            [21, 4, null, null, null],
            [8, 2, 'شرق', 'active', 'marzban'],
            [67, 6, 'حساب كيان', 'disable', 'LegacyDriver'],
        ];
        if ($scenario === '500') {
            $rows = [];
            for ($i = 1; $i <= 500; $i++) {
                $name = ($i % 5 === 0 ? 'Needle ' : 'Location ') . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
                $rows[] = [$i, $i, $name, $i % 3 === 0 ? 'disable' : 'active', $i % 2 === 0 ? 'rebecca' : 'marzban'];
            }
        }
        $insert = parent::prepare('INSERT INTO marzban_panel VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($rows as [$id, $position, $name, $state, $type]) {
            $insert->execute([$id, $position, "fixture-code-sentinel-$id", $name, $state, $type, 'unlimited', 'auto',
                '{"custom_ip_limit":2,"ip_notice_mode":"summary"}', 'onipguard', 'https://provider.fixture.invalid',
                'fixture-secret-key', 'fixture-secret-user', 'fixture-secret-password', '{"f":"150","n":"200","n2":"300"}']);
        }
    }

    private function record(string $query): void
    {
        if (!str_starts_with(ltrim($query), 'SELECT ')) {
            throw new LogicException('Provider fixture allows data reads only.');
        }
        $this->queries[] = $query;
    }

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
}

final class ProviderFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function providerSession(string $role): void
{
    Csrf::fx_session_start();
    PanelAccess::authenticate([
        'id_admin' => $role === 'admin' ? '101' : '102',
        'username' => $role === 'admin' ? 'fixture-admin' : 'fixture-staff',
        'rule' => $role === 'admin' ? 'administrator' : 'support',
        'password_hash' => 'fixture-hash',
    ]);
    $_SESSION['__faoxima_schema_ok'] = 1;
    // Stable synthetic values let the test compare the unchanged form HTML exactly.
    $_SESSION['csrf_token'] = str_repeat('a', 64);
    $_SESSION['panel_settings_key'] = str_repeat('b', 64);
}

function providerPrepare(string $root, ?string $before = null): void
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
    copy($before ?? "$repo/panel/providers.php", "$root/panel/providers.php");
    file_put_contents("$root/config.php", '<?php $pdo = $GLOBALS["pdo"] = new ProviderFixturePdo($GLOBALS["providerScenario"]); $adminnumber = "101";');
    touch("$root/.rel024-fixture");
}

function providerPage(string $root): void
{
    if (!is_file("$root/.rel024-fixture")) {
        throw new RuntimeException('Use the prepared disposable fixture.');
    }
    class_alias(ProviderFixtureAdGate::class, Faoxima\Admin\Web\Support\AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/providers.php';
    $scenario = $_GET['fixture'] ?? '';
    $GLOBALS['providerScenario'] = is_string($scenario) ? $scenario : '';
    require "$root/panel/providers.php";
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || !is_file("$root/.rel024-fixture") || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(404);
        return true;
    }
    session_save_path("$root/sessions");
    if ($path === '/fixture-session') {
        providerSession(($_GET['role'] ?? '') === 'staff' ? 'staff' : 'admin');
        http_response_code(204);
    } elseif ($path === '/panel/providers.php') {
        providerPage($root);
    } elseif ($path === '/panel/ad_api.php' && ($_GET['action'] ?? '') === 'modal') {
        header('Content-Type: application/json');
        echo '{"ok":false}';
    } elseif (preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._/-]+\z~', $path) && !str_contains($path, '..')) {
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
    providerPrepare($argv[2], $argv[3] ?? null);
    exit;
}
if (($argv[1] ?? '') === '--inspect-page') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    parse_str($argv[4] ?? '', $_GET);
    session_save_path($argv[2] . '/sessions');
    ob_start();
    register_shutdown_function(static function (): void {
        $html = ob_get_clean();
        echo json_encode(['status' => http_response_code() ?: 200, 'html' => $html,
            'queries' => $GLOBALS['pdo']->queries ?? []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    });
    if ($argv[3] !== 'anonymous') {
        providerSession($argv[3]);
    }
    providerPage($argv[2]);
    exit;
}

function providerInspect(string $root, string $query = '', string $role = 'admin'): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--inspect-page', $root, $role, $query], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to render the provider fixture.');
    }
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    providerSame(0, proc_close($process), 'Read-side capture');
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function providerDocument(string $html): DOMXPath
{
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    return new DOMXPath($document);
}

$model = ProviderDirectoryView::present([
    ['id' => 3, 'name_panel' => 'Alpha', 'type' => 'rebecca', 'status' => 'active', 'code_panel' => 'secret', 'api_key' => 'secret'],
    ['id' => 1, 'name_panel' => 'Beta', 'type' => 'rebecca', 'status' => 'disable'],
    ['id' => 5, 'name_panel' => null, 'type' => null, 'status' => 'provider-online'],
    ['id' => 4, 'name_panel' => 'Gamma', 'type' => 'LegacyDriver'],
]);
providerSame([3, 1, 5, 4], array_column($model['rows'], 'id'), 'Preserve source order');
providerSame([1, 1, 2, 3], array_column($model['rows'], 'type_id'), 'Type controls use opaque display ordinals');
providerSame(['active' => 1, 'disable' => 1, 'unknown' => 2], $model['counts'], 'Only known sale values qualify');
providerSame([1 => 'rebecca', 2 => 'نوع ثبت نشده', 3 => 'LegacyDriver'], $model['types'], 'Keep recorded provider type and missing label');
providerSame(false, str_contains(json_encode($model, JSON_THROW_ON_ERROR), 'secret'), 'No hidden field projection');

$root = sys_get_temp_dir() . '/rel024-' . bin2hex(random_bytes(6));
providerPrepare($root);
try {
    foreach ([
        '' => [200, 6, 0],
        'fixture=empty' => [200, 0, 0],
        'fixture=500' => [200, 500, 0],
        'id=7' => [200, 0, 1],
        'add=rebecca' => [200, 0, 1],
        'id=9876' => [404, 6, 0],
    ] as $query => [$status, $rows, $forms]) {
        $response = providerInspect($root, $query);
        providerSame($status, $response['status'], "Page status $query");
        $observer = providerDocument($response['html']);
        providerSame($rows, $observer->query('//table[@id="provider-directory-table"]/tbody/tr')->length, "Rows in expected route $query");
        providerSame($forms, $observer->query('//main//form[@method="post"]')->length, "Original mutation forms $query");
        providerSame(1, count(preg_grep('~^SELECT id, code_panel, name_panel, status, type FROM marzban_panel ORDER BY position, id$~', $response['queries'])),
            'Existing ordered directory query');
        foreach (['fixture-code-sentinel-', 'fixture-secret-key', 'fixture-secret-password', 'fixture-secret-user', 'https://provider.fixture.invalid', 'legacy-opaque-state'] as $sentinel) {
            providerSame(false, str_contains($response['html'], $sentinel), "No extra database fields in HTML $query");
        }
        if ($query === '') {
            $links = iterator_to_array($observer->query('//table[@id="provider-directory-table"]/tbody//a'), false);
            providerSame([5, 8, 7, 21, 42, 67], array_map(static fn ($link): int => (int) substr($link->getAttribute('href'), 17), $links),
                'Existing row links and order');
            providerSame('نام ثبت نشده', $observer->evaluate('string((//tr[@data-sale="unknown"]/td[1])[2])'), 'Missing visible name');
            providerSame('۲', $observer->evaluate('string(//*[@data-provider-total="unknown"]/dd)'), 'Unknown sales counted');
            providerSame(true, str_contains($response['html'], 'تهران‌غرب &lt;نمونه&gt;'), 'Name escape retained');
        }
    }
    providerSame(303, providerInspect($root, '', 'anonymous')['status'], 'Guest gate');
    providerSame(403, providerInspect($root, '', 'staff')['status'], 'Staff gate');
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}
printf("REL-024 presenter and real directory/unchanged form routes passed on PHP %s.\n", PHP_VERSION);

if (($argv[1] ?? '') === '--benchmark') {
    $db = new ProviderFixturePdo('500');
    $rows = Faoxima\Admin\Web\Pages\PanelProviders::list($db);
    $times = [];
    for ($i = 0; $i < 9; $i++) {
        $start = hrtime(true);
        for ($j = 0; $j < 100; $j++) {
            ProviderDirectoryView::present($rows);
        }
        $times[] = (hrtime(true) - $start) / 1000000 / 100;
    }
    sort($times);
    printf("500-row provider projection: median %.3f ms.\n", $times[4]);
}
