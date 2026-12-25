<?php
declare(strict_types=1);
if (getenv('YASB_STOREFRONT_UI', true) === 'legacy' || getenv('FAOXIMA_TEST_LEGACY_MINIAPP', true) === '1') {
    require __DIR__ . '/../scripts/tests/fixtures/legacy-miniapp.php';
    return;
}
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');

$primary = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
$base = trim((string) getenv('FAOXIMA_SELLER_MINIAPP_URL', true));
if ($base === '') $base = '/app/seller.php';
$parts = parse_url($base);
if (!is_array($parts)) $parts = ['path' => '/app/seller.php'];
$path = (string) ($parts['path'] ?? '/app/seller.php');
$query = [];
parse_str((string) ($parts['query'] ?? ''), $query);
$query['channel'] = $primary;
$target = (isset($parts['scheme'], $parts['host']) ? $parts['scheme'] . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : '')
    . $path . '?' . http_build_query($query);
$safeTarget = htmlspecialchars($target, ENT_QUOTES);
$jsonTarget = json_encode($target, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
?>
<!doctype html>
<html lang="fa" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta http-equiv="refresh" content="0;url=<?= $safeTarget ?>">
<title>در حال انتقال به فروشگاه…</title>
<script>
(function () {
    var target = <?= $jsonTarget ?>;
    var hash = location.hash || '';
    var path = (hash.split('&')[0] || '').replace(/^#/, '');
    var map = {'/tickets': 'tickets', '/recharge': 'wallet', '/buy': 'buy', '/services': 'services', '/account': 'account', '/history': 'orders'};
    var section = map[path] || '';
    if (section) target += (target.indexOf('?') === -1 ? '?' : '&') + 'section=' + encodeURIComponent(section);
    if (/^#(?:tgWebApp|start_param)/.test(hash)) target += hash;
    location.replace(target);
})();
</script>
</head>
<body>
<p><a href="<?= $safeTarget ?>">باز کردن فروشگاه</a></p>
</body>
</html>
