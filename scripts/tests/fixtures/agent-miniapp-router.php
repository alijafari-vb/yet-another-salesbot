<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CheckoutDraft;

ini_set('display_errors', '0');
require dirname(__DIR__, 3) . '/src/bootstrap.php';
$_SERVER['HTTPS'] = 'on';
$channels = (string) getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS');
$web = $_SERVER['HTTP_X_TEST_WEB_CUSTOMER'] ?? null;
CheckoutDraft::run($channels, static function (): PDO {
    $db = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
        getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
    $mode = getenv('FAOXIMA_TEST_SQL_MODE');
    if ($mode !== false && $mode !== '') $db->exec('SET SESSION sql_mode = ' . $db->quote($mode));
    return $db;
}, is_string($web) && $web !== '' ? static function (string $name, array $config, ?array &$owner = null) use ($web): string {
    return $web;
} : null);
