<?php

declare(strict_types=1);

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Users\UserDirectoryView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

final class DirectoryFixturePdo extends PDO
{
    public array $statements = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements[] = $query;
        if (($_GET['fixture_error'] ?? null) === 'list'
            && preg_match('/\bFROM user WHERE\b.*\bLIMIT :perPage OFFSET :offset\z/s', $query)) {
            throw new PDOException('Synthetic directory read failure.');
        }
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->statements[] = $query;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        $this->statements[] = $statement;
        return parent::exec($statement);
    }
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!is_file($root . '/.plat019-fixture')) {
        http_response_code(404);
        return;
    }
    if (preg_match('~\A/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) {
        return false;
    }
    $_SERVER['SCRIPT_NAME'] = $path;
    if ($path === '/panel/users.php') {
        ob_start();
        $directoryWarnings = 0;
        error_reporting(E_ALL);
        set_error_handler(static function (int $level, string $message, string $file) use (&$directoryWarnings): bool {
            if ($file === $_SERVER['DOCUMENT_ROOT'] . '/panel/users.php') {
                $directoryWarnings++;
            }
            return false;
        }, E_WARNING | E_DEPRECATED);
        register_shutdown_function(static function () use (&$directoryWarnings): void {
            $pdo = $GLOBALS['pdo'] ?? null;
            if ($pdo instanceof DirectoryFixturePdo) {
                header('X-Plat019-Statements: ' . base64_encode(json_encode($pdo->statements, JSON_THROW_ON_ERROR)));
            }
            header('X-Plat019-Directory-Warnings: ' . $directoryWarnings);
        });
        require $root . '/panel/users.php';
    } elseif ($path === '/panel/fixture-login.php') {
        require $root . '/src/bootstrap.php';
        require $root . '/config.php';
        Csrf::fx_session_start();
        $name = match ($_GET['role'] ?? '') {
            'seller' => 'fixture-seller',
            'support' => 'fixture-support',
            'denied' => 'fixture-denied',
            default => 'fixture-administrator',
        };
        $admin = WebAccess::findByUsername($pdo, $name);
        if (!$admin) throw new RuntimeException('Fixture administrator record missing.');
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

function expectSame(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test);
    }
}

$source = getenv('PLAT019_SOURCE_ROOT') ?: dirname(__DIR__, 2);
$search = 'نمونه & + ۱۰۰%_';
if (($argv[1] ?? '') === '--prepare-web') {
    $root = $argv[2] ?? throw new InvalidArgumentException('Choose a new fixture directory.');
    $pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Set an empty disposable fixture DSN.'),
        getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    expectSame($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Use an empty fixture database.');
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE user (id VARCHAR(40) PRIMARY KEY, username VARCHAR(80), number VARBINARY(120), number_username VARCHAR(40) DEFAULT 'none',
        Balance INT, affiliatescount VARCHAR(100), User_Status VARCHAR(16), agent VARCHAR(5), namecustom VARCHAR(120),
        private_fixture_note TEXT) $charset");
    $insert = $pdo->prepare("INSERT INTO user (id, username, number, Balance, affiliatescount, User_Status, agent, namecustom, private_fixture_note)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'PLAT029-PRIVATE-FIXTURE-SENTINEL')");
    foreach ([
        ['8101', 'buyer-zero', 0, null, 'f', 'نمونه مشتری'],
        ['8102', 'buyer-one', 350, 'active', 'f', 'نمونه مشتری'],
        ['8103', 'buyer-debt', -900, 'active', 'f', 'نمونه مشتری'],
        ['8104', 'agent-block', -450, 'block', 'n2', 'نمونه پیشرفته'],
        ['8105', 'agent-advanced', -300, 'active', 'n2', 'نمونه پیشرفته'],
        ['8106', 'agent-positive', 210, null, 'n2', 'نمونه پیشرفته'],
        ['8107', 'agent-held', -90, 'BLOCK', 'n', 'نمونه نماینده'],
        ['8108', 'agent-next', -80, 'active', 'n', 'نمونه نماینده'],
        ['8109', 'agent-encoded', -70, 'active', 'n', $search],
        ['8110', 'agent-late', -60, 'active', 'n', 'نمونه نماینده'],
        ['8111', 'agent-middle', -50, 'active', 'n', 'نمونه نماینده'],
        ['8112', 'agent-lower', -40, 'active', 'n', 'نمونه نماینده'],
        ['8113', 'agent-last', -30, 'active', 'n', 'نمونه نماینده'],
    ] as $row) {
        [$id, $username, $balance, $status, $role, $name] = $row;
        $insert->execute([$id, $username, 'none', $balance, '0', $status, $role, $name]);
    }
    foreach ([
        ['7001<fixture-id>&"\'', 'ژ<fixture-name>&"\'', '+98 (912) 123-4567', 12345, '007', 'active', 'f', 'Directory display'],
        ['7002', null, '  ', null, '12x', null, 'f', 'Directory display'],
        ['7003', 'Legacy phone', "\xFF<fixture-phone>&\"'", 0, '0', 'BLOCK', 'f', 'Directory display'],
        ['', '  ', 'NONE', 0, null, null, 'f', 'Directory display'],
    ] as $row) {
        $insert->execute($row);
    }
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) $charset");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-administrator','administrator','synthetic',NULL,0,0),
        ('102','fixture-support','support','synthetic',NULL,0,0), ('103','fixture-seller','seller','synthetic',NULL,0,0),
        ('104','fixture-denied','', 'synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE marzban_panel (type VARCHAR(50)) $charset");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('rebecca')");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30)) $charset");
    $pdo->exec("INSERT INTO support_message VALUES (1,'fixture-ticket-user','Unseen','fixture-ticket-1')");
    $pdo->exec("CREATE TABLE invoice (time_sell VARCHAR(30), status VARCHAR(40), name_product VARCHAR(100)) $charset");
    $pdo->prepare("INSERT INTO invoice VALUES (?, 'active', 'Synthetic plan')")->execute([time() - 150]);
    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) throw new RuntimeException('Could not create fixture root.');
    foreach (['src', 'version'] as $entry) symlink($source . '/' . $entry, $root . '/' . $entry);
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    foreach (['users.php', 'header.php'] as $entry) copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    file_put_contents($root . '/config.php', <<<'PHP'
<?php
$pdo = new DirectoryFixturePdo(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$adminnumber = '101';
PHP);
    touch($root . '/.plat019-fixture');
    echo "User directory browser fixture prepared.\n";
    exit;
}

require $source . '/src/bootstrap.php';
if (($argv[1] ?? '') === '--benchmark') {
    for ($i = 0; $i < 1000; $i++) UserDirectoryView::navigation('n', 'agent_debt', $search);
    $times = [];
    for ($round = 0; $round < 7; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < 10000; $i++) UserDirectoryView::navigation('n', 'agent_debt', $search);
        $times[] = (hrtime(true) - $start) / 10000 / 1000;
    }
    sort($times);
    printf("Three active filters: median %.3f µs (%.3f–%.3f) per navigation model\n", $times[3], $times[0], $times[6]);
    exit;
}

function queryFor(string $url): array
{
    expectSame(parse_url($url, PHP_URL_PATH), 'users.php', 'Fixed local destination.');
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $query);
    return $query;
}

$view = UserDirectoryView::navigation('n', 'agent_debt', $search);
expectSame(array_column($view['active'], 'value'), ['نماینده', 'بدهی نمایندگان', $search], 'Use the existing labels and original search.');
expectSame($view['reset'], 'users.php', 'Reset removes all filters and pagination.');
expectSame(array_map('queryFor', array_column($view['active'], 'remove')), [
    ['q' => $search, 'ufilter' => 'agent_debt'],
    ['q' => $search, 'role' => 'n'],
    ['ufilter' => 'agent_debt', 'role' => 'n'],
], 'Each remove action clears a single dimension, and omits pagination.');
expectSame(queryFor($view['roles'][3]['url']), ['q' => $search, 'ufilter' => 'agent_debt', 'role' => 'n2'], 'Changing role keeps the account view and search.');
expectSame(queryFor($view['views'][3]['url']), ['q' => $search, 'ufilter' => 'balance', 'role' => 'n'], 'Changing account view keeps role and search.');
expectSame(array_column($view['roles'], 'current'), [false, false, true, false], 'Exactly one current role.');
expectSame(array_column($view['views'], 'current'), [false, false, false, false, true], 'Exactly one current view.');
$empty = UserDirectoryView::navigation('', '', '');
expectSame($empty['active'], [], 'Empty defaults have no applied filters.');
expectSame([$empty['roles'][0]['url'], $empty['views'][0]['url']], ['users.php', 'users.php'], 'Unfiltered choices use the existing route.');
$zero = UserDirectoryView::navigation('', '', '0');
expectSame(queryFor($zero['views'][1]['url']), ['q' => '0', 'ufilter' => 'active'], 'The string zero is an explicit search.');
echo "PLAT-019 directory navigation checks passed.\n";
