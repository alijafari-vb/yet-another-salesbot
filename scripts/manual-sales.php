<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$command = $argv[1] ?? '';
if (!in_array($command, ['install', 'people-check', 'people-install'], true)) {
    fwrite(STDERR, "Usage: php scripts/manual-sales.php install|people-check|people-install\n");
    exit(2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);

chdir(dirname(__DIR__));
require_once 'src/bootstrap.php';
require 'config.php';

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('database_unavailable');
    }
    if ($command !== 'install') {
        $state = ManualSalesDossierSchema::inspect($pdo);
        echo json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
        if (!$state['legacy_ready'] || $state['incompatible'] !== []) {
            exit(1);
        }
        if ($command === 'people-install') {
            ManualSalesDossierSchema::install($pdo);
            echo "MANUAL SALES DOSSIER READY\n";
        }
        exit(0);
    }
    ManualSales::install($pdo);
    if (!ManualSales::available($pdo)) {
        throw new RuntimeException('schema_unavailable');
    }
    echo "MANUAL SALES READY\n";
} catch (Throwable $error) {
    fwrite(STDERR, 'Manual sales setup failed (' . $error::class . ' ' . $error->getCode() . ").\n");
    exit(1);
}
