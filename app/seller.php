<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use Faoxima\Api\Runtime\StorefrontDomain;
use Faoxima\Api\Runtime\StorefrontAssets;
use Faoxima\Api\Runtime\SellerPublication;
use Faoxima\Api\Runtime\SellerManagementWorkspace;
use Faoxima\Api\Runtime\SellerPlanWorkspace;
use Faoxima\Api\Runtime\SellerReceiptWorkspace;
use Faoxima\Orders\Checkout\CheckoutChannels;

header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
if (getenv('YASB_STOREFRONT_UI', true) !== 'legacy'
    && (isset($_GET['legacy']) || ($_GET['ui'] ?? '') === 'legacy')
    && !(defined('YASB_STOREFRONT_WEB') && isset($_GET['shop']))) {
    $clean = $_GET;
    unset($clean['legacy'], $clean['ui'], $clean['ownerReturn']);
    $path = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ?: '/app/seller.php');
    $query = http_build_query($clean);
    header('Location: ' . $path . ($query !== '' ? '?' . $query : ''), true, 302);
    exit;
}
$short = defined('YASB_STOREFRONT_WEB') && isset($_GET['shop']);
$privateSlug = null;
$channel = $short ? 'pending' : ($_GET['channel'] ?? '');
$web = defined('YASB_STOREFRONT_WEB');
$registration = \Faoxima\Orders\Checkout\CheckoutChannelStore::config();
if (!is_string($channel) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $channel)
    || !$registration
    || !getenv($web ? 'FAOXIMA_STOREFRONT_WEB_ORIGIN' : 'FAOXIMA_SELLER_MINIAPP_URL', true)) {
    http_response_code(404);
    exit;
}
$identityEnabled = $supportEnabled = $pointsEnabled = false;
$publicBrand = null;
try {
    $channels = CheckoutChannels::parse($registration);
    $db = null;
    if ($short) {
        $code = $_GET['shop'];
        if (!is_string($code) || !preg_match('/\A[a-f0-9]{12}(?:[a-f0-9]{4})?\z/', $code)
            || !($route = SellerPublication::resolve($db = SellerPublication::database(), 's-' . $code, $channels))) {
            http_response_code(404);
            exit('این پیش‌نویس در دسترس نیست');
        }
        [$channel, $privateSlug] = $route;
    }
    $store = $channels[$channel] ?? [];
    if ($web && isset($store['publicationSource'])) {
        $store = SellerPublication::storefront($db ?? SellerPublication::database(), $channel, $channels);
        if (!$store) {
            http_response_code(404);
            exit;
        }
    }
    if ($web && !StorefrontDomain::allows($channel, $store['sellerId'] ?? 0)) {
        http_response_code(404);
        exit;
    }
    if (!$web && ($store['webOnly'] ?? false)) {
        http_response_code(404);
        exit;
    }
    $identityEnabled = isset($store['identityApp']);
    $supportEnabled = isset($store['supportKey']) && !CheckoutChannels::directSupport($store);
    foreach ($store['offers'] ?? [] as $offer) {
        if (!empty($offer['loyaltyPoints']) || !empty($offer['renewalLoyaltyPoints'])) $pointsEnabled = true;
    }
    if ($web) $publicBrand = CheckoutChannels::brand($store);
} catch (InvalidArgumentException | JsonException) {
    if ($short || ($web && getenv('YASB_DOMAIN_REGISTRY', true) !== false)) {
        http_response_code(404);
        exit;
    }
    // Checkout will report an unavailable registration through its API.
}
$asset = static fn (string $file): string => htmlspecialchars('../app/' . StorefrontAssets::url($file), ENT_QUOTES);
$themeIconsVersion = parse_url(StorefrontAssets::url(StorefrontAssets::THEME_ICONS), PHP_URL_QUERY);
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark" data-storefront-theme-icons="<?= htmlspecialchars(substr($themeIconsVersion, 2), ENT_QUOTES) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#1b1b1d">
    <script>
    (function () { var d = (window.matchMedia && matchMedia('(prefers-color-scheme: dark)').matches) ? 'dark' : 'light';
        document.documentElement.dataset.theme = d;
        var m = document.querySelector('meta[name=theme-color]'); if (m) m.content = d === 'dark' ? '#1b1b1d' : '#f3f6f7'; })();
    </script>
    <title>فروشگاه اشتراک</title>
    <?php if ($web): ?>
    <link rel="manifest" crossorigin="use-credentials" href="../app/storefront-manifest.php?channel=<?= rawurlencode($channel) ?>">
    <link rel="apple-touch-icon" href="<?= $asset(StorefrontAssets::ICON) ?>">
    <?php endif; ?>
    <?php
    $workspace = $_GET['workspace'] ?? '';
    $sellerWorkspace = !$web && in_array($workspace, [...SellerManagementWorkspace::TABS,
        ...SellerManagementWorkspace::EXTRA,
        SellerReceiptWorkspace::INBOX, SellerPlanWorkspace::PRODUCTS,
        \Faoxima\Api\Runtime\OwnerCustomerWorkspace::PEOPLE, \Faoxima\Api\Runtime\OwnerCustomerWorkspace::CUSTOMER,
        \Faoxima\Api\Runtime\OwnerCustomerWorkspace::BROADCAST, 'owner/creditHub', 'owner/bank', 'owner/setup',
        'owner/agencyFund', 'owner/fundStatus', 'owner/report', 'owner/expense'], true);
    $migratedWorkspace = $sellerWorkspace || in_array($workspace, ['owner/bank','owner/localPolicy','admin/rules'], true);
    $customerView = !$web && ($_GET['view'] ?? '') === 'customer' && CheckoutChannels::directSupport($store ?? []);
    if (!$privateSlug && ($migratedWorkspace || $customerView
        || ($_GET['ui'] ?? '') === 'design'
        || getenv('YASB_STOREFRONT_UI', true) !== 'legacy')): ?>
    <style>html[data-theme="dark"]{color-scheme:dark;background:#0c171f}html[data-theme="light"]{color-scheme:light;background:#f3f6f7}</style>
    <link rel="stylesheet" href="<?= $asset('assets/v1.3.5/design.css') ?>">
    <link rel="stylesheet" href="<?= $asset('assets/v1.3.5/design-workspace.css') ?>">
    <style>
    .agency-embed .card-body{display:grid;gap:10px;width:100%}
    .agency-embed .btn-ghost,.agency-embed .btn-primary{display:block;width:100%;margin-top:8px;padding:11px 14px;border-radius:12px;border:0;background:#0f766e;color:#fff;font:inherit;font-weight:700;cursor:pointer}
    .agency-embed .btn-ghost{background:#e2e8f0;color:#0f172a}
    .agency-embed .seller-link,.agency-embed input,.agency-embed textarea,.agency-embed select{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:10px;border:1px solid #cbd5e1;font:inherit;background:#fff;color:#0f172a}
    .agency-embed dl{display:grid;grid-template-columns:auto 1fr;gap:6px 14px;margin:8px 0}
    .agency-embed dt{color:#64748b}.agency-embed dd{margin:0;font-weight:700}
    .agency-embed .seller-list{display:grid;gap:10px}.agency-embed .seller-membership{border:1px solid #cbd5e1;border-radius:12px;padding:10px}
    .owner-setup form{display:grid;gap:10px;margin-top:10px}.owner-setup input{width:100%;box-sizing:border-box;padding:10px 12px;border-radius:10px;border:1px solid #cbd5e1;font:inherit}
    .owner-setup .result{word-break:break-all;background:#f1f5f9;padding:10px;border-radius:10px;direction:ltr;text-align:left}
    </style>
    <?php if (!$web): ?>
    <script src="js/telegram-web-app.js?v=<?= substr(hash_file('sha256', __DIR__ . '/js/telegram-web-app.js'), 0, 16) ?>"></script>
    <?php endif; ?>
    <?php foreach (['admin', 'owner', 'web', 'dealer', 'dialogs', 'states'] as $surface): ?>
    <link rel="alternate" type="application/json" data-layout="<?= $surface ?>" href="<?= $asset("assets/v1.3.5/design-$surface.json") ?>">
    <?php endforeach; ?>
    <?php foreach (['views', 'store', 'auth', 'workspace', 'screens'] as $entry): ?>
    <script defer src="<?= $asset("assets/v1.3.5/design-$entry.js") ?>"></script>
    <?php endforeach; ?>
</head>
<body data-channel="<?= htmlspecialchars($channel, ENT_QUOTES) ?>" data-client="<?= $web ? 'web' : 'telegram' ?>"
    data-primary="<?= $channel === (getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary') ? '1' : '0' ?>"
    <?= $supportEnabled ? 'data-support' : '' ?>
    data-brand="<?= htmlspecialchars($publicBrand['name'] ?? '', ENT_QUOTES) ?>"<?= $pointsEnabled ? ' data-points' : '' ?>>
<div id="app"><div class="narrow"><section class="card stack center" role="status">در حال دریافت اطلاعات فروشگاه…</section></div></div><dialog id="dialog" aria-label="گزینه‌ها و جزئیات"></dialog><div id="toast" role="status" hidden></div>
</body>
</html>
<?php return; endif; ?>
    <link rel="stylesheet" href="<?= $asset('assets/css/app.css') ?>">
    <link rel="stylesheet" href="<?= $asset('assets/css/seller-store.css') ?>">
    <?php if (!$web): ?>
    <script src="js/telegram-web-app.js?v=<?= substr(hash_file('sha256', __DIR__ . '/js/telegram-web-app.js'), 0, 16) ?>"></script>
    <?php endif; ?>
    <script type="module" src="<?= $asset('assets/v1.3.5/seller-store.js') ?>"></script>
</head>
<body>
    <main id="app" class="app-shell seller-store"
        <?= $supportEnabled ? 'data-support' : '' ?> <?= $pointsEnabled ? 'data-points' : '' ?>
        <?php if ($privateSlug): ?>data-private-shop="<?= htmlspecialchars($privateSlug, ENT_QUOTES) ?>"<?php endif; ?>
        data-brand="<?= htmlspecialchars(json_encode($publicBrand, JSON_THROW_ON_ERROR), ENT_QUOTES) ?>" data-channel="<?= htmlspecialchars($channel, ENT_QUOTES) ?>" data-client="<?= $web ? 'web' : 'telegram' ?>"<?= $identityEnabled ? ' data-identity-enabled' : '' ?>>
        <header class="home-header home-header-v2" id="seller-brand" hidden>
            <div class="home-header-main">
                <div class="home-identity">
                    <div class="home-brand">
                        <div class="home-brand-avatar"><span class="brand-mark" aria-hidden="true"></span></div>
                        <div class="home-brand-copy"><h1 class="brand-title"></h1><small>پنل کاربری</small></div>
                    </div>
                </div>
                <div class="header-actions">
                    <button type="button" class="icon-btn" data-section="account" aria-label="پروفایل"></button>
                    <button type="button" class="icon-btn" data-retry aria-label="به‌روزرسانی"></button>
                </div>
            </div>
        </header>
        <section id="seller-content" aria-busy="true"><p role="status" class="muted">در حال دریافت اطلاعات فروشگاه…</p></section>
        <p id="seller-feedback" role="status" class="muted" hidden></p>
        <nav class="seller-nav" aria-label="ناوبری اصلی" hidden></nav>
    </main>
</body>
</html>
