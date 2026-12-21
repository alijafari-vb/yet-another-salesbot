<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use PDO;

/** Optional activation of one owner-assigned bot already provisioned on the edge. */
final class AgentShop
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS seller_bot_profile (
            bot_id BIGINT UNSIGNED PRIMARY KEY, title VARCHAR(40) NOT NULL,
            pixels VARBINARY(1152) NOT NULL,
            FOREIGN KEY (bot_id) REFERENCES seller_bot_registry(bot_id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function enabled(array $config): bool
    {
        return ($config['agentSetup'] ?? false) === true && isset($config['registrationOwner'], $config['identityApp'])
            && !empty($config['manualCardOnly']) && !isset($config['publicationSource']);
    }

    public static function setup(PDO $db, string $owner, array $channels, array $data): ?array
    {
        $matches = array_filter($channels, static fn ($channel) => self::enabled($channel)
            && (string) $channel['registrationOwner'] === $owner);
        $activate = ($data['operation'] ?? '') === 'activate';
        if (count($matches) !== 1) {
            if ($activate) throw new DomainException();
            return null;
        }
        $name = array_key_first($matches);
        $channel = $matches[$name];
        $bot = explode(':', $channel['botToken'], 2)[0];
        $username = explode('/', $channel['identityApp'], 2)[0];
        $url = 'https://t.me/' . $username;
        if (SellerBotRegistry::active($db, $name, $channel)) {
            if ($activate) throw new DomainException();
            return ['state' => 'active', 'url' => $url, 'manage' => $url . '?start=manage'];
        }
        $lock = $db->prepare('SELECT bot_id, tenant_id, channel, owner_id, confirmed_at, requested_by FROM seller_bot_registry
            WHERE bot_id=? OR tenant_id=? OR channel=?' . ($activate ? ' FOR UPDATE' : ''));
        $lock->execute([$bot, $channel['sellerId'], $name]);
        foreach ($lock->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ((string) $row['bot_id'] !== $bot || (int) $row['tenant_id'] !== $channel['sellerId']
                || $row['channel'] !== $name || (string) $row['owner_id'] !== $owner
                || $row['confirmed_at'] !== null || $row['requested_by'] !== 'agent-setup') {
                if ($activate) throw new DomainException();
                return ['state' => 'reserved'];
            }
        }
        if (!$activate) return ['state' => 'ready', 'suggestion' => $channel['brand']['name']];
        $title = $data['title'] ?? null;
        $logo = $data['logo'] ?? null;
        $proof = $data['proof'] ?? null;
        if (count($data) !== 4 || !is_string($title) || !is_string($logo) || !is_string($proof)
            || !preg_match('/\A[\p{L}\p{N}][\p{L}\p{M}\p{N} ._\x{200C}-]{1,39}\z/u', trim($title))
            || !preg_match('/\A[A-Za-z0-9_-]{1536}\z/', $logo)
            || !hash_equals(hash('sha256', $channel['botToken']), $proof)) throw new DomainException();
        $pixels = base64_decode(strtr($logo, '-_', '+/'), true);
        $command = SellerBotRegistry::issueLocked($db, $name, $channel, 'agent-setup');
        $db->prepare('INSERT INTO seller_bot_profile (bot_id,title,pixels) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE title=VALUES(title),pixels=VALUES(pixels)')->execute([$bot, trim($title), $pixels]);
        return ['state' => 'pending', 'url' => $url . '?start=' . substr($command, strlen('/start '))];
    }

    /** Active binding was checked by the caller before displaying this profile. */
    public static function brand(PDO $db, array $channel, array $brand): array
    {
        if (!self::enabled($channel)) return $brand;
        $q = $db->prepare("SELECT p.title,p.pixels FROM seller_bot_profile p JOIN seller_bot_registry r USING(bot_id)
            WHERE r.bot_id=? AND r.owner_id=? AND r.tenant_id=? AND r.confirmed_at IS NOT NULL AND r.requested_by='agent-setup'");
        $q->execute([explode(':', $channel['botToken'], 2)[0], $channel['registrationOwner'], $channel['sellerId']]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $brand;
        return ['name' => $row['title'], 'logo' => base64_encode($row['pixels'])] + $brand;
    }
}
