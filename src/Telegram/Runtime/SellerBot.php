<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use Faoxima\Api\Runtime\Response;
use Faoxima\Core\Http\CurlRequest;
use Faoxima\Orders\Checkout\CheckoutChannels;
use JsonException;
use PDO;
use Throwable;

final class SellerBot
{
    public static function schema(): string
    {
        return 'CREATE TABLE IF NOT EXISTS seller_bot_updates (
            bot_id BIGINT UNSIGNED NOT NULL,
            update_id BIGINT UNSIGNED NOT NULL,
            received_at INT UNSIGNED NOT NULL,
            PRIMARY KEY (bot_id, update_id),
            KEY idx_seller_bot_received (received_at)
        ) ENGINE=InnoDB';
    }

    public static function run(string $config, string $appUrl, callable $connect, string $apiOrigin, ?array $gatewayUpdate = null): void
    {
        if (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)) {
            Response::forbidden();
        }
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            header('Allow: POST');
            Response::methodNotAllowed('POST');
        }
        try {
            $channels = CheckoutChannels::parse($config);
            $name = $_GET['channel'] ?? null;
            $channel = is_string($name) && count($_GET) === 1 ? ($channels[$name] ?? null) : null;
            if (!isset($channel['webhookSecret'])) {
                Response::notFound();
            }
            $provided = $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '';
            if (!hash_equals($channel['webhookSecret'], $provided)) {
                Response::unauthorized('Invalid Telegram webhook credential');
            }
            $brand = CheckoutChannels::brand($channel);
            if ($brand === null) {
                Response::notFound();
            }
            $link = self::miniAppLink($appUrl, $name);
            $update = $gatewayUpdate ?? self::readUpdate();
            $callback = $update['callback_query'] ?? null;
            $message = $update['message'] ?? $callback['message'] ?? [];
            $chat = $message['chat'] ?? [];
            $chatId = $chat['id'] ?? null;
            $text = $message['text'] ?? null;
            $callbackId = $callback['id'] ?? null;
            $help = ($callback['data'] ?? null) === 'seller:help' && is_string($callbackId)
                && preg_match('/\A[0-9]{1,32}\z/', $callbackId);
            $command = $callback === null && is_string($text)
                && preg_match('/\A(?:\/(start)(?: [A-Za-z0-9_-]{1,64})?|\/(menu|shop|orders))\z/', $text, $match)
                ? ($match[2] ?? $match[1]) : null;
            if (($chat['type'] ?? null) !== 'private' || !is_int($chatId) || $chatId <= 0
                || ($callback['from']['id'] ?? $message['from']['id'] ?? null) !== $chatId || (!$help && $command === null)) {
                Response::ok();
            }
            $botId = strstr($channel['botToken'], ':', true);
            $updateId = $update['update_id'];
            $pdo = $connect();
            $claim = $pdo->prepare('INSERT IGNORE INTO seller_bot_updates (bot_id, update_id, received_at) VALUES (?, ?, ?)');
            $claim->execute([$botId, $updateId, time()]);
            if ($claim->rowCount() !== 1) {
                Response::ok();
            }
            $method = $help ? 'answerCallbackQuery' : 'sendMessage';
            $client = new CurlRequest($apiOrigin . '/bot' . $channel['botToken'] . '/' . $method);
            $client->redactUrl();
            $client->requireTlsVerification();
            $client->setTimeout(6);
            $client->setHeaders(['Content-Type: application/json']);
            $payload = $help ? ['callback_query_id' => $callbackId, 'text' => 'خرید را از فروشگاه و وضعیت اشتراک را از سفارش‌های من دنبال کنید.'] : [
                'chat_id' => $chatId,
                'text' => match ($command) {
                    'start' => 'به ' . $brand['name'] . ' خوش آمدید.' . "\n" . 'اشتراک‌ها و سفارش‌هایتان را در فروشگاه ببینید.',
                    'orders' => 'سفارش‌های ' . $brand['name'] . ' را از اینجا ببینید.',
                    default => 'فروشگاه ' . $brand['name'],
                },
                'reply_markup' => ['inline_keyboard' => [
                    [['text' => 'باز کردن فروشگاه', 'web_app' => ['url' => $link]],
                        ['text' => 'سفارش‌های من', 'web_app' => ['url' => $link . '&section=orders']]],
                    [['text' => 'راهنما', 'callback_data' => 'seller:help']],
                ]],
            ];
            $result = $client->post(json_encode($payload, JSON_THROW_ON_ERROR));
            $reply = json_decode((string) ($result['body'] ?? ''), true);
            if (($reply['ok'] ?? null) !== true) {
                if (($reply['ok'] ?? null) === false && ($result['status'] ?? 0) === 429) {
                    $pdo->prepare('DELETE FROM seller_bot_updates WHERE bot_id = ? AND update_id = ?')->execute([$botId, $updateId]);
                    Response::fail(503, 'Telegram rate limited the send');
                }
                // A missing response cannot establish delivery. Keep the claim to avoid a second message.
                error_log('[seller-bot] outbound message was not confirmed');
            }
            Response::ok();
        } catch (Throwable $error) {
            error_log('[seller-bot] ' . $error::class . ' ' . $error->getCode());
            Response::fail(503, 'Seller bot temporarily unavailable');
        }
    }

    private static function miniAppLink(string $url, string $channel): string
    {
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['fragment']) || isset($parts['query'])) {
            throw new \InvalidArgumentException('Seller Mini App requires an HTTPS URL without query or fragment');
        }
        return $url . '?channel=' . rawurlencode($channel);
    }

    private static function readUpdate(): array
    {
        $raw = file_get_contents('php://input', false, null, 0, 65537);
        if ($raw === false || strlen($raw) > 65536) {
            Response::fail(413, 'Telegram update too large');
        }
        try {
            $update = json_decode($raw, true, 24, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            Response::badRequest('Invalid Telegram update');
        }
        if (!is_int($update['update_id'] ?? null) || $update['update_id'] <= 0) {
            Response::badRequest('Invalid Telegram update ID');
        }
        return $update;
    }
}
