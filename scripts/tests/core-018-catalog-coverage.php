<?php

declare(strict_types=1);

use Faoxima\Admin\Web\Support\AdRedirect;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Orders\Catalog\CatalogCoverage;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function coverageSame(mixed $actual, mixed $expected, string $where): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($where . ': ' . var_export($actual, true));
    }
}

final class CoverageFixturePdo extends PDO
{
    public array $queries = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        if (str_contains($query, 'INFORMATION_SCHEMA.COLUMNS')) {
            $query = "SELECT 1 WHERE :t IN ('marzban_panel', 'category') AND :c = 'position'";
        }
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->queries[] = $statement;
        return parent::exec($statement);
    }
}

function coverageDatabase(): CoverageFixturePdo
{
    $pdo = new CoverageFixturePdo('sqlite::memory:', options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->sqliteCreateFunction('FIND_IN_SET', static function (string $needle, ?string $list): int {
        $index = array_search($needle, explode(',', $list ?? ''), true);
        return $index === false ? 0 : $index + 1;
    }, 2);
    $pdo->exec(<<<'SQL'
        CREATE TABLE admin (
            id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER
        );
        INSERT INTO admin VALUES
            ('101', 'fixture-admin', 'administrator', 'fixture-hash', NULL, 0),
            ('102', 'fixture-staff', 'support', 'fixture-hash', NULL, 0);
        CREATE TABLE user (id TEXT, step TEXT, nav_state TEXT);
        CREATE TABLE setting (redis_enabled TEXT);
        INSERT INTO setting VALUES ('0');
        CREATE TABLE invoice (time_sell TEXT, status TEXT, name_product TEXT);
        CREATE TABLE support_message (id INTEGER, Tracking TEXT, status TEXT);
        CREATE TABLE marzban_panel (id INTEGER, name_panel TEXT, type TEXT, position INTEGER);
        INSERT INTO marzban_panel VALUES (1, 'east', 'marzban', 1), (2, 'west', 'rebecca', 2);
        CREATE TABLE category (id INTEGER, remark TEXT, position INTEGER);
        INSERT INTO category VALUES (1, 'standard', 1), (2, '0', 2);
        CREATE TABLE product (
            id INTEGER, name_product TEXT, code_product TEXT, agent TEXT, price_product TEXT, role_prices TEXT,
            category TEXT, Location TEXT, Volume_constraint TEXT, Service_time TEXT, position INTEGER
        );
        INSERT INTO product VALUES
            (1, 'Alpha مشترک', 'alpha', 'allusers', '5000', '{"n":"0","n2":"4500.50"}', 'standard, standard', 'east', '20', '30', 1),
            (2, 'Beta customer', 'beta', 'f', '0', NULL, 'standard', '/all', '0', '0', 2),
            (3, 'Gamma & reseller', 'gamma', ' n, n2 ', '2250', '{"n":"bad"}', '0,alias', 'east,ghost', '5', '20', 3),
            (4, 'Delta legacy', 'delta', 'historical', '100', '{broken', '', '', NULL, 'bad', 4),
            (5, 'Epsilon reseller', 'epsilon', 'n2', NULL, '{}', 'missing', '/all,west', '2', '4', 5),
            (6, 'Zeta reseller', 'zeta', 'n', '1750', '{"n":null}', 'standard', 'west', '20', '30', 0);
        SQL);
    $pdo->queries = [];
    return $pdo;
}

final class CoverageAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function coveragePrepare(string $root): void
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
    foreach (['product.php', 'header.php'] as $name) {
        copy($repo . '/panel/' . $name, $root . '/panel/' . $name);
    }
    copy($repo . '/function.php', $root . '/function.php');
    file_put_contents($root . '/config.php', '<?php $pdo = coverageDatabase(); $adminnumber = "101";');
    file_put_contents($root . '/.core018-fixture', '');
}

function coverageSession(string $role): void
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

function coveragePage(string $root): array
{
    global $pdo;
    if (!is_file($root . '/.core018-fixture')) {
        throw new RuntimeException('Missing synthetic fixture marker.');
    }
    class_alias(CoverageAdGate::class, AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/product.php';
    require $root . '/panel/product.php';
    return $pdo->queries;
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        || !is_file($root . '/.core018-fixture') || $_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(404);
        return true;
    }
    if ($path === '/fixture-session') {
        coverageSession(($_GET['role'] ?? '') === 'staff' ? 'staff' : 'admin');
        header('Location: /panel/product.php', true, 303);
        return true;
    }
    if ($path === '/panel/product.php') {
        coveragePage($root);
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
    coveragePrepare($argv[2]);
    exit;
}
if ($action === '--inspect-page') {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    parse_str($argv[4], $_GET);
    session_save_path($argv[2] . '/sessions');
    coverageSession($argv[3]);
    ob_start();
    $queries = coveragePage($argv[2] . '/web');
    $html = ob_get_clean();
    echo json_encode(['html' => $html, 'queries' => $queries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === '--benchmark') {
    $db = coverageDatabase();
    $rows = $db->query('SELECT * FROM product ORDER BY id LIMIT 5')->fetchAll();
    $samples = [];
    for ($batch = 0; $batch <= 9; ++$batch) {
        $start = hrtime(true);
        for ($i = 0; $i < 5000; ++$i) {
            CatalogCoverage::summarize($rows, ['standard', '0'], ['east' => 'marzban', 'west' => 'rebecca']);
        }
        $samples[] = (hrtime(true) - $start) / 5000 / 1000;
    }
    array_shift($samples);
    sort($samples);
    printf("Five-row summary: %.3f µs median (%.3f–%.3f).\n", $samples[4], $samples[0], $samples[8]);
    exit;
}

function coverageInspect(string $root, string $role, string $query): array
{
    $process = proc_open([PHP_BINARY, '-d', 'error_reporting=E_ALL', __FILE__, '--inspect-page', $root, $role, $query],
        [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not launch the product view fixture.');
    }
    $json = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    coverageSame(proc_close($process), 0, 'Product view process status');
    return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
}

$root = sys_get_temp_dir() . '/core018-' . bin2hex(random_bytes(6));
mkdir($root, 0700);
mkdir($root . '/sessions', 0700);
coveragePrepare($root . '/web');
try {
    $scenarios = [
        'all' => ['admin', '', ['1', '2', '3', '4', '5'], 6],
        'next' => ['admin', 'p=2', ['6'], 6],
        'retail' => ['staff', 'role=f', ['1', '2'], 2],
        'reseller' => ['admin', 'role=n', ['1', '3', '6'], 3],
        'advanced' => ['staff', 'role=n2', ['1', '3', '5'], 3],
        'search' => ['admin', 'q=Gamma+%26&role=n&p=99', ['3'], 1],
        'none' => ['staff', 'q=absent', [], 0],
    ];
    $results = [];
    foreach ($scenarios as $label => [$role, $query, $ids, $total]) {
        $result = coverageInspect($root, $role, $query);
        $results[$label] = $result;
        preg_match_all('~<bdi class="product-id">#(\d+)</bdi>~', $result['html'], $matches);
        coverageSame($matches[1], $ids, "$label visible rows");
        $listQueries = array_values(array_filter($result['queries'], static fn (string $sql): bool => str_contains($sql, ' FROM product WHERE ')));
        coverageSame(count($listQueries), 2, "$label existing count and list only");
        coverageSame(str_starts_with($listQueries[0], 'SELECT COUNT(*)'), true, "$label count query");
        coverageSame(str_contains($listQueries[1], 'LIMIT :perPage OFFSET :offset'), true, "$label bounded list");
        if ($action === '--capture') {
            continue;
        }
        $number = Faoxima\Admin\Web\Support\Pagination::fx_persian_num(...);
        coverageSame(str_contains($result['html'], 'کل نتایج فهرست: ' . $number($total)), true, "$label existing total");
        coverageSame(str_contains($result['html'], $number(count($ids)) . ' محصول در این صفحه'), true, "$label current page count");
        coverageSame(substr_count($result['html'], 'data-coverage-tier='), $ids === [] ? 0 : 3, "$label tier cards");
        coverageSame(str_contains($result['html'], 'href="productedit.php?id='), $role === 'admin', "$label edit permission");
        coverageSame(str_contains($result['html'], 'name="ids[]"'), $role === 'admin', "$label selection permission");
    }
    if ($action === '--capture') {
        echo json_encode($results, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return;
    }

    $db = coverageDatabase();
    $rows = $db->query('SELECT * FROM product WHERE id <= 5 ORDER BY id')->fetchAll();
    $before = $db->queries;
    $summary = CatalogCoverage::summarize($rows, ['standard', '0'], ['east' => 'marzban', 'west' => 'rebecca']);
    coverageSame($db->queries, $before, 'Projection issues zero SQL');
    coverageSame($summary, [
        'shown' => 5,
        'tiers' => [
            'f' => ['offered' => 2, 'override' => 0, 'base' => 2, 'unknown' => 0],
            'n' => ['offered' => 2, 'override' => 1, 'base' => 1, 'unknown' => 0],
            'n2' => ['offered' => 3, 'override' => 1, 'base' => 1, 'unknown' => 1],
        ],
        'category' => ['matched' => 2, 'missing' => 1, 'unmatched' => 2],
        'location' => ['matched' => 2, 'missing' => 1, 'unmatched' => 2, 'all' => 1],
        'unknown_audience' => 1, 'override_review' => 2,
    ], 'Page projection preserves zero, scope and reference evidence');
    $other = CatalogCoverage::summarize([
        ['agent' => 'all', 'role_prices' => '{"n":"1e9999","n2":""}', 'price_product' => ' 0 ', 'category' => '/all'],
    ], ['/all'], []);
    coverageSame($other['tiers']['n']['unknown'], 1, 'Selected non-finite value is unknown');
    coverageSame($other['tiers']['n2']['base'], 1, 'Blank override inherits explicit base zero');
    coverageSame($other['category']['matched'], 1, 'All-panels token is special only in locations');
    coverageSame($other['override_review'], 1, 'Unreadable amount observation');
    coverageSame(str_contains($results['search']['html'], 'href="product.php?q=Gamma+%26&amp;role=n2"'), true, 'Role filter preserves encoded search and resets page');
    printf("CORE-018 catalog coverage passed on PHP %s (%d rendered pages).\n", PHP_VERSION, count($scenarios));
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
