<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

/** Canonical Mini App URL for the primary shop in the current storefront design. */
final class PrimaryMiniApp
{
    public static function url(?string $host = null, string $section = ''): string
    {
        $primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
        $base = trim((string) getenv('FAOXIMA_SELLER_MINIAPP_URL', true));
        if ($base === '') {
            $raw = rtrim((string) preg_replace('#^https?://#i', '', trim((string) ($host ?? ($GLOBALS['domainhosts'] ?? '')))), '/');
            if ($raw === '') return '';
            $base = 'https://' . $raw . '/app/seller.php';
        }
        $parts = parse_url($base);
        if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) return '';
        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        $query['channel'] = $primary;
        if ($section !== '') $query['section'] = $section;
        return 'https://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '/app/seller.php') . '?' . http_build_query($query);
    }
}
