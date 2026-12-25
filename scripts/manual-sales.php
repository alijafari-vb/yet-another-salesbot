<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualLedger;
use Faoxima\Admin\Reporting\ManualLedgerSchema;
use Faoxima\Admin\Reporting\ManualReceiptControl;
use Faoxima\Admin\Reporting\ManualReceiptReadiness;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSaleReceipts;
use Faoxima\Admin\Reporting\ManualSalesDossierSchema;
use Faoxima\Admin\Reporting\ManualSalesMigration;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$command = $argv[1] ?? '';
if (!in_array($command, ['install', 'ledger-install', 'ledger-check', 'ledger-status', 'ledger-migrate', 'people-check', 'people-install', 'receipts-check', 'receipts-check-all', 'receipts-install', 'receipts-enable',
    'receipts-status', 'receipts-pause', 'receipts-resume'], true)) {
    fwrite(STDERR, "Usage: php scripts/manual-sales.php install|ledger-install|ledger-check|ledger-status|ledger-migrate [--dry-run] [--backup=<path>]|people-check|people-install|receipts-install|receipts-check [after-order-id]|receipts-check-all|receipts-enable <order-id>|receipts-status|receipts-pause|receipts-resume\n");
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
    if ($command === 'ledger-check' || $command === 'ledger-status') {
        echo json_encode(ManualLedgerSchema::status($pdo), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
        exit(ManualLedgerSchema::ready($pdo) ? 0 : 3);
    }
    if ($command === 'ledger-install') {
        ManualLedgerSchema::install($pdo);
        echo "MANUAL LEDGER SCHEMA READY\n";
        exit(0);
    }
    if ($command === 'ledger-migrate') {
        $dryRun = in_array('--dry-run', $argv, true);
        $backup = null;
        foreach (array_slice($argv, 2) as $argument) {
            if (str_starts_with($argument, '--backup=')) {
                $backup = substr($argument, 9);
            }
        }
        $report = ManualSalesMigration::run($pdo, $dryRun, $backup);
        echo json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) . PHP_EOL;
        exit($report['ok'] ? 0 : 3);
    }
    if ($command === 'receipts-check') {
        $report = ManualReceiptReadiness::inspect($pdo, $argv[2] ?? '');
        echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
        exit($report['blocked'] === [] ? 0 : 3);
    }
    if ($command === 'receipts-check-all') {
        $report = ManualReceiptReadiness::inspectAll($pdo);
        echo json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
        exit($report['blocked_total'] === 0 ? 0 : 3);
    }
    if ($command === 'receipts-install') {
        if (ManualLedger::active($pdo)) {
            throw new RuntimeException('receipts_legacy_disabled_after_ledger');
        }
        ManualSaleReceipts::install($pdo);
        echo "MANUAL RECEIPT SCHEMA READY\n";
        exit(0);
    }
    if (in_array($command, ['receipts-status', 'receipts-pause', 'receipts-resume'], true)) {
        if ($command !== 'receipts-status') {
            ManualReceiptControl::setAccepting($pdo, $command === 'receipts-resume');
        }
        echo ManualReceiptControl::generation($pdo) === null ? "MANUAL RECEIPTS PAUSED\n" : "MANUAL RECEIPTS OPEN\n";
        exit(0);
    }
    if ($command === 'receipts-enable') {
        if (ManualLedger::active($pdo)) {
            throw new RuntimeException('receipts_legacy_disabled_after_ledger');
        }
        ManualSaleReceipts::enable($pdo, $argv[2] ?? '');
        echo "MANUAL RECEIPTS ENABLED FOR ORDER\n";
        exit(0);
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
    $reason = preg_match('/\A[a-z_]+\z/', $error->getMessage()) ? $error->getMessage() : (string) $error->getCode();
    fwrite(STDERR, 'Manual sales setup failed (' . $error::class . ' ' . $reason . ").\n");
    exit(1);
}
