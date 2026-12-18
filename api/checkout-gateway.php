<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CheckoutGateway;
use Faoxima\Api\Runtime\Response;

ini_set('display_errors', '0');
require_once __DIR__ . '/../src/bootstrap.php';

$peers = getenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS', true);
$channels = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
if (!$peers || !$channels) {
    Response::notFound();
}

CheckoutGateway::run($peers, $channels, static function (): PDO {
    define('FAOXIMA_LAZY_MYSQLI', true);
    require __DIR__ . '/../config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Gateway database unavailable');
    }
    return $pdo;
});
