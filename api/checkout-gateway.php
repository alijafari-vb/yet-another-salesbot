<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CheckoutGateway;
use Faoxima\Api\Runtime\Input;
use Faoxima\Api\Runtime\MiniApp;
use Faoxima\Api\Runtime\Response;

ini_set('display_errors', '0');
require_once __DIR__ . '/../src/bootstrap.php';

$peers = getenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS', true);
$dbConnect = static function (): PDO {
    static $database;
    if ($database instanceof PDO) return $database;
    define('FAOXIMA_LAZY_MYSQLI', true);
    require __DIR__ . '/../config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Gateway database unavailable');
    }
    return $database = $pdo;
};
$db = null;
try { $db = $dbConnect(); } catch (Throwable) {}
$channels = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($db);
if (!$peers || !$channels) {
    Response::notFound();
}

$gatewayRequest = CheckoutGateway::run($peers, $channels, $dbConnect);

if (isset($gatewayRequest['update'])) {
    http_response_code(200);
    $gatewayTelegramUpdate = $gatewayRequest['update'];
    // Both handlers still enforce their native credential. This value comes from core configuration.
    $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = $gatewayRequest['secret'];
    if ($gatewayRequest['channel'] === 'primary') {
        require __DIR__ . '/../index.php';
    } else {
        $_GET = ['channel' => $gatewayRequest['channel']];
        require __DIR__ . '/seller-bot.php';
    }
    return;
}

if ($gatewayRequest !== null) {
    try {
        define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
        require_once __DIR__ . '/../src/Api/Runtime/bootstrap.php';
        $_SERVER['REQUEST_METHOD'] = $gatewayRequest['method'];
        $payload = Input::sanitise($gatewayRequest['payload']);
        MiniApp::dispatch($payload, static fn (string $action): array => MiniApp::rx_miniapp_user(
            $action, $gatewayRequest['token'], $gatewayRequest['allowed']
        ));
    } catch (Throwable $error) {
        error_log('[primary-miniapp-gateway] ' . $error::class);
        Response::fail(503, 'Gateway core unavailable');
    }
}
