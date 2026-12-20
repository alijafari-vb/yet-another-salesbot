<?php

declare(strict_types=1);

namespace Faoxima\Api\Runtime;

final class StorefrontDomain
{
    // Dedicated storefront pools share a read-only registry outside the document root.
    public static function allows(string $channel, int $seller): bool
    {
        $path = getenv('YASB_DOMAIN_REGISTRY', true);
        if ($path === false) return true;
        $host = $_SERVER['HTTP_HOST'] ?? '';
        if (!$path || !$host || $seller <= 0 || !in_array($_SERVER['HTTPS'] ?? '', ['1', 'on'], true)
            || getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN', true) !== 'https://' . $host) return false;
        $entries = json_decode((string) @file_get_contents($path), true);
        $row = $entries[$host] ?? null;
        return ($row['channel'] ?? null) === $channel && ($row['seller'] ?? null) === $seller
            && is_int($row['until'] ?? null) && $row['until'] > time();
    }
}
