<?php

declare(strict_types=1);

use Faoxima\Telegram\Runtime\SellerBot;

ini_set('display_errors', '0');
$root = dirname(__DIR__, 3);
require $root . '/src/bootstrap.php';
require $root . '/config.php';

$db = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
$mode = getenv('FAOXIMA_TEST_SQL_MODE');
if (is_string($mode) && $mode !== '') $db->exec('SET SESSION sql_mode = ' . $db->quote($mode));
$pdo = $db;
$connect = null;
$GLOBALS['pdo'] = $pdo;
$GLOBALS['connect'] = null;
$adminnumber = '9100';
$domainhosts = 'fixture.invalid';
$usernamebot = 'FixturePanelBot';
$APIKEY = '';
$setting = ['Channel_Report' => ''];
$panelHeaderSchemaSetup = false;
foreach (['adminnumber', 'domainhosts', 'usernamebot', 'APIKEY', 'setting', 'panelHeaderSchemaSetup'] as $name) {
    $GLOBALS[$name] = $$name;
}

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if (preg_match('~\A/bot[^/]+/([A-Za-z]+)\z~', $path, $method)) {
    $log = getenv('YASB_ADMIN_BOT_LOG');
    if (is_string($log) && $log !== '') {
        file_put_contents($log, $method[1] . PHP_EOL, FILE_APPEND | LOCK_EX);
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['ok' => true, 'result' => ['message_id' => 1, 'id' => 124, 'username' => 'FixtureShopBot']]);
    exit;
}
if ($path === '/api/seller-bot.php') {
    $_SERVER['HTTPS'] = 'on';
    SellerBot::run((string) getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'),
        'https://fixture.invalid/app/seller.php',
        static function () use ($db): PDO {
            return $db;
        },
        (string) getenv('YASB_ADMIN_BOT_API'), null);
    exit;
}
if (preg_match('~\A/panel/([a-z0-9_]+\.php)\z~', $path, $page)) {
    $file = $root . '/panel/' . $page[1];
    if (is_file($file)) {
        $_SERVER['SCRIPT_NAME'] = '/panel/' . $page[1];
        $_SERVER['PHP_SELF'] = '/panel/' . $page[1];
        chdir($root);
        require $file;
        exit;
    }
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo 'Not found';
