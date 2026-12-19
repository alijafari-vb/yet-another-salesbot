<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CheckoutGateway;
use Faoxima\Api\Runtime\Input;
use Faoxima\Api\Runtime\MiniApp;
use Faoxima\Api\Runtime\Response;

ini_set('display_errors', '0');
require_once __DIR__ . '/../src/bootstrap.php';

$peers = getenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS', true);
$channels = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
if (!$peers || !$channels) {
    Response::notFound();
}

$miniAppRequest = CheckoutGateway::run($peers, $channels, static function (): PDO {
    define('FAOXIMA_LAZY_MYSQLI', true);
    require __DIR__ . '/../config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Gateway database unavailable');
    }
    return $pdo;
});

if ($miniAppRequest !== null) {
    try {
        define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
        require_once __DIR__ . '/../src/Api/Runtime/bootstrap.php';
        $_SERVER['REQUEST_METHOD'] = $miniAppRequest['method'];
        $payload = Input::sanitise($miniAppRequest['payload']);
        MiniApp::dispatch($payload, static fn (string $action): array => MiniApp::rx_miniapp_user(
            $action, $miniAppRequest['token'], $miniAppRequest['allowed']
        ));
    } catch (Throwable $error) {
        error_log('[primary-miniapp-gateway] ' . $error::class);
        Response::fail(503, 'Gateway core unavailable');
    }
}
