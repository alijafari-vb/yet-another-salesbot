<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';

use Faoxima\Api\Runtime\StorefrontAssets;
use Faoxima\Orders\Checkout\CheckoutChannels;

header('Cache-Control: no-store, max-age=0');
header('Referrer-Policy: no-referrer');
$channel = $_GET['channel'] ?? '';
$web = defined('YASB_STOREFRONT_WEB');
$registration = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
if (!is_string($channel) || !preg_match('/\A[a-z][a-z0-9-]{0,63}\z/', $channel)
    || !$registration
    || !getenv($web ? 'FAOXIMA_STOREFRONT_WEB_ORIGIN' : 'FAOXIMA_SELLER_MINIAPP_URL', true)) {
    http_response_code(404);
    exit;
}
$identityEnabled = false;
try {
    $identityEnabled = isset(CheckoutChannels::parse($registration)[$channel]['identityApp']);
} catch (InvalidArgumentException | JsonException) {
    // Checkout will report an unavailable registration through its API.
}
$asset = static fn (string $file): string => htmlspecialchars(StorefrontAssets::url($file), ENT_QUOTES);
$themeIconsVersion = parse_url(StorefrontAssets::url(StorefrontAssets::THEME_ICONS), PHP_URL_QUERY);
?>
<!doctype html>
<html lang="fa" dir="rtl" data-theme="dark" data-storefront-theme-icons="<?= htmlspecialchars(substr($themeIconsVersion, 2), ENT_QUOTES) ?>">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#1b1b1d">
    <title>فروشگاه اشتراک</title>
    <?php if ($web): ?>
    <link rel="manifest" crossorigin="use-credentials" href="./storefront-manifest.php?channel=<?= rawurlencode($channel) ?>">
    <link rel="apple-touch-icon" href="<?= $asset(StorefrontAssets::ICON) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= $asset('assets/css/app.css') ?>">
    <link rel="stylesheet" href="<?= $asset('assets/css/seller-store.css') ?>">
    <?php if (!$web): ?>
    <script src="<?= $asset('js/telegram-web-app.js') ?>"></script>
    <?php endif; ?>
    <script type="module" src="<?= $asset('assets/v1.3.5/seller-store.js') ?>"></script>
</head>
<body>
    <main class="app-shell seller-store" data-channel="<?= htmlspecialchars($channel, ENT_QUOTES) ?>" data-client="<?= $web ? 'web' : 'telegram' ?>"<?= $identityEnabled ? ' data-identity-enabled' : '' ?>>
        <header class="home-header home-header-v2" id="seller-brand" hidden>
            <div class="home-header-main">
                <div class="home-identity">
                    <div class="home-brand">
                        <div class="home-brand-avatar"><span class="brand-mark" aria-hidden="true"></span></div>
                        <div class="home-brand-copy"><h1 class="brand-title"></h1><small>فروشگاه اشتراک</small></div>
                    </div>
                </div>
                <?php if ($web): ?><button type="button" class="btn btn-secondary seller-logout" data-session="end">خروج</button><?php endif; ?>
            </div>
        </header>
        <nav class="seller-nav" aria-label="فروشگاه" hidden>
            <button type="button" class="btn" data-section="shop" aria-pressed="true">خرید اشتراک</button>
            <button type="button" class="btn" data-section="orders" aria-pressed="false">سفارش‌های من</button>
            <?php if ($identityEnabled): ?><button type="button" class="btn" data-section="identity" aria-pressed="false">پیوند حساب</button><?php endif; ?>
            <?php if (!$web): ?><button type="button" class="btn" data-section="campaigns" aria-pressed="false">پیام‌های فروشگاه</button><?php endif; ?>
        </nav>
        <section id="seller-content" aria-busy="true"><p role="status" class="muted">در حال دریافت اطلاعات فروشگاه…</p></section>
        <p id="seller-feedback" role="status" class="muted" hidden></p>
    </main>
</body>
</html>
