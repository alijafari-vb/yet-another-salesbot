<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Keyboard\NativeWorkspace;
use PDO;

/** Server-side tokens and role checks for NativeWorkspace v3 callback buttons. */
final class NativeWorkspaceCallbacks
{
    private const ROUTES = [
        'mainBot/agencyFund', 'mainBot/fundStatus', 'ownerBot/agencyFund', 'ownerBot/fundStatus',
        'ownerBot/creditHub', 'ownerBot/chat', 'ownerBot/payg', 'sellerBot/chat',
    ];
    private const TTL = 900;

    public static function schema(): string
    {
        return "CREATE TABLE IF NOT EXISTS workspace_callback_token (
            token_hash BINARY(32) NOT NULL PRIMARY KEY,
            route VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            actor_id BIGINT UNSIGNED NOT NULL,
            channel VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            tenant_id BIGINT UNSIGNED NOT NULL,
            expires_at INT UNSIGNED NOT NULL,
            consumed_at INT UNSIGNED NULL,
            KEY idx_workspace_callback_expiry (expires_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4";
    }

    public static function issue(PDO $db, string $channelName, array $channel, int $actor, string $route): string
    {
        if (!in_array($route, self::ROUTES, true)) {
            throw new DomainException('Unknown workspace destination');
        }
        if (!self::allowed($channel, $actor, $route)) {
            throw new DomainException('Destination is not allowed for this actor');
        }
        $token = bin2hex(random_bytes(16));
        $tenant = isset($channel['sellerId']) ? (int) $channel['sellerId'] : 0;
        if ($tenant <= 0) throw new DomainException('Unknown workspace shop');
        $db->prepare('INSERT INTO workspace_callback_token
            (token_hash,route,actor_id,channel,tenant_id,expires_at) VALUES (?,?,?,?,?,?)')
            ->execute([hash('sha256', $token, true), $route, $actor, $channelName, $tenant, time() + self::TTL]);
        return 'v3:' . $token;
    }

    public static function consume(
        PDO $db,
        string $channelName,
        array $channel,
        int $actor,
        string $callbackData
    ): ?string {
        if (!preg_match('/\Av3:([a-f0-9]{32})\z/', $callbackData, $match)) return null;
        $hash = hash('sha256', $match[1], true);
        return Store::tx($db, static function () use ($db, $channelName, $channel, $actor, $hash): ?string {
            $now = time();
            $read = $db->prepare('SELECT route,actor_id,channel,expires_at,consumed_at
                FROM workspace_callback_token WHERE token_hash=? FOR UPDATE');
            $read->execute([$hash]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['consumed_at'] !== null || (int) $row['expires_at'] <= $now
                || $row['channel'] !== $channelName || (int) $row['actor_id'] !== $actor
                || !in_array($row['route'], self::ROUTES, true)
                || !self::allowed($channel, $actor, (string) $row['route'])) {
                return null;
            }
            $db->prepare('UPDATE workspace_callback_token SET consumed_at=? WHERE token_hash=?')
                ->execute([$now, $hash]);
            return (string) $row['route'];
        });
    }

    public static function response(string $route): array
    {
        if (!in_array($route, self::ROUTES, true)) throw new DomainException('Unknown workspace destination');
        return NativeWorkspace::message($route, ['facts' => []]);
    }

    public static function allowed(array $channel, int $actor, string $route): bool
    {
        if (!in_array($route, self::ROUTES, true) || $actor <= 0) return false;
        if (!isset($channel['registrationOwner'], $channel['sellerId']) || (int) $channel['sellerId'] <= 0) {
            return false;
        }
        if ($route === 'sellerBot/chat') return true;
        // Main/owner workspace funding and management destinations stay owner-only.
        return $actor === (int) $channel['registrationOwner'];
    }
}
