<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\SellerCredit;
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
foreach (['primary', 'seller'] as $entry) {
    foreach (['contact' => ['user_id' => 420001], 'photo' => [['file_id' => 'fixture']]] as $kind => $media) {
        $unsupported = $makeUpdate(420001, '/start');
        $unsupported['message'][$kind] = $media;
        $edgeUpdate($unsupported, 403, $entry);
    }
}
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
$agentApi($setup, 409);
$shopList = $agentWeb($list);
check($shopList['shop']['manage'] === 'https://t.me/FixtureAgentBot?start=manage'
    && $shopList === $agentApi($list) && $balance() === -40000
    && (int) $scalar('SELECT COUNT(*) FROM seller_bot_credential WHERE bot_id=124') === 1, 'Shop activation or replay');
$shopBrand = $request('/api/checkout-draft.php?channel=seller&view=brand', 200, null, [$proof(420001, $sellerBotKey)])['obj'];
check($shopBrand['name'] === $setup['title'] && $shopBrand['logo'] === str_repeat('/', 1536), 'Mini App brand');

// Exercise a second assignment without adding any ingress permission.
$second = ['sellerId' => 24, 'registrationOwner' => 420002, 'identityApp' => 'SecondFixtureBot',
    'botToken' => '125:' . bin2hex(random_bytes(24)), 'webhookSecret' => bin2hex(random_bytes(32))] + $channels['seller'];
unset($second["supportKey"], $second["reportKey"], $second["forappAccount"], $second["forappKey"]);
$bothShops = \Faoxima\Orders\Checkout\CheckoutChannels::parse(json_encode($channels + ['second' => $second], JSON_THROW_ON_ERROR));
$otherShop = static fn ($params) => \Faoxima\Payments\Fulfillment\Store::tx($pdo, static fn () =>
    \Faoxima\Telegram\Runtime\AgentShop::setup($pdo, '420002', $bothShops, $params));
check($otherShop($list)['state'] === 'ready', 'Unexpected state for independent assignment');
try {
    $otherShop($setup);
    throw new RuntimeException('First shop proof accepted for second assignment');
} catch (DomainException) {
}
$otherLink = $otherShop(['proof' => hash('sha256', $second['botToken']), 'title' => 'فروشگاه دوم'] + $setup);
check(str_starts_with($otherLink['url'], 'https://t.me/SecondFixtureBot?start=bind_')
    && !SellerBotRegistry::confirm($pdo, 'seller', $bothShops['seller'], 420001, substr($otherLink['url'], -32))
    && $agentWeb($list) === $shopList, 'Cross-shop profile or confirmation');
echo "Optional shop setup passed: profile, role, owner, expiry, replay and assignment isolation.\n";

$contactApi = static fn ($value, $expected = 200, $actor = 420001) =>
    $request('/api/checkout-draft.php?channel=seller&support=direct', $expected, ['username' => $value],
        [$proof($actor, $sellerBotKey)])['obj'] ?? [];
$customerBrand = static fn () =>
    $request('/api/checkout-draft.php?channel=seller&view=brand', 200, null, [$proof(420002, $sellerBotKey)])['obj'];
$contactApi('OtherFixture', 403, 420002);
foreach (['@bad', 'https://t.me/other', '@share', 'a_b?start=test', '@@double'] as $bad) $contactApi($bad, 409);
check($customerBrand()['directSupport'] === '', 'Invalid or non-owner update');
check($contactApi('@HelpFixture')['username'] === 'HelpFixture', 'Save direct contact');
$edgeUpdate($makeUpdate(420002, '/setsupport AnotherFixture'), 200, 'seller');
$edgeUpdate($makeUpdate(420002, '/support'), 200, 'seller');
$contactRows = file("$lab/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES);
$contactMenu = json_decode(end($contactRows), true, 16, JSON_THROW_ON_ERROR)[1]['reply_markup']['inline_keyboard'];
$contactButtons = array_merge(...$contactMenu);
check(in_array('https://t.me/HelpFixture', array_column($contactButtons, 'url'), true)
    && !str_contains(json_encode($contactMenu), 'ys:t:') && !str_contains(json_encode($contactMenu), 'section=tickets'),
    'Direct customer support menu');
$request('/api/checkout-draft.php?channel=seller&tickets=customer', 404, null, [$proof(420002, $sellerBotKey)]);
$oldTicket = bin2hex(random_bytes(16));
$pdo->prepare("INSERT INTO storefront_ticket (tenant_id,id,customer_id,subject,closed) VALUES (22,?,'420002','archive',1)")
    ->execute([$oldTicket]);
$oldPath = '/api/checkout-draft.php?channel=seller&tickets=customer&ticketId=' . $oldTicket;
$request($oldPath, 200, null, [$proof(420002, $sellerBotKey)]);
$request($oldPath, 404, null, [$proof(420001, $sellerBotKey)]);
$request($oldPath, 404, ['message' => 'closed'], [$proof(420002, $sellerBotKey)]);
$request('/api/checkout-draft.php?channel=seller&tickets=customer', 404, ['subject' => 'new'], [$proof(420002, $sellerBotKey)]);
$helpUpdate = $makeUpdate(420001, 'ys:fixture');
$helpUpdate['callback_query']['data'] = 'seller:help';
$edgeUpdate($helpUpdate, 200, 'seller');
$helpRows = file("$lab/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES);
check(str_contains(json_decode(end($helpRows), true)[1]['text'], '/setsupport'), 'Missing support setup help');
$edgeUpdate($makeUpdate(420001, '/setsupport @UpdatedFixture'), 200, 'seller');
check($customerBrand()['directSupport'] === 'UpdatedFixture', 'Bot contact not reflected in Mini App');
// Card and amount are copied separately on the buyer's private invoice.
SellerCredit::configure($pdo, 22, 1000000, false);
$runSellerWorker = static function (?string $order, string $invoiceText = '') use ($proof, $base, $gatewayPeers, $sellerBotKey, $botKey): void {
    $worker = proc_open(['node', __DIR__ . '/agent-support-worker.mjs'], [0 => ['pipe', 'r']], $workerPipes);
    check(is_resource($worker), 'Cannot start staging Worker fixture');
    $init = static fn ($actor, $key) => substr($proof($actor, $key), strlen('X-Telegram-Init-Data: '));
    fwrite($workerPipes[0], json_encode([
        'invoice' => $order, 'invoiceText' => $invoiceText, 'cardsKey' => $gatewayPeers['cards-peer']['key'],
        'port' => parse_url($base, PHP_URL_PORT),
        'key' => $gatewayPeers['stage-peer']['key'], 'limitedKey' => $gatewayPeers['limited-peer']['key'],
        'owner' => $init(420001, $sellerBotKey), 'customer' => $init(420002, $sellerBotKey),
        'wrongBot' => $init(420001, $botKey),
    ], JSON_THROW_ON_ERROR));
    fclose($workerPipes[0]);
    check(proc_close($worker) === 0, 'Staging Worker seller contract');
};
$shopReply = static function (string $command) use ($lab, $makeUpdate, $edgeUpdate): array {
    $log = "$lab/telegram/calls.jsonl";
    $before = count(file($log, FILE_IGNORE_NEW_LINES));
    $edgeUpdate($makeUpdate(420002, $command), 200, 'seller', 'cards-peer');
    // Button taps also produce a trailing answerCallbackQuery, which contains no menu.
    $messages = [];
    foreach (array_slice(file($log, FILE_IGNORE_NEW_LINES), $before) as $line) {
        [$method, $payload] = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        if ($method === 'seller:sendmessage' && $payload['chat_id'] === 420002) $messages[] = $payload;
    }
    check(count($messages) === 1, 'Expected exactly one new customer message');
    return $messages[0];
};
$go = static fn ($reply, $key) => $button(['reply_markup' => json_encode($reply['reply_markup'], JSON_THROW_ON_ERROR)], $key);
$quoteReply = $shopReply($go($shopReply('/shop'), 'q'));
$issueButton = $go($quoteReply, 'p');
$buyerProof = [$proof(420002, $sellerBotKey)];
$sellerApi = '/api/checkout-draft.php?channel=seller';
$resume = static fn (int $status) =>
    $request($sellerApi, $status, ['draftId' => substr($issueButton, strlen('ys:p:'))], $buyerProof)['obj'] ?? [];
$assertBlocked = static function (string $why, int $status = 409) use ($resume, $shopReply, $issueButton, $scalar): void {
    $resume($status);
    $reply = $shopReply($issueButton);
    check(!str_contains(json_encode($reply), '4111111111111111')
        && !str_contains($reply['text'], 'در انتظار پرداخت')
        && !(int) $scalar('SELECT COUNT(*) FROM checkout_seller_invoice i JOIN checkout_draft d ON d.id=i.draft_id WHERE d.tenant_id=22')
        && !(int) $scalar('SELECT COUNT(*) FROM checkout_seller_credit_hold WHERE tenant_id=22')
        && !(int) $scalar('SELECT reserved_toman FROM checkout_seller_credit WHERE tenant_id=22')
        && !(int) $scalar('SELECT COUNT(*) FROM checkout_gateway_notice WHERE tenant_id=22'),
        "Unsafe seller checkout: $why");
};
$pdo->prepare("INSERT INTO marzban_panel (code_panel,type,status,url_panel,username_panel,
    version_panel,conecton,api_key,on_hold_test) VALUES ('beta','rebecca','active',?,'beta','0','offconecton','fixture-beta','0')")->execute([$provider]);
$assertBlocked('missing card');
$edgeUpdate($makeUpdate(420001, '/setcard 4111111111111111 نام دیگر'), 403, 'seller');
$pdo->exec("UPDATE user SET expire='1' WHERE id=420001");
$request($sellerApi . '&card=register', 409, ['card' => '4111111111111111', 'holder' => 'نام آزمایشی'],
    [$proof(420001, $sellerBotKey)]);
$edgeUpdate($makeUpdate(420001, '/setcard 4111111111111111 نام آزمایشی'), 200, 'seller', 'cards-peer');
check(!(int) $scalar('SELECT COUNT(*) FROM checkout_transfer_card WHERE tenant_id=22')
    && !(int) $scalar('SELECT COUNT(*) FROM checkout_transfer_holder WHERE tenant_id=22'),
    'An expired agent registered a payment destination');
$pdo->exec("UPDATE user SET expire=NULL WHERE id=420001");
$runSellerWorker(null);
// Simulate a destination registered before the holder table existed, then complete it from chat.
$pdo->exec('DELETE FROM checkout_transfer_holder WHERE tenant_id=22');
$assertBlocked('legacy card without holder');
$edgeUpdate($makeUpdate(420001, '/setcard 4111111111111111 نام آزمایشی'), 200, 'seller', 'cards-peer');
$cardRows = file("$lab/telegram/calls.jsonl", FILE_IGNORE_NEW_LINES);
check(str_contains(json_decode(end($cardRows), true)[1]['text'], '1111 ثبت شد'), 'Same holder from the bot');
$edgeUpdate($makeUpdate(420001, '/setcard 4111111111111111 نام دیگر'), 200, 'seller', 'cards-peer');

$pdo->exec("UPDATE marzban_panel SET code_panel='absent' WHERE code_panel='beta'");
$assertBlocked('missing panel');
$pdo->exec("UPDATE marzban_panel SET code_panel='beta',status='inactive' WHERE code_panel='absent'");
$assertBlocked('inactive panel');
$pdo->exec("UPDATE marzban_panel SET status='active',api_key='fixture-alpha' WHERE code_panel='beta'");
$assertBlocked('shared panel credential');
$pdo->exec("UPDATE marzban_panel SET api_key='fixture-global' WHERE code_panel='beta'");
$assertBlocked('wrong remote seller identity');
$pdo->exec("UPDATE marzban_panel SET api_key='fixture-beta' WHERE code_panel='beta'");
SellerCredit::configure($pdo, 22, 53999, false);
$assertBlocked('one toman short', 503);
SellerCredit::configure($pdo, 22, 54000, true);
$assertBlocked('suspended credit', 503);
SellerCredit::configure($pdo, 22, 54000, false);
$orderReply = $shopReply($issueButton);
$orderButtons = array_merge(...$orderReply['reply_markup']['inline_keyboard']);
check(array_column($orderButtons, 'copy_text') === [['text' => '4111111111111111'], ['text' => '89000'], ['text' => $invoice($orderReply)]]
    && str_contains($orderReply['text'], 'به نام نام آزمایشی')
    && array_column($orderButtons, 'url') === ['https://t.me/UpdatedFixture'], 'Order contact or copy payload');
$contactApi('');
check($customerBrand()['directSupport'] === '' && isset($bothShops['primary']['supportKey'])
    && !\Faoxima\Orders\Checkout\CheckoutChannels::directSupport($bothShops['primary']), 'Removal or primary support policy');
echo "Direct support passed: owner control, bot and Mini App parity, legacy ticket separation.\n";

$workerInvoice = $invoice($orderReply);
$refresh = static fn () => $request($sellerApi . '&invoiceId=' . $workerInvoice, 200, null, $buyerProof)['obj'];
check($resume(200)['invoiceId'] === $workerInvoice
    && (int) $scalar("SELECT COUNT(*) FROM checkout_seller_credit_hold WHERE tenant_id=22 AND state='reserved'") === 1
    && (int) $scalar('SELECT reserved_toman FROM checkout_seller_credit WHERE tenant_id=22') === 54000
    && (int) $scalar('SELECT COUNT(*) FROM checkout_gateway_notice WHERE tenant_id=22') === 1,
    'The last available credit must cover exactly one invoice across both channels');
$details = $refresh();
$designBrowser = static function (string $mode) use ($base, $buyerProof, $workerInvoice): void {
    $browser = proc_open(['node', __DIR__ . '/design-store.cjs'], [0 => ['pipe', 'r']], $pipes);
    check(is_resource($browser), 'Cannot start Design browser');
    fwrite($pipes[0], json_encode([$base, substr($buyerProof[0], strlen('X-Telegram-Init-Data: ')), $workerInvoice, $mode]));
    fclose($pipes[0]);
    check(proc_close($browser) === 0, 'Design browser failed in ' . $mode);
};
$designBrowser('payable');
check($details['transferAmountToman'] === '89000' && $details['transferHolder'] === 'نام آزمایشی' && $details['transferCard'] === '4111111111111111', 'Card and holder mismatch');
check(str_contains($orderReply['text'], 'در پاسخ به همین پیام'), 'Missing reply instruction');
$pdo->exec("UPDATE marzban_panel SET status='inactive' WHERE code_panel='beta'");
foreach ([$refresh(), $resume(200)] as $hidden) {
    check(($hidden['paymentBlocked'] ?? false) === true && !isset($hidden['transferCard']) && !isset($hidden['transferAmountToman'])
        && !str_contains(json_encode($hidden), '4111111111111111'), 'A blocked order exposed payment instructions');
}
$paused = $shopReply('ys:o:' . $workerInvoice);
check(!str_contains(json_encode($paused), '4111111111111111')
    && !in_array(['text' => '89000'], array_column(array_merge(...$paused['reply_markup']['inline_keyboard']), 'copy_text'), true), 'Payment still offered in chat');
$mobile = proc_open(['node', __DIR__ . '/seller-readiness.cjs'], [0 => ['pipe', 'r']], $mobilePipes);
check(is_resource($mobile), 'Cannot start checkout browser');
fwrite($mobilePipes[0], json_encode([$base, substr($buyerProof[0], strlen('X-Telegram-Init-Data: ')), $workerInvoice]));
fclose($mobilePipes[0]);
check(proc_close($mobile) === 0, 'Blocked payment display in Mini App');
$designBrowser('blocked');
// The buyer may already have paid before the outage. Keep the receipt channel open.
$photo = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nWQAAAAASUVORK5CYII=';
$request($sellerApi . '&card=upload', 200, ['invoice' => $workerInvoice, 'photo' => $photo], $buyerProof);
check($refresh()['receiptState'] === 'pending', 'Receipt unavailable during panel outage');
$pdo->exec("UPDATE marzban_panel SET status='active' WHERE code_panel='beta'");
$ownerProof = [$proof(420001, $sellerBotKey)];
$receipt = $request($sellerApi . '&card=inbox', 200, [], $ownerProof)['obj']['items'][0];
check($receipt['invoice'] === $workerInvoice, 'Receipt landed on another order');
$request($sellerApi . '&card=reject', 200, ['receipt' => $receipt['receipt']], $ownerProof);
echo "Seller readiness passed: destination, panel, exact credit, chat and Mini App replay, outage receipt.\n";
$runSellerWorker($workerInvoice, $orderReply['text']);
check($customerBrand()['directSupport'] === '', 'Staging Worker support contract');
check(\Faoxima\Orders\Checkout\CheckoutInvoices::find($pdo, 22, '420002', $workerInvoice)['state'] === 'ready_for_delivery',
    'Only manual receipt approval should queue delivery');
echo "Staging Worker and PHP support settings passed.\n";
echo "Staging Worker receipt upload, rejection, replacement and manual approval passed.\n";

// The same checks must work for renewal of a verified account, without provisioning a second one.
check((int) $scalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22') === 1,
    'Issued invoices or repeated receipt actions recorded extra payments');
[$delivered] = cli('scripts/checkout-delivery.php', '22', $workerInvoice);
check($delivered === 0, 'Seller delivery after panel recovery');
SellerCredit::configure($pdo, 22, 82000, false);
$renewButton = $go($shopReply($go($shopReply('ys:o:' . $workerInvoice), 'r')), 'p');
$renewDraft = ['draftId' => substr($renewButton, strlen('ys:p:'))];
$pdo->exec("UPDATE marzban_panel SET api_key='fixture-global' WHERE code_panel='beta'");
$request($sellerApi, 409, $renewDraft, $buyerProof);
check((int) $scalar('SELECT COUNT(*) FROM checkout_seller_credit_hold WHERE tenant_id=22') === 1,
    'Renewal charged against a different panel principal');
$pdo->exec("UPDATE marzban_panel SET api_key='fixture-beta' WHERE code_panel='beta'");
$renewInvoice = $invoice($shopReply($renewButton));
$renewDetails = $request($sellerApi, 200, $renewDraft, $buyerProof)['obj'];
check($renewDetails['invoiceId'] === $renewInvoice && $renewDetails['renewalOf'] === $workerInvoice
    && $renewDetails['transferAmountToman'] === '45000'
    && (int) $scalar('SELECT reserved_toman FROM checkout_seller_credit WHERE tenant_id=22') === 28000,
    'Renewal must recheck the account and reserve only its own wholesale cost');
echo "Seller renewal readiness passed: verified account, panel identity, one renewal hold.\n";
require __DIR__ . '/agent-plans.php';
require __DIR__ . '/agent-destination.php';
SellerCredit::configure($pdo, 22, 1000000, false);
$designBrowser('purchase');
