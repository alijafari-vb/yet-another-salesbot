<?php

declare(strict_types=1);

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Users\UserDirectory;
use Faoxima\Admin\Web\Support\PanelAccess;

const DIRECTORY_FIELDS = ['id', 'username', 'number', 'Balance', 'affiliatescount', 'User_Status'];
const DIRECTORY_PRIVATE = 'PLAT029-PRIVATE-FIXTURE-SENTINEL';

final class ProjectionFixturePdo extends PDO
{
    public ?array $reads = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->reads !== null) $this->reads[] = $query;
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        if ($this->reads !== null) $this->reads[] = $query;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

function same(mixed $actual, mixed $expected, string $test): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($test . "\nExpected: " . var_export($expected, true) . "\nActual: " . var_export($actual, true));
    }
}

function seed(ProjectionFixturePdo $pdo): void
{
    same($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Use an empty disposable fixture database');
    $pdo->exec("CREATE TABLE user (
        id VARCHAR(40) PRIMARY KEY, username VARCHAR(80), number VARCHAR(40), Balance INT,
        affiliatescount VARCHAR(100), User_Status VARCHAR(16), agent VARCHAR(5), number_username VARCHAR(40),
        namecustom VARCHAR(120), private_fixture_note TEXT
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255), iplogin TEXT)");
    $pdo->exec("INSERT INTO admin VALUES ('204', 'fixture-denied', '', 'synthetic', NULL)");

    $insert = $pdo->prepare('INSERT INTO user VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $private = DIRECTORY_PRIVATE . str_repeat('x', 4096);
    $pdo->beginTransaction();
    for ($i = 1000; $i < 2000; $i++) {
        $insert->execute([(string) $i, '', 'none', 0, '0', 'active', 'other', 'none', '', $private]);
    }
    foreach ([
        ['8101', 'buyer_alpha', '09121234567', 350, '007', null, 'f', null, ''],
        ['8102', 'buyer_alpha_plus', 'none', -900, '0', 'active', 'f', '+989121234567', ''],
        ['8103', 'agency_a', null, -450, null, 'block', 'n2', null, ''],
        ['8104', 'agency_b', null, -300, '0', 'active', 'n2', null, ''],
        ['8105', 'agency_c', null, 210, '0', null, 'n2', null, ''],
        ['8106', 'agency_d', null, -90, '0', 'BLOCK', 'n', null, ''],
        ['8107', 'agency_e', null, -90, '0', 'active', 'n', null, ''],
        ['8108', 'agency_f', null, -80, '0', 'active', 'n', null, 'خاص + XA'],
        ['8109', 'agency_g', null, -70, '0', 'active', 'n', null, 'خاص + %_'],
        ['8110', 'agency_follower', null, -500, '0', 'active', 'n', null, ''],
        ['8111', 'wallet_plus', null, 350, '0', 'active', 'f', null, ''],
    ] as $row) {
        $insert->execute([...$row, $private]);
    }
    $pdo->commit();
}

function samples(ProjectionFixturePdo $pdo, bool $baseline): array
{
    $pdo->reads = [];
    $summary = UserDirectory::summary($pdo);
    same($summary, [1011, 2, 1009, 910, 1580], 'Summary and representative debt');
    same(count($pdo->reads), 1, 'Summary reads');
    $cases = [
        // search, account view, role, requested page, result ids, total, effective page, SQL attempts
        ['', '', '', 1, ['8111', '8110', '8109', '8108', '8107'], 1011, 1, 2],
        ['', '', 'unknown', 999, ['1000'], 1011, 203, 2],
        ['', 'active', 'n2', 1, ['8105', '8104'], 2, 1, 2],
        ['', 'block', '', 1, ['8106', '8103'], 2, 1, 2],
        ['', 'balance', '', 1, ['8111', '8101', '8105'], 3, 1, 2],
        ['', 'agent_debt', '', 2, ['8108', '8109'], 7, 2, 2],
        ['', 'agent_debt', 'n', 1, ['8110', '8107', '8106', '8108', '8109'], 5, 1, 2],
        ['', 'agent_debt', 'f', 1, [], 0, 1, 2],
        ['@BUYER_ALPHA', '', '', 1, ['8101'], 1, 1, 2],
        ['buyer_alpha', '', '', 1, ['8101'], 1, 1, 3],
        ['buyer', '', '', 0, ['8102', '8101'], 2, 1, 3],
        ['https://t.me/agency_f', 'agent_debt', 'n', 1, ['8108'], 1, 1, 2],
        ['@missing_nobody', '', '', 1, [], 0, 1, 2],
        ['خاص + %_', 'agent_debt', 'n', 1, ['8109'], 1, 1, 2],
        ['+98 (912) 123-4567', '', 'f', 1, ['8102', '8101'], 2, 1, 2],
        ['09121234567', 'balance', 'f', 1, ['8101'], 1, 1, 2],
        ['۸۱۰۳', 'block', 'n2', 1, ['8103'], 1, 1, 2],
        ['8103', 'block', 'f', 1, [], 0, 1, 2],
    ];
    $result = ['summary' => $summary, 'sql' => $pdo->reads, 'cases' => []];
    foreach ($cases as $index => [$search, $filter, $role, $page, $ids, $total, $effectivePage, $attempts]) {
        $_GET = ['p' => (string) $page];
        $pdo->reads = [];
        [$pg, $rows] = UserDirectory::page($pdo, $search, $filter, $role);
        $label = 'Directory case ' . ($index + 1);
        same(array_column($rows, 'id'), $ids, "$label returned IDs in order");
        same($pg, ['page' => $effectivePage, 'perPage' => 5, 'offset' => ($effectivePage - 1) * 5, 'total' => $total,
            'pages' => max(1, (int) ceil($total / 5))], "$label pagination");
        same(count($pdo->reads), $attempts, "$label SQL attempts");

        $list = $pdo->reads[$attempts - 1];
        preg_match('/\ASELECT (.*?)\s+FROM user WHERE/s', $list, $projection);
        same($projection[1] ?? null, $baseline ? '*' : implode(', ', DIRECTORY_FIELDS), "$label SQL projection");
        $pdo->reads[$attempts - 1] = preg_replace('/\ASELECT .*?\s+FROM user WHERE/s', 'SELECT [columns] FROM user WHERE', $list);
        foreach ($rows as $row) {
            if (!$baseline) same(array_keys($row), DIRECTORY_FIELDS, "$label exact row keys");
            same(isset($row['private_fixture_note']), $baseline, "$label private field selection");
        }
        $visibleRows = array_map(static fn (array $row): array => array_intersect_key($row, array_flip(DIRECTORY_FIELDS)), $rows);
        $result['cases'][] = [$pg, $visibleRows, $pdo->reads];
    }
    $exact = $result['cases'][8][1][0];
    same($exact, ['id' => '8101', 'username' => 'buyer_alpha', 'number' => '09121234567',
        'Balance' => 350, 'affiliatescount' => '007', 'User_Status' => null], 'Projected row retains source values');
    $_GET = [];
    return $result;
}

function measure(ProjectionFixturePdo $pdo): array
{
    $pdo->reads = null;
    [, $page] = UserDirectory::page($pdo, '', '');
    $associativeRows = array_map(static fn (array $row): array => array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY), $page);
    for ($i = 0; $i < 30; $i++) UserDirectory::page($pdo, '', '');
    $times = [];
    for ($round = 0; $round < 7; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < 150; $i++) UserDirectory::page($pdo, '', '');
        $times[] = (hrtime(true) - $start) / 150 / 1000;
    }
    sort($times);
    return ['associative_page_bytes' => strlen(serialize($associativeRows)), 'median_us' => round($times[3], 2),
        'min_us' => round($times[0], 2), 'max_us' => round($times[6], 2)];
}

function child(string ...$arguments): array
{
    $process = proc_open([PHP_BINARY, __FILE__, ...$arguments], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Fixture subprocess could not start');
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    same(proc_close($process), 0, 'Fixture subprocess exit');
    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

$mode = $argv[1] ?? '';
$baseline = $mode === '--baseline';
$source = $baseline ? $argv[2] : dirname(__DIR__, 2);
require $source . '/src/bootstrap.php';
restore_exception_handler();
$pdo = new ProjectionFixturePdo(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('An empty test database is required.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
if ($mode === '--unauthorized') {
    $_GET = ['ajax' => '1'];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SESSION = [];
    if ($argv[2] === 'forbidden') {
        session_start();
        PanelAccess::authenticate(WebAccess::findByUsername($pdo, 'fixture-denied'));
    }
    $pdo->reads = [];
    ob_start();
    register_shutdown_function(static function () use ($pdo): void {
        $body = ob_get_clean();
        echo json_encode([http_response_code(), json_decode($body, true), $pdo->reads], JSON_THROW_ON_ERROR);
    });
    PanelAccess::protect($pdo, 'users.php', '101');
    UserDirectory::summary($pdo);
    UserDirectory::page($pdo, '', '');
    exit;
}
if ($baseline) {
    echo json_encode(['report' => samples($pdo, true), 'measurement' => measure($pdo)], JSON_THROW_ON_ERROR);
    exit;
}

seed($pdo);
$report = samples($pdo, false);
same(child('--unauthorized', 'anonymous'), [401, ['ok' => false, 'error' => 'auth'], []], 'Anonymous request stops before directory reads');
same(child('--unauthorized', 'forbidden'), [403, ['ok' => false, 'error' => 'forbidden'],
    ['SELECT * FROM admin WHERE username = :username LIMIT 2']], 'Authenticated denied role stops after the access lookup');
if ($reference = getenv('PLAT029_BASELINE_ROOT')) {
    $sourceReport = child('--baseline', $reference);
    same($report, $sourceReport['report'], 'Pinned baseline visible values, pagination, and non-projection SQL');
    $candidate = measure($pdo);
    if ($candidate['associative_page_bytes'] >= $sourceReport['measurement']['associative_page_bytes']) {
        throw new RuntimeException('Explicit projection did not reduce the synthetic associative page size');
    }
    echo json_encode(['baseline' => $sourceReport['measurement'], 'candidate' => $candidate], JSON_THROW_ON_ERROR) . "\n";
}
echo "PLAT-029 passed 18 directory cases, summary and authorization SQL checks.\n";
