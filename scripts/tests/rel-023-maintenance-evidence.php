<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\MaintenanceEvidenceView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function maintenanceSame(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

final class MaintenanceFixturePdo extends PDO
{
    public array $queries = [];

    public function __construct(private readonly string $scenario)
    {
        parent::__construct('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $now = intdiv(time(), 60) * 60;
        // A separate clock makes the original issue predicate observable independently of presentation.
        $this->sqliteCreateFunction('UNIX_TIMESTAMP', static fn (): int => $now + 600, 0);
        $this->sqliteCreateFunction('UNIX_TIMESTAMP', static fn (mixed $value): mixed => $value, 1);
        $this->sqliteCreateFunction('CONCAT', static fn (...$parts): string => implode('', $parts), -1);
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
            CREATE TABLE marzban_panel (type TEXT);
            INSERT INTO marzban_panel VALUES ('rebecca');
            CREATE TABLE cron_task_state (
                task_key TEXT, job_key TEXT, worker INTEGER, workers INTEGER, state TEXT, outcome TEXT,
                lease_expires INTEGER, next_attempt_at INTEGER, updated_at INTEGER
            );
            CREATE TABLE cron_backup_delivery (
                id INTEGER, occurrence INTEGER, state TEXT, attempts INTEGER, created_at INTEGER, updated_at INTEGER
            );
            SQL);
        if ($scenario === 'empty') {
            return;
        }

        $job = parent::prepare('INSERT INTO cron_task_state VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $samples = [
            ['A', 'statusday', 1, 2, 'running', '', $now - 3600, 0, $now - 20],
            ['B', 'boundary clocks', 1, 1, 'running', '', $now + 300, 0, $now - 20],
            ['C', 'claimed unknown', 1, 1, 'claimed', '', 0, 0, $now - 25],
            ['D', '<b>fixture-job</b>', 1, 1, '<b>fixture-state</b>', '', 0, $now + 2000, $now - 30],
            ['E', 'sendmessage', 1, 1, 'uncertain', '', 0, 0, $now - 35],
            ['F', 'statusday', 1, 2, 'completed', 'completed', 0, 0, $now - 100],
            ['G', 'pending local', 1, 1, 'pending', '', 0, $now + 300, $now - 110],
            ['H', 'failed run', 1, 1, 'failed', '', 0, 0, $now - 130],
            ['I', 'not in issue filter', 1, 1, 'claimed', '', $now + 7200, 0, $now - 140],
        ];
        foreach ($samples as $row) {
            $job->execute($row);
        }
        for ($i = 1; $i <= 15; $i++) {
            $job->execute(["Old $i", "Earlier task $i", 1, 1, 'failed', '', 0, 0, $now - 1000 - $i]);
        }
        $backup = parent::prepare('INSERT INTO cron_backup_delivery VALUES (?, ?, ?, ?, ?, ?)');
        foreach (['sent', 'superseded', 'sent', 'sending', '<b>fixture-state</b>', 'pending'] as $index => $state) {
            $epoch = $now - 3000 + 300 * $index;
            $backup->execute([$index + 1, $epoch, $state, $index, $epoch + 2, $epoch + 12]);
        }
    }

    private function record(string $query): void
    {
        if (!str_starts_with(ltrim($query), 'SELECT ')) {
            throw new LogicException('Maintenance fixture allows data reads only.');
        }
        $this->queries[] = $query;
        $failure = match ($this->scenario) {
            'count' => str_starts_with($query, 'SELECT COUNT(*) FROM cron_task_state'),
            'job-list' => str_starts_with($query, 'SELECT job_key, worker, workers'),
            'history' => str_starts_with($query, 'SELECT CONCAT(job_key'),
            'backup-summary' => str_starts_with($query, 'SELECT UNIX_TIMESTAMP(MAX(created_at))'),
            'backup-list' => str_starts_with($query, 'SELECT occurrence, state, attempts'),
            default => false,
        };
        if ($failure) {
            throw new PDOException('synthetic read failure', 991);
        }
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

final class MaintenanceFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function maintenanceSession(string $role): void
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

function maintenancePrepare(string $root, ?string $before = null): void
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
    copy($before ?? "$repo/panel/maintenance.php", "$root/panel/maintenance.php");
    file_put_contents("$root/config.php", '<?php $pdo = $GLOBALS["maintenanceFixtureDb"] = new MaintenanceFixturePdo($GLOBALS["maintenanceScenario"]); $adminnumber = "101";');
    touch("$root/.rel023-fixture");
}

function maintenancePage(string $root): void
{
    if (!is_file("$root/.rel023-fixture")) {
        throw new RuntimeException('Use the prepared disposable fixture.');
    }
    class_alias(MaintenanceFixtureAdGate::class, Faoxima\Admin\Web\Support\AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/maintenance.php';
    $scenario = $_GET['fixture'] ?? '';
    $GLOBALS['maintenanceScenario'] = is_string($scenario) ? $scenario : '';
    require "$root/panel/maintenance.php";
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || !is_file("$root/.rel023-fixture") || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(404);
        return true;
    }
    session_save_path("$root/sessions");
    if ($path === '/fixture-session') {
        maintenanceSession(($_GET['role'] ?? '') === 'staff' ? 'staff' : 'admin');
        http_response_code(204);
    } elseif ($path === '/panel/maintenance.php') {
        maintenancePage($root);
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
    maintenancePrepare($argv[2], $argv[3] ?? null);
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
            'queries' => $GLOBALS['maintenanceFixtureDb']->queries ?? []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    });
    if ($argv[3] !== 'anonymous') {
        maintenanceSession($argv[3]);
    }
    maintenancePage($argv[2]);
    exit;
}

function maintenanceInspect(string $root, string $query = '', string $role = 'admin'): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--inspect-page', $root, $role, $query], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to render fixture page.');
    }
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    maintenanceSame(0, proc_close($process), 'Read-side capture');
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function maintenanceDocument(string $html): DOMXPath
{
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    return new DOMXPath($document);
}

$observed = 1700000000;
$testRows = [];
foreach ([$observed - 1, $observed, $observed + 1, 0, null, 'invalid'] as $lease) {
    $testRows[] = ['job_key' => 'Example', 'worker' => 2, 'workers' => 2, 'state' => 'running',
        'lease_expires' => $lease, 'changed' => $observed - 150, 'next_attempt_at' => 0];
}
$testRows[] = $testRows[0];
$testRows[6]['state'] = 'new-state';
$report = MaintenanceEvidenceView::jobs($testRows, ['Example#2' => $observed - 300], [], $observed);
maintenanceSame(['expired', 'boundary', 'remaining', 'unknown', 'unknown', 'unknown', null], array_column($report['rows'], 'lease'), 'One shared observation and strict expiry');
maintenanceSame(['running', 'running', 'running', 'running', 'running', 'running', 'unknown'], array_column($report['rows'], 'state'), 'Recorded states unchanged by leases');
maintenanceSame(1, $report['expired'], 'Only known active expired lease counted');
maintenanceSame(6, $report['groups']['running']['count'], 'State counts partition');
maintenanceSame(1699999700, $report['rows'][0]['success'], 'Worker-specific previous success');
maintenanceSame(null, MaintenanceEvidenceView::timestamp(true), 'Invalid timestamp');
maintenanceSame(['page' => 2, 'pages' => 2, 'perPage' => 15, 'offset' => 15], MaintenanceEvidenceView::jobPage(99, 24), 'Existing last-page clamp');
maintenanceSame(1, MaintenanceEvidenceView::jobPage(2, null)['page'], 'Count failure existing offset fallback');

$root = sys_get_temp_dir() . '/rel023-' . bin2hex(random_bytes(6));
maintenancePrepare($root);
try {
    foreach ([
        '' => [24, 15, 5, 5],
        'view=issues' => [19, 15, 5, 5],
        'view=issues&p=2' => [19, 4, 5, 5],
        'fixture=empty' => [0, 0, 0, 5],
        'fixture=count&p=2' => [null, 15, 5, 5],
        'fixture=job-list' => [24, null, 5, 4],
        'fixture=history' => [24, 15, 5, 5],
        'fixture=backup-summary' => [24, 15, 0, 4],
        'fixture=backup-list' => [24, 15, 0, 5],
    ] as $query => [$total, $jobs, $backups, $reads]) {
        $response = maintenanceInspect($root, $query);
        maintenanceSame(200, $response['status'], "Page status $query");
        $observer = maintenanceDocument($response['html']);
        $displayCount = static fn (?int $n): string => $n === null ? 'در دسترس نیست' : Faoxima\Admin\Web\Support\Pagination::fx_persian_num($n);
        maintenanceSame($displayCount($total), $observer->evaluate('string(//*[@id="maintenance-total"])'), "Filtered total $query");
        maintenanceSame($displayCount($jobs), $observer->evaluate('string(//*[@id="maintenance-shown"])'), "Rendered total $query");
        maintenanceSame($jobs ?? 0, $observer->query('//section[@aria-labelledby="maintenance-jobs-title"]//tbody/tr')->length, "Job row count $query");
        maintenanceSame($backups, $observer->query('//section[@aria-labelledby="maintenance-backups-title"]//tbody/tr')->length, "Backup row count $query");
        $evidenceSql = preg_grep('~FROM cron_(task_state|backup_delivery)~', $response['queries']);
        maintenanceSame($reads, count($evidenceSql), "Existing evidence statement sequence $query");
        if ($query === 'view=issues') {
            maintenanceSame(1, $observer->query('//*[@data-lease="remaining"]')->length, 'DB clock includes a locally unexpired lease');
            maintenanceSame(1, $observer->query('//*[@data-lease="expired"]')->length, 'Single expired lease on this page');
            maintenanceSame(true, str_contains(implode(' ', $evidenceSql), "lease_expires < UNIX_TIMESTAMP()"), 'SQL clock preserved');
            maintenanceSame('maintenance.php?view=issues&p=2', $observer->evaluate('string((//a[@class="mdt-page"])[1]/@href)'), 'Issues pagination preserved');
        }
        if ($query === '') {
            maintenanceSame(1, $observer->query('//*[@data-job-state="unknown"]')->length, 'Unknown recorded state is visible');
            maintenanceSame(false, str_contains($response['html'], '<b>fixture-job</b>'), 'Job label is escaped');
            maintenanceSame(2, $observer->query('//tr[contains(., "وضعیت روزانه")]//td[@data-label="آخرین اجرای موفق"]//time')->length, 'Success evidence retained for both records');
        }
        if ($query === 'fixture=history') {
            maintenanceSame('در دسترس نیست', $observer->evaluate('string((//td[@data-label="آخرین اجرای موفق"])[1])'), 'Failed historical read is not empty');
        }
        if (str_starts_with($query, 'fixture=backup-')) {
            $expected = $query === 'fixture=backup-list' ? 2 : 0;
            maintenanceSame($expected, $observer->query('//section[@aria-labelledby="maintenance-backups-title"]//dl//time')->length, 'Retain successful backup metadata only');
        }
    }
    maintenanceSame(303, maintenanceInspect($root, '', 'anonymous')['status'], 'Guest gate');
    maintenanceSame(403, maintenanceInspect($root, '', 'staff')['status'], 'Staff gate');
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}
printf("REL-023 presenter, observation boundaries and real maintenance page passed on PHP %s.\n", PHP_VERSION);

if (($argv[1] ?? '') === '--benchmark') {
    $rows = [...$testRows, ...$testRows, $testRows[0]];
    $timings = [];
    for ($i = 0; $i < 9; $i++) {
        $start = hrtime(true);
        for ($j = 0; $j < 1000; $j++) {
            MaintenanceEvidenceView::jobs($rows, [], [], $observed);
        }
        $timings[] = (hrtime(true) - $start) / 1000000;
    }
    sort($timings);
    printf("1,000 15-row presentations: median %.3f ms.\n", $timings[4]);
}
