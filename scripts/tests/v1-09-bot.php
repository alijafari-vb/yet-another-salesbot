<?php
declare(strict_types=1);
use Faoxima\Telegram\Conversation\MiniAppRedirect;
use Faoxima\Telegram\Runtime\PrimaryMiniApp;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
function checkV109(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }

$env = ['FAOXIMA_SELLER_MINIAPP_URL' => 'https://shop.example.test/app/seller.php',
    'FAOXIMA_PRIMARY_CHECKOUT_CHANNEL' => 'primary'];
foreach ($env as $key => $value) putenv($key . '=' . $value);
checkV109(PrimaryMiniApp::url('ignored.example', 'tickets') === 'https://shop.example.test/app/seller.php?channel=primary&section=tickets',
    'PrimaryMiniApp did not build the canonical tickets URL');
checkV109(PrimaryMiniApp::url('ignored.example') === 'https://shop.example.test/app/seller.php?channel=primary',
    'PrimaryMiniApp did not build the canonical home URL');
$message = null;
MiniAppRedirect::show(42, 0, 'Ali', 'ignored.example', 'Open', PrimaryMiniApp::url('ignored.example', 'wallet'),
    static function (): void {}, static function ($chat, $text, $keyboard, $mode) use (&$message): void { $message = $keyboard; });
$decoded = json_decode((string) $message, true);
checkV109(($decoded['inline_keyboard'][0][0]['web_app']['url'] ?? '') === 'https://shop.example.test/app/seller.php?channel=primary&section=wallet',
    'MiniAppRedirect did not use the full canonical URL');

putenv('FAOXIMA_SELLER_MINIAPP_URL');
checkV109(PrimaryMiniApp::url('store.example.test', 'account') === 'https://store.example.test/app/seller.php?channel=primary&section=account',
    'PrimaryMiniApp host fallback failed');
putenv('FAOXIMA_SELLER_MINIAPP_URL=https://shop.example.test/app/seller.php');

// The non-test entry must redirect to the new design and never serve the old Mini App shell.
putenv('YASB_STOREFRONT_UI=false');
ob_start();
$_SERVER['REQUEST_METHOD'] = 'GET';
require dirname(__DIR__, 2) . '/app/index.php';
$html = (string) ob_get_clean();
checkV109(str_contains($html, '/app/seller.php?channel=primary') && !str_contains($html, 'assets/v1.3.5/app.js')
    && !str_contains($html, 'app.css'), 'app/index.php still serves the legacy Mini App or misses the new target');
echo "V1.09 bot links passed: canonical new storefront URLs and old entry redirect.\n";
