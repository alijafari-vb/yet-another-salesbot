<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\ReadOnlyAssistant;
use Faoxima\Api\Runtime\Response;

ini_set('display_errors', '0');
require_once __DIR__ . '/../src/bootstrap.php';

$dbConnect = static function (): PDO {
    static $database;
    if ($database instanceof PDO) return $database;
    define('FAOXIMA_LAZY_MYSQLI', true);
    define('FAOXIMA_SKIP_INSTALLER_CLEANUP', true);
    require __DIR__ . '/../config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Assistant database unavailable');
    }
    return $database = $pdo;
};
$db = null;
try { $db = $dbConnect(); } catch (Throwable) {}
$channels = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($db);
if (getenv('FAOXIMA_READ_ONLY_ASSISTANT', true) !== '1' || $channels === false || $channels === '') {
    Response::notFound();
}

ReadOnlyAssistant::run($channels, $dbConnect);
