<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CheckoutDraft;
use Faoxima\Api\Runtime\Response;

ini_set('display_errors', '0');
require_once __DIR__ . '/../src/bootstrap.php';

$channels = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
if ($channels === false || $channels === '') {
    Response::notFound();
}

CheckoutDraft::run($channels, static function (): PDO {
    define('FAOXIMA_LAZY_MYSQLI', true);
    require __DIR__ . '/../config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Draft database unavailable');
    }
    return $pdo;
});
