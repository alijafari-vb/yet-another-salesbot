<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use Faoxima\Api\Runtime\StorefrontDomain;
use Faoxima\Api\Runtime\StorefrontAssets;
use Faoxima\Api\Runtime\SellerPublication;
use Faoxima\Orders\Checkout\CheckoutChannels;

header('Cache-Control: no-store, max-age=0');
$channel = $_GET['channel'] ?? '';
$registration = \Faoxima\Orders\Checkout\CheckoutChannelStore::config();
if (!is_string($channel) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $channel)
    || !$registration || !getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN', true)) {
    http_response_code(404);
    exit;
}
try {
    $channels = CheckoutChannels::parse($registration);
    $seller = $channels[$channel] ?? null;
    if (isset($seller['publicationSource'])) {
        $seller = SellerPublication::storefront(SellerPublication::database(), $channel, $channels);
    }
} catch (InvalidArgumentException | JsonException) {
    $seller = null;
}
if ($seller === null || !StorefrontDomain::allows($channel, $seller['sellerId'] ?? 0)) {
    http_response_code(404);
    exit;
}

$name = $seller['brand']['name'] ?? 'فروشگاه اشتراک';
$storefront = rtrim(dirname($_SERVER['SCRIPT_NAME'] ?? '/app/storefront-manifest.php'), '/') . '/storefront.php';
$launch = $storefront . '?channel=' . rawurlencode($channel);
if (isset($seller['publicSlug'])) {
    $launch = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/') . '/s/' . substr($seller['publicSlug'], 2);
    $storefront = $launch;
}
header('Content-Type: application/manifest+json; charset=utf-8');
echo json_encode([
    'id' => $launch,
    'name' => $name,
    'short_name' => $name,
    'start_url' => $launch,
    'scope' => $storefront,
    'display' => 'standalone',
    'lang' => 'fa',
    'dir' => 'rtl',
    'background_color' => '#1b1b1d',
    'theme_color' => '#1b1b1d',
    'icons' => [
        ['src' => StorefrontAssets::url(StorefrontAssets::ICON), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => StorefrontAssets::url(StorefrontAssets::LARGE_ICON), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
    ],
], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
