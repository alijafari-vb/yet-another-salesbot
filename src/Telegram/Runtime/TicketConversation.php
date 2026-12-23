<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use Faoxima\Orders\Checkout\StorefrontIdentityLink;
use Faoxima\Support\StorefrontTickets;
use Faoxima\Telegram\Gateway\TelegramUpdate;
use PDO;

final class TicketConversation
{
    private const NEW_PROMPT = 'برای ثبت تیکت، مشکل را در پاسخ به همین پیام بنویسید. خط اول موضوع است. رمز و توکن نفرستید.';
    private const REPLY_PROMPT = 'پاسخ خود را برای این تیکت بنویسید. رمز و توکن نفرستید.';

    public static function action(array $update): ?array
    {
        $message = $update['message'] ?? [];
        $data = $update['callback_query']['data'] ?? null;
        if (is_string($data) && preg_match('/\Ays:t:(list|new|view|reply|ask|close):([a-f0-9]{32}|0)(?::([1-9][0-9]{0,18}))?\z/', $data, $m)) {
            if (($m[2] === '0' && !in_array($m[1], ['new', 'list'], true))
                || ($m[1] === 'new' && $m[2] !== '0') || (isset($m[3]) && $m[1] !== 'view')) return null;
            return [$m[1], $m[2], $m[3] ?? null];
        }
        $text = $message['text'] ?? null;
        if ($text === '/tickets') return ['list', '0', null];
        if ($text === '/ticket') return ['new', '0', null];
        if (!is_string($text) || str_starts_with(trim($text), '/')) return null;
        $prompt = $message['reply_to_message']['text'] ?? null;
        if ($prompt === self::NEW_PROMPT) return ['write', '0', null];
        if (is_string($prompt) && str_starts_with($prompt, self::REPLY_PROMPT . "\n#")) {
            $id = substr($prompt, strlen(self::REPLY_PROMPT . "\n#"));
            if (preg_match('/\A[a-f0-9]{32}\z/', $id)) return ['write', $id, null];
        }
        return null;
    }

    private static function button(string $label, string $action, string $id = '0'): array
    {
        return [['text' => $label, 'callback_data' => "ys:t:$action:$id"]];
    }

    private static function prompt(string $text): array
    {
        return [$text, ['force_reply' => true, 'input_field_placeholder' => 'متن پیام پشتیبانی']];
    }

    public static function respond(PDO $db, string $name, array $channel, array $update, array $action): array
    {
        [$op, $id, $before] = $action;
        $sender = TelegramUpdate::privateSender($update);
        $back = self::button('تیکت‌های من', 'list');
        $unavailable = ['این تیکت در دسترس نیست.', ['inline_keyboard' => [$back]]];
        if (!$sender || !isset($channel['supportKey'])) return ['پشتیبانی تیکتی در دسترس نیست.', []];
        $customer = (string) $sender;
        $bot = strstr($channel['botToken'], ':', true);
        $linked = isset($channel['identityApp'])
            ? (new StorefrontIdentityLink($db, $channel['sellerId'], $name, $channel['botToken']))->linkedCustomer($customer)
            : null;
        $tickets = new StorefrontTickets($db, $channel['sellerId'], $customer, $linked);
        if ($op === 'new') return self::prompt(self::NEW_PROMPT);
        if ($op === 'list') {
            $page = $tickets->listing($id === '0' ? '' : $id, 8);
            $rows = [self::button('ثبت تیکت جدید', 'new')];
            foreach ($page['items'] as $item) {
                $label = ($item['closed'] ? 'بسته' : 'باز') . ' · ' . mb_substr($item['subject'], 0, 40, 'UTF-8');
                $rows[] = self::button($label, 'view', $item['id']);
            }
            if ($page['next']) $rows[] = self::button('تیکت‌های بیشتر', 'list', $page['next']);
            if ($id !== '0') $rows[] = $back;
            return ['پشتیبانی · ' . ($page['items'] ? 'برای مشاهدهٔ پیام‌ها یک تیکت را انتخاب کنید.' : 'هنوز تیکتی ندارید.'),
                ['inline_keyboard' => $rows]];
        }
        if ($op === 'write') {
            $message = $update['message'];
            $prompt = $message['reply_to_message'];
            if (($prompt['from']['is_bot'] ?? null) !== true || (string) ($prompt['from']['id'] ?? '') !== $bot
                || ($prompt['chat']['id'] ?? null) !== $sender || isset($prompt['forward_origin'])) return $unavailable;
            $body = trim($message['text']);
            if ($body === '' || mb_strlen($body, 'UTF-8') > 4000) {
                return ['متن باید بین ۱ تا ۴۰۰۰ نویسه باشد. دوباره به درخواست قبلی پاسخ دهید.', ['inline_keyboard' => [$back]]];
            }
            $key = substr(hash('sha256', "ticket:$bot:$customer:" . $update['update_id']), 0, 32);
            if ($id === '0') {
                $id = $key;
                $result = $tickets->create($id, mb_substr(strtok($body, "\r\n"), 0, 160, 'UTF-8'), $body, null);
            } else {
                $result = $tickets->reply($id, $key, $body, null);
            }
            if ($result === 'missing') return $unavailable;
            if ($result === 'conflict') return ['پیام ثبت نشد. وضعیت تیکت را بررسی کنید.', ['inline_keyboard' => [$back]]];
            return ['پیام شما ثبت شد.', ['inline_keyboard' => [self::button('مشاهدهٔ تیکت', 'view', $id), $back]]];
        }
        $thread = $tickets->thread($id, $before ?? '0', true);
        if (!$thread) return $unavailable;
        if ($op === 'reply' && !$thread['closed']) return self::prompt(self::REPLY_PROMPT . "\n#" . $id);
        if ($op === 'ask' && !$thread['closed']) {
            return ['تیکت «' . $thread['subject'] . '» بسته شود؟', ['inline_keyboard' => [
                self::button('بله، تیکت را ببند', 'close', $id), self::button('بازگشت', 'view', $id)]]];
        }
        if ($op === 'close') {
            if ($tickets->close($id) !== 'closed') return $unavailable;
            return ['تیکت بسته شد.', ['inline_keyboard' => [$back]]];
        }
        $message = $thread['messages'][0] ?? null;
        if (!$message) return $unavailable;
        $label = $message['author'] === 'customer' ? 'شما' : 'پشتیبانی';
        $text = ($thread['closed'] ? 'بسته' : 'باز') . " · $label\n" . $message['body'];
        if ($message['attachmentType']) $text .= "\nپیوست در مینی‌اپ در دسترس است.";
        $rows = [];
        if ($thread['next']) $rows[] = self::button('پیام قبلی', 'view', $id . ':' . $thread['next']);
        $rows[] = self::button('آخرین پیام', 'view', $id);
        if (!$thread['closed']) {
            $rows[] = self::button('پاسخ', 'reply', $id);
            $rows[] = self::button('بستن تیکت', 'ask', $id);
        }
        $rows[] = $back;
        return [$text, ['inline_keyboard' => $rows]];
    }
}
