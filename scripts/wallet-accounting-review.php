<?php

declare(strict_types=1);

use Faoxima\Core\Bootstrap\Autoloader;
use Faoxima\Orders\Accounting\RecordedWalletEvidence;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(2);
}

require_once dirname(__DIR__) . '/src/Core/Bootstrap/Autoloader.php';
Autoloader::register();

if (array_slice($argv, 1) === ['--help']) {
    fwrite(STDOUT, <<<'HELP'
        Usage: php scripts/wallet-accounting-review.php --disposable-restore --snapshot=NAME --user=NAME
               [--port=3306 | --socket=/absolute/path] [--max-rows=100000]

        Select an authorized disposable local MySQL/MariaDB restore. Use an account with direct
        SELECT grants only. Set FAOXIMA_WALLET_REVIEW_PASSWORD in the environment.
        The report describes recorded wallet movement in legacy units and gaps in balance-after
        evidence. Exit 0 available, 1 partial, 2 invalid invocation, 3 unavailable.
        HELP . "\n");
    exit(0);
}

$options = [];
$valid = true;
foreach (array_slice($argv, 1) as $argument) {
    [$name, $value] = array_pad(explode('=', $argument, 2), 2, null);
    if (array_key_exists($name, $options) || !in_array($name, [
        '--disposable-restore', '--snapshot', '--user', '--port', '--socket', '--max-rows',
    ], true) || (($name === '--disposable-restore') !== ($value === null))) {
        $valid = false;
        break;
    }
    $options[$name] = $value;
}
$snapshot = $options['--snapshot'] ?? '';
$user = $options['--user'] ?? '';
$port = $options['--port'] ?? '3306';
$socket = $options['--socket'] ?? null;
$limit = $options['--max-rows'] ?? (string) RecordedWalletEvidence::MAX_ROWS;

if (!$valid || !array_key_exists('--disposable-restore', $options)
    || preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $snapshot) !== 1
    || preg_match('/\A[A-Za-z0-9_%-]{1,32}\z/', $user) !== 1
    || preg_match('/\A[1-9][0-9]{0,4}\z/', $port) !== 1 || (int) $port > 65535
    || ($socket !== null && (isset($options['--port']) || preg_match('~\A/[^;\x00-\x1f\x7f]{1,106}\z~', $socket) !== 1))
    || preg_match('/\A[1-9][0-9]{0,5}\z/', $limit) !== 1 || (int) $limit > RecordedWalletEvidence::MAX_ROWS) {
    $result = RecordedWalletEvidence::report('unavailable', 'invalid_arguments');
    $exit = 2;
} else {
    $endpoint = $socket === null ? 'host=127.0.0.1;port=' . $port : 'unix_socket=' . $socket;
    try {
        $pdo = @new PDO("mysql:$endpoint;dbname=$snapshot;charset=utf8mb4", $user, (string) getenv('FAOXIMA_WALLET_REVIEW_PASSWORD'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);
        $result = RecordedWalletEvidence::inspect($pdo, (int) $limit);
    } catch (PDOException) {
        $result = RecordedWalletEvidence::report('unavailable', 'snapshot_connection_failed');
    }
    $exit = match ($result['state']) {
        'available' => 0,
        'partial' => 1,
        default => 3,
    };
}
fwrite(STDOUT, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
exit($exit);
