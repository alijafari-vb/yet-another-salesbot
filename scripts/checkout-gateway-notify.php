<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Gateway\AgentNotices;
use Faoxima\Telegram\Gateway\Notices;
use Faoxima\Telegram\Gateway\Protocol;
use Faoxima\Telegram\Gateway\Routes;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if ($argc !== 3) {
    fwrite(STDERR, "Usage: php scripts/checkout-gateway-notify.php <peer> <channel>\n");
    exit(2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require dirname(__DIR__) . '/src/bootstrap.php';

try {
    [, $peer, $channel] = $argv;
    require dirname(__DIR__) . '/config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('Gateway database unavailable');
    }
    $peers = Protocol::peers(getenv('FAOXIMA_CHECKOUT_GATEWAY_PEERS', true) ?: '');
    $channels = CheckoutChannels::parse(\Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo) ?: '');
    $target = getenv('FAOXIMA_CHECKOUT_GATEWAY_NOTIFY', true) ?: '';
    $url = parse_url($target);
    $allowedChannel = isset($peers[$peer], $channels[$channel]) && (in_array($channel, $peers[$peer]['channels'], true)
        || Routes::allowsChannel($pdo, $peer, $channel));
    $envTarget = $allowedChannel
        && is_array($url) && filter_var($target, FILTER_VALIDATE_URL) !== false
        && ($url['path'] ?? '') === '/notify' && array_intersect(['user', 'pass', 'fragment', 'query'], array_keys($url)) === []
        && ($url['scheme'] === 'https' || ($url['scheme'] === 'http' && $url['host'] === '127.0.0.1'));
    if (!$allowedChannel) {
        throw new RuntimeException('Invalid notice route');
    }
    if (isset($channels[$channel]['registrationOwner'])
        && !\Faoxima\Telegram\Runtime\SellerBotRegistry::active($pdo, $channel, $channels[$channel])) {
        echo json_encode(['paused' => true, 'sent' => 0], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }

    $lockName = 'yasb.gateway.notify.' . substr(hash('sha256', $peer . '|' . $channel), 0, 40);
    $lock = $pdo->prepare('SELECT GET_LOCK(?, 0)');
    $lock->execute([$lockName]);
    if ((int) $lock->fetchColumn() !== 1) {
        echo json_encode(['locked' => true, 'pending' => 0, 'sent' => 0, 'review' => 0, 'unconfirmed' => 0],
            JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    try {
        try { Notices::prune($pdo); } catch (Throwable) {}
        $pending = Notices::pending($pdo, $channel, $channels[$channel]['sellerId']);
        if (isset($channels[$channel]['registrationOwner']) || isset($channels[$channel]['cardOwner'])) {
            $pending = array_merge($pending, Notices::pendingReceipts($pdo, $channels[$channel]['sellerId']));
        }
        if (AgentNotices::enabled($channel, $peers[$peer])) {
            $pending = array_merge($pending, AgentNotices::pending($pdo));
        }
        $results = ['pending' => count($pending), 'sent' => 0, 'review' => 0, 'unconfirmed' => 0];
        $mapped = Routes::hasMappedRoutes($pdo, $channel, $peer);
        if (!$mapped && !$envTarget) throw new RuntimeException('Invalid notice route');
        if ($mapped && Routes::routesForNotify($pdo, $channel, $peer) === []) {
            // Every mapped route is mismatched, down or backing off. Pending stays durable.
            $next = Routes::nextBackoff($pdo, $channel, $peer);
            if ($next > 0) $results['next_attempt_at'] = $next;
            echo json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
            exit(count($pending) > 0 ? 3 : 0);
        }
        $dispatch = static function (string $route, string $endpoint, string $id) use ($pdo, $peer, $peers, $channel): array {
            $body = json_encode(Protocol::notice($peer, $peers[$peer]['key'], $channel, $id), JSON_THROW_ON_ERROR);
            $curl = curl_init($endpoint);
            curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 10, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
                CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
            $raw = curl_exec($curl);
            $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $error = curl_error($curl);
            unset($curl);
            $response = is_string($raw) ? json_decode($raw, true) : null;
            $outcome = $response['obj']['outcome'] ?? null;
            if ($status === 200 && in_array($outcome, ['sent', 'review'], true)) {
                if ($route !== '') Routes::recordSuccess($pdo, $route);
                return ['ok' => true, 'outcome' => $outcome];
            }
            $code = $status >= 500 ? 'route_http_' . $status : ($status > 0 ? 'route_http_' . $status : 'route_transport');
            if ($route !== '') {
                try { Routes::recordFailure($pdo, $route, $code); } catch (Throwable) {}
            }
            return ['ok' => false, 'code' => $code];
        };
        foreach ($pending as $id) {
            $delivered = false;
            $lastCode = 'route_unavailable';
            if ($mapped) {
                $tried = [];
                while (true) {
                    $candidates = Routes::routesForNotify($pdo, $channel, $peer);
                    $next = null;
                    foreach ($candidates as $candidate) {
                        if (!isset($tried[$candidate['route']])) { $next = $candidate; break; }
                    }
                    if ($next === null) break;
                    $route = (string) $next['route'];
                    $tried[$route] = true;
                    $attempt = $dispatch($route, (string) $next['notify_url'], (string) $id);
                    if ($attempt['ok']) {
                        $results[$attempt['outcome']]++;
                        $delivered = true;
                        break;
                    }
                    $lastCode = $attempt['code'];
                }
            } elseif ($envTarget) {
                $attempt = $dispatch('', $target, (string) $id);
                if ($attempt['ok']) {
                    $results[$attempt['outcome']]++;
                    $delivered = true;
                } else {
                    $lastCode = $attempt['code'];
                }
            }
            if (!$delivered) {
                $results['unconfirmed']++;
                try {
                    if (!str_starts_with((string) $id, 'agent:')) {
                        Notices::defer($pdo, $channel, $channels[$channel]['sellerId'], (string) $id, $lastCode);
                    }
                } catch (Throwable) {}
            }
        }
        if ($results['unconfirmed'] > 0) {
            $next = Routes::nextBackoff($pdo, $channel, $peer);
            if ($next > 0) $results['next_attempt_at'] = $next;
        }
        echo json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
        exit($results['unconfirmed'] > 0 ? 3 : 0);
    } finally {
        try { $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]); } catch (Throwable) {}
    }
} catch (Throwable) {
    fwrite(STDERR, "Checkout gateway notification dispatch is unavailable.\n");
    exit(1);
}
