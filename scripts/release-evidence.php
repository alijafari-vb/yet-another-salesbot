<?php

declare(strict_types=1);

use Faoxima\Payments\Fulfillment\Store;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 1) {
    fwrite(STDERR, "Usage: php scripts/release-evidence.php\n");
    exit($argc === 2 && $argv[1] === '--help' ? 0 : 2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);

$root = dirname(__DIR__);
require_once $root . '/src/bootstrap.php';
require $root . '/config.php';

try {
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('database_unavailable');
    }

    $catalog = file($root . '/docs/recovery/schema/catalog.sql', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($catalog === false || $catalog === []) {
        throw new RuntimeException('schema_catalog_unavailable');
    }

    $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ, READ ONLY');
    $database = Store::tx($pdo, static function (PDO $pdo) use ($catalog): array {
        $database = $pdo->query("SELECT VERSION() AS version,
            @@lower_case_table_names AS lower_case_table_names,
            DEFAULT_CHARACTER_SET_NAME AS charset, DEFAULT_COLLATION_NAME AS collation
            FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = DATABASE()")->fetch(PDO::FETCH_ASSOC);
        if (!is_array($database)) {
            throw new RuntimeException('schema_metadata_unavailable');
        }
        $digest = hash_init('sha256');
        $count = 0;
        foreach ($catalog as $statement) {
            $rows = $pdo->query($statement);
            while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                $values = array_map(static fn ($value) => $value === null ? null : (string) $value, $row);
                hash_update($digest, json_encode($values, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
                ++$count;
            }
        }
        return $database + ['catalog_rows' => $count, 'catalog_sha256' => hash_final($digest)];
    });

    $head = null;
    if (file_exists($root . '/.git') && function_exists('proc_open')) {
        $git = @proc_open(['git', 'rev-parse', '--verify', 'HEAD'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
        if (is_resource($git)) {
            $candidate = trim((string) stream_get_contents($pipes[1]));
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($git) === 0 && preg_match('/\A[0-9a-f]{40}(?:[0-9a-f]{24})?\z/', $candidate)) {
                $head = $candidate;
            }
        }
    }

    $hashes = [];
    foreach (['version', 'table.php', 'scripts/manual-sales.php', 'src/Admin/Reporting/ManualSaleReceipts.php',
        'src/Admin/Reporting/ManualReceiptReadiness.php', 'src/Services/Fulfillment/PaymentDelivery.php'] as $path) {
        $hashes[$path] = is_file($root . '/' . $path) ? hash_file('sha256', $root . '/' . $path) : null;
    }
    $extensions = [];
    foreach (['curl', 'gd', 'intl', 'mbstring', 'mysqli', 'openssl', 'pdo_mysql', 'redis', 'zip'] as $extension) {
        $extensions[$extension] = phpversion($extension) ?: null;
    }
    $version = trim((string) file_get_contents($root . '/version'));
    echo json_encode([
        'format' => 1,
        'observed_at_utc' => gmdate(DATE_ATOM),
        'php' => ['version' => PHP_VERSION, 'sapi' => PHP_SAPI, 'extensions' => $extensions],
        'database' => $database,
        'code' => ['version' => $version, 'git_head' => $head, 'file_sha256' => $hashes],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (Throwable $error) {
    $reason = preg_match('/\A[a-z_]+\z/', $error->getMessage()) ? $error->getMessage() : (string) $error->getCode();
    fwrite(STDERR, 'Release evidence unavailable (' . $reason . ").\n");
    exit(1);
}
