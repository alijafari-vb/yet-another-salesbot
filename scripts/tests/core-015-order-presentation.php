<?php

declare(strict_types=1);

use Faoxima\Admin\Telegram\Handlers\AdminOrderDirectory;
use Faoxima\Admin\Web\Support\Csrf;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Orders\Presentation\OrderDisplay;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

function orderSame(mixed $expected, mixed $actual, string $case): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($case . ': ' . var_export($actual, true));
    }
}

final class OrderFixturePdo extends PDO
{
    public array $queries = [];

    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        $query = preg_replace('/CONVERT\(([^()]+) USING utf8mb4\) COLLATE utf8mb4_unicode_ci/', 'CAST($1 AS TEXT) COLLATE NOCASE', $query);
        $query = str_replace(['LEFT(', 'BINARY username', 'BINARY id_invoice'], ['FIXTURE_LEFT(', 'username', 'id_invoice'], $query);
        return parent::prepare($query, $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $this->queries[] = $query;
        return parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
}

function orderFixtureDatabase(): PDO
{
    $pdo = new OrderFixturePdo('sqlite::memory:', options: [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $pdo->sqliteCreateFunction('REGEXP', static fn (string $pattern, ?string $value): int => (int) preg_match("~$pattern~", $value ?? ''), 2);
    $pdo->sqliteCreateFunction('FIXTURE_LEFT', static fn (string $value, int $count): string => substr($value, 0, $count), 2);
    $pdo->sqliteCreateFunction('SHA2', static fn (string $value, int $bits): string => hash("sha$bits", $value), 2);
    $pdo->sqliteCreateFunction('UNIX_TIMESTAMP', static fn (?string $value): int|false => strtotime($value ?? ''), 1);
    $pdo->sqliteCreateFunction('FROM_UNIXTIME', static fn (int $value): int => $value, 1);
    $pdo->sqliteCreateFunction('STR_TO_DATE', static fn (?string $value, string $format): int|false => strtotime($value ?? ''), 2);
    $pdo->exec(<<<'SQL'
        CREATE TABLE admin (
            id_admin TEXT, username TEXT, rule TEXT, password_hash TEXT, iplogin TEXT, last_ticket_seen INTEGER
        );
        INSERT INTO admin VALUES
            ('101', 'fixture-admin', 'administrator', 'fixture-hash', NULL, 0),
            ('102', 'fixture-staff', 'support', 'fixture-hash', NULL, 0);
        CREATE TABLE setting (redis_enabled TEXT);
        INSERT INTO setting VALUES ('0');
        CREATE TABLE user (id TEXT, step TEXT, nav_state TEXT);
        INSERT INTO user VALUES ('101', 'home', 'orders');
        CREATE TABLE marzban_panel (type TEXT);
        INSERT INTO marzban_panel VALUES ('marzban');
        CREATE TABLE support_message (id INTEGER, Tracking TEXT, status TEXT);
        CREATE TABLE invoice (
            id_invoice TEXT, id_user TEXT, username TEXT, Status TEXT, name_product TEXT, bottype TEXT, price_product TEXT,
            time_sell TEXT, Service_location TEXT, Volume TEXT, Volume_unit TEXT, Service_time TEXT, user_info TEXT
        );
        INSERT INTO invoice VALUES
            ('41', '303', 'purchase-41', 'paid', 'پلن نمونه', '', '1600.5', '1750000090', 'تهران', '20', 'GB', '30', '{}'),
            ('order-active', '303', 'existing', 'active', 'پلن ماهانه', '', '0', '1750000060', 'تهران', '20', 'GB', '30', '{}'),
            ('order-pending', '303', 'waiting', 'pending', 'پلن نمونه', '', NULL, '1750000080', 'تهران', '20', 'GB', '30', '{}'),
            ('order-unknown', '303', 'نام <b>نمونه</b>', '<b>custom-state</b>', 'پلن نمونه', '', NULL, '1750000070', 'تهران', '20', 'GB', '30', '{}'),
            ('order-unpaid', '303', 'unpaid', 'unpaid', 'پلن نمونه', '', '2500', '1750000010', 'تهران', '20', 'GB', '30', '{}'),
            ('10', '909', 'second-page', 'paid', 'پلن نمونه', '', '3000', '1750000000', 'شیراز', '20', 'GB', '30', '{}');
        CREATE TABLE service_other (id INTEGER, id_user TEXT, username TEXT, type TEXT, status TEXT, price TEXT, time TEXT, value TEXT);
        INSERT INTO service_other VALUES
            (41, '404', 'renewal-41', 'extend_user', 'paid', '9000.5', '1750000050', '{}'),
            (42, '404', 'waiting-extra', 'extra_user', 'pending', '0', '1750000060', '{}'),
            (43, '404', 'failed-extra', 'extra_time_user', 'failed', NULL, '1750000070', '{}'),
            (44, '404', 'review-rename', 'change_location', 'review', '20.49', '1750000080', '{"invoice_id":"order-active","old_panel":"Old","new_panel":"New"}'),
            (45, '404', 'done-extra', 'extra_user', 'done', '20.50', '1750000090', '{}'),
            (46, '404', 'unknown-extra', '<b>fixture-type</b>', '<b>fixture-state</b>', NULL, '1750000100', '{}');
        CREATE TABLE Payment_report (id INTEGER, id_order TEXT, id_user TEXT, payment_Status TEXT, price TEXT, time TEXT, Payment_Method TEXT, id_invoice TEXT);
        INSERT INTO Payment_report VALUES (41, 'fixture-receipt', '505', 'waiting', '1250', '1750000030', 'cart to cart', 'getconfigafterpay|41');
        SQL);
    return $pdo;
}

// Transport capture for the existing Telegram renderer. The fixture makes no Telegram request.
function sendmessage($chat, $caption, $keyboard, $parseMode): array
{
    $GLOBALS['core015Reply'] = [$chat, $caption, $keyboard, $parseMode];
    return ['ok' => true];
}

function orderTelegram(string $callback): array
{
    global $pdo;
    $pdo = orderFixtureDatabase();
    unset($GLOBALS['core015Reply']);
    orderSame(true, AdminOrderDirectory::handle($pdo, 101, $callback, [], ['step' => 'home']), 'Directory handled callback');
    return $GLOBALS['core015Reply'];
}

final class OrderFixtureAdGate
{
    public static function _ax_domain(): string
    {
        return '';
    }
}

function orderFixtureSession(string $role): void
{
    Csrf::fx_session_start();
    PanelAccess::authenticate([
        'id_admin' => $role === 'admin' ? '101' : '102',
        'username' => $role === 'admin' ? 'fixture-admin' : 'fixture-staff',
        'rule' => $role === 'admin' ? 'administrator' : 'support',
        'password_hash' => 'fixture-hash',
    ]);
    // The test already initialized the schema and has no ad/provider integrations.
    $_SESSION['__faoxima_schema_ok'] = 1;
}

function orderPrepareWeb(string $root): void
{
    $repo = dirname(__DIR__, 2);
    if (!mkdir($root, 0700) || !mkdir($root . '/panel', 0700)) {
        throw new RuntimeException('Use a new fixture directory.');
    }
    foreach (['src', 'jdf.php', 'version'] as $name) {
        symlink($repo . '/' . $name, $root . '/' . $name);
    }
    foreach (['lib', 'css', 'js', 'fonts', 'logo'] as $name) {
        symlink($repo . '/panel/' . $name, $root . '/panel/' . $name);
    }
    foreach (['invoice.php', 'service.php', 'header.php'] as $name) {
        copy($repo . '/panel/' . $name, $root . '/panel/' . $name);
    }
    file_put_contents($root . '/config.php', '<?php $pdo = orderFixtureDatabase(); $adminnumber = "101";');
    file_put_contents($root . '/.core015-fixture', '');
}

function orderWebPage(string $root, string $page): array
{
    if (!is_file($root . '/.core015-fixture') || !in_array($page, ['invoice.php', 'service.php'], true)) {
        throw new RuntimeException('The web fixture serves only its prepared administration pages.');
    }
    class_alias(OrderFixtureAdGate::class, Faoxima\Admin\Web\Support\AdRedirect::class);
    $_SERVER['SCRIPT_NAME'] = '/panel/' . $page;
    require $root . '/panel/' . $page;
    return $pdo->queries;
}

// Other fixture regressions can import these helpers without running the CLI or web entry points.
if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== __FILE__) {
    return;
}

if (PHP_SAPI === 'cli-server') {
    $root = $_SERVER['DOCUMENT_ROOT'];
    $path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    if (!in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        || !is_file($root . '/.core015-fixture') || $_SERVER['REQUEST_METHOD'] !== 'GET') {
        http_response_code(404);
        return true;
    }
    if ($path === '/fixture-session') {
        orderFixtureSession(($_GET['role'] ?? '') === 'staff' ? 'staff' : 'admin');
        header('Location: /panel/invoice.php', true, 303);
        return true;
    }
    if (in_array($path, ['/panel/invoice.php', '/panel/service.php'], true)) {
        orderWebPage($root, basename($path));
        return true;
    }
    if (preg_match('~\A/panel/(?:css|js|fonts|logo)/[a-zA-Z0-9._-]+\z~', (string) $path)) {
        return false;
    }
    http_response_code(404);
    return true;
}

if (($argv[1] ?? '') === '--prepare-web') {
    orderPrepareWeb($argv[2]);
    exit(0);
}
if (in_array($argv[1] ?? '', ['--page', '--inspect-page'], true)) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    parse_str($argv[5] ?? '', $_GET);
    session_save_path($argv[2]);
    orderFixtureSession($argv[4]);
    if (($_GET['lookup'] ?? '') === 'fixture-private' && $argv[4] === 'admin') {
        $_SESSION['invoice_service_lookups']['fixture-private'] = ['term' => 'order:41', 'until' => time() + 60];
    }
    if ($argv[1] === '--inspect-page') {
        ob_start();
    }
    $queries = orderWebPage($argv[2], $argv[3]);
    if ($argv[1] === '--inspect-page') {
        $html = ob_get_clean();
        echo json_encode(['html' => $html, 'queries' => $queries], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
    session_destroy();
    exit(0);
}

function orderCapture(?array $views = null): array
{
    $root = sys_get_temp_dir() . '/core015-' . bin2hex(random_bytes(6));
    orderPrepareWeb($root);
    try {
        $output = $views !== null ? [] : [
            'telegram-purchase' => orderTelegram('oadm_d:i:41:buy:t:d:1'),
            'telegram-renewal' => orderTelegram('oadm_d:o:41:renew:t:d:1'),
            'telegram-extras' => orderTelegram('oadm:extra:t:d:1'),
            'telegram-receipt' => orderTelegram('oadm_d:r:41:receipts:t:d:1'),
            'telegram-unknown' => orderTelegram('oadm_d:i:order-unknown:buy:t:d:1'),
            'telegram-open' => orderTelegram('oadm:open:t:d:1'),
        ];
        foreach ($views ?? [
            'purchases' => ['invoice.php', 'admin', ''],
            'operations' => ['service.php', 'admin', ''],
            'renewals' => ['service.php', 'admin', 'status=extend_user'],
            'open' => ['service.php', 'admin', 'state=open'],
            'staff' => ['service.php', 'staff', ''],
        ] as $key => $args) {
            $mode = $views === null ? '--page' : '--inspect-page';
            $process = proc_open([PHP_BINARY, __FILE__, $mode, $root, ...$args], [1 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) {
                throw new RuntimeException('Unable to render a fixture page.');
            }
            $output[$key] = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            orderSame(0, proc_close($process), "Render $key");
        }
        return $output;
    } finally {
        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($files as $file) {
            $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($root);
    }
}

$output = orderCapture();
if (($argv[1] ?? '') === '--capture') {
    echo json_encode($output, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), PHP_EOL;
    exit(0);
}

function orderContains(string $haystack, string $text, string $case): void
{
    orderSame(true, str_contains($haystack, $text), $case);
}

orderContains($output['telegram-purchase'][1], '💳 وضعیت پرداخت ثبت شده', 'Paid purchase signal');
orderContains($output['telegram-purchase'][1], '<code>purchase-41</code>', 'Invoice identity');
orderContains($output['telegram-renewal'][1], '<code>renewal-41</code>', 'Independent operation identity');
orderContains($output['telegram-renewal'][1], '💰 مبلغ 9,001 تومان', 'Fractional Telegram price');
orderContains(json_encode($output['telegram-extras'][2], JSON_THROW_ON_ERROR), 'oadm_d:o:42:extra:t:d:1', 'Extra row callback');
orderContains(json_encode($output['telegram-receipt'][2], JSON_THROW_ON_ERROR), 'oadm_r:c:41:receipts:t:d:1', 'Original receipt action');
orderContains($output['telegram-receipt'][1], 'کد پرداخت <code>fixture-receipt</code>', 'Independent receipt identity');
orderContains($output['telegram-unknown'][1], '▫️ وضعیت &lt;b&gt;custom-state&lt;/b&gt;', 'Unknown Telegram state is escaped and neutral');
orderContains(json_encode($output['telegram-open'][2], JSON_THROW_ON_ERROR), 'oadm_d:o:42:open:t:d:1', 'Telegram open operation');

foreach ([
    'purchases' => ['aria-current="page">سفارش‌های خرید', 'پرداخت ثبت شده', '>1,601</bdi>', 'رایگان', 'invoice-amount"><bdi>—</bdi>', 'وضعیت نامشخص', '&lt;b&gt;نمونه&lt;/b&gt;'],
    'operations' => ['href="invoice.php">سفارش‌های خرید', 'نیاز به بررسی', 'تکمیل شد', 'ناموفق یا برگشت داده‌شده', '&lt;b&gt;fixture-type&lt;/b&gt;', '&lt;b&gt;fixture-state&lt;/b&gt;', '>21</bdi>', 'invoice-amount"><bdi>—</bdi>'],
    'renewals' => ['renewal-41', 'پرداخت ثبت شده', '>9,001</bdi>'],
    'open' => ['aria-current="page">عملیات معلق', '#FXM-44', '#42', 'name="reconcile_move" value="44"'],
    'staff' => ['href="invoice.php">سفارش‌های خرید', 'آرشیو عملیات اشتراک'],
] as $page => $parts) {
    foreach ($parts as $part) {
        orderContains($output[$page], $part, "$page output");
    }
}
foreach (['&lt;b&gt;fixture-type&lt;/b&gt;', '#45'] as $closed) {
    orderSame(false, str_contains($output['open'], $closed), 'Only open operations appear');
}
orderSame(false, str_contains($output['renewals'], 'تکمیل شد'), 'Paid renewal does not imply completion');
orderSame(0, preg_match('/<(?:input|button)\b[^>]+name="(?:ids\[\]|reconcile_move|resume_move)"/', $output['staff']),
    'Staff lack destructive and reconciliation controls');
orderSame(false, str_contains($output['operations'], '<b>fixture-type</b>'), 'Raw kind is text in the web renderer');

foreach (['9007199254740993', '20.5', ' 0 ', 0, null, '', 'not-numeric'] as $amount) {
    $web = OrderDisplay::webOperation('extra_user', 'done', $amount);
    $telegram = OrderDisplay::telegram('o', 'extra_user', 'done', $amount);
    orderSame($amount, $web['raw_amount'], 'Web raw amount');
    orderSame($amount, $telegram['raw_amount'], 'Telegram raw amount');
    $number = is_numeric($amount) ? number_format((float) $amount) : '—';
    orderSame($number, $telegram['amount_label'], 'Telegram numeric compatibility');
    orderSame(is_numeric($amount) && (float) $amount === 0.0 ? 'رایگان' : $number, $web['amount_label'], 'Web numeric compatibility');
}
orderSame('PAID', OrderDisplay::telegram('i', 'purchase', 'PAID', 0)['raw_state'], 'Original uppercase state');
orderSame('badge-gray', OrderDisplay::webPurchase('unknown', null, [])['state_marker'], 'Unknown purchase stays neutral');
orderSame('', OrderDisplay::webOperation('extra_user', 'maybe', 0)['state_marker'], 'Unknown operation stays neutral');

printf("CORE-015 order presentation passed on PHP %s (6 Telegram callbacks, 5 web views).\n", PHP_VERSION);
