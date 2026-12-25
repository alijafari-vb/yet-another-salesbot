<?php

declare(strict_types=1);

use Faoxima\Core\Http\CurlRequest;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\SellerCampaigns;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!match ($argv[1] ?? '') {
    'preview' => $argc === 5,
    'create' => $argc === 8,
    'run', 'report', 'stop' => $argc === 4,
    default => false,
}) {
    fwrite(STDERR, "Usage: php scripts/checkout-campaign.php preview <channel> <reference> <audience-limit>\n"
        . "       php scripts/checkout-campaign.php create <channel> <reference> <audience-limit> <starts-utc> <ends-utc> <message-file>\n"
        . "       php scripts/checkout-campaign.php <run|report|stop> <channel> <reference>\n");
    exit(2);
}

define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require dirname(__DIR__) . '/src/bootstrap.php';

try {
    [, $action, $name, $reference] = $argv;
    require dirname(__DIR__) . '/config.php';
    if (!$pdo instanceof PDO) {
        throw new RuntimeException('database_unavailable');
    }
    $channels = CheckoutChannels::parse(\Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo) ?: '');
    if (!isset($channels[$name]['botToken']) || !preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,63}\z/', $reference)) {
        throw new InvalidArgumentException('invalid_campaign_channel_or_reference');
    }
    $channel = $channels[$name];
    $bot = strstr($channel['botToken'], ':', true);
    $seller = $channel['sellerId'];

    if (isset($channel['registrationOwner']) && !\Faoxima\Telegram\Runtime\SellerBotRegistry::active($pdo, $name, $channel)) {
        throw new RuntimeException('inactive_seller_bot');
    }
    if ($action === 'preview' || $action === 'create') {
        $limit = filter_var($argv[4], FILTER_VALIDATE_INT, ['options' => ['min_range' => 2, 'max_range' => 10000]]);
        if ($limit === false) {
            throw new InvalidArgumentException('invalid_campaign_audience');
        }
        if ($action === 'preview') {
            echo json_encode(SellerCampaigns::preview($pdo, $seller, $bot, $reference, $limit), JSON_THROW_ON_ERROR) . PHP_EOL;
            exit;
        }
        $start = filter_var($argv[5], FILTER_VALIDATE_INT);
        $end = filter_var($argv[6], FILTER_VALIDATE_INT);
        $body = is_file($argv[7]) ? @file_get_contents($argv[7], false, null, 0, 4001) : false;
        if ($body === false || $start === false || $end === false) {
            throw new InvalidArgumentException('invalid_campaign');
        }
        $result = SellerCampaigns::create($pdo, $seller, $bot, $reference, $limit, trim($body), $start, $end);
        echo json_encode(['status' => $result], JSON_THROW_ON_ERROR) . PHP_EOL;
        exit;
    }

    if ($action === 'run') {
        $app = getenv('FAOXIMA_SELLER_MINIAPP_URL', true) ?: '';
        $parts = parse_url($app);
        $origin = getenv('FAOXIMA_SELLER_BOT_FIXTURE_API', true) ?: 'https://api.telegram.org';
        if (!filter_var($app, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
            || array_intersect(['user', 'pass', 'fragment', 'query'], array_keys($parts)) !== []
            || ($origin !== 'https://api.telegram.org' && !preg_match('~\Ahttp://127\.0\.0\.1:[1-9][0-9]{0,4}\z~', $origin))) {
            throw new InvalidArgumentException('invalid_campaign_transport');
        }
        $client = new CurlRequest($origin . '/bot' . $channel['botToken'] . '/sendMessage');
        $client->redactUrl();
        $client->requireTlsVerification();
        $client->setTimeout(6);
        $client->setHeaders(['Content-Type: application/json']);
        $preferences = $app . '?' . http_build_query(['channel' => $name, 'section' => 'campaigns'], '', '&', PHP_QUERY_RFC3986);
        SellerCampaigns::dispatch($pdo, $seller, $bot, $reference,
            static function (int $chat, string $message) use ($client, $preferences): bool {
                $response = $client->post(json_encode(['chat_id' => $chat, 'text' => $message,
                    'reply_markup' => ['inline_keyboard' => [[['text' => 'لغو دریافت پیام‌ها', 'web_app' => ['url' => $preferences]]]]],
                ], JSON_THROW_ON_ERROR));
                $reply = json_decode((string) ($response['body'] ?? ''), true);
                return ($response['status'] ?? 0) === 200 && ($reply['ok'] ?? false) === true;
            });
    } elseif ($action === 'stop') {
        SellerCampaigns::stop($pdo, $seller, $bot, $reference);
    }
    echo json_encode(SellerCampaigns::report($pdo, $seller, $bot, $reference), JSON_THROW_ON_ERROR) . PHP_EOL;
} catch (InvalidArgumentException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(2);
} catch (DomainException $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(3);
} catch (Throwable) {
    fwrite(STDERR, "Seller campaign is unavailable.\n");
    exit(1);
}
