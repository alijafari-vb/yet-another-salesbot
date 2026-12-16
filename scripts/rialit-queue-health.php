<?php

declare(strict_types=1);

use Faoxima\Payments\Gateways\Rialit\QueueHealth;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$age = $argv[1] ?? '300';
if ($argc > 2 || !preg_match('/\A[1-9][0-9]{0,5}\z/', $age)) {
    fwrite(STDERR, "Usage: php scripts/rialit-queue-health.php [max-age-seconds]\n");
    exit($argc === 2 && $age === '--help' ? 0 : 2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require dirname(__DIR__) . '/src/bootstrap.php';
require dirname(__DIR__) . '/config.php';

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('database_unavailable');
    }
    $report = QueueHealth::inspect($pdo, (int) $age);
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    exit($report['status'] === 'ok' ? 0 : 3);
} catch (Throwable $error) {
    $reason = $error instanceof PDOException ? (string) $error->getCode() : 'inspection_failed';
    fwrite(STDERR, 'Rialit queue health unavailable (' . $reason . ").\n");
    exit(1);
}
