<?php

declare(strict_types=1);

use Faoxima\Payments\Gateways\Rialit\QueueHealth;
use Faoxima\Payments\Gateways\Rialit\QueueMetrics;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$args = array_slice($argv, 1);
$metricsFile = null;
$option = array_search('--prometheus', $args, true);
if ($option !== false && isset($args[$option + 1])) {
    $metricsFile = $args[$option + 1];
    array_splice($args, $option, 2);
}
$age = $args[0] ?? '300';
if (count($args) > 1 || !preg_match('/\A[1-9][0-9]{0,5}\z/', $age)
    || ($metricsFile !== null && !preg_match('~\A/[^\r\n\x00]+\.prom\z~', $metricsFile))) {
    fwrite(STDERR, "Usage: php scripts/rialit-queue-health.php [max-age-seconds] [--prometheus /absolute/path/rialit.prom]\n");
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
    if ($metricsFile !== null) {
        QueueMetrics::publish($report, $metricsFile);
    }
    echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
    exit($report['status'] === 'ok' ? 0 : 3);
} catch (Throwable $error) {
    $reason = $error instanceof PDOException ? (string) $error->getCode() : 'inspection_failed';
    fwrite(STDERR, 'Rialit queue health unavailable (' . $reason . ").\n");
    exit(1);
}
