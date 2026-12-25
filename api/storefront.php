<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CheckoutDraft;
use Faoxima\Api\Runtime\Response;
use Faoxima\Api\Runtime\StorefrontSession;

ini_set('display_errors', '0');
require_once __DIR__ . '/../src/bootstrap.php';

$origin = getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN', true);
$issuer = getenv('FAOXIMA_STOREFRONT_WEB_ISSUER', true);
if (($_SERVER['HTTP_HOST'] ?? '') !== substr($origin, 8)) {
    Response::forbidden();
}
if (array_key_exists('event', $_GET)
    || in_array($_GET['export'] ?? null, ['seller-invoices', 'seller-credit', 'seller-funnel', 'seller-cohorts', 'seller-loyalty'], true)) {
    Response::notFound();
}

$dbConnect = static function (): PDO {
    static $database;
    if ($database instanceof PDO) {
        return $database;
    }
    define('FAOXIMA_LAZY_MYSQLI', true);
    require __DIR__ . '/../config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Storefront database unavailable');
    }
    return $database = $pdo;
};
$db = null;
try { $db = $dbConnect(); } catch (Throwable) {}
$channels = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($db);
if (!$channels || !$issuer || !is_string($origin) || !preg_match('~\Ahttps://[a-zA-Z0-9.-]+(?::[0-9]{1,5})?\z~', $origin)) {
    Response::notFound();
}
CheckoutDraft::run($channels, $dbConnect, static function (string $channel, array $config, ?array &$owner = null) use ($origin, $issuer, $dbConnect): string {
    return StorefrontSession::authorize($origin, $issuer, $channel, $config['sellerId'], $dbConnect, $config, $owner);
});
