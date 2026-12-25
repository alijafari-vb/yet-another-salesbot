<?php

declare(strict_types=1);

use Faoxima\Telegram\Gateway\Protocol;
use Faoxima\Telegram\Gateway\Routes;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require dirname(__DIR__) . '/src/bootstrap.php';

try {
    require dirname(__DIR__) . '/config.php';
    if (!$pdo instanceof PDO) throw new RuntimeException('Gateway database unavailable');
    $command = $argv[1] ?? 'status';
    $peerConfig = getenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS', true) ?: '';
    $peers = $peerConfig !== '' ? Protocol::peers($peerConfig) : null;
    if ($command === 'status' || $command === 'list') {
        $peer = $argv[2] ?? null;
        echo json_encode(['status' => true, 'routes' => Routes::health($pdo, is_string($peer) && $peer !== '' ? $peer : null)],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'register') {
        $route = $argv[2] ?? '';
        $peer = $argv[3] ?? '';
        $kind = $argv[4] ?? '';
        $priority = $argv[5] ?? '';
        if (!ctype_digit((string) $priority)) throw new InvalidArgumentException('Priority must be numeric.');
        $options = [];
        foreach (array_slice($argv, 6) as $arg) {
            if (!preg_match('/\A--(base|notify|channels|capabilities)=(.+)\z/', $arg, $match)) {
                throw new InvalidArgumentException('Invalid register option.');
            }
            $options[$match[1]] = $match[2];
        }
        $capabilities = [];
        if (isset($options['capabilities'])) {
            $capabilities = json_decode($options['capabilities'], true, 5, JSON_THROW_ON_ERROR);
            if (!is_array($capabilities)) throw new InvalidArgumentException('Invalid capabilities JSON.');
        }
        $channels = isset($options['channels']) ? array_values(array_filter(explode(',', $options['channels']), 'strlen')) : [];
        $saved = Routes::register($pdo, $route, [
            'peer' => $peer, 'kind' => $kind, 'priority' => (int) $priority,
            'base_url' => $options['base'] ?? null, 'notify_url' => $options['notify'] ?? null,
            'channels' => $channels, 'capabilities' => $capabilities,
        ], $peers);
        echo json_encode(['status' => true, 'route' => Routes::health($pdo, $peer)[0] ?? null],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'bind') {
        $channel = $argv[2] ?? '';
        $route = $argv[3] ?? '';
        $ok = Routes::bind($pdo, $channel, $route);
        echo json_encode(['status' => $ok], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($ok ? 0 : 1);
    }
    if ($command === 'close' || $command === 'unbind') {
        $channel = $argv[2] ?? '';
        if (!Routes::names($channel)) throw new InvalidArgumentException('Invalid channel.');
        Routes::closeChannel($pdo, $channel);
        echo json_encode(['status' => true], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    if ($command === 'up') {
        $route = $argv[2] ?? '';
        $ok = Routes::markUp($pdo, $route);
        echo json_encode(['status' => $ok], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($ok ? 0 : 1);
    }
    if ($command === 'down') {
        $route = $argv[2] ?? '';
        $ok = Routes::markDown($pdo, $route, $argv[3] ?? 'operator_down');
        echo json_encode(['status' => $ok], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($ok ? 0 : 1);
    }
    if ($command === 'remove') {
        $route = $argv[2] ?? '';
        $ok = Routes::remove($pdo, $route);
        echo json_encode(['status' => $ok], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($ok ? 0 : 1);
    }
    throw new InvalidArgumentException('Unknown route command.');
} catch (Throwable $error) {
    fwrite(STDERR, "Gateway route command failed.\n");
    exit(1);
}
