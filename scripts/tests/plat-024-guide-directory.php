<?php

declare(strict_types=1);

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Pages\GuideDirectoryView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

const GUIDE_CATEGORY = '01 دسته & + / # <آزمون>';
const GUIDE_SEARCH = 'آزمایش & + / # <راهنما> ۱۰۰%_!';

final class GuideFixturePdo extends PDO
{
    public array $statements = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->record($query);
        $failure = $_GET['fixture_failure'] ?? '';
        if (($failure === 'count' && str_starts_with($query, 'SELECT COUNT(*) FROM help'))
            || ($failure === 'rows' && str_starts_with($query, 'SELECT id, name_os, category,') && str_contains($query, ' LIMIT '))) {
            throw new PDOException('Synthetic guide read failure.');
        }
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

    private function record(string $statement): void
    {
        if (!preg_match('/\A\s*(SELECT|SHOW)\s/i', $statement)) {
            throw new LogicException('Only reads are allowed on this browser fixture.');
        }
        $this->statements[] = $statement;
    }
}

function same(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function guideFixtureDsn(): string
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    if (!preg_match('/\Amysql:host=127\.0\.0\.1;port=[0-9]+;dbname=plat024_(before|after);charset=utf8mb4\z/', $dsn)) {
        throw new InvalidArgumentException('Use a disposable loopback database named plat024_before or plat024_after.');
    }
    return $dsn;
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!is_file($root . '/.plat024-fixture')) {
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
    if ($path === '/panel/guides.php') {
        ob_start();
        require $root . '/panel/guides.php';
        header('X-Plat024-Statements: ' . base64_encode(json_encode($pdo->statements, JSON_THROW_ON_ERROR)));
        ob_end_flush();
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
        // Match the revision HMAC across paired fixture instances.
        $_SESSION['panel_guides_key'] = 'synthetic-only-revision-key';
        http_response_code(204);
    } elseif ($path === '/panel/ad_api.php') {
        header('Content-Type: application/json');
        echo '{"ok":true,"ad":null}';
    } else {
        http_response_code(404);
    }
    return;
}

$source = getenv('PLAT024_SOURCE_ROOT') ?: dirname(__DIR__, 2);
$rows = [
    [1, '01 ' . GUIDE_SEARCH, GUIDE_CATEGORY, 'fixturePrivateMedia_1', 'photo', 'https://guides.invalid/fixture-private-link-one'],
    [2, '02 ' . GUIDE_SEARCH . ' ویژه', GUIDE_CATEGORY . ' ویژه', null, 'document', 'https://guides.invalid/fixture-private-link-two'],
    [3, '03 آزمایش & + / # <راهنما> ۱۰۰xy!', GUIDE_CATEGORY, 'fixturePrivateMedia_3', 'video', null],
    [4, '04 آزمایش Windows', '02 Windows', 'fixturePrivateMedia_4', 'legacy', null],
    [5, '05 آزمایش Windows', '02 Windows', null, '', null],
];
for ($id = 6; $id <= 21; $id++) {
    $rows[] = [$id, sprintf('%02d آزمایش Android', $id), '03 Android', 'fixturePrivateMedia_' . $id, 'document', null];
}
$rows[] = [22, '22 اتصال مستقل', '04 Linux', null, '', null];

if (($argv[1] ?? '') === '--prepare-web') {
    $root = $argv[2] ?? throw new InvalidArgumentException('Choose a new fixture directory.');
    if (file_exists($root)) {
        throw new InvalidArgumentException('Choose a new fixture directory.');
    }
    $pdo = new PDO(guideFixtureDsn(), getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    same($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Use an empty fixture database.');
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE help (id INT PRIMARY KEY, name_os VARCHAR(149), category VARCHAR(149), Description_os TEXT,
        Media_os TEXT, type_Media_os VARCHAR(20), app_title VARCHAR(200), app_link TEXT) $charset");
    $insert = $pdo->prepare("INSERT INTO help VALUES (?,?,?,'fixture-private-guide-body <b>synthetic</b>',?,?,'fixture-private-download-title',?)");
    foreach ($rows as $row) {
        $insert->execute($row);
    }

    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) $charset");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-administrator','administrator','synthetic',NULL,0,0),
        ('102','fixture-support','support','synthetic',NULL,0,0), ('103','fixture-seller','seller','synthetic',NULL,0,0),
        ('104','fixture-owner','','synthetic',NULL,0,0), ('105','fixture-viewer','viewer','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30)) $charset");
    $pdo->exec("CREATE TABLE invoice (time_sell VARCHAR(30), status VARCHAR(40), name_product VARCHAR(100)) $charset");
    $pdo->exec("CREATE TABLE marzban_panel (type VARCHAR(50)) $charset");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('marzban')");

    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) {
        throw new RuntimeException('Could not create fixture root.');
    }
    foreach (['src', 'version'] as $entry) {
        symlink($source . '/' . $entry, $root . '/' . $entry);
    }
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) {
        symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    }
    foreach (['guides.php', 'header.php'] as $entry) {
        copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    }
    file_put_contents($root . '/config.php', <<<'CONFIG'
<?php
$pdo = new GuideFixturePdo(guideFixtureDsn(), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$adminnumber = '104';
CONFIG);
    touch($root . '/.plat024-fixture');
    echo "Guide browser fixture prepared.\n";
    exit;
}

require $source . '/src/bootstrap.php';
$viewRows = array_map(static fn (array $row): array => array_combine(
    ['id', 'name_os', 'category', 'Media_os', 'type_Media_os', 'app_link'], $row
), array_slice($rows, 0, 18));
if (($argv[1] ?? '') === '--benchmark') {
    for ($i = 0; $i < 1000; $i++) {
        GuideDirectoryView::build($viewRows);
    }
    $times = [];
    for ($round = 0; $round < 7; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < 10000; $i++) {
            GuideDirectoryView::build($viewRows);
        }
        $times[] = (hrtime(true) - $start) / 10000 / 1000;
    }
    sort($times);
    printf("Eighteen-row model: median %.3f µs (%.3f–%.3f) per build\n", $times[3], $times[0], $times[6]);
    exit;
}

$model = GuideDirectoryView::build($viewRows);
same(array_keys($model['cards']), array_keys($viewRows), 'Card indices preserve row order');
same(array_values($model['categories']), [GUIDE_CATEGORY, GUIDE_CATEGORY . ' ویژه', '02 Windows', '03 Android'],
    'Exact similar categories stay distinct and are deduplicated in visible order');
same(array_column(array_slice($model['cards'], 0, 5), 'content'), [
    ['photo', 'download'], ['download'], ['video'], ['media'], ['unrecorded'],
], 'Content uses stored presence and known types, and skips type-only rows');
same(array_keys($model['contentTypes']), ['photo', 'download', 'video', 'media', 'unrecorded', 'document'], 'Available content filters');
same($model['cards'][0]['category'], $model['cards'][2]['category'], 'Rows can share a category');
same($model['cards'][1]['badges'], ['download' => 'لینک دانلود ثبت‌شده'], 'The label describes recorded presence');
same(GuideDirectoryView::build([]), ['categories' => [], 'contentTypes' => [], 'cards' => []], 'Empty page');
$legacy = GuideDirectoryView::build([
    ['category' => '0', 'Media_os' => '0', 'app_link' => '0'],
    ['category' => '', 'Media_os' => 'fixturePrivateMedia', 'type_Media_os' => null],
]);
same(array_values($legacy['categories']), ['0', 'بدون دسته'], 'Zero category survives while a blank legacy category is labelled');
same(array_column($legacy['cards'], 'content'), [['unrecorded'], ['media']], 'Legacy presence semantics and unknown type');
same(preg_match('/fixturePrivate|fixture-private|guides\.invalid/', json_encode($model, JSON_THROW_ON_ERROR)), 0,
    'Model contains only category labels, fixed badges and local tokens');
echo "PLAT-024 guide directory model passed.\n";
