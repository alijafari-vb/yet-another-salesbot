<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use PDO;
use PDOException;

/** Telegram identity requirements. Independent web accounts do not require Telegram. */
final class PolicyEntry
{
    /** Called only after the bot contact owner or signed Mini App contact matches the actor. */
    public static function contact(PDO $db, string $id): void
    {
        if (!preg_match('/\A[1-9][0-9]{0,15}\z/', $id)) return;
        try {
            $db->prepare('INSERT INTO checkout_policy_contact VALUES (?,UTC_TIMESTAMP())
                ON DUPLICATE KEY UPDATE verified_at=UTC_TIMESTAMP()')->execute([$id]);
        } catch (PDOException $error) {
            if ($error->getCode() !== '42S02' || getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL',true)) throw $error;
        }
    }

    public static function verified(PDO $db, string $id): bool
    {
        if (!preg_match('/\A[1-9][0-9]{0,15}\z/', $id)) return false;
        $query = $db->prepare('SELECT 1 FROM checkout_policy_contact WHERE telegram_id=? LOCK IN SHARE MODE');
        $query->execute([$id]);
        return (bool)$query->fetchColumn();
    }

    public static function channel(PDO $db, bool $lock = false): ?string
    {
        try {
            $result = $db->query('SELECT link FROM channels LIMIT 2' . ($lock ? ' LOCK IN SHARE MODE' : ''));
            $channels = $result->fetchAll(PDO::FETCH_COLUMN);
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') return null;
            throw $error;
        }
        if (count($channels)!==1) return null;
        $chat = \Faoxima\Admin\Telegram\ChannelNavigation::rx_normalize_channel_chat_id($channels[0]);
        return $chat === '' ? null : $chat;
    }

    public static function membership(PDO $db, int $shop, bool $reseller, string $id, int $draft): ?string
    {
        if (!StorePolicy::effective($db,$shop,$reseller)['channel']) return null;
        if (!preg_match('/\A[1-9][0-9]{0,15}\z/', $id)) return null;
        $new = $db->prepare('SELECT 1 FROM checkout_draft d LEFT JOIN checkout_seller_invoice i ON i.draft_id=d.id
            WHERE d.id=? AND d.tenant_id=? AND d.customer_id=? AND i.id IS NULL AND d.expired_at IS NULL AND d.expires_at>?');
        $new->execute([$draft,$shop,$id,time()]);
        if (!$new->fetchColumn()) return null;
        $chat = self::channel($db);
        if (!$chat) return null;
        $config = CheckoutChannels::parse(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS',true) ?: '{}');
        $token = $config[getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL',true)]['botToken'] ?? null;
        if (!$token) return null;
        if (!function_exists('telegram')) require_once dirname(__DIR__,3).'/botapi.php';
        $response = telegram('getChatMember',['chat_id'=>$chat,'user_id'=>(int)$id,'_rx_curl_timeout'=>5],$token);
        if (empty($response['ok'])) throw new MembershipUnavailable();
        $member = $response['result'] ?? [];
        $verified = in_array($member['status'] ?? '',['member','creator','administrator'],true)
            || (($member['status'] ?? '') === 'restricted' && !empty($member['is_member']));
        return $verified ? $chat : null;
    }
}
