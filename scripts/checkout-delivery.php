<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\MarzbanCheckoutDelivery;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$seller = filter_var($argv[1] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$job = $argv[2] ?? '';
if ($argc !== 3 || $seller === false || ($job !== '--batch' && !preg_match('/\A[0-9a-f]{32}\z/', $job))) {
    fwrite(STDERR, "Usage: php scripts/checkout-delivery.php <seller-id> <invoice-id|--batch>\n");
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
    $driver = new MarzbanCheckoutDelivery($pdo, $routes);
    $pdo->query('SELECT subscription_url FROM checkout_seller_delivery_result LIMIT 0');
    if ($job === '--batch') {
        if (!$driver->hasSeller($seller)) {
            fwrite(STDERR, "Checkout delivery seller is not configured.\n");
            exit(2);
        }
        $results = CheckoutDelivery::runBatch($pdo, $seller, $driver);
        echo json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($results['retry'] === 0 ? 0 : 3);
    }
    $result = CheckoutDelivery::run($pdo, $seller, $job, $driver);
    echo json_encode(['status' => $result], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($result === 'delivered' ? 0 : 3);
} catch (Throwable $error) {
    fwrite(STDERR, "Checkout delivery worker is unavailable.\n");
    exit(1);
}
