<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\CustomerIdentitySchema;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$command = $argv[1] ?? '';
if ($argc !== 2 || !in_array($command, ['install-v1', 'prune'], true)) {
    fwrite(STDERR, "Usage: php scripts/customer-identity.php install-v1|prune\n");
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
    if ($command === 'install-v1') {
        CustomerIdentitySchema::installV1($pdo);
        echo "Customer identity schema v1 ready.\n";
    } else {
        echo json_encode(CustomerIdentitySchema::pruneExpired($pdo), JSON_THROW_ON_ERROR) . PHP_EOL;
    }
} catch (Throwable $error) {
    fwrite(STDERR, 'Customer identity operation failed (' . $error::class . ' ' . $error->getCode() . ").\n");
    exit(1);
}
