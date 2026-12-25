<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CheckoutDraft;
use Faoxima\Api\Runtime\Response;

ini_set('display_errors', '0');
require_once __DIR__ . '/../src/bootstrap.php';

$dbConnect = static function (): PDO {
    static $database;
    if ($database instanceof PDO) return $database;
    define('FAOXIMA_LAZY_MYSQLI', true);
    require __DIR__ . '/../config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Draft database unavailable');
    }
    return $database = $pdo;
};
$db = null;
try { $db = $dbConnect(); } catch (Throwable) {}
$channels = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($db);
if ($channels === false || $channels === '') {
    Response::notFound();
}

CheckoutDraft::run($channels, $dbConnect);
