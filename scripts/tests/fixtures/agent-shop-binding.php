<?php

declare(strict_types=1);

use Faoxima\Telegram\Runtime\SellerBotRegistry;

$agentApi = static fn ($params, $expected = 200) =>
    $gatewayRequest('POST', ['actions' => 'agent_services'] + $params, $buyerSession, $expected)['obj'] ?? [];
check($agentApi(['operation' => 'list'])['shop']['state'] === 'ready', 'Missing optional setup');
$setup = ['operation' => 'activate', 'title' => 'فروشگاه آزمایشی', 'logo' => str_repeat('_', 1536),
    'proof' => hash('sha256', $sellerBotKey)];
foreach (['title' => '<b>', 'logo' => 'short', 'proof' => 'wrong', 'owner' => 'other'] as $key => $value) {
    $agentApi([$key => $value] + $setup, 409);
}
check(!(int) $scalar('SELECT COUNT(*) FROM seller_bot_profile'), 'Invalid setup mutated profile');
$bindCommand = static function (array $response): string {
    $url = $response['shop']['url'] ?? '';
    check(preg_match('~^https://t.me/FixtureAgentBot\?start=(bind_[0-9a-f]{32})$~', $url) === 1, 'Invalid binding link');
    return '/start ' . substr($url, strpos($url, '=') + 1);
};
foreach (['primary', 'seller'] as $entry) {
    foreach (['contact' => ['user_id' => 420001], 'photo' => [['file_id' => 'fixture']]] as $kind => $media) {
        $unsupported = $makeUpdate(420001, '/start');
        $unsupported['message'][$kind] = $media;
        $edgeUpdate($unsupported, 403, $entry);
    }
}
$oldCommand = $bindCommand($agentApi($setup));
$newCommand = $bindCommand($agentApi($setup));
$edgeUpdate($makeUpdate(420001, $oldCommand), 200, 'seller');
$edgeUpdate($makeUpdate(420002, $newCommand), 200, 'seller');
$pdo->exec("UPDATE user SET expire='1' WHERE id=420001");
$edgeUpdate($makeUpdate(420001, $newCommand), 200, 'seller');
$pdo->exec("UPDATE user SET expire=NULL WHERE id=420001");
check(!SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Unexpected owner or expired account');
$pdo->exec("UPDATE seller_bot_registry SET expires_at=UTC_TIMESTAMP() WHERE channel='seller'");
$edgeUpdate($makeUpdate(420001, $newCommand), 200, 'seller');
check(!SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Stale binding');
$beforeSetupBalance = $balance();
fwrite($pipes[0], json_encode(['token' => $sellerBotKey], JSON_THROW_ON_ERROR) . PHP_EOL);
$pendingUrl = trim((string) fgets($pipes[1]));
$newCommand = $bindCommand(['shop' => ['url' => $pendingUrl]]);
check(!SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Browser request activated the bot without its owner');
$edgeUpdate($makeUpdate(420002, $newCommand), 200, 'seller');
check(!SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Another customer confirmed the browser request');
$edgeUpdate($makeUpdate(420001, $newCommand), 200, 'seller');
$edgeUpdate($makeUpdate(420001, $newCommand), 200, 'seller');
$edgeUpdate($makeUpdate(420002, '/start manage'), 200, 'seller');
$shopMessages = array_values(array_filter(array_map(static fn ($row) => json_decode($row, true, 16, JSON_THROW_ON_ERROR),
    file("$lab/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES)), static fn ($row) => $row[0] === 'seller:sendmessage'));
check(count($shopMessages) === 2, 'Binding should send exactly one owner menu');
foreach ($shopMessages as $index => [, $message]) {
    $menu = json_encode($message['reply_markup'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    check(str_contains($message['text'], $setup['title'])
        && str_contains($menu, 'ورود به مدیریت') === ($index === 0)
        && str_contains($menu, 'section=transfer') === ($index === 0), 'Management entry or branding');
}
$menu = array_merge(...$shopMessages[0][1]['reply_markup']['inline_keyboard']);
$links = array_column($menu, 'web_app', 'text');
$manage = $links['ورود به مدیریت']['url'];
$store = $links['باز کردن فروشگاه']['url'];
check($store === 'https://store-fixture.invalid/app/seller.php?channel=seller'
    && $manage === "$store&section=transfer" && $beforeSetupBalance === $balance(),
    'Setup must preserve balance and use the shared platform origin');

$exchange(['manage' => $manage, 'store' => $store,
    'owner' => substr($proof(420001, $sellerBotKey), strlen('X-Telegram-Init-Data: ')),
    'customer' => substr($proof(420002, $sellerBotKey), strlen('X-Telegram-Init-Data: '))], 'shop-ready');
echo "Mobile seller setup passed: three fields, named bot, shared origin, owner access and customer denial.\n";
