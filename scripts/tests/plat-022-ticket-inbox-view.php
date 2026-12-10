<?php

declare(strict_types=1);

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Pages\TicketInboxView;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;

final class TicketInboxFixturePdo extends PDO
{
    public array $statements = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->statements[] = $query;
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
    if (!is_file($root . '/.plat022-fixture')) {
        http_response_code(404);
        return;
    }
    if (preg_match('~\A/panel/(css|js|logo|fonts)/[a-zA-Z0-9._/-]+\z~', $path)
        && !in_array('..', explode('/', $path), true) && is_file($root . $path)) {
        return false;
    }
    $_SERVER['SCRIPT_NAME'] = $path;
    if ($path === '/panel/tickets.php') {
        ob_start();
        register_shutdown_function(static function (): void {
            $pdo = $GLOBALS['pdo'] ?? null;
            if ($pdo instanceof TicketInboxFixturePdo) {
                header('X-Plat022-Statements: ' . base64_encode(json_encode($pdo->statements, JSON_THROW_ON_ERROR)));
            }
        });
        require $root . '/panel/tickets.php';
    } elseif ($path === '/panel/fixture-login.php') {
        require $root . '/src/bootstrap.php';
        require $root . '/config.php';
        Csrf::fx_session_start();
        $name = match ($_GET['role'] ?? '') {
            'seller' => 'fixture-seller',
            'support' => 'fixture-support',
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

$source = getenv('PLAT022_SOURCE_ROOT') ?: dirname(__DIR__, 2);
$search = 'بازدید & + آلفا';
if (($argv[1] ?? '') === '--prepare-web') {
    $root = $argv[2] ?? throw new InvalidArgumentException('Choose a new fixture directory.');
    $pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Set an empty disposable fixture DSN.'),
        getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    expectSame($pdo->query('SHOW TABLES')->fetchColumn(), false, 'Use an empty fixture database.');
    $charset = 'ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TABLE support_message (id INT AUTO_INCREMENT PRIMARY KEY, Tracking VARCHAR(40), idsupport VARCHAR(40),
        iduser VARCHAR(40), name_departman VARCHAR(100), text TEXT, result VARCHAR(12), time VARCHAR(40), status VARCHAR(30),
        reply_to_id INT, seen_by_user TINYINT DEFAULT 0, seen_by_admin TINYINT DEFAULT 0) $charset");
    $pdo->exec("CREATE TABLE support_message_reaction (message_id INT, actor VARCHAR(20), actor_id VARCHAR(40), emoji VARCHAR(20)) $charset");
    $pdo->exec("CREATE TABLE departman (id INT, name_departman VARCHAR(100)) $charset");
    $pdo->exec("INSERT INTO departman VALUES (1,'راهنمای خرید'),(2,'حساب کاربری')");
    $city = new DateTimeZone('Asia/Tehran');
    $recent = (new DateTimeImmutable('today', $city))->modify('-2 days')->setTime(12, 0);
    $insert = $pdo->prepare("INSERT INTO support_message (Tracking, idsupport, iduser, name_departman, text, result, time, status)
        VALUES (?, '1', ?, 'حساب کاربری', ?, ?, ?, ?)");
    foreach (['Unseen', 'Unseen', 'close', 'legacy', 'Customerresponse', 'Unseen', 'Customerresponse', 'Unseen', 'Unseen', 'Answered'] as $i => $state) {
        $number = $i + 1;
        $time = $number === 10 ? $recent->modify('-30 days') : $recent;
        $insert->execute([sprintf('a000000%x', $number), (string) (9100 + $number),
            "[[subj:موضوع نمونهٔ $number]] متن مصنوعی $search", 'user', $time->format('Y/m/d H:i:s'), $state]);
    }
    $insert->execute(['a0000002', '9102', 'پاسخ مصنوعی', 'admin', $recent->modify('+1 hour')->format('Y/m/d H:i:s'), 'Answered']);
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(40), username VARCHAR(80), rule VARCHAR(40), password_hash VARCHAR(255),
        iplogin TEXT, last_ticket_seen INT, ad_modal_hidden_until INT) $charset");
    $pdo->exec("INSERT INTO admin VALUES ('101','fixture-administrator','administrator','synthetic',NULL,0,0),
        ('102','fixture-support','support','synthetic',NULL,0,0), ('103','fixture-seller','seller','synthetic',NULL,0,0)");
    $pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10), miniapp_ticket_mode VARCHAR(10)) $charset");
    $pdo->exec("INSERT INTO setting VALUES ('off','0')");
    $pdo->exec("CREATE TABLE marzban_panel (type VARCHAR(50)) $charset");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('rebecca')");
    $pdo->exec("CREATE TABLE invoice (time_sell VARCHAR(30), status VARCHAR(40), name_product VARCHAR(100)) $charset");
    $pdo->prepare("INSERT INTO invoice VALUES (?, 'active', 'Synthetic plan')")->execute([time() - 150]);
    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) throw new RuntimeException('Could not create fixture root.');
    foreach (['src', 'lib', 'vendor', 'jdf.php', 'version'] as $entry) symlink($source . '/' . $entry, $root . '/' . $entry);
    foreach (['function.php', 'botapi.php'] as $entry) copy($source . '/' . $entry, $root . '/' . $entry);
    foreach (['css', 'js', 'fonts', 'logo', 'lib'] as $entry) symlink($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    foreach (['tickets.php', 'header.php'] as $entry) copy($source . '/panel/' . $entry, $root . '/panel/' . $entry);
    file_put_contents($root . '/config.php', <<<'PHP'
<?php
$pdo = new TicketInboxFixturePdo(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$adminnumber = '101';
PHP);
    touch($root . '/.plat022-fixture');
    echo "Ticket inbox browser fixture prepared.\n";
    exit;
}

require $source . '/src/bootstrap.php';
$statuses = ['unanswered' => 'پاسخ‌نداده', 'answered' => 'پاسخ‌داده', 'open' => 'باز', 'close' => 'بسته'];
$tickets = array_map(static fn ($status) => ['status' => $status], ['Unseen', 'Customerresponse', 'Answered', 'legacy', 'close']);
$date = ['dfrom' => '1404/02/10', 'dto' => '1404/05/15', 'p' => '4', 't' => 'untrusted'];
if (($argv[1] ?? '') === '--benchmark') {
    for ($i = 0; $i < 1000; $i++) TicketInboxView::build($tickets, $statuses, 'unanswered', $search, $date);
    $times = [];
    for ($round = 0; $round < 7; $round++) {
        $start = hrtime(true);
        for ($i = 0; $i < 10000; $i++) TicketInboxView::build($tickets, $statuses, 'unanswered', $search, $date);
        $times[] = (hrtime(true) - $start) / 10000 / 1000;
    }
    sort($times);
    printf("Five page rows with search and dates: median %.3f µs (%.3f–%.3f)\n", $times[3], $times[0], $times[6]);
    exit;
}

$view = TicketInboxView::build($tickets, $statuses, 'unanswered', $search, $date);
expectSame($view['counts'], ['unanswered' => 2, 'answered' => 1, 'open' => 1, 'close' => 1], 'Use the same badge buckets as the table.');
expectSame(array_column($view['links'], 'current'), [false, true, false, false, false], 'Existing default is unanswered.');
foreach (array_keys(['all' => 'همه'] + $statuses) as $i => $status) {
    $url = $view['links'][$i]['url'];
    expectSame(parse_url($url, PHP_URL_PATH), 'tickets.php', 'Fixed routing path.');
    parse_str(parse_url($url, PHP_URL_QUERY) ?? '', $params);
    expectSame($params, ['dfrom' => '1404/02/10', 'dto' => '1404/05/15', 'q' => $search, 'status' => $status],
        'Each status keeps the validated search and date and resets pagination and thread context.');
}
$empty = TicketInboxView::build([], $statuses, 'legacy', '', []);
expectSame($empty['links'][0], ['label' => 'همهٔ تیکت‌ها', 'url' => 'tickets.php?status=all', 'current' => true], 'Unknown status already means all.');
expectSame(array_sum($empty['counts']), 0, 'An empty page has no workload.');
expectSame(TicketInboxView::build([[]], $statuses, 'all', '', [])['counts']['open'], 1, 'Missing status follows the existing fallback badge.');
echo "PLAT-022 inbox navigation and existing badge bucket checks passed.\n";
