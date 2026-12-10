<?php

declare(strict_types=1);

use Faoxima\Admin\Agents\AgentRequestOverview;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

final class AgentOverviewFixturePdo extends PDO
{
    public array $statements = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements[] = $query;
        if (($_GET['fixture_error'] ?? null) === 'listing' && str_starts_with($query, 'SELECT id, username, time, Description')) {
            throw new PDOException('Synthetic read failure');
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
    if (!is_file($root . '/.plat018-fixture')) {
        http_response_code(404);
        return;
    }
    if (preg_match('~\A/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) {
        return false;
    }
    $_SERVER['SCRIPT_NAME'] = $path;
    if ($path === '/panel/agent_requests.php') {
        ob_start();
        register_shutdown_function(static function (): void {
            $pdo = $GLOBALS['pdo'] ?? null;
            if ($pdo instanceof AgentOverviewFixturePdo) {
                header('X-Plat018-Statements: ' . base64_encode(json_encode($pdo->statements, JSON_THROW_ON_ERROR)));
            }
        });
        require $root . '/panel/agent_requests.php';
    } elseif ($path === '/panel/fixture-login.php') {
        require $root . '/src/bootstrap.php';
        require $root . '/config.php';
        Csrf::fx_session_start();
        $name = match ($_GET['role'] ?? '') {
            'support' => 'fixture-support',
            'seller' => 'fixture-seller',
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

function fixtureRows(): array
{
    return [
        ['7001', 'group_recorded', '1750000120', 'waiting', 'n'],
        ['7002', 'group_legacy', '1750000110', 'waiting', 'n2'],
        ['7003', 'group_accept', '1750000100', 'accept', 'n2'],
        ['7004', 'group_reject', '1750000090', 'reject', 'n'],
        ['7005', 'group_future', '2200000000', 'waiting', 'n2'],
        ['7006', 'extra_accept_a', '1750000080', 'accept', 'n'],
        ['7007', 'extra_accept_b', '1750000070', 'accept', 'n2'],
        ['7008', 'extra_reject', '1750000060', 'reject', 'n2'],
        ['7009', 'extra_waiting', '1750000050', 'waiting', 'n'],
        ['7010', 'custom_old', '1750000040', 'accept', 'historic'],
        ['7011', 'older_n', '1750000030', 'reject', 'n'],
        ['7012', 'last_reject', 'none', 'reject', 'n'],
        ['7013', 'unknown_entry', 'none', 'historic', null],
    ];
}

$source = getenv('PLAT018_SOURCE_ROOT') ?: dirname(__DIR__, 2);
if (($argv[1] ?? '') === '--prepare-web') {
    $root = $argv[2] ?? throw new InvalidArgumentException('Choose a new fixture directory.');
    $pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Set an empty disposable fixture DSN.'),
        getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    expectSame($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Use an empty fixture database.');
    $collation = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE Requestagent (id VARCHAR(40) PRIMARY KEY, username VARCHAR(80), time VARCHAR(30),
        Description TEXT, status VARCHAR(16), type VARCHAR(16)) $collation");
    $insert = $pdo->prepare("INSERT INTO Requestagent (id, username, time, status, type, Description) VALUES (?,?,?,?,?,'توضیح آزمایشی')");
    foreach (fixtureRows() as $row) {
        $insert->execute($row);
    }
    $pdo->exec("CREATE TABLE agent_request_finance (token CHAR(20) PRIMARY KEY, user_id VARCHAR(40), requested_at BIGINT UNSIGNED,
        paid_amount BIGINT UNSIGNED, decided_by VARCHAR(80), decided_at BIGINT UNSIGNED, evidence VARCHAR(100), decision_reason VARCHAR(100)) $collation");
    $pdo->exec("INSERT INTO agent_request_finance VALUES ('fixture-record-token','7001',1750000120,0,NULL,NULL,NULL,NULL),
        ('fixture-accept-token','7003',1750000100,1250,'fixture-administrator',1750000200,'fixture-evidence','fixture-reason')");
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) $collation");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-administrator','administrator','synthetic',NULL,0,0),
        ('102','fixture-support','support','synthetic',NULL,0,0), ('103','fixture-seller','seller','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE marzban_panel (type VARCHAR(50)) $collation");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('rebecca')");
    $pdo->exec("CREATE TABLE support_message (id INT PRIMARY KEY, id_user VARCHAR(200), status VARCHAR(30), Tracking VARCHAR(30)) $collation");
    $pdo->exec("INSERT INTO support_message VALUES (1,'fixture-ticket-user','Unseen','fixture-ticket-1')");
    $pdo->exec("CREATE TABLE invoice (time_sell VARCHAR(30), status VARCHAR(40), name_product VARCHAR(100)) $collation");
    $pdo->prepare("INSERT INTO invoice VALUES (?, 'active', 'Synthetic plan')")->execute([time() - 150]);

    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) throw new RuntimeException('Could not create fixture root.');
    foreach (['src', 'jdf.php', 'version'] as $entry) symlink($source . '/' . $entry, $root . '/' . $entry);
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    foreach (['agent_requests.php', 'header.php'] as $entry) copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    file_put_contents($root . '/config.php', <<<'PHP'
<?php
$pdo = new AgentOverviewFixturePdo(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$adminnumber = '101';
PHP);
    touch($root . '/.plat018-fixture');
    echo "Representative request browser fixture prepared.\n";
    exit;
}

require $source . '/src/bootstrap.php';
$rows = array_map(static fn (array $row): array => ['status' => $row[3], 'type' => $row[4], 'time' => $row[2]], fixtureRows());
$rows = array_values(array_filter($rows, static fn (array $row, int $index): bool => $index !== 11, ARRAY_FILTER_USE_BOTH));
$observedAt = 1800000000;
if (($argv[1] ?? '') === '--benchmark') {
    for ($i = 0; $i < 1000; $i++) AgentRequestOverview::summarize($rows, $observedAt);
    $times = [];
    for ($round = 0; $round < 7; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < 10000; $i++) AgentRequestOverview::summarize($rows, $observedAt);
        $times[] = (hrtime(true) - $start) / 10000 / 1000;
    }
    sort($times);
    printf("12 rows: median %.3f µs (%.3f–%.3f) per overview\n", $times[3], $times[0], $times[6]);
    exit;
}

expectSame(AgentRequestOverview::summarize($rows, $observedAt), [
    'states' => ['waiting' => 4, 'accept' => 4, 'reject' => 3, 'unknown' => 1],
    'tiers' => ['n' => 5, 'n2' => 5, 'unknown' => 2],
    'unknownAge' => 2, 'oldestWaiting' => 1750000050,
], 'Counts, future and malformed timestamps, and earliest waiting timestamp.');
$empty = AgentRequestOverview::summarize([], $observedAt);
expectSame([array_sum($empty['states']), array_sum($empty['tiers']), $empty['unknownAge'], $empty['oldestWaiting']],
    [0, 0, 0, null], 'Empty page has no recorded age.');
expectSame(AgentRequestOverview::summarize([['status' => 'waiting', 'time' => $observedAt]], $observedAt)['oldestWaiting'],
    $observedAt, 'A timestamp equal to observation time is known.');
foreach ([null, '', 'none', '0000000000', '۱۲۳۴۵۶۷۸۹', '1750000000.1', "1750000000\n", 1750000000.0, [], false] as $value) {
    expectSame(AgentRequestOverview::recordedTimestamp($value), null, 'Malformed legacy timestamp remains unknown.');
}
expectSame(AgentRequestOverview::recordedTimestamp('1750000000'), 1750000000, 'Legacy decimal seconds remain recorded.');
echo "PLAT-018 representative request overview checks passed.\n";
