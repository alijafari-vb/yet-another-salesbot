<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Gateway;

final class TelegramUpdate
{
    public static function privateSender(array $update, bool $allowCreation = false): ?int
    {
        if (array_key_exists('managed_bot', $update)) {
            return $allowCreation ? self::managedBotOwner($update) : null;
        }
        $message = $update['message'] ?? null;
        $callback = $update['callback_query'] ?? null;
        if (count($update) !== 2 || is_array($message) === is_array($callback)) {
            return null;
        }
        $event = $message ?? $callback;
        $sender = $event['from']['id'] ?? null;
        if (!self::validId($sender) || ($event['from']['is_bot'] ?? null) !== false) {
            return null;
        }
        $chat = ($message ?? ($callback['message'] ?? []))['chat'] ?? [];
        if (($chat['type'] ?? null) !== 'private' || ($chat['id'] ?? null) !== $sender) {
            return null;
        }
        if ($message !== null) {
            if (array_key_exists('managed_bot_created', $message)) {
                $bot = $message['managed_bot_created']['bot'] ?? null;
                return $allowCreation && ($bot['is_bot'] ?? null) === true && self::validId($bot['id'] ?? null)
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

    /** Owner of the managed bot update sent to the manager bot on creation, token or owner change. */
    public static function managedBotOwner(array $update): ?int
    {
        if (count($update) !== 2 || !array_key_exists('managed_bot', $update) || !is_array($update['managed_bot'])) {
            return null;
        }
        $event = $update['managed_bot'];
        $user = $event['user'] ?? null;
        $bot = $event['bot'] ?? null;
        if (!is_array($user) || !is_array($bot)
            || ($user['is_bot'] ?? null) !== false || !self::validId($user['id'] ?? null)
            || ($bot['is_bot'] ?? null) !== true || !self::validId($bot['id'] ?? null)) {
            return null;
        }
        return $user['id'];
    }

    private static function validId(mixed $id): bool
    {
        return is_int($id) && $id > 0 && $id <= 9007199254740991;
    }
}
