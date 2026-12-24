<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use PDO;
use Faoxima\Payments\Fulfillment\Store;

final class SellerBotRegistry
{
    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS seller_bot_registry (
            bot_id BIGINT UNSIGNED PRIMARY KEY,
            tenant_id BIGINT UNSIGNED NOT NULL UNIQUE,
            channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,
            owner_id BIGINT UNSIGNED NOT NULL,
            requested_by VARCHAR(255) NOT NULL,
            challenge_hash BINARY(32) NULL,
            expires_at DATETIME NULL,
            confirmed_at DATETIME NULL,
            profile_confirmed TINYINT UNSIGNED NOT NULL DEFAULT 0,
            suspended_at DATETIME NULL,
            suspended_by VARCHAR(255) NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    private static function binding(string $name, array $channel): array
    {
        if (!isset($channel['registrationOwner'], $channel['webhookSecret'], $channel['botToken'], $channel['brand'])
            || $name === 'primary' || $name === getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true)) {
            throw new DomainException();
        }
        return [strstr($channel['botToken'], ':', true), $channel['sellerId'], $name, $channel['registrationOwner']];
    }

    public static function credentialSchema(): string
    {
        return "CREATE TABLE IF NOT EXISTS seller_bot_credential (
            bot_id BIGINT UNSIGNED NOT NULL,
            token_hash BINARY(32) NOT NULL,
            webhook_hash BINARY(32) NOT NULL,
            activated_at DATETIME NOT NULL,
            revoked_at DATETIME NULL,
            revoked_by VARCHAR(255) NULL,
            PRIMARY KEY (bot_id,token_hash),
            UNIQUE KEY unique_hook (bot_id,webhook_hash)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    private static function fingerprints(array $channel): array
    {
        return [hash('sha256', $channel['botToken'], true), hash('sha256', $channel['webhookSecret'], true)];
    }

    private static function challenge(array $channel, string $nonce): string
    {
        return hash('sha256', implode('', self::fingerprints($channel)) . $nonce, true);
    }

    public static function issue(PDO $db, string $name, array $channel, string $actor): string
    {
        return Store::tx($db, static fn () => self::issueLocked($db, $name, $channel, $actor));
    }

    public static function issueLocked(PDO $db, string $name, array $channel, string $actor): string
    {
        if (!$db->inTransaction()) throw new DomainException();
        $binding = self::binding($name, $channel);
        $nonce = bin2hex(random_bytes(16));
        $hash = self::challenge($channel, $nonce);
        $db->exec('DELETE FROM seller_bot_registry WHERE confirmed_at IS NULL AND expires_at <= UTC_TIMESTAMP()');
        $lock = $db->prepare('SELECT 1 FROM seller_bot_registry
            WHERE bot_id=? AND tenant_id=? AND channel=? AND owner_id=? FOR UPDATE');
        $lock->execute($binding);
        if (!$lock->fetchColumn()) {
            $db->prepare('INSERT INTO seller_bot_registry
                (bot_id,tenant_id,channel,owner_id,requested_by,challenge_hash,expires_at)
                VALUES (?,?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE))')
                ->execute([...$binding, $actor, $hash]);
            return '/start bind_' . $nonce;
        }
        // Keep the confirmed ownership tuple reserved even after disconnection.
        $used = $db->prepare('SELECT 1 FROM seller_bot_credential WHERE bot_id=?
            AND (revoked_at IS NULL OR token_hash=? OR webhook_hash=?)');
        $used->execute([$binding[0], ...self::fingerprints($channel)]);
        if ($used->fetchColumn()) throw new DomainException();
        $db->prepare('UPDATE seller_bot_registry SET requested_by=?,challenge_hash=?,
            expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE) WHERE bot_id=?')
            ->execute([$actor, $hash, $binding[0]]);
        return '/start bind_' . $nonce;
    }

    /** Refresh a previously issued first-time Managed Bots confirmation. */
    public static function renewManaged(PDO $db, string $name, array $channel, int $sender): ?string
    {
        if (!AgentShop::enabled($channel) || $sender !== $channel['registrationOwner']) return null;
        $binding = self::binding($name, $channel);
        return Store::tx($db, static function () use ($db, $name, $channel, $binding): ?string {
            if (!self::eligibleOwner($db, $binding[3])) return null;
            $read = $db->prepare("SELECT requested_by FROM seller_bot_registry r
                WHERE bot_id=? AND tenant_id=? AND channel=? AND owner_id=?
                AND confirmed_at IS NOT NULL AND profile_confirmed=0 AND challenge_hash IS NOT NULL
                AND requested_by IN ('managed-bot','managed-bot-setup')
                AND NOT EXISTS (SELECT 1 FROM seller_bot_credential c WHERE c.bot_id=r.bot_id)
                FOR UPDATE");
            $read->execute($binding);
            $actor = $read->fetchColumn();
            if ($actor === false) return null;
            return substr(self::issueLocked($db, $name, $channel, $actor), strlen('/start bind_'));
        });
    }

    private static function eligibleOwner(PDO $db, int $owner): bool
    {
        $agent = $db->prepare('SELECT agent,expire,User_Status FROM user WHERE id=? FOR UPDATE');
        $agent->execute([$owner]);
        $row = $agent->fetch(PDO::FETCH_ASSOC);
        return $row && in_array($row['agent'], ['n','n2'], true) && strtolower($row['User_Status']) !== 'block'
            && ($row['expire'] === null || (int) $row['expire'] > time());
    }

    public static function confirm(PDO $db, string $name, array $channel, int $sender, string $nonce): bool
    {
        $binding = self::binding($name, $channel);
        if ($sender !== $channel['registrationOwner']) return false;
        return Store::tx($db, static function () use ($db, $binding, $channel, $nonce): bool {
            if (AgentShop::enabled($channel) && !self::eligibleOwner($db, $binding[3])) return false;
            $update = $db->prepare("UPDATE seller_bot_registry SET confirmed_at=UTC_TIMESTAMP(),challenge_hash=NULL,expires_at=NULL,
                suspended_at=NULL,suspended_by=NULL,
                profile_confirmed=CASE WHEN requested_by IN ('agent-setup','managed-bot-setup') THEN 1 ELSE profile_confirmed END
                WHERE bot_id=? AND tenant_id=? AND channel=? AND owner_id=?
                AND expires_at>UTC_TIMESTAMP() AND challenge_hash=?"
                . (AgentShop::enabled($channel) ? '' : " AND requested_by NOT IN ('agent-setup','managed-bot-setup')"));
            $update->execute([...$binding, self::challenge($channel, $nonce)]);
            if (!$update->rowCount()) return false;
            $db->prepare('INSERT INTO seller_bot_credential (bot_id,token_hash,webhook_hash,activated_at)
                VALUES (?,?,?,UTC_TIMESTAMP())')->execute([$binding[0], ...self::fingerprints($channel)]);
            return true;
        });
    }

    public static function revoke(PDO $db, string $name, array $channel, string $actor): bool
    {
        $binding = self::binding($name, $channel);
        return Store::tx($db, static function () use ($db, $binding, $actor): bool {
            $lock = $db->prepare('SELECT 1 FROM seller_bot_registry WHERE bot_id=? AND tenant_id=?
                AND channel=? AND owner_id=? AND confirmed_at IS NOT NULL FOR UPDATE');
            $lock->execute($binding);
            if (!$lock->fetchColumn()) return false;
            $update = $db->prepare('UPDATE seller_bot_credential SET revoked_at=UTC_TIMESTAMP(), revoked_by=?
                WHERE bot_id=? AND revoked_at IS NULL');
            $update->execute([$actor, $binding[0]]);
            if ($update->rowCount() !== 1) return false;
            $db->prepare('UPDATE seller_bot_registry SET suspended_at=NULL, suspended_by=NULL WHERE bot_id=?')
                ->execute([$binding[0]]);
            return true;
        });
    }

    public static function suspend(PDO $db, string $name, array $channel, string $actor): bool
    {
        $binding = self::binding($name, $channel);
        return Store::tx($db, static function () use ($db, $binding, $channel, $actor): bool {
            $lock = $db->prepare('SELECT r.suspended_at,c.token_hash,c.webhook_hash FROM seller_bot_registry r
                JOIN seller_bot_credential c ON c.bot_id=r.bot_id AND c.revoked_at IS NULL
                WHERE r.bot_id=? AND r.tenant_id=? AND r.channel=? AND r.owner_id=? AND r.confirmed_at IS NOT NULL FOR UPDATE');
            $lock->execute($binding);
            $row = $lock->fetch(PDO::FETCH_NUM);
            if (!$row || $row[0] !== null || [$row[1], $row[2]] !== self::fingerprints($channel)) return false;
            $update = $db->prepare('UPDATE seller_bot_registry SET suspended_at=UTC_TIMESTAMP(), suspended_by=?
                WHERE bot_id=? AND suspended_at IS NULL');
            $update->execute([$actor, $binding[0]]);
            return $update->rowCount() === 1;
        });
    }

    public static function restore(PDO $db, string $name, array $channel, string $actor): bool
    {
        $binding = self::binding($name, $channel);
        return Store::tx($db, static function () use ($db, $binding, $channel, $actor): bool {
            $lock = $db->prepare('SELECT r.suspended_at,c.token_hash,c.webhook_hash FROM seller_bot_registry r
                JOIN seller_bot_credential c ON c.bot_id=r.bot_id AND c.revoked_at IS NULL
                WHERE r.bot_id=? AND r.tenant_id=? AND r.channel=? AND r.owner_id=? AND r.confirmed_at IS NOT NULL FOR UPDATE');
            $lock->execute($binding);
            $row = $lock->fetch(PDO::FETCH_NUM);
            if (!$row || $row[0] === null || [$row[1], $row[2]] !== self::fingerprints($channel)) return false;
            $update = $db->prepare('UPDATE seller_bot_registry SET suspended_at=NULL, suspended_by=NULL
                WHERE bot_id=? AND suspended_at IS NOT NULL');
            $update->execute([$binding[0]]);
            return $update->rowCount() === 1;
        });
    }

    public static function status(PDO $db, string $name, array $channel, bool $lock = false): string
    {
        $query = $db->prepare('SELECT r.suspended_at,c.token_hash,c.webhook_hash FROM seller_bot_registry r
            JOIN seller_bot_credential c ON c.bot_id=r.bot_id AND c.revoked_at IS NULL
            WHERE r.bot_id=? AND r.tenant_id=? AND r.channel=? AND r.owner_id=? AND r.confirmed_at IS NOT NULL' . ($lock ? ' FOR UPDATE' : ''));
        $query->execute(self::binding($name, $channel));
        $row = $query->fetch(PDO::FETCH_NUM);
        if (!$row) return 'inactive';
        if ([$row[1], $row[2]] !== self::fingerprints($channel)) return 'changed';
        return $row[0] === null ? 'active' : 'suspended';
    }

    public static function active(PDO $db, string $name, array $channel): bool
    {
        return self::status($db, $name, $channel) === 'active';
    }
}
