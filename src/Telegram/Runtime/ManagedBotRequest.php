<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Gateway\TelegramUpdate;
use PDO;
use PDOException;

final class ManagedBotRequest
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS seller_bot_request (
            owner_id BIGINT UNSIGNED PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
            channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            started BIGINT UNSIGNED NOT NULL, expires_at DATETIME NOT NULL,
            bot_id BIGINT UNSIGNED NULL, confirmation BINARY(16) NULL
        ) ENGINE=InnoDB";
    }

    public static function handle(PDO $db, array $update): bool
    {
        $match = $parts = [];
        $message = $update['message'] ?? [];
        $text = $message['text'] ?? '';
        $callback = $update['callback_query'] ?? [];
        $start = is_string($text) && preg_match('/\A\/createbot ([a-z][a-z0-9-]{0,63})\z/', $text, $match);
        $cancel = $text === '/cancelbot';
        $created = $message['managed_bot_created']['bot'] ?? null;
        $createdEvent = is_array($created);
        $managedEvent = array_key_exists('managed_bot', $update);
        $choice = $callback['data'] ?? '';
        $decision = is_string($choice) && preg_match('/\Ays:(bind|abort):([0-9a-f]{32})\z/', $choice, $parts);
        if (!$start && !$cancel && !$createdEvent && !$decision && !$managedEvent) return false;
        $owner = TelegramUpdate::privateSender($update, true);
        if (!$owner || !is_int($update['update_id'] ?? null) || $update['update_id'] <= 0) return true;
        $eventBotId = $createdEvent ? (int) $created['id']
            : ($managedEvent ? (int) $update['managed_bot']['bot']['id'] : 0);
        try {
            $channels = CheckoutChannels::parse(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true) ?: '{}');
        } catch (\JsonException | \InvalidArgumentException $invalid) {
            return true;
        }
        $remove = ['remove_keyboard' => true];
        $stale = ['درخواست فعال نیست. از فروشگاه خود دوباره شروع کنید.', $remove];
        try {
            [$reply, $keyboard] = Store::tx($db, static function () use (
                $db, $owner, $channels, $start, $match, $cancel, $decision, $parts, $update, $remove, $stale, $eventBotId
            ): array {
                if ($start) {
                    $name = $match[1];
                    $shop = $channels[$name] ?? [];
                    if (($shop['managedOwner'] ?? null) !== $owner) return $stale;
                    $exists = $db->prepare('SELECT 1 FROM seller_bot_registry WHERE tenant_id=? OR channel=?');
                    $exists->execute([$shop['sellerId'], $name]);
                    if ($exists->fetchColumn()) return ['این فروشگاه قبلاً ربات ثبت کرده است.', $remove];
                    $db->prepare('INSERT INTO seller_bot_request (owner_id,tenant_id,channel,started,expires_at)
                        VALUES (?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 10 MINUTE))
                        ON DUPLICATE KEY UPDATE tenant_id=VALUES(tenant_id),channel=VALUES(channel),
                        started=VALUES(started),expires_at=VALUES(expires_at),bot_id=NULL,confirmation=NULL')
                        ->execute([$owner, $shop['sellerId'], $name, $update['update_id']]);
                    return ["ساخت ربات برای فروشگاه $name\nتا ۱۰ دقیقه فرصت دارید. برای لغو /cancelbot را بفرستید.", [
                        'keyboard' => [[['text' => 'ساخت ربات فروشگاه', 'request_managed_bot' => [
                            'request_id' => random_int(1, 2147483647),
                        ]]], [['text' => '/cancelbot']]],
                        'resize_keyboard' => true, 'one_time_keyboard' => true,
                    ]];
                }
                $read = $db->prepare('SELECT tenant_id,channel,started,bot_id,LOWER(HEX(confirmation)) AS proof
                    FROM seller_bot_request WHERE owner_id=? AND expires_at>UTC_TIMESTAMP() FOR UPDATE');
                $read->execute([$owner]);
                $row = $read->fetch(PDO::FETCH_ASSOC);
                if (!$row || $update['update_id'] <= (int) $row['started']) {
                    // A rotation or paired event for an already registered bot needs no reply.
                    if ($eventBotId > 0) {
                        $known = $db->prepare('SELECT 1 FROM seller_bot_registry WHERE bot_id=?');
                        $known->execute([$eventBotId]);
                        if ($known->fetchColumn()) return [null, null];
                    }
                    return $stale;
                }
                $name = $row['channel'];
                $shop = $channels[$name] ?? [];
                if (($shop['managedOwner'] ?? null) !== $owner || $shop['sellerId'] !== (int) $row['tenant_id']) return $stale;
                $delete = $db->prepare('DELETE FROM seller_bot_request WHERE owner_id=?');
                if ($decision && (!$row['proof'] || !hash_equals($row['proof'], $parts[2]))) return $stale;
                if ($cancel || ($decision && $parts[1] === 'abort')) {
                    $delete->execute([$owner]);
                    return ['درخواست اتصال لغو شد. ربات ساخته‌شده در تلگرام حذف نمی‌شود.', $remove];
                }
                $id = $decision ? (int) $row['bot_id'] : $eventBotId;
                foreach ($channels as $channel) {
                    if (isset($channel['botToken']) && strstr($channel['botToken'], ':', true) === (string) $id) return $stale;
                }
                if (!$decision) {
                    // Creation sends managed_bot and a message with managed_bot_created as two updates.
                    if ($row['bot_id'] !== null && (int) $row['bot_id'] === $id) return [null, null];
                    // A token or owner change event for a registered bot never starts or replaces a registration,
                    // even while another bot waits for the owner confirmation.
                    if (array_key_exists('managed_bot', $update)) {
                        $known = $db->prepare('SELECT 1 FROM seller_bot_registry WHERE bot_id=?');
                        $known->execute([$id]);
                        if ($known->fetchColumn()) return [null, null];
                    }
                    if ($row['bot_id'] !== null) return $stale;
                    $proof = bin2hex(random_bytes(16));
                    $db->prepare('UPDATE seller_bot_request SET bot_id=?,confirmation=UNHEX(?) WHERE owner_id=?')
                        ->execute([$id, $proof, $owner]);
                    return ["ربات با شناسهٔ $id برای فروشگاه $name ثبت شود؟\nفعال‌سازی پس از آماده‌سازی اتصال انجام می‌شود.", [
                        'inline_keyboard' => [[['text' => 'تأیید ثبت', 'callback_data' => "ys:bind:$proof"],
                            ['text' => 'لغو', 'callback_data' => "ys:abort:$proof"]]],
                    ]];
                }
                $db->prepare("INSERT INTO seller_bot_registry (bot_id,tenant_id,channel,owner_id,requested_by,confirmed_at)
                    VALUES (?,?,?,?,'managed-bot',UTC_TIMESTAMP())")->execute([$id, $row['tenant_id'], $name, $owner]);
                $delete->execute([$owner]);
                return ["ربات $id برای فروشگاه $name ثبت شد. اتصال در انتظار فعال‌سازی است.", $remove];
            });
        } catch (PDOException $e) {
            if (($e->errorInfo[1] ?? null) !== 1062) throw $e;
            [$reply, $keyboard] = ['ربات یا فروشگاه قبلاً ثبت شده است.', $remove];
        }
        if ($reply !== null) {
            if ($decision) telegram('answerCallbackQuery', ['callback_query_id' => $callback['id']]);
            sendmessage($owner, $reply, json_encode($keyboard, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'HTML');
        }
        return true;
    }
}
