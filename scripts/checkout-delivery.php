<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\MarzbanCheckoutDelivery;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$seller = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$invoice = $argv[2] ?? '';
if ($argc !== 3 || $seller === false || !preg_match('/\A[0-9a-f]{32}\z/', $invoice)) {
    fwrite(STDERR, "Usage: php scripts/checkout-delivery.php <seller-id> <invoice-id>\n");
    exit(2);
}
$routes = getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES', true);
if ($routes === false || $routes === '') {
    fwrite(STDERR, "Checkout delivery is disabled.\n");
    exit(2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/config.php';

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('database_unavailable');
    }
    $result = CheckoutDelivery::run($pdo, $seller, $invoice, new MarzbanCheckoutDelivery($pdo, $routes));
    echo json_encode(['status' => $result], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($result === 'delivered' ? 0 : 3);
} catch (Throwable $error) {
    fwrite(STDERR, "Checkout delivery worker is unavailable.\n");
    exit(1);
}
