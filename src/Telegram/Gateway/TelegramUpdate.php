<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Gateway;

final class TelegramUpdate
{
    public static function privateSender(array $update, bool $allowCreation = false): ?int
    {
        $message = $update['message'] ?? null;
        $callback = $update['callback_query'] ?? null;
        if (count($update) !== 2 || is_array($message) === is_array($callback)) {
            return null;
        }
        $event = $message ?? $callback;
        $sender = $event['from']['id'] ?? null;
        if (!is_int($sender) || $sender <= 0 || $sender > 9007199254740991
            || ($event['from']['is_bot'] ?? null) !== false) {
            return null;
        }
        $chat = ($message ?? ($callback['message'] ?? []))['chat'] ?? [];
        if (($chat['type'] ?? null) !== 'private' || ($chat['id'] ?? null) !== $sender) {
            return null;
        }
        if ($message !== null) {
            if (array_key_exists('managed_bot_created', $message)) {
                $bot = $message['managed_bot_created']['bot'] ?? null;
                return $allowCreation && ($bot['is_bot'] ?? null) === true && is_int($bot['id'] ?? null)
                    && $bot['id'] > 0 && $bot['id'] <= 9007199254740991
                    && !array_diff(array_keys($message), ['message_id', 'date', 'from', 'chat', 'managed_bot_created'])
                    ? $sender : null;
            }
            $text = $message['text'] ?? null;
            if (!is_string($text) || $text === '' || mb_strlen($text, 'UTF-8') > 4096
                || array_intersect(['contact', 'photo', 'successful_payment', 'refunded_payment', 'web_app_data', 'passport_data',
                    'forward_origin', 'via_bot', 'business_connection_id'], array_keys($message)) !== []) {
                return null;
            }
        } elseif (!is_string($callback['id'] ?? null) || !preg_match('/\A[0-9]{1,32}\z/', $callback['id'])
            || array_key_exists('inline_message_id', $callback) || !is_string($callback['data'] ?? null)
            || $callback['data'] === '' || strlen($callback['data']) > 64) {
            return null;
        }
        return $sender;
    }
}
