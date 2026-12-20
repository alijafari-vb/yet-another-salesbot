<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use PDO;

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
            confirmed_at DATETIME NULL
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

    public static function issue(PDO $db, string $name, array $channel, string $actor): string
    {
        $binding = self::binding($name, $channel);
        $nonce = bin2hex(random_bytes(16));
        $hash = hash('sha256', $nonce, true);
        $db->exec('DELETE FROM seller_bot_registry WHERE confirmed_at IS NULL AND expires_at <= UTC_TIMESTAMP()');
        // A retry can only replace an unconfirmed challenge for this exact tuple.
        $renew = $db->prepare('UPDATE seller_bot_registry SET requested_by=?,challenge_hash=?,
            expires_at=DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE)
            WHERE bot_id=? AND tenant_id=? AND channel=? AND owner_id=? AND confirmed_at IS NULL');
        $renew->execute([$actor, $hash, ...$binding]);
        if (!$renew->rowCount()) {
            $db->prepare('INSERT INTO seller_bot_registry
                (bot_id,tenant_id,channel,owner_id,requested_by,challenge_hash,expires_at)
                VALUES (?,?,?,?,?,?,DATE_ADD(UTC_TIMESTAMP(),INTERVAL 5 MINUTE))')
                ->execute([...$binding, $actor, $hash]);
        }
        return '/start bind_' . $nonce;
    }

    public static function confirm(PDO $db, string $name, array $channel, int $sender, string $nonce): bool
    {
        $binding = self::binding($name, $channel);
        if ($sender !== $channel['registrationOwner']) return false;
        $update = $db->prepare('UPDATE seller_bot_registry SET confirmed_at=UTC_TIMESTAMP(),challenge_hash=NULL,expires_at=NULL
            WHERE bot_id=? AND tenant_id=? AND channel=? AND owner_id=? AND confirmed_at IS NULL
            AND expires_at>UTC_TIMESTAMP() AND challenge_hash=?');
        $update->execute([...$binding, hash('sha256', $nonce, true)]);
        return $update->rowCount() === 1;
    }

    public static function active(PDO $db, string $name, array $channel): bool
    {
        $query = $db->prepare('SELECT 1 FROM seller_bot_registry WHERE bot_id=? AND tenant_id=?
            AND channel=? AND owner_id=? AND confirmed_at IS NOT NULL');
        $query->execute(self::binding($name, $channel));
        return (bool) $query->fetchColumn();
    }
}
