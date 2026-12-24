<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks;

ini_set('display_errors', '0');
require dirname(__DIR__, 3) . '/src/bootstrap.php';
$_SERVER['HTTPS'] = 'on';
$secret = (string) getenv('OWNER_TEST_WEBHOOK_SECRET');
if ($secret === '' || !hash_equals($secret, $_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '')) {
    http_response_code(403);
    exit;
}
$update = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($update)) {
    http_response_code(400);
    exit;
}
$channels = CheckoutChannels::parse((string) getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'));
$name = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true) ?: 'primary';
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
$ownerId = (int) (getenv('OWNER_TEST_MAIN_OWNER') ?: 0);
NativeWorkspaceCallbacks::handleLegacyUpdate($pdo, $channels, $name, $update,
    static function (string $method, array $payload): void {
        $url = rtrim((string) getenv('OWNER_TEST_TG_API'), '/') . '/botfixture/' . $method;
        $curl = curl_init($url);
        curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR), CURLOPT_TIMEOUT => 6]);
        curl_exec($curl);
        curl_close($curl);
    }, $ownerId > 0 ? $ownerId : null);
http_response_code(200);
echo '{"ok":true}';
