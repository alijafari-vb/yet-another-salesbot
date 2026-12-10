<?php

declare(strict_types=1);

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Pages\CategoryDirectoryView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

const CATEGORY_NAME = 'آزمایش & + / # <نمونه>';

final class CategoryFixturePdo extends PDO
{
    public array $statements = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->recordRead($query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->recordRead($query);
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->recordRead($statement);
        return parent::exec($statement);
    }

    private function recordRead(string $sql): void
    {
        $this->statements[] = $sql;
        if (!preg_match('/\A\s*(SELECT|SHOW)\s/i', $sql)) {
            throw new LogicException('Only reads are allowed on this browser fixture.');
        }
    }
}

function same(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function categoryFixtureDsn(): string
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    if (!preg_match('/\Amysql:host=127\.0\.0\.1;port=[0-9]+;dbname=plat023_(before|after);charset=utf8mb4\z/', $dsn)) {
        throw new InvalidArgumentException('Use a disposable loopback database named plat023_before or plat023_after.');
    }
    return $dsn;
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!is_file($root . '/.plat023-fixture')) {
        http_response_code(404);
        return;
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        return;
    }
    if (preg_match('~\A/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) {
        return false;
    }

    $_SERVER['SCRIPT_NAME'] = $path;
    if (in_array($path, ['/panel/category.php', '/panel/product.php', '/panel/order.php'], true)) {
        ob_start();
        header_register_callback(static function (): void {
            $pdo = $GLOBALS['pdo'] ?? null;
            if ($pdo instanceof CategoryFixturePdo) {
                header('X-Plat023-Statements: ' . base64_encode(json_encode($pdo->statements, JSON_THROW_ON_ERROR)));
            }
        });
        require $root . $path;
    } elseif ($path === '/panel/fixture-login.php') {
        require $root . '/src/bootstrap.php';
        require $root . '/config.php';
        Csrf::fx_session_start();
        $role = $_GET['role'] ?? 'administrator';
        if (!in_array($role, ['administrator', 'support', 'seller', 'owner', 'viewer'], true)) {
            http_response_code(400);
            return;
        }
        $admin = WebAccess::findByUsername($pdo, 'fixture-' . $role);
        if (!$admin) {
            throw new RuntimeException('Synthetic operator is missing.');
        }
        PanelAccess::authenticate($admin);
        $_SESSION['__faoxima_schema_ok'] = true;
        http_response_code(204);
    } elseif ($path === '/panel/ad_api.php') {
        header('Content-Type: application/json');
        echo '{"ok":true,"ad":null}';
    } else {
        http_response_code(404);
    }
    return;
}

$source = getenv('PLAT023_SOURCE_ROOT') ?: dirname(__DIR__, 2);
$categoryRows = [
    [1, CATEGORY_NAME, 3], [2, CATEGORY_NAME . ' ویژه', 1], [3, 'آزمایش ساده', 2],
    [4, 'آزمایش ب', 4], [5, 'آزمایش ج', 5], [6, 'آزمایش د', 6], [7, 'دیگر', 0], [8, '0', 7],
];
if (($argv[1] ?? '') === '--prepare-web') {
    $root = $argv[2] ?? throw new InvalidArgumentException('Choose a new fixture directory.');
    if (file_exists($root)) {
        throw new InvalidArgumentException('Choose a new fixture directory.');
    }
    $pdo = new PDO(categoryFixtureDsn(), getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    same($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Use an empty fixture database.');
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE category (id INT PRIMARY KEY, remark VARCHAR(255), position INT) $charset");
    $insert = $pdo->prepare('INSERT INTO category VALUES (?, ?, ?)');
    foreach ($categoryRows as $row) {
        $insert->execute($row);
    }

    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) $charset");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-administrator','administrator','synthetic',NULL,0,0),
        ('102','fixture-support','support','synthetic',NULL,0,0), ('103','fixture-seller','seller','synthetic',NULL,0,0),
        ('104','fixture-owner','','synthetic',NULL,0,0), ('105','fixture-viewer','viewer','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(8)) $charset");
    $pdo->exec("INSERT INTO setting VALUES ('0')");
    $pdo->exec("CREATE TABLE user (id VARCHAR(40), step VARCHAR(80), nav_state TEXT) $charset");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30)) $charset");
    $pdo->exec("CREATE TABLE invoice (time_sell VARCHAR(30), status VARCHAR(40), name_product VARCHAR(100)) $charset");
    $pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, name_panel VARCHAR(120), type VARCHAR(50), position INT) $charset");
    $pdo->exec("INSERT INTO marzban_panel VALUES (1,'پنل آزمایشی','marzban',1)");
    $pdo->exec("CREATE TABLE product (id INT PRIMARY KEY, name_product VARCHAR(255), code_product VARCHAR(40), agent VARCHAR(40),
        price_product VARCHAR(40), role_prices TEXT, category VARCHAR(255), Location VARCHAR(255), Volume_constraint VARCHAR(40),
        Service_time VARCHAR(40), position INT, note TEXT, hwid_limit INT, ip_limit INT, symbolic_limit_enabled INT, symbolic_limit_users INT) $charset");
    $insert = $pdo->prepare("INSERT INTO product VALUES (?,?,'synthetic','allusers','5000',NULL,?,?,'20','30',?,NULL,0,0,0,0)");
    foreach ([
        [11, 'محصول دسته', CATEGORY_NAME, 'پنل آزمایشی', 1],
        [12, 'محصول ' . CATEGORY_NAME, 'دیگر', 'پنل آزمایشی', 2],
        [13, 'محصول دستهٔ مشابه', CATEGORY_NAME . ' ویژه', 'پنل آزمایشی', 3],
        [14, 'محصول مستقل', 'دیگر', 'پنل آزمایشی', 4],
    ] as $row) {
        $insert->execute($row);
    }

    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) {
        throw new RuntimeException('Could not create fixture root.');
    }
    foreach (['src', 'version', 'vendor', 'jdf.php'] as $entry) {
        if (file_exists($source . '/' . $entry)) {
            symlink($source . '/' . $entry, $root . '/' . $entry);
        }
    }
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) {
        symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    }
    foreach (['category.php', 'product.php', 'header.php', 'order.php'] as $entry) {
        copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    }
    copy($source . '/function.php', $root . '/function.php');
    file_put_contents($root . '/config.php', <<<'CONFIG'
<?php
$pdo = new CategoryFixturePdo(categoryFixtureDsn(), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$adminnumber = '104';
CONFIG);
    touch($root . '/.plat023-fixture');
    echo "Category browser fixture prepared.\n";
    exit;
}

require $source . '/src/bootstrap.php';
$rows = array_map(static fn (array $row): array => ['remark' => $row[1]], array_slice($categoryRows, 0, 5));
if (($argv[1] ?? '') === '--benchmark') {
    for ($i = 0; $i < 1000; $i++) {
        CategoryDirectoryView::build(CATEGORY_NAME, 8, $rows, true);
    }
    $times = [];
    for ($round = 0; $round < 7; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < 10000; $i++) {
            CategoryDirectoryView::build(CATEGORY_NAME, 8, $rows, true);
        }
        $times[] = (hrtime(true) - $start) / 10000 / 1000;
    }
    sort($times);
    printf("Five-row model: median %.3f µs (%.3f–%.3f) per build\n", $times[3], $times[0], $times[6]);
    exit;
}

$view = CategoryDirectoryView::build(CATEGORY_NAME, 8, $rows, true);
same([$view['query'], $view['total'], $view['shown']], [CATEGORY_NAME, 8, 5], 'Current query, total and visible count');
foreach ($rows as $index => $row) {
    $parts = parse_url($view['productSearch'][$index]);
    same(array_keys($parts), ['path', 'query'], 'Same-origin relative search only');
    same($parts['path'], 'product.php', 'Existing product route');
    parse_str($parts['query'], $query);
    same($query, ['q' => $row['remark']], 'One query parameter with exact decoded category');
    same($parts['query'], 'q=' . rawurlencode($row['remark']), 'RFC3986 encoding');
}
same(CategoryDirectoryView::build(CATEGORY_NAME, 8, $rows, false)['productSearch'], [], 'A denied destination yields no links');
same(CategoryDirectoryView::build('absent', 0, [], true),
    ['query' => 'absent', 'total' => 0, 'shown' => 0, 'productSearch' => []], 'An empty result preserves its search');
same(CategoryDirectoryView::build('', 4, [
    'zero' => ['remark' => '0'], 'empty' => ['remark' => ''], 'space' => ['remark' => ' '], 'null' => ['remark' => null],
], true)['productSearch'], ['zero' => 'product.php?q=0'], 'Zero is a search term and blank legacy names are skipped');
foreach ([
    ['administrator', '101', true, true], ['support', '102', false, true], ['seller', '103', false, true],
    ['', '104', true, true], ['viewer', '105', false, false], ['', '106', false, false],
] as [$role, $id, $category, $product]) {
    $actor = ['id_admin' => $id, 'rule' => $role];
    same(PanelAccess::allows($actor, 'category.php', 'GET', '104'), $category, 'Existing category permission for ' . $id);
    same(PanelAccess::allows($actor, 'product.php', 'GET', '104'), $product, 'Existing product permission for ' . $id);
}
echo "PLAT-023 category view model and access-policy regression passed.\n";
