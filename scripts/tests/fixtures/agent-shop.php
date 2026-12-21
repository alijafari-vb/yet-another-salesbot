<?php

declare(strict_types=1);

use Faoxima\Telegram\Runtime\SellerBotRegistry;

check($finalAgent['shop']['state'] === 'ready', 'Missing optional setup');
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
$oldCommand = $bindCommand($agentWeb($setup));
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
$newCommand = $bindCommand($agentApi($setup));
$edgeUpdate($makeUpdate(420001, $newCommand), 200, 'seller');
$edgeUpdate($makeUpdate(420001, $newCommand), 200, 'seller');
$agentApi($setup, 409);
$shopList = $agentWeb($list);
check($shopList['shop']['manage'] === 'https://t.me/FixtureAgentBot?start=manage'
    && $shopList === $agentApi($list) && $balance() === -40000
    && (int) $scalar('SELECT COUNT(*) FROM seller_bot_credential WHERE bot_id=124') === 1, 'Shop activation or replay');
$shopBrand = $request('/api/checkout-draft.php?channel=seller&view=brand', 200, null, [$proof(420001, $sellerBotKey)])['obj'];
check($shopBrand['name'] === $setup['title'] && $shopBrand['logo'] === str_repeat('/', 1536), 'Mini App brand');
echo "Optional shop setup passed: profile, role, owner, expiry and replay.\n";
