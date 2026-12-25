<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Core\Cache\RedisCache;
use PDO;

/** Caches the immutable quote summary after authentication. Writes always use the database. */
final class CheckoutDraftCache
{
    private const MAX_TTL = 30;

    public static function find(PDO $pdo, int $sellerId, string $customerId, int $draftId): ?array
    {
        if (RedisCache::rx_redis_config()['host'] === '' || !RedisCache::rx_redis_extension_available()) {
            return CheckoutDrafts::find($pdo, $sellerId, $customerId, $draftId);
        }

        $scope = 'checkout:draft:v1:' . $sellerId . ':' . hash('sha256', $customerId) . ':' . $draftId;
        $now = time();
        $cached = RedisCache::rx_redis_get($scope, $pdo);
        $snapshot = is_string($cached) ? json_decode($cached, true, 4) : null;
        if (is_array($snapshot) && ($snapshot['scope'] ?? null) === $scope && ($snapshot['id'] ?? null) === $draftId
            && is_int($snapshot['final_price'] ?? null) && $snapshot['final_price'] > 0
            && is_int($snapshot['expires_at'] ?? null) && $snapshot['expires_at'] > $now) {
            return ['id' => $draftId, 'final_price' => $snapshot['final_price'], 'expires_at' => $snapshot['expires_at']]
                + (isset($snapshot['rate_version']) ? ['rate_version' => $snapshot['rate_version']] : []);
        }

        $draft = CheckoutDrafts::find($pdo, $sellerId, $customerId, $draftId);
        $now = time();
        if ($draft !== null && $draft['expired_at'] === null && (int) $draft['expires_at'] > $now) {
            $snapshot = ['scope' => $scope, 'id' => $draftId, 'final_price' => (int) $draft['final_price'],
                'expires_at' => (int) $draft['expires_at']];
            $rateVersion = CheckoutDrafts::rateVersion($draft);
            if ($rateVersion !== null) $snapshot['rate_version'] = $rateVersion;
            RedisCache::rx_redis_set($scope, json_encode($snapshot, JSON_THROW_ON_ERROR),
                min(self::MAX_TTL, $snapshot['expires_at'] - $now), $pdo);
        }
        return $draft;
    }
}
