<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\ServiceQueueView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Orders\Presentation\OrderDisplay;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

const QUEUE_TERM = 'موج & + # <نمونه>';

function queueSame(mixed $expected, mixed $actual, string $test): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($test . ': ' . var_export($actual, true));
    }
}

final class QueueFixturePdo extends PDO
{
    public array $queries = [];

    public function __construct()
    {
        parent::__construct('sqlite::memory:', options: [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $this->sqliteCreateFunction('REGEXP', static fn (string $pattern, ?string $value): int => (int) preg_match("~$pattern~", $value ?? ''), 2);
        $this->sqliteCreateFunction('FROM_UNIXTIME', static fn (int $value): int => $value, 1);
        $this->sqliteCreateFunction('STR_TO_DATE', static fn (?string $value): int|false => strtotime($value ?? ''), 2);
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
            CREATE TABLE service_other (id INTEGER, id_user TEXT, username TEXT, type TEXT, status TEXT, price TEXT, time TEXT, value TEXT);
            SQL);

        $insert = parent::prepare('INSERT INTO service_other VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        $now = intdiv(time() - 300, 60) * 60;
        foreach ([
            [18, 'wallet_renewal', 'paid'], [17, 'extend_user', 'done'], [16, 'extend_user', 'pending'],
            [15, 'change_location', 'review'], [14, '<b>fixture-type</b>', '<b>fixture-state</b>'],
            [13, 'extend_user', 'processing'], [12, 'transfertouser', 'pending'], [11, 'extra_user', 'applying'],
            [10, 'extra_user', 'manual_review'], [9, 'extend_user', 'failed'], [8, 'extend_user', 'pending'],
            [7, 'extend_user', 'completed'], [6, 'extend_user', 'review'], [5, 'extend_user', 'processing'],
            [4, 'extend_user', 'pending'], [3, 'extend_user', 'review'], [2, null, null], [1, 'extend_user', 'pending'],
        ] as [$id, $type, $state]) {
            $name = $type === 'extend_user' ? QUEUE_TERM . " $id" : "fixture-$id";
            $value = in_array($id, [12, 15], true) ? '{"invoice_id":"receipt # 42+","old_panel":"Old","new_panel":"New"}' : '{}';
            $time = $id === 1 ? $now - 40 * 86400 : $now;
            $insert->execute([$id, '404', $name, $type, $state, $id === 18 ? '9000.5' : '0', $time, $value]);
        }
    }

    private function record(string $query): void
    {
        if (!str_starts_with(ltrim($query), 'SELECT ')) {
            throw new LogicException('Queue fixture allows data reads only.');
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

final class QueueFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function queueSession(string $role): void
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

function queuePrepare(string $root, ?string $baseline = null): void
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
    copy($baseline ?? "$repo/panel/service.php", "$root/panel/service.php");
    file_put_contents("$root/config.php", '<?php $pdo = $GLOBALS["queueFixtureDb"] = new QueueFixturePdo(); $adminnumber = "101";');
    touch("$root/.rel022-fixture");
}

function queuePage(string $root): void
{
    if (!is_file("$root/.rel022-fixture")) {
        throw new RuntimeException('Use the prepared disposable fixture.');
    }
    class_alias(QueueFixtureAdGate::class, Faoxima\Admin\Web\Support\AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/service.php';
    require "$root/panel/service.php";
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || !is_file("$root/.rel022-fixture") || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET') {
        http_response_code(404);
        return true;
    }
    session_save_path("$root/sessions");
    if ($path === '/fixture-session') {
        queueSession(($_GET['role'] ?? '') === 'staff' ? 'staff' : 'admin');
        http_response_code(204);
    } elseif ($path === '/panel/service.php') {
        queuePage($root);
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
    queuePrepare($argv[2], $argv[3] ?? null);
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
            'queries' => $GLOBALS['queueFixtureDb']->queries ?? []], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    });
    if ($argv[3] !== 'anonymous') {
        queueSession($argv[3]);
    }
    queuePage($argv[2]);
    exit;
}

function queueInspect(string $root, string $query = '', string $role = 'admin'): array
{
    $process = proc_open([PHP_BINARY, __FILE__, '--inspect-page', $root, $role, $query], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to render fixture page.');
    }
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    queueSame(0, proc_close($process), 'Read-side capture');
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function queueDocument(string $html): DOMXPath
{
    $document = new DOMDocument();
    $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    return new DOMXPath($document);
}

function queueHrefQuery(string $href): array
{
    parse_str((string) parse_url($href, PHP_URL_QUERY), $params);
    return $params;
}

function queueRows(DOMXPath $doc): array
{
    return array_map(static fn (DOMElement $row): string => $row->getAttribute('data-detail-title'),
        iterator_to_array($doc->query('//*[@id="servicesTable"]/tbody/tr'), false));
}

function queueTypes(DOMXPath $doc): array
{
    $types = [];
    foreach ($doc->query('//dl[@aria-labelledby="service-queue-types"]/div') as $element) {
        $types[$doc->evaluate('string(dt)', $element)] = $doc->evaluate('string(dd)', $element);
    }
    return $types;
}

$baseRows = [
    ['type' => 'wallet_renewal', 'status' => 'paid', 'price' => '9000.5'],
    ['type' => 'extend_user', 'status' => 'completed', 'price' => '0'],
    ['type' => '<b>fixture-type</b>', 'status' => '', 'price' => null],
    ['type' => null, 'status' => 'custom', 'price' => null],
];
$model = ServiceQueueView::present($baseRows, ['state' => 'open', 'status' => 'extend_user', 'q' => QUEUE_TERM,
    'dfrom' => '1405/09/01', 'dto' => '1405/09/21', 'ddays' => '7', 'dpreset' => '1m', 'p' => 3], true);
queueSame([2, 1, 1], array_column($model['types'], 'count'), 'Count same operation presentation label once per row');
queueSame('تمدید اشتراک', $model['types'][0]['label'], 'Wallet and legacy renewals share display semantics');
queueSame(array_map(static fn ($row) => OrderDisplay::webOperation($row['type'], $row['status'], $row['price']), $baseRows),
    $model['displays'], 'Original row display retained for every row');
queueSame(['q' => QUEUE_TERM, 'status' => 'extend_user', 'dfrom' => '1405/09/01', 'dto' => '1405/09/21'],
    queueHrefQuery($model['all_href']), 'Scope switch preserves active filters and restarts paging');
queueSame('service.php?state=open', $model['reset_href'], 'Reset keeps open scope');
queueSame(['ddays' => 7], ServiceQueueView::present([], ['ddays' => '7', 'dpreset' => '1m'], false)['date'], 'Relative date wins over preset');

foreach (['https://fixture.invalid/sub/example', '600f383a-dc8b-4181-a558-a552246d4960', str_repeat('x', 2049)] as $query) {
    $private = ServiceQueueView::present([], ['q' => $query, 'status' => 'extra_user', 'dpreset' => '24h'], false);
    queueSame(true, $private['search_omitted'], 'Non-portable search stays out of new scope URLs');
    queueSame(['status' => 'extra_user', 'dpreset' => '24h', 'state' => 'open'],
        queueHrefQuery($private['open_href']), 'Retain the compatible date and type');
}

$root = sys_get_temp_dir() . '/rel022-' . bin2hex(random_bytes(6));
queuePrepare($root);
try {
    $read = static function (string $query = '', string $role = 'admin') use ($root): DOMXPath {
        $result = queueInspect($root, $query, $role);
        queueSame(200, $result['status'], 'Authorized real page');
        queueSame(2, count(preg_grep('~^SELECT (?:COUNT\(\*\)|\*) FROM service_other WHERE~', $result['queries'])),
            'Existing operations count and bounded page only');
        return queueDocument($result['html']);
    };
    $all = $read();
    queueSame(['عملیات #18', 'عملیات #17', 'عملیات #16', 'عملیات #15', 'عملیات #14'], queueRows($all), 'All order and identity');
    queueSame(['تمدید اشتراک' => '۳', 'تغییر موقعیت' => '۱', '<b>fixture-type</b>' => '۱'], queueTypes($all), 'Visible page types and escaping');
    foreach (['paid', 'completed', 'processing', 'review', 'unknown'] as $group) {
        queueSame('۱', $all->evaluate('string(//*[@data-overview-group="' . $group . '"]/dd)'), "Distinct state $group");
    }

    $q = http_build_query(['q' => QUEUE_TERM, 'status' => 'extend_user', 'state' => 'open', 'dpreset' => '1w', 'p' => 2]);
    $open = $read($q);
    queueSame(['عملیات #4', 'عملیات #3'], queueRows($open), 'Page two stays bounded and sorted');
    queueSame(['تمدید اشتراک' => '۲'], queueTypes($open), 'Only second page contributes to summary');
    queueSame('۷', $open->evaluate('string(//*[@id="service-queue-total"])'), 'Filtered whole-list total');
    $scope = $open->evaluate('string(//nav[@aria-label="دامنهٔ عملیات"]/a[1]/@href)');
    queueSame(['q' => QUEUE_TERM, 'status' => 'extend_user', 'dpreset' => '1w'],
        queueHrefQuery($scope), 'Encoded filters and fresh page when switching to all');
    queueSame('service.php?state=open', $open->evaluate('string(//a[contains(@class,"invoice-reset")]/@href)'), 'Open reset link');
    queueSame(['q' => QUEUE_TERM, 'state' => 'open', 'dpreset' => '1w', 'status' => 'extend_user', 'p' => '1'],
        queueHrefQuery($open->evaluate('string((//a[@class="mdt-page"])[1]/@href)')), 'Existing pagination carries filters');

    $empty = $read('status=transfertouser&q=absent&dpreset=bogus');
    queueSame([], queueRows($empty), 'No matching operations');
    queueSame([], queueTypes($empty), 'No fabricated groups on empty result');
    queueSame(['q' => 'absent', 'status' => 'transfertouser', 'state' => 'open'],
        queueHrefQuery($empty->evaluate('string(//nav[@aria-label="دامنهٔ عملیات"]/a[2]/@href)')), 'Ignore unapplied date');
    $staff = $read('state=open', 'staff');
    queueSame(['عملیات #16', 'عملیات #15', 'عملیات #13', 'عملیات #12', 'عملیات #8'], queueRows($staff), 'Staff read scope');
    queueSame(0, $staff->query('//button[@form="reconcileMove"] | //input[@name="ids[]"]')->length, 'Staff action boundary');
    queueSame(303, queueInspect($root, '', 'anonymous')['status'], 'Guest access gate');
} finally {
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($entries as $item) {
        $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
}
printf("REL-022 queue presenter and real PHP render passed on PHP %s.\n", PHP_VERSION);

if (($argv[1] ?? '') === '--benchmark') {
    $rows = [...$baseRows, $baseRows[0]];
    $legacy = [];
    $candidate = [];
    for ($i = 0; $i < 9; $i++) {
        $start = hrtime(true);
        for ($j = 0; $j < 1000; $j++) {
            foreach ($rows as $row) {
                OrderDisplay::webOperation($row['type'], $row['status'], $row['price']);
            }
        }
        $legacy[] = (hrtime(true) - $start) / 1000000;
        $start = hrtime(true);
        for ($j = 0; $j < 1000; $j++) {
            ServiceQueueView::present($rows, ['status' => 'extend_user', 'q' => QUEUE_TERM, 'dpreset' => '1w'], true);
        }
        $candidate[] = (hrtime(true) - $start) / 1000000;
    }
    sort($legacy);
    sort($candidate);
    printf("1,000 five-row pages: raw OrderDisplay median %.2f ms, presenter including links/counts %.2f ms.\n", $legacy[4], $candidate[4]);
}
