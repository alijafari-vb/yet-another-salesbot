<?php

declare(strict_types=1);

use Faoxima\Core\Storefront\LocalPublicationSnapshot;
use Faoxima\Core\Storefront\PublicStoreMetadata;

ini_set('display_errors', '0');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header('Cross-Origin-Resource-Policy: same-origin');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src data:; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

$port = $_SERVER['SERVER_PORT'] ?? '';
if (PHP_SAPI !== 'cli-server' || ($_SERVER['SERVER_NAME'] ?? '') !== '127.0.0.1'
    || ($_SERVER['REMOTE_ADDR'] ?? '') !== '127.0.0.1' || ($_SERVER['HTTP_HOST'] ?? '') !== '127.0.0.1:' . $port) {
    http_response_code(404);
    return;
}
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    return;
}
$prefix = getenv('YASB_STOREFRONT_PREVIEW_PREFIX');
$prefix = $prefix === false ? '/' : $prefix;
if (strlen($prefix) > 160 || preg_match('~\A/(?:[A-Za-z0-9_-]+/)*\z~', $prefix) !== 1) {
    http_response_code(404);
    return;
}
[$path, $query] = array_pad(explode('?', $_SERVER['REQUEST_URI'] ?? '', 2), 2, '');
if (!str_starts_with($path, $prefix)) {
    http_response_code(404);
    return;
}
$route = substr($path, strlen($prefix));
$root = dirname(__DIR__);
$assets = [
    'storefront.css' => ['css/storefront.css', 'text/css'],
    'standalone-preview.js' => ['v1.3.5/storefront/standalone-preview.js', 'text/javascript'],
    'storefront-read-controller.js' => ['v1.3.5/storefront/storefront-read-controller.js', 'text/javascript'],
    'storefront-view.js' => ['v1.3.5/storefront/storefront-view.js', 'text/javascript'],
    'public-store-contract.js' => ['v1.3.5/storefront/public-store-contract.js', 'text/javascript'],
];
if (isset($assets[$route])) {
    [$file, $type] = $assets[$route];
    $asset = $root . '/app/assets/' . $file;
    if (!is_file($asset) || !is_readable($asset)) {
        http_response_code(404);
        return;
    }
    header('Content-Type: ' . $type . '; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        @readfile($asset);
    }
    return;
}
if ($route !== '' && $route !== 'publication') {
    http_response_code(404);
    return;
}

require_once $root . '/src/bootstrap.php';

$file = getenv('YASB_STOREFRONT_PREVIEW_SNAPSHOT');
$file = is_string($file) && str_starts_with($file, '/') && str_ends_with($file, '.json') ? realpath($file) : false;
$snapshot = null;
if ($file !== false && str_ends_with($file, '.json') && is_file($file)) {
    $json = @file_get_contents($file, false, null, 0, LocalPublicationSnapshot::MAX_BYTES + 1);
    if ($json !== false) {
        try {
            $snapshot = LocalPublicationSnapshot::fromJson($json);
        } catch (JsonException | InvalidArgumentException | OverflowException) {
            // The input is operator-selected local data. Keep its contents and filename out of the response.
        }
    }
}

if ($snapshot === null) {
    http_response_code(503);
}
if ($route === 'publication') {
    header('Content-Type: application/json; charset=utf-8');
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $reference = preg_match('/\Astore=([A-Za-z0-9_-]{1,128})\z/', $query, $match) === 1 ? $match[1] : null;
        echo json_encode($snapshot?->lookup($reference) ?? ['metadata' => PublicStoreMetadata::unavailable(), 'offers' => null],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
    return;
}
header('Content-Type: text/html; charset=utf-8');
if ($_SERVER['REQUEST_METHOD'] === 'HEAD') {
    return;
}
if ($snapshot === null) {
    echo '<!doctype html><meta charset="utf-8"><title>Preview unavailable</title><h1>Preview unavailable</h1>';
    return;
}
?>
<!doctype html>
<html lang="en" dir="ltr">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Storefront preview</title>
    <link rel="icon" href="data:,">
    <link rel="stylesheet" href="storefront.css">
    <script type="module" src="standalone-preview.js"></script>
</head>
<body class="sf-preview">
    <header class="sf-preview-bar">
        <p id="preview-label">Local storefront preview</p>
        <form action="./" method="get" class="sf-preview-form">
            <label for="store-reference">Store reference</label>
            <input id="store-reference" name="store" type="text" dir="ltr" maxlength="128" autocomplete="off" required>
            <button type="submit">Open store</button>
        </form>
    </header>
    <main id="storefront"></main>
    <noscript>JavaScript is required to load the storefront preview.</noscript>
</body>
</html>
