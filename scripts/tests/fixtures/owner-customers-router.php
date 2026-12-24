<?php

declare(strict_types=1);

use Faoxima\Api\Endpoints\CheckoutDraft;

ini_set('display_errors', '0');
require dirname(__DIR__, 3) . '/src/bootstrap.php';
$_SERVER['HTTPS'] = 'on';
$channels = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
CheckoutDraft::run($channels, static function (): PDO {
    return new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
        getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
});
