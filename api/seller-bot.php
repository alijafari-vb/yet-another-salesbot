<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\Response;
use Faoxima\Telegram\Runtime\SellerBot;

ini_set('display_errors', '0');
require_once __DIR__ . '/../src/bootstrap.php';

$dbConnect = static function (): PDO {
    static $database;
    if ($database instanceof PDO) return $database;
    define('FAOXIMA_LAZY_MYSQLI', true);
    require __DIR__ . '/../config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Seller bot database unavailable');
    }
    return $database = $pdo;
};
$appUrl = getenv('FAOXIMA_SELLER_MINIAPP_URL', true);
$db = null;
try { $db = $dbConnect(); } catch (Throwable) {}
$channels = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($db);
if (!$channels || !$appUrl) {
    Response::notFound();
}

$apiOrigin = getenv('FAOXIMA_SELLER_BOT_FIXTURE_API', true) ?: 'https://api.telegram.org';
if ($apiOrigin !== 'https://api.telegram.org' && !preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~', $apiOrigin)) {
    Response::fail(503, 'Seller bot temporarily unavailable');
}

SellerBot::run($channels, $appUrl, $dbConnect, $apiOrigin, $gatewayTelegramUpdate ?? null, $gatewayRequest['sellerCards'] ?? false, $gatewayRequest['sellerPlans'] ?? false);
