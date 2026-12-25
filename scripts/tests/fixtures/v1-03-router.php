<?php

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/src/bootstrap.php';

use Faoxima\Api\Endpoints\CheckoutDraft;
use Faoxima\Api\Endpoints\CheckoutGateway;
use Faoxima\Api\Runtime\Input;
use Faoxima\Api\Runtime\MiniApp;
use Faoxima\Orders\Checkout\CheckoutChannelStore;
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
$connect = static fn (): PDO => $pdo;
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($path === '/api/checkout-gateway.php') {
    $peers = getenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS', true) ?: '';
    $channels = CheckoutChannelStore::config($pdo);
    if ($peers === '' || !$channels) {
        http_response_code(404);
        return true;
    }
    $gatewayRequest = CheckoutGateway::run($peers, $channels, $connect);
    if (isset($gatewayRequest['update'])) {
        $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = $gatewayRequest['secret'];
        $apiOrigin = getenv('FAOXIMA_SELLER_BOT_FIXTURE_API', true) ?: 'https://api.telegram.org';
        if ($gatewayRequest['channel'] !== 'primary') {
            $_GET = ['channel' => $gatewayRequest['channel']];
            $appUrl = getenv('FAOXIMA_SELLER_MINIAPP_URL', true) ?: '';
            SellerBot::run($channels, $appUrl, $connect, $apiOrigin, $gatewayRequest['update'],
                $gatewayRequest['sellerCards'] ?? false, $gatewayRequest['sellerPlans'] ?? false);
        } else {
            http_response_code(404);
        }
        return true;
    }
    if ($gatewayRequest !== null) {
        define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
        require_once dirname(__DIR__, 3) . '/src/Api/Runtime/bootstrap.php';
        $_SERVER['REQUEST_METHOD'] = $gatewayRequest['method'];
        $payload = Input::sanitise($gatewayRequest['payload']);
        MiniApp::dispatch($payload, static fn (string $action): array =>
            MiniApp::rx_miniapp_user($action, $gatewayRequest['token'], $gatewayRequest['allowed']));
    }
    return true;
}
if ($path === '/api/checkout-draft.php') {
    CheckoutDraft::run(CheckoutChannelStore::config($pdo), $connect);
    return true;
}
if ($path === '/api/seller-bot.php') {
    $appUrl = getenv('FAOXIMA_SELLER_MINIAPP_URL', true) ?: '';
    $apiOrigin = getenv('FAOXIMA_SELLER_BOT_FIXTURE_API', true) ?: 'https://api.telegram.org';
    SellerBot::run(CheckoutChannelStore::config($pdo), $appUrl, $connect, $apiOrigin);
    return true;
}
if ($path === '/payment/forapp.php') {
    \Faoxima\Payments\Receipts\CheckoutForapp::respond($pdo, $_GET['account'] ?? null);
    return true;
}
http_response_code(404);
return true;
