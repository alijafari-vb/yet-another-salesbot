<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Gateway\AgentNotices;
use Faoxima\Telegram\Gateway\Notices;
use Faoxima\Telegram\Gateway\Protocol;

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
    if (!isset($peers[$peer], $channels[$channel]) || !in_array($channel, $peers[$peer]['channels'], true)
        || !is_array($url) || filter_var($target, FILTER_VALIDATE_URL) === false
        || ($url['path'] ?? '') !== '/notify' || array_intersect(['user', 'pass', 'fragment', 'query'], array_keys($url)) !== []
        || ($url['scheme'] !== 'https' && !($url['scheme'] === 'http' && $url['host'] === '127.0.0.1'))) {
        throw new RuntimeException('Invalid notice route');
    }
    if (isset($channels[$channel]['registrationOwner'])
        && !\Faoxima\Telegram\Runtime\SellerBotRegistry::active($pdo, $channel, $channels[$channel])) {
        echo json_encode(['paused' => true, 'sent' => 0], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit(0);
    }
    $pending = Notices::pending($pdo, $channel, $channels[$channel]['sellerId']);
    if (isset($channels[$channel]['registrationOwner']) || isset($channels[$channel]['cardOwner'])) {
        $pending = array_merge($pending, Notices::pendingReceipts($pdo, $channels[$channel]['sellerId']));
    }
    if (AgentNotices::enabled($channel, $peers[$peer])) {
        $pending = array_merge($pending, AgentNotices::pending($pdo));
    }
    $results = ['pending' => count($pending), 'sent' => 0, 'review' => 0, 'unconfirmed' => 0];
    foreach ($pending as $id) {
        $body = json_encode(Protocol::notice($peer, $peers[$peer]['key'], $channel, $id), JSON_THROW_ON_ERROR);
        $curl = curl_init($target);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 15, CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2]);
        $raw = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
        unset($curl);
        $response = is_string($raw) ? json_decode($raw, true) : null;
        $outcome = $response['obj']['outcome'] ?? null;
        if ($status === 200 && in_array($outcome, ['sent', 'review'], true)) {
            $results[$outcome]++;
        } else {
            $results['unconfirmed']++;
        }
    }
    echo json_encode($results, JSON_THROW_ON_ERROR) . PHP_EOL;
    exit($results['unconfirmed'] > 0 ? 3 : 0);
} catch (Throwable) {
    fwrite(STDERR, "Checkout gateway notification dispatch is unavailable.\n");
    exit(1);
}
