<?php

declare(strict_types=1);

use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Telegram\Runtime\AgentShop;

$originalBase = $base;
$managedChannels = $channels;
$managedChannels['seller'] = ['webOnly' => true, 'managedOwner' => 420001] + $channels['seller'];
unset($managedChannels['seller']['registrationOwner'], $managedChannels['seller']['botToken'],
    $managedChannels['seller']['identityApp'], $managedChannels['seller']['webhookSecret']);
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($managedChannels, JSON_THROW_ON_ERROR));
try {
    $base = server($app, 'managed-setup', ['-d', "auto_prepend_file=$lab/prepend.php", '-d', 'display_errors=0']);
    $pendingIngress = static function (array $update) use ($base, $webhookSecret, $gatewayKey): void {
        $worker = proc_open(['node', __DIR__ . '/managed-seller-worker.mjs'], [0 => ['pipe', 'r']], $input);
        check(is_resource($worker), 'Cannot run the manager-only staging Worker fixture');
        fwrite($input[0], json_encode(['channels' => ['primary' => ['webhookSecret' => $webhookSecret]],
            'port' => parse_url($base, PHP_URL_PORT), 'key' => bin2hex($gatewayKey), 'pendingUpdate' => $update], JSON_THROW_ON_ERROR));
        fclose($input[0]);
        check(proc_close($worker) === 0, 'Manager-only staging Worker did not accept the setup update');
    };
    $pendingIngress($makeUpdate(420001, '/createbot seller'));
    $keyboard = json_decode($last()['reply_markup'] ?? '{}', true, 16, JSON_THROW_ON_ERROR);
    check(isset($keyboard['keyboard'][0][0]['request_managed_bot']), 'Missing managed bot setup action');
    $created = $makeUpdate(420001, '');
    unset($created['message']['text']);
    $created['message']['managed_bot_created'] = ['bot' => ['id' => 124, 'is_bot' => true]];
    $pendingIngress($created);
    $confirmation = $button($last(), 'bind');
    $pendingIngress($makeUpdate(420001, $confirmation));
    $pendingIngress($makeUpdate(420001, $confirmation));
    check((int) $scalar("SELECT COUNT(*) FROM seller_bot_registry WHERE bot_id=124 AND tenant_id=22 AND owner_id=420001
        AND channel='seller' AND requested_by='managed-bot' AND confirmed_at IS NOT NULL") === 1,
        'Expected one owner-confirmed managed reservation');
    $directory = "$lab/managed-config";
    mkdir($directory, 0700);
    $insideApplication = "$app/managed-config";
    mkdir($insideApplication, 0700);
    [$unsafe] = cli('-d', "auto_prepend_file=$lab/prepend.php", 'scripts/checkout-managed-bot.php', 'connect-staging',
        "$insideApplication/staging.json");
    check($unsafe !== 0 && count(scandir($insideApplication)) === 2, 'Preparation accepted an output within the application');
    $bundle = "$directory/staging.json";
    [$code, $status] = cli('-d', "auto_prepend_file=$lab/prepend.php", 'scripts/checkout-managed-bot.php', 'connect-staging', $bundle);
    check($code === 0 && !str_contains($status, $sellerBotKey) && !str_contains($status, $botKey)
        && (fileperms($bundle) & 0777) === 0600,
        'Expected a private bundle without a printed credential');
    $secretConfig = file_get_contents($bundle);
    [$duplicate] = cli('-d', "auto_prepend_file=$lab/prepend.php", 'scripts/checkout-managed-bot.php', 'connect-staging', $bundle);
    check($duplicate !== 0 && file_get_contents($bundle) === $secretConfig && count(scandir($directory)) === 3,
        'Preparation overwrote the first bundle or left an extra file');
    [$replay] = cli('-d', "auto_prepend_file=$lab/prepend.php", 'scripts/checkout-managed-bot.php', 'connect-staging',
        "$directory/second.json");
    check($replay !== 0 && count(scandir($directory)) === 3,
        'Connection replay replaced an already registered managed bot');
    $prepared = json_decode($secretConfig, true, 16, JSON_THROW_ON_ERROR);
    $relayState = json_decode(file_get_contents("$lab/telegram/managed-bot-state.json"), true, 16, JSON_THROW_ON_ERROR);
    check(($prepared['reservation']['bot_id'] ?? null) === 124 && $prepared['reservation']['owner_id'] === 420001,
        'Preparation did not select the reserved bot and owner');
    check(($prepared['setup']['webhook']['url'] ?? null) === 'https://edge-fixture.invalid/webhook?channel=seller'
        && ($prepared['setup']['menu']['url'] ?? null) === 'https://store-fixture.invalid/app/seller.php?channel=seller'
        && ($relayState['124']['webhook']['url'] ?? null) === 'https://edge-fixture.invalid/webhook?channel=seller'
        && ($relayState['124']['secret'] ?? null) === $prepared['workerChannel']['seller']['webhookSecret']
        && ($relayState['124']['allowed'] ?? null) === ['message', 'callback_query']
        && ($relayState['124']['menu']['web_app']['url'] ?? null) === 'https://store-fixture.invalid/app/seller.php?channel=seller'
        && ($relayState['124']['menuChatId'] ?? null) === 420001
        && ($relayState['124']['defaultMenu'] ?? null) === ['type' => 'default'],
        'Managed connection did not register the webhook and owner-scoped Mini App menu on the reserved bot');
    check(!str_contains($secretConfig, $botKey) && !str_contains($secretConfig, $webhookSecret)
        && !str_contains($status, $prepared['workerChannel']['seller']['webhookSecret'])
        && $prepared['workerChannel']['seller']['botToken'] === $sellerBotKey
        && $prepared['workerChannel']['seller']['webhookSecret'] === $prepared['coreChannel']['seller']['webhookSecret']
        && $prepared['workerChannel']['seller']['storeUrl'] === 'https://store-fixture.invalid/app/seller.php?channel=seller',
        'Worker and core preparation must agree on bot, webhook credential and store route');
} finally {
    $base = $originalBase;
    putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
}
$channels['seller'] = $prepared['coreChannel']['seller'];
$sellerWebhookSecret = $channels['seller']['webhookSecret'];
putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
$base = server($app, 'managed-provisioned', ['-d', "auto_prepend_file=$lab/prepend.php", '-d', 'display_errors=0']);
foreach ([2 => 'managed-mini', 3 => 'managed-native'] as $index => $listener) {
    $listeners[$index] = server($app, $listener, ['-d', "auto_prepend_file=$lab/prepend.php", '-d', 'display_errors=0']);
}
check(!SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Managed reservation exposed an active bot');
$configuredSeller = \Faoxima\Orders\Checkout\CheckoutChannels::parse(json_encode($channels, JSON_THROW_ON_ERROR))['seller'];
foreach ([['registrationOwner' => 420002], ['sellerId' => 26], ['botToken' => '126:' . bin2hex(random_bytes(24))]] as $mismatch) {
    $different = $mismatch + $configuredSeller;
    check(AgentShop::setup($pdo, (string) $different['registrationOwner'], ['seller' => $different],
        ['operation' => 'list'])['state'] === 'reserved', 'Managed reservation accepted a mismatched configured assignment');
}

$agentApi = static fn ($params, $expected = 200) =>
    $gatewayRequest('POST', ['actions' => 'agent_services'] + $params, $buyerSession, $expected)['obj'] ?? [];
$ready = $agentApi(['operation' => 'list'])['shop'];
check($ready['state'] === 'ready' && ($ready['mode'] ?? null) === 'managed', 'Missing managed setup mode');
$expectedShopLogo = base64_encode(str_repeat("\x54\x17", 24 * 24)); // RGB565 for the browser's #5181bb fixture.
$setup = ['operation' => 'activate', 'title' => 'فروشگاه آزمایشی', 'logo' => strtr($expectedShopLogo, '+/', '-_')];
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
[$reinstall] = cli('-d', "auto_prepend_file=$lab/prepend.php", 'table.php');
check($reinstall === 0 && (int) $scalar('SELECT profile_confirmed FROM seller_bot_registry WHERE bot_id=124') === 0,
    'Schema replay approved a managed profile before the child bot confirmed it');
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
fwrite($pipes[0], json_encode(['preparedPort' => parse_url($base, PHP_URL_PORT)], JSON_THROW_ON_ERROR) . PHP_EOL);
$pendingUrl = trim((string) fgets($pipes[1]));
$newCommand = $bindCommand(['shop' => ['url' => $pendingUrl]]);
check(!SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Browser request activated the bot without its owner');
$pdo->exec("UPDATE seller_bot_registry SET expires_at=UTC_TIMESTAMP() WHERE channel='seller'");
$managedExpiredUpdate = $makeUpdate(420001, $newCommand);
$edgeUpdate($managedExpiredUpdate, 200, 'seller');
$managedSellerSends = static fn () => array_values(array_filter(array_map(
    static fn ($row) => json_decode($row, true, 16, JSON_THROW_ON_ERROR),
    file("$lab/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES)
), static fn ($row) => $row[0] === 'seller:sendmessage'));
$managedMessages = $managedSellerSends();
$managedRecoveryButton = end($managedMessages)[1]['reply_markup']['inline_keyboard'][0][0];
check($managedRecoveryButton['text'] === 'تأیید ثبت' && preg_match('/\Aseller:bind:[a-f0-9]{32}\z/', $managedRecoveryButton['callback_data']),
    'Expired link did not return a fresh managed confirmation');
$edgeUpdate($managedExpiredUpdate, 200, 'seller');
check($managedMessages === $managedSellerSends(), 'Duplicate Telegram delivery issued another confirmation');
check(!SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Recovery activated the bot before confirmation');
$managedConfirmCallback = $makeUpdate(420001, 'ys:fixture');
$managedConfirmCallback['callback_query']['data'] = $managedRecoveryButton['callback_data'];
$managedForeignCallback = $makeUpdate(420002, 'ys:fixture');
$managedForeignCallback['callback_query']['data'] = $managedRecoveryButton['callback_data'];
$worker = proc_open(['node', __DIR__ . '/managed-seller-worker.mjs'], [0 => ['pipe', 'r']], $workerPipes);
check(is_resource($worker), 'Cannot run the prepared staging Worker fixture');
$callback = $makeUpdate(420001, 'ys:fixture');
$callback['callback_query']['data'] = 'seller:help';
fwrite($workerPipes[0], json_encode(['channels' => ['primary' => ['botToken' => $botKey, 'webhookSecret' => $webhookSecret]]
    + $prepared['workerChannel'],
    'port' => parse_url($base, PHP_URL_PORT), 'key' => bin2hex($gatewayKey),
    'wrongOwner' => $managedForeignCallback, 'owner' => $managedConfirmCallback,
    'ownerProof' => substr($proof(420001, $sellerBotKey), strlen('X-Telegram-Init-Data: ')),
    'cardsKey' => $gatewayPeers['cards-peer']['key'],
    'callback' => $callback, 'proof' => substr($proof(420002, $sellerBotKey), strlen('X-Telegram-Init-Data: '))],
    JSON_THROW_ON_ERROR));
fclose($workerPipes[0]);
check(proc_close($worker) === 0, 'Managed activation through the prepared staging Worker failed');
check(SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Prepared owner binding was not activated');
$edgeUpdate($managedConfirmCallback, 200, 'seller');
check((int) $scalar('SELECT COUNT(*) FROM seller_bot_credential WHERE bot_id=124') === 1,
    'Replaying a managed confirmation duplicated active credentials');
$edgeUpdate($makeUpdate(420001, $newCommand), 200, 'seller');
$edgeUpdate($makeUpdate(420002, '/start manage'), 200, 'seller');
$shopMessages = array_values(array_filter($managedSellerSends(), static fn ($row) => str_contains($row[1]['text'], $setup['title'])));
check(count($shopMessages) === 2, 'Binding should send exactly one owner menu');
$menuItems = static fn ($message) => array_merge(...$message[1]['reply_markup']['inline_keyboard']);
$limitedMenu = $menuItems($shopMessages[0]);
$buyerMenu = $menuItems($shopMessages[1]);
check(count($limitedMenu) === 1
    && str_ends_with($limitedMenu[0]['web_app']['url'] ?? '', 'workspace=owner/products')
    && !isset($limitedMenu[0]['callback_data'])
    && !str_contains(json_encode($limitedMenu, JSON_UNESCAPED_UNICODE), 'ownerBot/')
    && !str_contains(json_encode($limitedMenu, JSON_UNESCAPED_UNICODE), 'plans:list'),
    'Plan-only peer exposed financial controls or inline plan actions');
$buyerCallbacks = array_column($buyerMenu, 'callback_data');
check(array_column($buyerMenu, 'text') === ['🔐 خرید اشتراک','♻️ تمدید اشتراک','حساب','📚 آموزش','سوابق','خانهٔ فروشگاه','ورود به مینی‌اپ']
    && array_slice($buyerCallbacks, 0, 3) === ['ys:c:0','ys:v:0','ys:s:0']
    && count($buyerCallbacks) === 4 && preg_match('/\Av3:[a-f0-9]{32}\z/', $buyerCallbacks[3]) === 1
    && ($buyerMenu[0]['style'] ?? null) === 'success' && ($buyerMenu[1]['style'] ?? null) === 'success'
    && ($buyerMenu[2]['style'] ?? null) === 'success' && ($buyerMenu[3]['style'] ?? null) === 'primary'
    && !str_contains(json_encode($buyerMenu, JSON_UNESCAPED_UNICODE), 'owner/'),
    'An ordinary customer received the wrong sellerBot/chat actions');
$links = array_column($buyerMenu, 'web_app', 'text');
$store = str_ends_with($links['ورود به مینی‌اپ']['url'], '&view=customer')
    ? substr($links['ورود به مینی‌اپ']['url'], 0, -strlen('&view=customer')) : '';
$guide = $links['📚 آموزش']['url'];
$managedAccountLink = $links['حساب']['url'];

$normalizeDynamicMenu = static function (array $menu): array {
    return array_map(static function (array $button): array {
        if (($button['text'] ?? null) === 'خانهٔ فروشگاه'
            && preg_match('/\Av3:[a-f0-9]{32}\z/', (string) ($button['callback_data'] ?? '')) === 1) {
            $button['callback_data'] = 'v3:dynamic';
        }
        return $button;
    }, $menu);
};
$menuCallback = static function (int $actor, string $choice) use ($makeUpdate, $edgeUpdate): void {
    $event = $makeUpdate($actor, 'ys:fixture');
    $event['callback_query']['data'] = $choice;
    $edgeUpdate($event, 200, 'seller', 'cards-peer');
};
$beforeMenus = $managedSellerSends();
$menuCallback(420002, 'seller:owner');
$menuCallback(420002, 'seller:view');
check($managedSellerSends() === $beforeMenus, 'A customer switched to an owner-only menu');
$menuCallback(420001, 'seller:view');
$allMenus = $managedSellerSends();
$previewMenu = $menuItems(end($allMenus));
check(array_pop($previewMenu)['callback_data'] === 'seller:owner'
    && $normalizeDynamicMenu($previewMenu) === $normalizeDynamicMenu($buyerMenu),
    'Owner preview must match the customer keyboard with a way back');
$menuCallback(420001, 'seller:owner');
$allMenus = $managedSellerSends();
$ownerMenu = $menuItems(end($allMenus));
$ownerLinks = array_column($ownerMenu, 'web_app', 'text');
$manage = $ownerLinks['ورود به مدیریت']['url'];
check($store === 'https://store-fixture.invalid/app/seller.php?channel=seller'
    && $manage === "$store&section=transfer&workspace=owner/manage" && $guide === "$store&section=guide&view=customer"
    && $managedAccountLink === "$store&section=account" && $beforeSetupBalance === $balance(),
    'Setup must preserve balance and use the shared platform origin');
$ownerLabels = array_column($ownerMenu, 'text');
check(count($ownerMenu) > 1
    && ($ownerLinks['ورود به مدیریت']['url'] ?? '') === "$store&section=transfer&workspace=owner/manage"
    && str_contains(implode('|', $ownerLabels), 'خرید اشتراک')
    && in_array('بازگشت به مدیریت', $ownerLabels, true)
    && !str_contains(json_encode($ownerMenu, JSON_UNESCAPED_UNICODE), 'owner/agencyFund')
    && !str_contains(json_encode($ownerMenu, JSON_UNESCAPED_UNICODE), 'plans:'),
    'Seller management menu did not keep management and customer actions:' . json_encode($ownerMenu, JSON_UNESCAPED_UNICODE));
echo "Private owner and buyer menus, limited peer, view switch, and forged role selection passed.\n";

$helpSettings = $pdo->query('SELECT keyboardmain, categoryhelp FROM setting LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$setHelp = $pdo->prepare('UPDATE setting SET keyboardmain=?, categoryhelp=?');
$insertGuide = $pdo->prepare("INSERT INTO help (name_os,Media_os,type_Media_os,category,Description_os,app_title,app_link)
    VALUES (?, '', '', ?, ?, ?, ?)");
$title = 'اتصال آزمایشی به برنامه';
$updatedTitle = 'راهنمای به‌روز اتصال';
$insertGuide->execute([$title, 'اندروید', '<b>نسخهٔ جاری برنامه را باز کنید.</b><br>اشتراک را به‌روز کنید.',
    'دریافت برنامه', 'https://guide.fixture.invalid/client']);
$guideId = (int) $pdo->lastInsertId();
$insertGuide->execute(['راهنمای بدون پیوند', 'اندروید', 'پیوند خارج از روش مجاز پنهان می‌شود.', 'پیوند نامعتبر', 'file:///guide']);
$invalidGuide = (int) $pdo->lastInsertId();
$primaryTopic = static function (string $expected) use ($makeUpdate, $edgeUpdate, $guideId, $last): void {
    $callback = $makeUpdate(420001, 'ys:fixture');
    $callback['callback_query']['data'] = 'helpos_' . $guideId;
    $edgeUpdate($callback);
    check(str_contains($last()['text'], $expected), 'Main bot must read the same central guide');
};
try {
    $setHelp->execute(['{"keyboard":[[{"text":"text_help"}]]}', '1']);
    $primaryTopic('نسخهٔ جاری برنامه را باز کنید.');
    $exchange(['manage' => $manage, 'store' => $store, 'guide' => $guide, 'guideTitle' => $title,
        'managedAccount' => $managedAccountLink,
        'welcome' => strtok($shopMessages[1][1]['text'], "\n"),
        'owner' => substr($proof(420001, $sellerBotKey), strlen('X-Telegram-Init-Data: ')),
        'customer' => substr($proof(420002, $sellerBotKey), strlen('X-Telegram-Init-Data: '))], 'guide-opened');
    $pdo->prepare('UPDATE help SET name_os=?, Description_os=? WHERE id=?')
        ->execute([$updatedTitle, 'راهنمای تازهٔ پنل اصلی رسید.', $guideId]);
    $primaryTopic('راهنمای تازهٔ پنل اصلی رسید.');
    $exchange(['guideTitle' => $updatedTitle], 'guide-updated');
    $setHelp->execute(['{"keyboard":[]}', '1']);
    $exchange([], 'shop-ready');
} finally {
    $setHelp->execute([$helpSettings['keyboardmain'], $helpSettings['categoryhelp']]);
    $pdo->prepare('DELETE FROM help WHERE id IN (?, ?)')->execute([$guideId, $invalidGuide]);
}
echo "Managed reservation prepared via Bot API, confirmed by its owner, and opened in the Mini App.\n";
echo "Mobile seller setup and guide passed: three fields, shared brand and welcome, central topic edits, disabled state, and RTL.\n";
