<?php

declare(strict_types=1);

use Faoxima\Admin\Agents\AgentBotInventory;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

final class InventoryFixturePdo extends PDO
{
    public array $statements = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->recordStatement($query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false
    {
        $this->recordStatement($query);
        if ($query === 'SELECT COUNT(*) FROM botsaz' && ($_GET['fixture'] ?? '') === 'empty') {
            $query .= ' WHERE id = 0';
        }
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$args);
    }

    private function recordStatement(string $query): void
    {
        $this->statements[] = $query;
        $prefix = match ($_GET['fixture'] ?? '') {
            'fail-count' => 'SELECT COUNT(*) FROM botsaz',
            'fail-list' => 'SELECT id, id_user,',
            'fail-duplicates' => 'SELECT CAST(LOWER(CONVERT(username USING ascii)) AS BINARY) FROM botsaz',
            default => null,
        };
        if ($prefix !== null && str_starts_with($query, $prefix)) {
            throw new PDOException('Synthetic inventory read failure.');
        }
    }
}

function inventoryDatabase(bool $traced): PDO
{
    $dsn = getenv('FAOXIMA_TEST_DSN') ?: '';
    $user = getenv('FAOXIMA_TEST_DB_USER');
    if (!preg_match('/\Amysql:host=127\.0\.0\.1(?:;port=[0-9]{1,5})?;dbname=(?:faoxima_plat_027_agent_inventory|faoxima_plat_028_agent_inventory_discovery|plat02[78]_(?:before|after));charset=utf8mb4\z/', $dsn)
        || $user === false || $user === '') {
        throw new RuntimeException('Use a disposable PLAT-027 database on loopback.');
    }
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
        PDO::MYSQL_ATTR_MULTI_STATEMENTS => false];
    return $traced ? new InventoryFixturePdo($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), $options)
        : new PDO($dsn, $user, (string) getenv('FAOXIMA_TEST_DB_PASSWORD'), $options);
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!is_file($root . '/.plat027-fixture')) {
        http_response_code(404);
        return;
    }
    if ($path !== '/panel/agent_registry.php' && $_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(405);
        return;
    }
    if (preg_match('~\A/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) {
        return false;
    }

    $_SERVER['SCRIPT_NAME'] = $path;
    if (in_array($path, ['/panel/agent_registry.php', '/panel/agent_requests.php'], true) && is_file($root . $path)) {
        ob_start();
        register_shutdown_function(static function () use (&$pdo): void {
            if ($pdo instanceof InventoryFixturePdo && !headers_sent()) {
                header('X-Plat027-Sql: ' . base64_encode(json_encode($pdo->statements, JSON_THROW_ON_ERROR)));
            }
        });
        require $root . $path;
    } elseif ($path === '/panel/fixture-login.php') {
        require $root . '/src/bootstrap.php';
        require $root . '/config.php';
        Csrf::fx_session_start();
        $role = $_GET['role'] ?? '';
        if (!in_array($role, ['administrator', 'support', 'seller'], true)) {
            http_response_code(400);
            return;
        }
        $record = WebAccess::findByUsername($pdo, 'fixture-' . $role);
        if (!$record) {
            throw new RuntimeException('Synthetic operator is missing.');
        }
        PanelAccess::authenticate($record);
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

function checkInventory(bool $result, string $test): void
{
    if (!$result) {
        throw new RuntimeException($test);
    }
}

function createBots(PDO $pdo): void
{
    $pdo->exec('CREATE TABLE botsaz (id INT UNSIGNED PRIMARY KEY, id_user VARCHAR(200) NOT NULL,
        username VARCHAR(200) NOT NULL, time VARCHAR(200) NOT NULL,
        bot_token VARCHAR(200) NOT NULL, admin_ids TEXT, setting TEXT, hide_panel JSON)
        ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
}

function seedBots(PDO $pdo, int $count, bool $discovery = false): void
{
    $special = [
        1 => ['9011', 'sunshinebot', '2025/03/20 12:00:00'],
        2 => ['9001', 'OlderBot', '2025/03/20 12:01:00'],
        21 => ['09003', 'OnlyvalıdBot', '2025/13/01 00:00:00'],
        22 => ['9003', 'OnlyvalidBot', '2025/03/20 12:08:00'],
        23 => ['9003 ', 'AnotherBot', '2025/03/20 12:10:00'],
        24 => ['<bad-owner>', '<bad-handle>', '2025/02/29 12:00:00'],
        25 => ['9001', 'SunshineBot', '2024/02/29 23:59:59'],
    ];
    if ($discovery) {
        for ($i = 26; $i <= 47; $i++) {
            $special[$i] = ['9001', 'OwnerSeriesBot' . $i, '2025/03/20 12:00:00'];
        }
        $special[48] = ['12345678901234567890', str_repeat('X', 32), '2025/03/20 12:00:00'];
        $special[49] = ['6', 'OnlyvalidBot ', '2025/03/20 12:00:00'];
        $special[50] = ['7', 'onlyvalidbot2', '2025/03/20 12:00:00'];
    }
    $statement = $pdo->prepare("INSERT INTO botsaz (id,id_user,username,time,bot_token,admin_ids,setting,hide_panel)
        VALUES (?,?,?,?,'synthetic-private-token','synthetic-private-admin','synthetic-private-config','{\"fixture\":\"synthetic-private-visibility\"}')");
    $pdo->beginTransaction();
    for ($i = 1; $i <= $count; $i++) {
        $statement->execute([$i, ...($special[$i] ?? [(string) (9100 + $i), 'FixtureBot' . $i, '2025/03/20 12:03:00'])]);
    }
    $pdo->commit();
}

function prepareInventoryWeb(PDO $pdo, string $root, string $source, bool $discovery): void
{
    if (file_exists($root)) {
        throw new InvalidArgumentException('Choose a new fixture directory.');
    }
    seedBots($pdo, $discovery ? 50 : 25, $discovery);
    $pdo->exec('CREATE TABLE Requestagent (id VARCHAR(40) PRIMARY KEY, username VARCHAR(80), time VARCHAR(30),
        Description TEXT, status VARCHAR(16), type VARCHAR(16)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec("INSERT INTO Requestagent VALUES ('7001','fixture-request','1750000120','توضیح آزمایشی','waiting','n')");
    $pdo->exec('CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-administrator','administrator','synthetic',NULL,0,0),
        ('102','fixture-support','support','synthetic',NULL,0,0), ('103','fixture-seller','seller','synthetic',NULL,0,0)");
    $pdo->exec('CREATE TABLE marzban_panel (type VARCHAR(50))');
    $pdo->exec('CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30))');
    $pdo->exec('CREATE TABLE invoice (time_sell VARCHAR(30), status VARCHAR(40), name_product VARCHAR(100))');

    checkInventory(mkdir($root, 0700) && mkdir($root . '/panel', 0700), 'Could not create fixture root');
    foreach (['src', 'jdf.php', 'version'] as $entry) {
        checkInventory(symlink($source . '/' . $entry, $root . '/' . $entry), 'Fixture file: ' . $entry);
    }
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) {
        checkInventory(symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry), 'Fixture asset: ' . $entry);
    }
    foreach (['agent_requests.php', 'header.php', 'agent_registry.php'] as $entry) {
        if (is_file($source . '/panel/' . $entry)) {
            checkInventory(copy($source . '/panel/' . $entry, $root . '/panel/' . $entry), 'Fixture page: ' . $entry);
        }
    }
    file_put_contents($root . '/config.php', <<<'CONFIG'
<?php
$pdo = inventoryDatabase(true);
$adminnumber = '101';
CONFIG);
    touch($root . '/.plat027-fixture');
}

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

$source = getenv('PLAT027_SOURCE_ROOT') ?: dirname(__DIR__, 2);
require $source . '/src/bootstrap.php';
$pdo = inventoryDatabase(true);
checkInventory($pdo->query('SHOW FULL TABLES')->fetchColumn() === false, 'Fixture database must be empty');
createBots($pdo);
if (($argv[1] ?? '') === '--prepare-web') {
    prepareInventoryWeb($pdo, $argv[2] ?? throw new InvalidArgumentException('Fixture directory required.'), $source,
        ($argv[3] ?? '') === '--discovery');
    exit;
}

try {
    checkInventory(AgentBotInventory::page($pdo, '2') === ['rows' => [], 'total' => 0, 'page' => 1, 'pages' => 1], 'Real empty inventory');
    seedBots($pdo, 25);
    $pdo->statements = [];
    $page = AgentBotInventory::page($pdo, '1');
    checkInventory($page['total'] === 25 && $page['pages'] === 2 && count($page['rows']) === 20, 'Bounded page and global count');
    [$match, $invalid, $padded, $singleton, $nonAscii] = $page['rows'];
    checkInventory($match === ['id' => '25', 'owner' => '9001', 'handle' => 'SunshineBot', 'time' => '2024/02/29 23:59:59',
        'duplicateHandle' => true, 'duplicateOwner' => true], 'Duplicates span pages and valid date is preserved');
    checkInventory($invalid['owner'] === null && $invalid['handle'] === null && $invalid['time'] === null, 'Malformed data is not displayed');
    checkInventory($padded['owner'] === null && !$singleton['duplicateOwner'] && !$singleton['duplicateHandle']
        && $nonAscii['owner'] === null && $nonAscii['handle'] === null, 'Byte-exact owner and ASCII handle classification');
    checkInventory(count($pdo->statements) === 4, 'Fixed query budget for a populated inventory page');
    foreach ($pdo->statements as $query) {
        checkInventory(!preg_match('/bot_token|admin_ids|setting|hide_panel/i', $query), 'Only authorized projection');
    }
    checkInventory(!str_contains(json_encode($page, JSON_THROW_ON_ERROR), 'synthetic-private'), 'Synthetic private values absent');
    $last = AgentBotInventory::page($pdo, '999');
    checkInventory($last['page'] === 2 && array_column($last['rows'], 'id') === ['5','4','3','2','1']
        && $last['rows'][4]['duplicateHandle'] && $last['rows'][3]['duplicateOwner'], 'Clamp and stable binary ownership evidence');
    checkInventory(AgentBotInventory::page($pdo, ['2'])['page'] === 1, 'Malformed page defaults safely');

    if (($argv[1] ?? '') === '--benchmark') {
        $pdo->exec('DELETE FROM botsaz');
        seedBots($pdo, 10000);
        $samples = [];
        for ($round = 0; $round < 7; $round++) {
            $start = hrtime(true);
            for ($i = 0; $i < 25; $i++) {
                $pdo->statements = [];
                AgentBotInventory::page($pdo, $i % 2 === 0 ? '1' : '500');
            }
            $samples[] = (hrtime(true) - $start) / 25 / 1000000;
        }
        sort($samples);
        printf("10,000 rows, first/last page median %.3f ms (%.3f–%.3f).\n", $samples[3], $samples[0], $samples[6]);
        $queries = $pdo->statements;
        foreach ($queries as $index => $sql) {
            $explain = $pdo->prepare('EXPLAIN ' . $sql);
            for ($i = 1; $i <= substr_count($sql, '?'); $i++) {
                $value = $index === 1 ? ($i === 1 ? 20 : 9980) : ($index === 2 ? 'fixturebot' . $i : (string) (9100 + $i));
                $explain->bindValue($i, $value, is_int($value) ? PDO::PARAM_INT : PDO::PARAM_STR);
            }
            $explain->execute();
            $plan = $explain->fetch(PDO::FETCH_ASSOC);
            printf("Query %d plan %s key %s estimated rows %s.\n", $index + 1, $plan['type'], $plan['key'] ?? '-', $plan['rows']);
        }
    }
    $version = $pdo->query('SELECT VERSION()')->fetchColumn();
} finally {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $pdo->exec('DROP TABLE botsaz');
}
try {
    AgentBotInventory::page($pdo, null);
    throw new RuntimeException('Native read failure became an empty inventory');
} catch (PDOException $error) {
    checkInventory($error->getCode() === '42S02', 'Missing-table read error propagates');
}
printf("PLAT-027 inventory passed on PHP %s / SQL %s.\n", PHP_VERSION, $version);
