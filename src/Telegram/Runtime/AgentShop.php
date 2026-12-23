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

    public static function supportSchema(): string
    {
        return "CREATE TABLE IF NOT EXISTS seller_bot_support (
            bot_id BIGINT UNSIGNED PRIMARY KEY, username VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            FOREIGN KEY (bot_id) REFERENCES seller_bot_registry(bot_id) ON DELETE CASCADE
        ) ENGINE=InnoDB";
    }

    private static function username(string $value): string
    {
        $value = trim($value);
        if ($value === '') return '';
        if (!preg_match('/\A@?([a-zA-Z][a-zA-Z0-9_]{3,30}[a-zA-Z0-9])\z/', $value, $match)
            || in_array(strtolower($match[1]), ['share','proxy','socks','login','joinchat','addstickers',
                'addemoji','setlanguage','addtheme','confirmphone','invoice','boost','giftcode','contact',
                'addlist','settings','passport','resolve','privatepost','premium','stars'], true)) {
            throw new DomainException();
        }
        return $match[1];
    }

    public static function setSupport(PDO $db, string $name, array $channel, string $actor, string $value): string
    {
        if (!self::enabled($channel) || $actor !== (string) $channel['registrationOwner']) throw new DomainException();
        $username = self::username($value);
        return \Faoxima\Payments\Fulfillment\Store::tx($db, static function () use ($db, $name, $channel, $username): string {
            if (SellerBotRegistry::status($db, $name, $channel, true) !== 'active') throw new DomainException();
            $db->prepare('INSERT INTO seller_bot_support (bot_id,username) VALUES (?,?)
                ON DUPLICATE KEY UPDATE username=VALUES(username)')
                ->execute([explode(':', $channel['botToken'], 2)[0], $username]);
            return $username;
        });
    }

    public static function enabled(array $config): bool
    {
        return \Faoxima\Orders\Checkout\CheckoutChannels::directSupport($config);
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
        $lock = $db->prepare('SELECT r.bot_id, r.tenant_id, r.channel, r.owner_id, r.confirmed_at, r.requested_by,
            r.profile_confirmed, EXISTS(SELECT 1 FROM seller_bot_credential c WHERE c.bot_id=r.bot_id) AS previously_active
            FROM seller_bot_registry r WHERE r.bot_id=? OR r.tenant_id=? OR r.channel=?' . ($activate ? ' FOR UPDATE' : ''));
        $lock->execute([$bot, $channel['sellerId'], $name]);
        $managed = false;
        foreach ($lock->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pendingSetup = $row['confirmed_at'] === null && $row['requested_by'] === 'agent-setup';
            // Managed Bots confirms ownership before the child bot has any checkout credential.
            $firstManagedSetup = $row['confirmed_at'] !== null && !(int) $row['profile_confirmed']
                && !(int) $row['previously_active']
                && in_array($row['requested_by'], ['managed-bot', 'managed-bot-setup'], true);
            // Earlier versions changed the reservation's provenance when issuing a challenge.
            // Those in-flight requests still require their original proof.
            $legacySetup = $row['confirmed_at'] !== null && $row['requested_by'] === 'agent-setup'
                && !(int) $row['profile_confirmed'] && !(int) $row['previously_active'];
            if ((string) $row['bot_id'] !== $bot || (int) $row['tenant_id'] !== $channel['sellerId']
                || $row['channel'] !== $name || (string) $row['owner_id'] !== $owner
                || (!$pendingSetup && !$firstManagedSetup && !$legacySetup)) {
                if ($activate) throw new DomainException();
                return ['state' => 'reserved'];
            }
            $managed = $firstManagedSetup;
        }
        if (!$activate) {
            $shop = ['state' => 'ready', 'suggestion' => $channel['brand']['name']];
            if ($managed) $shop['mode'] = 'managed';
            return $shop;
        }
        $title = $data['title'] ?? null;
        $logo = $data['logo'] ?? null;
        $proof = $data['proof'] ?? null;
        $validProof = $managed ? count($data) === 3 : count($data) === 4 && is_string($proof)
            && hash_equals(hash('sha256', $channel['botToken']), $proof);
        if (!$validProof || !is_string($title) || !is_string($logo)
            || !preg_match('/\A[\p{L}\p{N}][\p{L}\p{M}\p{N} ._\x{200C}-]{1,39}\z/u', trim($title))
            || !preg_match('/\A[A-Za-z0-9_-]{1536}\z/', $logo)) throw new DomainException();
        $pixels = base64_decode(strtr($logo, '-_', '+/'), true);
        $command = SellerBotRegistry::issueLocked($db, $name, $channel, $managed ? 'managed-bot-setup' : 'agent-setup');
        $db->prepare('INSERT INTO seller_bot_profile (bot_id,title,pixels) VALUES (?,?,?)
            ON DUPLICATE KEY UPDATE title=VALUES(title),pixels=VALUES(pixels)')->execute([$bot, trim($title), $pixels]);
        return ['state' => 'pending', 'url' => $url . '?start=' . substr($command, strlen('/start '))];
    }

    /** Active binding was checked by the caller before displaying this profile. */
    public static function brand(PDO $db, array $channel, array $brand): array
    {
        if (!self::enabled($channel)) return $brand;
        $q = $db->prepare("SELECT p.title,p.pixels,s.username FROM seller_bot_registry r
            LEFT JOIN seller_bot_profile p ON p.bot_id=r.bot_id AND r.profile_confirmed=1
            LEFT JOIN seller_bot_support s ON s.bot_id=r.bot_id
            WHERE r.bot_id=? AND r.owner_id=? AND r.tenant_id=? AND r.confirmed_at IS NOT NULL");
        $q->execute([explode(':', $channel['botToken'], 2)[0], $channel['registrationOwner'], $channel['sellerId']]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return $brand;
        $brand['directSupport'] = $row['username'] ?? '';
        if ($row['title'] === null) return $brand;
        return ['name' => $row['title'], 'logo' => base64_encode($row['pixels'])] + $brand;
    }
}
