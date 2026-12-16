<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CustomerIdentity;
use Faoxima\Api\Runtime\CustomerIdentityLink;

$origin = getenv('FAOXIMA_CUSTOMER_IDENTITY_ORIGIN');
$issuer = getenv('FAOXIMA_CUSTOMER_IDENTITY_ISSUER');
if (getenv('FAOXIMA_CUSTOMER_IDENTITY_STAGING') !== '1' || !$origin || !$issuer) {
    http_response_code(404);
    exit;
}

define('FAOXIMA_SKIP_BOTAPI_ROUTER', true);
define('FAOXIMA_LAZY_MYSQLI', true);
ini_set('display_errors', '0');
try {
    require_once __DIR__ . '/../src/bootstrap.php';
    require_once __DIR__ . '/../config.php';
    require_once __DIR__ . '/../botapi.php';
    CustomerIdentity::run(new CustomerIdentityLink($pdo, $issuer, $APIKEY), $origin);
} catch (Throwable $error) {
    error_log('[customer-identity] unavailable: ' . $error::class . ' ' . $error->getCode());
    http_response_code(503);
}
