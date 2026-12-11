<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Cron\Monitoring\PanelHealth;
use Faoxima\Cron\Monitoring\PanelHealthOverview;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function healthSame(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

final class HealthFixtureMissingColumn extends PDOException
{
    public function __construct()
    {
        parent::__construct('synthetic missing age evidence');
        $this->code = '42S22';
    }
}

final class HealthFixturePdo extends PDO
{
    public array $queries = [];
    public bool $listingFailure = false;
    public bool $renewalAgeUnavailable = false;

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        if ($this->listingFailure && str_contains($query, 'LEFT JOIN panel_health')) {
            throw new PDOException('synthetic health collection error');
        }
        if ($this->renewalAgeUnavailable && str_contains($query, 'created_at REGEXP')) {
            throw new HealthFixtureMissingColumn();
        }
        if (str_contains($query, 'FROM information_schema.COLUMNS')) {
            $query = "SELECT 'invoice', 'time_sell'";
        }
        // Execute the same joins and aggregates using SQLite and small adapters for MySQL date functions.
        $query = str_replace(['LEFT(created_at, 7)', 'TIMESTAMPDIFF(SECOND,'], ["SUBSTR(created_at, 1, 7)", "TIMESTAMPDIFF('SECOND',"], $query);
        $query = preg_replace('/CONVERT\(([^()]+) USING utf8mb4\) COLLATE utf8mb4_unicode_ci/', 'CAST($1 AS TEXT) COLLATE NOCASE', $query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

function healthFixtureDatabase(string $scenario): HealthFixturePdo
{
    $pdo = new HealthFixturePdo('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->sqliteCreateFunction('OCTET_LENGTH', static fn ($value) => $value === null ? null : strlen($value), 1);
    $pdo->sqliteCreateFunction('CHAR_LENGTH', static fn ($value) => $value === null ? null : mb_strlen($value, 'UTF-8'), 1);
    $pdo->sqliteCreateFunction('LPAD', static fn ($value, $size, $pad) => $value === null ? null : str_pad(substr($value, 0, $size), $size, $pad, STR_PAD_LEFT), 3);
    $pdo->sqliteCreateFunction('ASCII', static fn ($value) => $value === null ? null : (strlen($value) > 0 ? ord($value[0]) : 0), 1);
    $pdo->sqliteCreateFunction('REGEXP', static fn ($pattern, $value) => $value === null ? null : preg_match('~' . $pattern . '~', $value), 2);
    $pdo->sqliteCreateFunction('LAST_DAY', static fn ($date) => (new DateTimeImmutable($date, new DateTimeZone('UTC')))->modify('last day of this month')->format('Y-m-d'), 1);
    $pdo->sqliteCreateFunction('DAY', static fn ($date) => (int) substr($date, 8, 2), 1);
    $pdo->sqliteCreateFunction('TIMESTAMPDIFF', static function ($unit, $start, $end): int {
        $zone = new DateTimeZone('UTC');
        return (new DateTimeImmutable($end, $zone))->getTimestamp() - (new DateTimeImmutable($start, $zone))->getTimestamp();
    }, 3);
    $pdo->exec(<<<'SQL'
        CREATE TABLE admin (id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER);
        INSERT INTO admin VALUES ('101','fixture-admin','administrator','fixture-hash',NULL,0),
                                 ('102','fixture-staff','support','fixture-hash',NULL,0);
        CREATE TABLE setting (redis_enabled TEXT);
        INSERT INTO setting VALUES ('0');
        CREATE TABLE user (id TEXT, step TEXT, nav_state TEXT);
        INSERT INTO user VALUES ('101','home','');
        CREATE TABLE support_message (id INTEGER, Tracking TEXT, status TEXT);
        INSERT INTO support_message VALUES (7,'fixture-ticket','Unseen');
        CREATE TABLE marzban_panel (code_panel TEXT, name_panel TEXT, type TEXT, status TEXT);
        CREATE TABLE panel_health (panel_code TEXT, checked_at INTEGER, successful_at INTEGER, reachable INTEGER);
        CREATE TABLE queued_renewal (code_panel TEXT, status TEXT, created_at TEXT, legacy INTEGER, payment_ref TEXT);
        CREATE TABLE invoice (Status TEXT, Service_location TEXT, time_sell TEXT, name_product TEXT);
        SQL);
    $pdo->listingFailure = $scenario === 'error';
    $pdo->renewalAgeUnavailable = $scenario === 'age-unavailable';
    if ($scenario === 'empty') {
        return $pdo;
    }
    $panel = $pdo->prepare('INSERT INTO marzban_panel VALUES (?, ?, ?, ?)');
    $sample = $pdo->prepare('INSERT INTO panel_health VALUES (?, ?, ?, ?)');
    $now = time();
    foreach ([
        ['a', 'Atlas <نمونه>', 'active', -30, -30, 1],
        ['b', 'Bravo', 'active', -75, -280, 0],
        ['c', 'Cedar', 'active', -1500, -1500, 1],
        ['d', 'Delta', 'inactive', null, null, null],
        ['e', 'Echo', 'inactive', 240, 240, 1],
        ['f', 'Foxtrot', 'inactive', -50, null, 0],
    ] as [$code, $name, $sale, $age, $success, $reachable]) {
        $panel->execute([$code, $name, 'rebecca', $sale]);
        if ($age !== null) {
            $sample->execute([$code, $now + $age, $success === null ? null : $now + $success, $reachable]);
        }
    }
    $invoice = $pdo->prepare('INSERT INTO invoice VALUES (?, ?, ?, ?)');
    foreach ([
        ['active', 'Atlas <نمونه>', $now - 100], ['paid', 'Atlas <نمونه>', $now - 100], ['delivered', 'Atlas <نمونه>', $now - 100],
        ['unpaid', 'Bravo', $now - 90010], ['pending', 'Bravo', null], ['paid', 'Bravo', $now - 200000],
        ['pending', 'Cedar', '2025/03/07 12:00:00'], ['pending', 'Foxtrot', $now + 400], ['unpaid', 'Foxtrot', $now - 3605],
    ] as [$status, $name, $stamp]) {
        $invoice->execute([$status, $name, $stamp, 'fixture-plan']);
    }
    $renewal = $pdo->prepare('INSERT INTO queued_renewal VALUES (?, ?, ?, 0, NULL)');
    $wall = static fn (int $offset): string => gmdate('Y/m/d H:i:s', $now + 12600 + $offset);
    foreach ([
        ['b', 'retry', $wall(-7230)], ['b', 'completed', $wall(-200000)], ['c', 'pending', '2025/02/30 10:00:00'],
        ['c', 'reconciling', null], ['d', 'pending', $wall(-121)], ['d', 'processing', $wall(300)],
        ['d', 'retry', '0'], ['d', 'reconciling', 'unsupported'], ['a', 'completed', $wall(-400)],
    ] as $values) {
        $renewal->execute($values);
    }
    // Measure the request separately from test fixture creation.
    $pdo->queries = [];
    return $pdo;
}

final class HealthFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function healthFixtureSession(string $role): void
{
    Csrf::fx_session_start();
    PanelAccess::authenticate([
        'id_admin' => $role === 'admin' ? '101' : '102',
        'username' => $role === 'admin' ? 'fixture-admin' : 'fixture-staff',
        'rule' => $role === 'admin' ? 'administrator' : 'support',
        'password_hash' => 'fixture-hash',
    ]);
    $_SESSION['__faoxima_schema_ok'] = 1;
}

function healthPrepareWeb(string $root, ?string $beforePage = null, ?string $beforeCss = null): void
{
    $repo = dirname(__DIR__, 2);
    if (!mkdir($root, 0700) || !mkdir("$root/panel/css", 0700, true) || !mkdir("$root/sessions", 0700)) {
        throw new RuntimeException('Use a new fixture directory.');
    }
    foreach (['src', 'jdf.php', 'version'] as $name) {
        symlink("$repo/$name", "$root/$name");
    }
    foreach (['lib', 'js', 'fonts', 'logo'] as $name) {
        symlink("$repo/panel/$name", "$root/panel/$name");
    }
    foreach (new FilesystemIterator("$repo/panel/css") as $item) {
        if ($item->getFilename() !== 'activity.css') {
            symlink($item->getPathname(), "$root/panel/css/" . $item->getFilename());
        }
    }
    copy($beforeCss ?? "$repo/panel/css/activity.css", "$root/panel/css/activity.css");
    copy($beforePage ?? "$repo/panel/service_health.php", "$root/panel/service_health.php");
    copy("$repo/panel/header.php", "$root/panel/header.php");
    file_put_contents("$root/config.php", '<?php $pdo = $GLOBALS["rel018Database"] = healthFixtureDatabase($GLOBALS["rel018Scenario"]); $adminnumber = "101";');
    file_put_contents("$root/.rel018-fixture", '');
}

function healthFixturePage(string $root, string $scenario): void
{
    if (!is_file("$root/.rel018-fixture") || !in_array($scenario, ['full', 'empty', 'error', 'age-unavailable'], true)) {
        throw new RuntimeException('Use the prepared disposable health fixture.');
    }
    class_alias(HealthFixtureAdGate::class, Faoxima\Admin\Web\Support\AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/service_health.php';
    $GLOBALS['rel018Scenario'] = $scenario;
    require "$root/panel/service_health.php";
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || !is_file("$root/.rel018-fixture") || $_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(404);
        return true;
    }
    session_save_path("$root/sessions");
    if ($path === '/fixture-session') {
        healthFixtureSession(($_GET['role'] ?? '') === 'staff' ? 'staff' : 'admin');
        http_response_code(204);
    } elseif ($path === '/panel/service_health.php') {
        $scenario = $_GET['case'] ?? 'full';
        healthFixturePage($root, is_string($scenario) && in_array($scenario, ['full', 'empty', 'error', 'age-unavailable'], true) ? $scenario : 'full');
    } elseif ($path === '/panel/ad_api.php' && ($_GET['action'] ?? '') === 'modal') {
        header('Content-Type: application/json');
        echo '{"ok":false}';
    } elseif (preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._/-]+\z~', (string) $path) && !str_contains($path, '..')) {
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
    healthPrepareWeb($argv[2], $argv[3] ?? null, $argv[4] ?? null);
    exit;
}
if (($argv[1] ?? '') === '--inspect-page') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    session_save_path($argv[2] . '/sessions');
    ob_start();
    register_shutdown_function(static function (): void {
        $html = ob_get_clean();
        $queries = $GLOBALS['rel018Database']->queries ?? [];
        echo json_encode(['status' => http_response_code() ?: 200, 'html' => $html, 'queries' => $queries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    });
    if ($argv[4] !== 'anonymous') {
        healthFixtureSession($argv[4]);
    }
    healthFixturePage($argv[2], $argv[3]);
    exit;
}

function healthInspect(string $root, string $scenario, string $role): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--inspect-page', $root, $scenario, $role], [1 => ['pipe', 'w']], $pipes);
    healthSame(true, is_resource($process), 'Start page capture');
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    healthSame(0, proc_close($process), 'Render real fixture page');
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

$snapshot = 2000;
$samples = [
    ['checked_at' => 1100, 'reachable' => 1, 'status' => 'active', 'delivery_waiting' => '2', 'renewals' => 0],
    ['checked_at' => 1099, 'reachable' => 1],
    ['checked_at' => 2061, 'reachable' => 1],
    ['checked_at' => 2060, 'reachable' => 0],
    ['checked_at' => null, 'successful_at' => 1970],
    ['checked_at' => 1995, 'reachable' => 0, 'status' => 'inactive', 'renewals' => '3'],
];
$overview = PanelHealthOverview::present($samples, $snapshot);
healthSame($snapshot, $overview['snapshot'], 'Explicit snapshot');
healthSame(['success' => 1, 'failed' => 2, 'stale' => 2, 'waiting' => 1], $overview['totals'], 'Existing classification totals');
healthSame(array_map(static fn ($row) => PanelHealth::sampleState($row, $snapshot), $samples), array_column($overview['panels'], 'state'), 'Classifier parity');
healthSame(['current', 'aged', 'future', 'clock_skew', 'missing', 'current'], array_column($overview['panels'], 'sample_detail'), 'Missing, age and future explain source state');
healthSame(['active', 'inactive', 'inactive', 'inactive', 'inactive', 'inactive'], array_column($overview['panels'], 'sale'), 'Configured sale state independent of sample');
healthSame([2, 0, 0, 0, 0, 0], array_column($overview['panels'], 'orders'), 'Open orders remain a separate count');
healthSame([0, 0, 0, 0, 0, 3], array_column($overview['panels'], 'renewals'), 'Open renewals remain a separate count');
healthSame([3, 1, 1, 0, 2, 0], array_column($overview['panels'], 'priority'), 'Deterministic triage priorities');
healthSame(range(0, 5), array_column($overview['panels'], 'position'), 'Stable tie-break preserves listing order');

$root = sys_get_temp_dir() . '/rel018-' . bin2hex(random_bytes(6));
healthPrepareWeb($root);
try {
    $full = healthInspect($root, 'full', 'admin');
    healthSame(200, $full['status'], 'Administrator can view results');
    $doc = new DOMDocument();
    $doc->loadHTML('<?xml encoding="UTF-8">' . $full['html'], LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    $xpath = new DOMXPath($doc);
    $count = [];
    foreach ($xpath->query('//*[@data-health-total]') as $node) {
        $count[$node->getAttribute('data-health-total')] = $xpath->evaluate('string(dd)', $node);
    }
    healthSame(['success' => '۱', 'failed' => '۲', 'stale' => '۲', 'waiting' => '۱'], $count, 'Default totals remain global');
    $expected = [
        ['Atlas <نمونه>', 'success', 'active', '0', '0'], ['Bravo', 'failed', 'active', '2', '1'],
        ['Cedar', 'stale', 'active', '1', '2'], ['Delta', 'waiting', 'inactive', '0', '4'],
        ['Echo', 'stale', 'inactive', '0', '0'], ['Foxtrot', 'failed', 'inactive', '2', '0'],
    ];
    $actual = [];
    foreach ($xpath->query('//*[@id="fx-health-results"]/article') as $node) {
        $name = $xpath->evaluate('string(header/div/h2)', $node);
        $actual[] = [$name, ...array_map($node->getAttribute(...), ['data-state', 'data-sale', 'data-orders', 'data-renewals'])];
        healthSame('subscriptions.php?panel=' . rawurlencode($name), $xpath->evaluate('string(a/@href)', $node), 'Preserve authorized panel link');
    }
    healthSame($expected, $actual, 'Actual listing preserves order and excludes paid/delivered and completed renewal rows');
    healthSame(4, $xpath->query('//*[@data-age-state="known"]')->length, 'Known ages appear only in queues with grounded time evidence');
    healthSame(2, $xpath->query('//*[@data-age-state="unknown"]')->length, 'Queues with unusable times retain their totals');
    $noAge = healthInspect($root, 'age-unavailable', 'admin');
    healthSame(200, $noAge['status'], 'Missing age evidence keeps the dashboard available');
    healthSame(3, substr_count($noAge['html'], 'data-age-state="unavailable"'), 'Only the affected queue loses age evidence');
    healthSame(1, count(array_filter($full['queries'], static fn ($query) => str_contains($query, 'LEFT JOIN panel_health'))), 'One original listing statement');
    healthSame([], array_values(array_filter($full['queries'], static fn ($query) => !str_starts_with(ltrim($query), 'SELECT'))), 'Only read statements issued by the page');
    healthSame(1, $xpath->query('//*[@id="hdrBellWrap" and @data-notif-latest!="0"]')->length, 'Shared header still reads notifications');
    healthSame(1, $xpath->query('//main//a[@href="service.php?state=open"]')->length, 'Preserve operations link');
    healthSame(true, str_contains($full['html'], 'Atlas &lt;نمونه&gt;'), 'Escape source labels');
    foreach (['empty' => 'هنوز موقعیتی ثبت نشده', 'error' => 'دادهٔ پایش در دسترس نیست'] as $scenario => $message) {
        $view = healthInspect($root, $scenario, 'admin');
        healthSame(true, str_contains($view['html'], $message) && !str_contains($view['html'], 'data-health-total=')
            && !str_contains($view['html'], 'id="fx-health-filters"'), 'Distinguish empty and unavailable data');
    }
    foreach (['staff' => 403, 'anonymous' => 303] as $role => $status) {
        $view = healthInspect($root, 'full', $role);
        healthSame($status, $view['status'], 'Existing role gate: ' . $role);
        healthSame(0, count(array_filter($view['queries'], static fn ($query) => str_contains($query, 'LEFT JOIN panel_health'))), 'Denied role cannot load the listing');
    }
} finally {
    $paths = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($paths as $path) {
        $path->isDir() && !$path->isLink() ? rmdir($path->getPathname()) : unlink($path->getPathname());
    }
    rmdir($root);
}

if (($argv[1] ?? '') === '--benchmark') {
    $listing = array_fill(0, 1024, ['checked_at' => 1990, 'reachable' => 1, 'status' => 'active', 'delivery_waiting' => 2, 'renewals' => 1]);
    $legacy = $present = $peak = [];
    for ($i = 0; $i < 9; $i++) {
        $started = hrtime(true);
        $totals = ['success' => 0, 'failed' => 0, 'stale' => 0, 'waiting' => 0];
        foreach ($listing as $row) {
            $totals[PanelHealth::sampleState($row, $snapshot)]++;
        }
        $legacy[] = (hrtime(true) - $started) / 1e6;
        memory_reset_peak_usage();
        $baseline = memory_get_usage();
        $started = hrtime(true);
        $rendered = PanelHealthOverview::present($listing, $snapshot);
        $present[] = (hrtime(true) - $started) / 1e6;
        $peak[] = memory_get_peak_usage() - $baseline;
        healthSame($totals, $rendered['totals'], 'Benchmark preserves classification totals');
        unset($rendered);
    }
    sort($legacy, SORT_NUMERIC);
    sort($present, SORT_NUMERIC);
    printf("REL-018 PHP %s rows=%d legacy_median_ms=%.3f overview_median_ms=%.3f peak_php_delta_bytes=%d (9 samples)\n",
        PHP_VERSION, count($listing), $legacy[4], $present[4], max($peak));
}
printf("REL-018 presenter and real PHP administrator, empty, unavailable and denied captures passed on PHP %s.\n", PHP_VERSION);
