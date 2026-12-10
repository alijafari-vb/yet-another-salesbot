<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Pages\FinancialRequestReviewView;
use Faoxima\Admin\Web\Support\AdRedirect;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function requestSame(mixed $actual, mixed $expected, string $where): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($where . ': ' . var_export($actual, true));
    }
}

final class RequestFixturePdo extends PDO
{
    public array $queries = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        $query = preg_replace('~CONVERT\((.*?) USING utf8mb4\) COLLATE utf8mb4_unicode_ci~s', 'CAST($1 AS TEXT) COLLATE NOCASE', $query);
        $query = str_replace(['BINARY c.id_invoice', 'BINARY invoice.id_invoice', 'stamp BETWEEN ? AND ?'],
            ['c.id_invoice', 'invoice.id_invoice', 'stamp BETWEEN CAST(? AS INTEGER) AND CAST(? AS INTEGER)'], $query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        if (str_contains($query, 'information_schema.COLUMNS')) {
            $query = "SELECT m.name, p.name FROM sqlite_master m JOIN pragma_table_info(m.name) p
                WHERE m.name IN ('Payment_report','cancel_service','invoice')";
        } elseif ($query === "SHOW TABLES LIKE 'card_sms_payment'") {
            $query = "SELECT name FROM sqlite_master WHERE name = 'card_sms_payment'";
        }
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->queries[] = $statement;
        return parent::exec($statement);
    }
}

function requestDatabase(): RequestFixturePdo
{
    $pdo = new RequestFixturePdo('sqlite::memory:', options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->sqliteCreateFunction('REGEXP', static fn (string $pattern, ?string $value): int => (int) preg_match("~$pattern~", $value ?? ''), 2);
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn (?string $value): int|false => strtotime($value ?? ''), 1);
    $pdo->exec(<<<'SQL'
        CREATE TABLE admin (id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER);
        INSERT INTO admin VALUES
            ('101', 'fixture-admin', 'administrator', 'fixture-hash', NULL, 0),
            ('102', 'fixture-staff', 'support', 'fixture-hash', NULL, 0),
            ('103', 'fixture-seller', 'seller', 'fixture-hash', NULL, 0);
        CREATE TABLE user (id TEXT, step TEXT, nav_state TEXT);
        CREATE TABLE setting (redis_enabled TEXT);
        INSERT INTO setting VALUES ('0');
        CREATE TABLE marzban_panel (type TEXT);
        INSERT INTO marzban_panel VALUES ('marzban');
        CREATE TABLE support_message (id INTEGER, Tracking TEXT, status TEXT);
        CREATE TABLE invoice (
            id_invoice TEXT, id_user TEXT, username TEXT, Status TEXT, name_product TEXT, price_product TEXT, time_sell TEXT
        );
        INSERT INTO invoice VALUES ('nat &/04', '404', 'fixture-national', 'nm_refund_pending', 'نمونه', '1100', '1750000080');
        CREATE TABLE Payment_report (
            id INTEGER, id_order TEXT, id_user TEXT, id_invoice TEXT, payment_Status TEXT, price TEXT,
            time TEXT, Payment_Method TEXT, source TEXT, dec_not_confirmed TEXT
        );
        INSERT INTO Payment_report VALUES
            (1, 'bank &/01', '404', '', 'waiting', '2500', '1750000110', 'cart to cart', 'miniapp', ''),
            (2, 'sms &/02', '405', '', 'paid', '3500', '1750000100', 'cart to cart', 'bot', ''),
            (3, 'pv &/03', '404', '', 'reject', '1500', '1750000090', 'carttocart_pv', 'bot', 'fixture reason'),
            (6, '', '409', '', 'pending', '900', '1750000060', '', 'bot', ''),
            (7, 'coin <7>', '410', '', '<unknown>', '1300', '1750000050', 'plisio', 'miniapp', ''),
            (9, 'manual &/09', '404', '', 'waiting', '750', '1750000030', 'cart to cart', 'bot', '');
        CREATE TABLE card_sms_payment (id_order TEXT);
        INSERT INTO card_sms_payment VALUES ('sms &/02');
        CREATE TABLE cancel_service (
            id INTEGER, id_user TEXT, username TEXT, id_invoice TEXT, status TEXT, request_kind TEXT,
            requested_at INTEGER, resolved_at TEXT, refund_amount TEXT, description TEXT
        );
        INSERT INTO cancel_service VALUES
            (5, '407', 'fixture-subscription', 'svc &/05', 'accept', 'refund', 1750000070, NULL, '450', 'synthetic closed'),
            (8, '', 'fixture-missing-order', '', '', 'refund', 1750000040, NULL, NULL, ''),
            (10, '404', 'fixture-pending', 'svc &/10', 'waiting', 'refund', 1750000020, NULL, NULL, '');
        SQL);
    $pdo->queries = [];
    return $pdo;
}

final class RequestFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function requestSession(string $role): void
{
    [$id, $username, $rule] = match ($role) {
        'staff' => ['102', 'fixture-staff', 'support'],
        'seller' => ['103', 'fixture-seller', 'seller'],
        default => ['101', 'fixture-admin', 'administrator'],
    };
    Csrf::fx_session_start();
    PanelAccess::authenticate(['id_admin' => $id, 'username' => $username, 'rule' => $rule, 'password_hash' => 'fixture-hash']);
    $_SESSION['__faoxima_schema_ok'] = 1;
}

function requestPrepare(string $root): void
{
    $repo = dirname(__DIR__, 2);
    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) {
        throw new RuntimeException('Use a new fixture directory.');
    }
    foreach (['src', 'jdf.php', 'version', 'vendor'] as $name) {
        symlink($repo . '/' . $name, $root . '/' . $name);
    }
    foreach (['lib', 'css', 'js', 'fonts', 'logo'] as $name) {
        symlink($repo . '/panel/' . $name, $root . '/panel/' . $name);
    }
    foreach (['cancelService.php', 'header.php'] as $name) {
        copy($repo . '/panel/' . $name, $root . '/panel/' . $name);
    }
    copy($repo . '/function.php', $root . '/function.php');
    file_put_contents($root . '/config.php', '<?php $pdo = requestDatabase(); $adminnumber = "101";');
    file_put_contents($root . '/.core019-fixture', '');
}

function requestPage(string $root): array
{
    global $pdo;
    if (!is_file($root . '/.core019-fixture')) {
        throw new RuntimeException('Missing synthetic fixture marker.');
    }
    class_alias(RequestFixtureAdGate::class, AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/cancelService.php';
    require $root . '/panel/cancelService.php';
    return $pdo->queries;
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        || !is_file($root . '/.core019-fixture') || $_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(404);
        return true;
    }
    if ($path === '/fixture-session') {
        requestSession((string) ($_GET['role'] ?? 'admin'));
        header('Location: /panel/cancelService.php', true, 303);
        return true;
    }
    if ($path === '/panel/cancelService.php') {
        requestPage($root);
        return true;
    }
    if (preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._-]+\z~', $path)) {
        return false;
    }
    http_response_code(404);
    return true;
}

$action = $argv[1] ?? '';
if ($action === '--prepare-web') {
    requestPrepare($argv[2]);
    exit;
}
if ($action === '--inspect') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    parse_str($argv[3], $_GET);
    session_save_path($argv[2] . '/sessions');
    requestSession('admin');
    ob_start();
    $queries = requestPage($argv[2] . '/web');
    $html = ob_get_clean();
    echo json_encode(['html' => $html, 'queries' => $queries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

function requestInspect(string $root, string $query): array
{
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=E_ALL', __FILE__, '--inspect', $root, $query],
        [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch the archive fixture.');
    }
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    requestSame(proc_close($process), 0, 'Fixture process status');
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

function requestDocument(string $html): DOMXPath
{
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
    return new DOMXPath($dom);
}

function requestSignature(DOMXPath $doc, array $queries): array
{
    $rows = [];
    foreach ($doc->query('//table[@id="requestsTable"]//tr[@data-detail-row]') as $row) {
        $links = [];
        foreach ($doc->query('.//a[@href]', $row) as $link) {
            $links[] = $link->getAttribute('href');
        }
        $columns = [];
        foreach ($doc->query('./td[position() > 2 and position() < 10]', $row) as $cell) {
            $columns[] = trim($cell->textContent);
        }
        $rows[$row->getAttribute('data-detail-title')] = ['links' => $links, 'data' => $columns];
    }
    $forms = [];
    foreach ($doc->query('//form[@action="cancelService.php"]') as $form) {
        $controls = [];
        foreach ($doc->query('.//input | .//button', $form) as $control) {
            $name = $control->getAttribute('name');
            $controls[] = [
                $control->nodeName, $control->getAttribute('type'), $name,
                $name === '_csrf' ? (int) ($control->getAttribute('value') !== '') : $control->getAttribute('value'),
                $control->hasAttribute('disabled'),
            ];
        }
        $forms[] = [$form->getAttribute('method'), $form->getAttribute('id'), $controls];
    }
    $links = [];
    foreach ($doc->query('//a[@href][not(ancestor::section[@aria-labelledby="request-review-title"])]') as $link) {
        $links[] = $link->getAttribute('href');
    }
    return compact('queries', 'rows', 'forms', 'links');
}

$scenarios = [
    'first' => ['', ['bank &/01', 'sms &/02', 'pv &/03', 'nat &/04', 'C5'], ['1', '1', '1', '2', '0']],
    'next' => ['p=2', ['6', 'coin <7>', 'C8', 'manual &/09', 'C10'], ['1', '0', '1', '1', '2']],
    'receipts' => ['type=receipt', ['bank &/01', 'pv &/03', 'manual &/09'], ['2', '0', '1', '0', '0']],
    'refund' => ['type=refund', ['C5', 'C8', 'C10'], ['0', '0', '0', '2', '1']],
    'national' => ['type=national', ['nat &/04'], ['0', '0', '0', '1', '0']],
    'scoped' => ['type=receipt&q=404&status=wait&dfrom=1404%2F03%2F24&dto=1404%2F03%2F26&p=99',
        ['bank &/01', 'manual &/09'], ['2', '0', '0', '0', '0']],
    'unknown' => ['type=unknown&status=unknown&dpreset=bogus&q=coin+%3C7%3E', ['coin <7>'], ['0', '0', '1', '0', '0']],
    'empty' => ['q=fixture-absent', [], []],
];

$root = sys_get_temp_dir() . '/core019-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root . '/sessions', 0700);
requestPrepare($root . '/web');
try {
    $signatures = [];
    foreach ($scenarios as $case => [$query, $ids, $counts]) {
        $result = requestInspect($root, $query);
        $doc = requestDocument($result['html']);
        $signature = requestSignature($doc, $result['queries']);
        $signatures[$case] = $signature;
        requestSame(array_map('strval', array_keys($signature['rows'])), $ids, "$case row order");
        requestSame(count(array_filter($signature['queries'], static fn (string $sql): bool => str_contains($sql, ') records WHERE 1=1'))), 2,
            "$case existing bounded queries");
        requestSame((bool) array_filter($signature['queries'], static fn (string $sql): bool => preg_match('/\A(?:UPDATE|DELETE|INSERT|CREATE|ALTER)\b/i', $sql) === 1),
            false, "$case read path");
        if ($action === '--capture') {
            continue;
        }
        $number = Faoxima\Admin\Web\Support\Pagination::fx_persian_num(...);
        $actualCounts = array_map(static fn (DOMElement $node): string => $node->textContent, iterator_to_array($doc->query('//dd[@data-review-count]')));
        requestSame($actualCounts, array_map($number, $counts), "$case current-page group counts");
        if ($case === 'scoped') {
            $shortcut = $doc->query('//nav[@class="request-review__filters"]/a')->item(1)->getAttribute('href');
            parse_str(parse_url($shortcut, PHP_URL_QUERY), $params);
            requestSame($params, ['q' => '404', 'status' => 'wait', 'dfrom' => '1404/03/24', 'dto' => '1404/03/26', 'type' => 'refund'],
                'Archive filter semantics, no stale pagination');
        }
        if ($case === 'unknown') {
            requestSame($doc->query('//nav[@class="request-review__filters"]/a')->item(0)->getAttribute('href'),
                'cancelService.php?q=coin+%3C7%3E&type=receipt', 'Unrecognized status/date/type are not propagated');
        }
    }

    if ($action === '--capture') {
        echo json_encode($signatures, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }
    requestSame(array_column($signatures['first']['rows'], 'links'), [
        ['receipts.php?order=bank%20%26%2F01', 'user.php?id=404'],
        ['forapp.php?order=sms%20%26%2F02', 'user.php?id=405'],
        ['payment.php?q=pv%20%26%2F03', 'user.php?id=404'],
        ['refund_review.php?national=nat%20%26%2F04', 'user.php?id=404'],
        ['refund_review.php?id=5', 'user.php?id=407'],
    ], 'Existing row destination identities');
    $bulk = array_values(array_filter($signatures['first']['forms'], static fn (array $form): bool => $form[1] === 'bulk-form'))[0];
    $controls = array_values(array_filter($bulk[2], static fn (array $control): bool => in_array($control[2], ['ids[]', 'delete_request'], true)));
    requestSame(array_column($controls, 3), ['pr:3', 'pr:3', 'cs:5', 'cs:5'], 'Allowed delete tokens only');
    requestSame(FinancialRequestReviewView::destination(['order' => '0', 'stKey' => 'wait']), [
        'group' => 'none', 'label' => 'بررسی در ربات مدیر', 'href' => null,
    ], 'Legacy empty order and pending bot hint');
    requestSame(FinancialRequestReviewView::destination([]), [
        'group' => 'none', 'label' => 'بدون مسیر بررسی وب', 'href' => null,
    ], 'Unknown row has no invented destination');
    printf("CORE-019 financial request review passed on PHP %s (%d rendered pages).\n", PHP_VERSION, count($scenarios));
} finally {
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        if ($file->isDir() && !$file->isLink()) {
            rmdir($file->getPathname());
        } else {
            unlink($file->getPathname());
        }
    }
    rmdir($root);
}
