<?php

declare(strict_types=1);

// Test router: exposes SellerBot::run over HTTP the same way api/seller-bot.php does for a direct
// webhook update, so the customer chat entry can be checked end to end against a local Telegram mock.
use Faoxima\Telegram\Runtime\SellerBot;

ini_set('display_errors', '0');
require dirname(__DIR__, 3) . '/src/bootstrap.php';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_METHOD'] = 'POST';
$channels = (string) getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS');
$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = (string) (getenv('OWNER_TEST_WEBHOOK_SECRET') ?: '');
SellerBot::run($channels, 'https://fixture.invalid/app/seller.php', static function (): PDO {
    $db = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
        getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
    $mode = getenv('FAOXIMA_TEST_SQL_MODE');
    if ($mode !== false && $mode !== '') $db->exec('SET SESSION sql_mode = ' . $db->quote($mode));
    return $db;
}, (string) getenv('FAOXIMA_SELLER_BOT_FIXTURE_API'));
