<?php

declare(strict_types=1);

namespace Faoxima\Admin\Agents;

use PDO;

/** Historical web charges never confer a Telegram role or become main-wallet funds. */
final class LegacyAgentReview
{
    /** Called with the web account locked. The reference is only for the original owner's withdrawal. */
    public static function forOwner(PDO $db, string $owner, int $source): ?array
    {
        $query = $db->prepare("SELECT HEX(id) AS reference, state, fee_toman, submitted_at AS submittedAt
            FROM seller_review WHERE account_id=UNHEX(?) AND source_id=?
            AND (state='pending' OR (state='approved' AND fee_toman>0)) FOR UPDATE");
        $query->execute([$owner, $source]);
        $row = $query->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        return ['state' => $row['state'], 'reference' => $row['reference'],
            'fee' => (int) $row['fee_toman'], 'submittedAt' => $row['submittedAt']];
    }

    /** Bot and Mini App know only the main user. Never match by username or a history-only link. */
    public static function blocks(PDO $db, string $id): bool
    {
        $config = json_decode(getenv('YASB_MANUAL_SELLER', true) ?: '{}', true);
        $bot = $config['faoximaBotId'] ?? null;
        if ($bot === null) return false;
        $channel = $config['channel'] ?? null;
        $source = $config['seller'] ?? null;
        $channels = json_decode(\Faoxima\Orders\Checkout\CheckoutChannelStore::config($db) ?: '{}', true);
        if (!is_string($channel) || !is_int($source) || ($channels[$channel]['sellerId'] ?? null) !== $source
            || !is_string($bot) || !preg_match('/^[1-9][0-9]{0,15}$/D', $bot)
            || explode(':', $channels[$channel]['botToken'] ?? '', 2)[0] !== $bot) {
            throw new \DomainException('تنظیمات اتصال حساب اصلی را بررسی کنید.');
        }
        // The current grant is unique per Telegram user and cascades on disconnect.
        $query = $db->prepare("SELECT 1 FROM storefront_auth_grant g
            JOIN checkout_identity_link l USING (tenant_id,channel,bot_id,web_customer,telegram_customer)
            JOIN seller_review r ON r.account_id=g.account_id AND r.source_id=g.tenant_id
            WHERE g.tenant_id=? AND g.channel=? AND g.bot_id=? AND g.telegram_customer=?
            AND (r.state='pending' OR (r.state='approved' AND r.fee_toman>0))");
        $query->execute([$source, $channel, $bot, $id]);
        return (bool) $query->fetchColumn();
    }
}
