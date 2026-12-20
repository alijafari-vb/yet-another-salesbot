<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use Faoxima\Orders\Checkout\CheckoutChannels;
use PDO;

final class PrimaryCheckout
{
    public static function ownsUpdate(array $update): bool
    {
        if (!getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true)) {
            return false;
        }
        $data = $update['callback_query']['data'] ?? null;
        return in_array($update['message']['text'] ?? null, ['/shop', '/services'], true)
            || StorefrontLinkPrompt::challenge($update['message']['text'] ?? null, $data) !== null
            || (is_string($data) && str_starts_with($data, 'ys:'));
    }

    /** Called after main-bot webhook authentication, deduplication and customer gates. */
    public static function handle(PDO $pdo, array $update, string $mainToken): bool
    {
        $name = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true);
        $config = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
        if (!$name || !$config || $mainToken === '') {
            return false;
        }
        $callback = $update['callback_query'] ?? null;
        $message = $callback['message'] ?? $update['message'] ?? [];
        $customer = $callback['from']['id'] ?? $message['from']['id'] ?? null;
        if (!is_int($customer) || $customer <= 0 || ($message['chat']['type'] ?? null) !== 'private'
            || ($message['chat']['id'] ?? null) !== $customer) {
            return false;
        }
        $data = $callback['data'] ?? null;
        if ($callback === null) {
            $data = match ($message['text'] ?? null) {
                '/shop' => 'ys:c:0',
                '/services' => 'ys:v:0',
                default => null,
            };
        }
        $action = CheckoutConversation::action($data);
        $challenge = StorefrontLinkPrompt::challenge($callback === null ? ($message['text'] ?? null) : null, $data);
        if ($action === null && $challenge === null) {
            return false;
        }
        $updateId = $update['update_id'] ?? null;
        if (!is_int($updateId) || $updateId <= 0) {
            return false;
        }
        $channel = CheckoutChannels::parse($config)[$name] ?? null;
        if (!isset($channel['botToken']) || !hash_equals($mainToken, $channel['botToken'])) {
            return false;
        }

        if ($challenge !== null && !isset($channel['identityApp'])) {
            return false;
        }
        $link = null;
        $appUrl = getenv('FAOXIMA_SELLER_MINIAPP_URL', true);
        if ($appUrl && isset($channel['brand'])) {
            try {
                $link = CheckoutConversation::miniAppLink($appUrl, $name);
            } catch (\InvalidArgumentException) {
                // A missing storefront must not interrupt a native purchase.
            }
        }
        [$text, $buttons] = $challenge !== null
            ? StorefrontLinkPrompt::respond($pdo, $name, $channel, $customer, $challenge, $callback !== null)
            : CheckoutConversation::respond($pdo, $channel, (string) $customer, $action, $updateId, null, $link);
        $sent = \telegram('sendMessage', [
            'chat_id' => $customer,
            'text' => $text,
            '_rx_no_network_retry' => true,
            'reply_markup' => json_encode(['inline_keyboard' => $buttons], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'link_preview_options' => json_encode(['is_disabled' => true], JSON_THROW_ON_ERROR),
        ]);
        if (($sent['ok'] ?? false) !== true) {
            // Business operations are durable. A retry resolves the same quote or invoice.
            http_response_code(503);
            return true;
        }
        if (is_string($callback['id'] ?? null)) {
            \telegram('answerCallbackQuery', ['callback_query_id' => $callback['id']]);
        }
        return true;
    }
}
