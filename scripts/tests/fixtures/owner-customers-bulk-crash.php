<?php

declare(strict_types=1);

// Test helper: runs one owner bulk commit and dies while sending the second recipient,
// imitating a killed worker/API timeout halfway through the delivery loop.
use Faoxima\Api\Runtime\OwnerCustomerWorkspace;
use Faoxima\Orders\Checkout\CheckoutChannels;

require dirname(__DIR__, 3) . '/src/bootstrap.php';
restore_exception_handler();

$payload = json_decode((string) file_get_contents($argv[1] ?? ''), true, 8, JSON_THROW_ON_ERROR);
$db = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
    getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES => false]);
$channels = CheckoutChannels::parse((string) getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'));
$calls = 0;
$sender = static function (string $chat, string $text, string $kind) use (&$calls): array {
    $calls++;
    if ($calls >= 2) exit(9);
    return ['ok' => true];
};
OwnerCustomerWorkspace::handle($db, 'seller', $channels['seller'], 420001, $payload, $sender);
exit(0);
