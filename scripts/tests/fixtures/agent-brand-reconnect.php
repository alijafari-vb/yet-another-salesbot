<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

// Rotate after the final use of the original fixture credentials.
$pdo->exec('ALTER TABLE seller_bot_registry DROP COLUMN profile_confirmed');
$pdo->exec("INSERT INTO seller_bot_registry (bot_id,tenant_id,channel,owner_id,requested_by)
    VALUES (126,26,'pending-profile',420001,'agent-setup')");
[$migration] = cli('-d', "auto_prepend_file=$lab/prepend.php", 'table.php');
check($migration === 0 && (int) $scalar('SELECT COUNT(*) FROM seller_bot_registry
    WHERE bot_id IN (124,125) AND profile_confirmed=1') === 2
    && (int) $scalar('SELECT profile_confirmed FROM seller_bot_registry WHERE bot_id=126') === 0,
    'Upgrade must keep confirmed brands and leave pending setup unapproved');
$pdo->exec('DELETE FROM seller_bot_registry WHERE bot_id=126');

$brandPath = $sellerApi . '&view=brand';
$servicePath = $sellerApi . '&invoiceId=' . $workerInvoice;
$openPath = $sellerApi . '&invoiceId=' . $newOrder['invoiceId'];
$publicBrand = static function (string $path, array $identity) use ($request): array {
    $client = curl_init();
    $cacheControl = '';
    curl_setopt($client, CURLOPT_HEADERFUNCTION, static function ($client, string $line) use (&$cacheControl): int {
        if (stripos($line, 'Cache-Control:') === 0) $cacheControl = substr($line, strlen('Cache-Control:'));
        return strlen($line);
    });
    $result = $request($path, 200, null, $identity, $client)['obj'];
    check(in_array('no-store', array_map('trim', explode(',', $cacheControl)), true), 'Storefront cached private brand data');
    return $result;
};
$brandBefore = $publicBrand($brandPath, $buyerProof);
$secondBefore = $publicBrand($secondApi . '&view=brand', $secondOwner);
$secondOrderBefore = $readSecond($secondInvoice);
$openBefore = $request($openPath, 200, null, $buyerProof)['obj'];
$serviceBefore = $request($servicePath, 200, null, $buyerProof)['obj'];
$nextServiceLink = $serviceBefore['subscriptionUrl'];
$normalizeWorkspaceTokens = static function (array $message): array {
    $visit = static function (&$value) use (&$visit): void {
        if (!is_array($value)) return;
        foreach ($value as $key => &$item) {
            if ($key === 'callback_data' && is_string($item)
                && preg_match('/\Av3:[a-f0-9]{32}\z/', $item) === 1) {
                $item = 'v3:<fresh>';
            } elseif (is_array($item)) {
                $visit($item);
            }
        }
    };
    $visit($message);
    return $message;
};
$ownerMenu = $normalizeWorkspaceTokens($shopReply('/start manage', 'seller', 420001));
$creditBefore = [SellerCredit::statement($pdo, 22), SellerCredit::statement($pdo, 24)];
check(isset($brandBefore['logo'], $secondBefore['logo']) && $brandBefore['name'] !== $secondBefore['name']
    && $openBefore['status'] === 'awaiting_payment' && $serviceBefore['status'] === 'delivered'
    && $nextServiceLink === $firstLink, 'Rotation requires two brands, an open invoice and a delivered service');

$previousSeller = $bothShops['seller'];
check(SellerBotRegistry::revoke($pdo, 'seller', $previousSeller, 'fixture-admin'), 'Expected an active agent bot to disconnect');
$pdo->exec('UPDATE seller_bot_registry SET profile_confirmed=0 WHERE bot_id=124');
check(AgentShop::setup($pdo, '420001', ['seller' => $previousSeller], ['operation' => 'list'])['state'] === 'reserved',
    'A legacy profile marker must not reopen self-service after revocation');
$pdo->exec('UPDATE seller_bot_registry SET profile_confirmed=1 WHERE bot_id=124');
$freshSeller = $channels['seller'];
$freshSeller['botToken'] = strstr($sellerBotKey, ':', true) . ':' . bin2hex(random_bytes(24));
$freshSeller['webhookSecret'] = bin2hex(random_bytes(32));
$channels['seller'] = $freshSeller;
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
$base = server($app, 'agent-reconnected', ['-d', "auto_prepend_file=$lab/prepend.php", '-d', 'display_errors=0']);
$freshBuyer = [$proof(420002, $freshSeller['botToken'])];
$freshOwner = [$proof(420001, $freshSeller['botToken'])];
$command = SellerBotRegistry::issue($pdo, 'seller', $freshSeller, 'fixture-admin');
$edgeUpdate($makeUpdate(420002, $command), 200, 'seller');
check(!SellerBotRegistry::active($pdo, 'seller', $freshSeller), 'Another customer confirmed the rotated bot');
$edgeUpdate($makeUpdate(420001, $command), 200, 'seller');
check(SellerBotRegistry::active($pdo, 'seller', $freshSeller) && !SellerBotRegistry::active($pdo, 'seller', $previousSeller),
    'Only the new binding should be active after the same owner confirms');
check($scalar("SELECT requested_by FROM seller_bot_registry WHERE bot_id=124") === 'fixture-admin',
    'Brand persistence must retain the rotation operator in the registry');
$request('/api/seller-bot.php?channel=seller', 401, $makeUpdate(420001, '/menu'),
    ['X-Telegram-Bot-Api-Secret-Token: ' . $sellerWebhookSecret]);
$request($brandPath, 401, null, $buyerProof);
check($publicBrand($brandPath, $freshBuyer) === $brandBefore,
    'Confirmed name, logo or support was lost after rotating the same bot');
check($publicBrand($secondApi . '&view=brand', $secondOwner) === $secondBefore, 'Rotation changed the other brand');
$request($servicePath, 404, null, $freshOwner);
$request($secondApi . '&invoiceId=' . $workerInvoice, 404, null, $secondBuyer);
$request($sellerApi . '&invoiceId=' . $secondInvoice, 404, null, $freshBuyer);
$request($sellerApi . '&card=inbox', 403, [], $freshBuyer);
$request($sellerApi . '&card=inbox', 200, [], $freshOwner);
check($request($openPath, 200, null, $freshBuyer)['obj'] === $openBefore
    && $request($servicePath, 200, null, $freshBuyer)['obj'] === $serviceBefore
    && $readSecond($secondInvoice) === $secondOrderBefore, 'Rotation changed an open invoice or delivered service');
$ownerMenuAfter = $normalizeWorkspaceTokens($shopReply('/start manage', 'seller', 420001));
check($ownerMenuAfter === $ownerMenu
    && str_contains($shopReply('ys:o:' . $workerInvoice)['text'], $nextServiceLink)
    && [SellerCredit::statement($pdo, 22), SellerCredit::statement($pdo, 24)] === $creditBefore,
    'Rotation changed a store link, its native menu, delivered service or wholesale balance');
echo "Agent brand reconnect passed: confirmed profile, owner, open invoice, service link, separate brand and no-store.\n";
require __DIR__ . '/agent-receipt-renewal.php';
require __DIR__ . '/agent-subagency-rejection.php';
