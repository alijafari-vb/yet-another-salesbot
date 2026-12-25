<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Api\Endpoints\CheckoutDraft;
use Faoxima\Payments\Receipts\CheckoutForapp;
use Faoxima\Telegram\Runtime\SellerBot;

set_exception_handler(static function (Throwable $error): void {
    http_response_code(500);
    header('Content-Type: application/json');
    echo json_encode(['debug' => $error::class, 'message' => $error->getMessage()], JSON_UNESCAPED_UNICODE);
});
$_SERVER['HTTPS'] = 'on';
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Fixture database required'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/api/seller-bot.php') {
    $appUrl = getenv('FAOXIMA_SELLER_MINIAPP_URL', true) ?: '';
    $apiOrigin = getenv('FAOXIMA_SELLER_BOT_FIXTURE_API', true) ?: 'https://api.telegram.org';
    SellerBot::run(CheckoutChannelStore::config($pdo), $appUrl, static fn (): PDO => $pdo, $apiOrigin);
    return true;
}
if ($path === '/payment/forapp.php') {
    CheckoutForapp::respond($pdo, $_GET['account'] ?? null);
    return true;
}
if ($path === '/api/checkout-draft.php') {
    CheckoutDraft::run(CheckoutChannelStore::config($pdo), static fn (): PDO => $pdo);
    return true;
}
http_response_code(404);
return true;
