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
        return in_array($update['message']['text'] ?? null, ['/shop', '/services', '/storewallet'], true)
            || str_starts_with((string) ($update['message']['text'] ?? ''), '/verifycard ')
            || TicketConversation::action($update) !== null
            || StorefrontLinkPrompt::challenge($update['message']['text'] ?? null, $data) !== null
            || (is_string($data) && str_starts_with($data, 'ys:'));
    }

    /** Called after main-bot webhook authentication, deduplication and customer gates. */
    public static function handle(PDO $pdo, array $update, string $mainToken): bool
    {
        $name = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true);
        $config = \Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo);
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
                '/storewallet' => 'ys:w:0',
                default => null,
            };
        }
        $rotation = $callback === null
            ? preg_match('/\A\/verifycard ([a-f0-9]{32})\z/', (string) ($message['text'] ?? ''), $match)
            : preg_match('/\Ays:(cardyes|cardno):([a-f0-9]{32})\z/', (string) $data, $match);
        $action = CheckoutConversation::action($data);
        $challenge = StorefrontLinkPrompt::challenge($callback === null ? ($message['text'] ?? null) : null, $data);
        $ticket = TicketConversation::action($update);
        if (!$rotation && $ticket === null && $action === null && $challenge === null) {
            return false;
        }
        $updateId = $update['update_id'] ?? null;
        if (!is_int($updateId) || $updateId <= 0) {
            return false;
        }
        $channels = CheckoutChannels::parse($config);
        $channel = $channels[$name] ?? null;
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
        $blocked = $ticket === null
            && \Faoxima\Orders\Checkout\OwnerCustomers::blocked($pdo, (int) $channel['sellerId'], (string) $customer);
        if ($blocked) {
            [$text, $markup] = [CheckoutConversation::UNAVAILABLE, ['inline_keyboard' => []]];
        } elseif ($rotation) {
            try {
                [$text, $markup] = \Faoxima\Orders\Checkout\TransferDestination::respond($pdo, $channels, $customer,
                    $callback ? $match[1] : 'preview', $callback ? $match[2] : $match[1]);
            } catch (\DomainException) {
                $text = 'درخواست معتبر نیست یا پایان یافته است. وضعیت کارت را در فروشگاه بررسی کنید.';
                $markup = null;
            }
        } elseif ($ticket !== null) {
            [$text, $markup] = TicketConversation::respond($pdo, $name, $channel, $update, $ticket);
        } else {
            [$text, $buttons] = $challenge !== null
                ? StorefrontLinkPrompt::respond($pdo, $name, $channel, $customer, $challenge, $callback !== null)
                : CheckoutConversation::respond($pdo, $channel, (string) $customer, $action, $updateId, null, $link);
            $markup = ['inline_keyboard' => $buttons];
        }
        $sent = \telegram('sendMessage', [
            'chat_id' => $customer,
            'text' => $text,
            '_rx_no_network_retry' => true,
            '_rx_already_transformed' => $ticket !== null,
            ...($markup ? ['reply_markup' => json_encode($markup, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)] : []),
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
