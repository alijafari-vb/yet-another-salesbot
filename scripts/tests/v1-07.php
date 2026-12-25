<?php
declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannelStore;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Telegram\Gateway\AgentNotices;
use Faoxima\Telegram\Gateway\Notices;
use Faoxima\Telegram\Gateway\Protocol;
use Faoxima\Telegram\Gateway\Routes;
use Faoxima\Telegram\Runtime\AgentShop;
use Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks;
use Faoxima\Telegram\Runtime\SellerBot;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Telegram\Runtime\SellerChatMenu;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
function checkV107(bool $ok, string $message): void { if (!$ok) throw new RuntimeException($message); }
function startV107(string $router, array $env): array {
    $log = tempnam(sys_get_temp_dir(), 'v107-http-');
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:0', '-t', dirname(__DIR__, 2), $router],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2), $env);
    $deadline = microtime(true) + 10; $output = '';
    while (microtime(true) < $deadline) {
        $output = (string) @file_get_contents($log);
        if (preg_match('~http://127\.0\.0\.1:[0-9]+~', $output, $match)) { return [$process, $match[0], $log]; }
        usleep(50000);
    }
    proc_terminate($process); @unlink($log); throw new RuntimeException('Fixture server did not start.');
}
function callV107(string $url, string $body, array $headers = []): array {
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 15, CURLOPT_NOPROXY => '127.0.0.1,localhost',
        CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers)]);
    $raw = curl_exec($curl); $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE); unset($curl);
    return [$status, json_decode((string) $raw, true), (string) $raw];
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an isolated fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$schema = [CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), SellerBot::schema(), SellerBotRegistry::schema(),
    SellerBotRegistry::credentialSchema(), AgentShop::schema(), AgentShop::supportSchema(),
    NativeWorkspaceCallbacks::schema(), CheckoutChannelStore::schema(), \Faoxima\Orders\Checkout\SellerPlans::schema()];
foreach ($schema as $ddl) $db->exec($ddl);
$db->exec('CREATE TABLE user (id BIGINT UNSIGNED PRIMARY KEY, agent VARCHAR(5), expire BIGINT NULL, User_Status VARCHAR(20), Balance BIGINT UNSIGNED NOT NULL DEFAULT 0)');
$db->exec("INSERT INTO user (id,agent,expire,User_Status,Balance) VALUES (420001,'n2',NULL,'Active',500000),(420002,'n2',NULL,'Active',500000)");

$shopToken = '201:' . str_repeat('a', 32);
$shopSecret = str_repeat('b', 64);
$channel = [
    'sellerId' => 22, 'botToken' => $shopToken, 'webhookSecret' => $shopSecret,
    'registrationOwner' => 420001, 'identityApp' => 'ShopFixtureBot', 'agentSetup' => true,
    'brand' => ['name' => 'فروشگاه آزمایش', 'mark' => 'آ', 'accent' => '#155e75'],
    'offers' => ['standard' => ['target' => 'standard', 'label' => 'اشتراک ۳۰ روزه', 'finalPrice' => 45000, 'wholesalePrice' => 30000]],
];
$config = json_encode(['shop' => $channel], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$channels = CheckoutChannels::parse($config);
checkV107(CheckoutChannels::directSupport($channels['shop']) && !empty($channels['shop']['manualCardOnly']),
    'Fixture seller channel was not active manual-card direct support.');
$db->prepare("INSERT INTO seller_bot_registry (bot_id,tenant_id,channel,owner_id,requested_by,confirmed_at,profile_confirmed)
    VALUES (201,22,'shop',420001,'fixture',UTC_TIMESTAMP(),1)")->execute();
$db->prepare('INSERT INTO seller_bot_credential (bot_id,token_hash,webhook_hash,activated_at)
    VALUES (201,UNHEX(?),UNHEX(?),UTC_TIMESTAMP())')->execute([hash('sha256', $shopToken), hash('sha256', $shopSecret)]);
SellerTransfer::register($db, 22, 'tg/420001', '4111111111111111', 'نام آزمایشی');
$draft = CheckoutDrafts::open($db, 22, '420002', 'bot:201:1', CheckoutChannels::PURCHASE_KEY . 'standard',
    45000, time(), ['driver' => 'rebecca'], null, null, 0);
checkV107(is_array($draft), 'Draft setup failed');
$invoice = CheckoutInvoices::issue($db, 22, '420002', (int) $draft['id'], time(), null, true, true);
checkV107(is_array($invoice) && preg_match('/\A[a-f0-9]{32}\z/', $invoice['invoice_id']),
    'Invoice setup failed: ' . json_encode($invoice));
$invoiceId = $invoice['invoice_id'];

$photoBytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nWQAAAAASUVORK5CYII=');
$tgState = sys_get_temp_dir() . '/v107-tg-' . bin2hex(random_bytes(6)) . '.json';
file_put_contents($tgState, '{}');
$tgEnv = ['YASB_V107_TG_STATE' => $tgState,
    'YASB_V107_TG_TOKENS' => json_encode([$shopToken => ['id' => 201, 'username' => 'ShopFixtureBot']], JSON_THROW_ON_ERROR),
    'YASB_V107_PHOTO' => base64_encode($photoBytes)];
$env = array_replace(getenv(), $tgEnv, [
    'FAOXIMA_TEST_DSN' => getenv('FAOXIMA_TEST_DSN'),
    'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER'),
    'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD'),
    'FAOXIMA_PRIMARY_CHECKOUT_CHANNEL' => 'primary',
    'FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => $config,
    'FAOXIMA_SELLER_MINIAPP_URL' => 'https://store-fixture.invalid/app/seller.php',
    'FAOXIMA_SELLER_BOT_RELAY_ALIAS' => '',
    'NO_PROXY' => '127.0.0.1,localhost', 'no_proxy' => '127.0.0.1,localhost',
]);
[$tgProcess, $tgOrigin] = startV107(dirname(__DIR__, 2) . '/scripts/tests/fixtures/v1-07-telegram.php', $env);
$env['FAOXIMA_SELLER_BOT_FIXTURE_API'] = $tgOrigin;
putenv('FAOXIMA_SELLER_BOT_FIXTURE_API=' . $tgOrigin);
[$routerProcess, $origin, $routerLog] = startV107(dirname(__DIR__, 2) . '/scripts/tests/fixtures/v1-02-router.php', $env);
$update = static fn (int $updateId, int $sender, $message) => json_encode(['update_id' => $updateId,
    'message' => ['message_id' => 700 + $updateId, 'date' => time(), 'from' => ['id' => $sender, 'is_bot' => false],
        'chat' => ['id' => $sender, 'type' => 'private']] + $message], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$tgCalls = static fn () => json_decode((string) file_get_contents($tgState), true)['calls'] ?? [];
try {
    // Menu copy: complete customer actions, no legacy shortcut or dead campaign settings.
    [$status, , $raw] = callV107($origin . '/api/seller-bot.php?channel=shop', $update(1, 420002, ['text' => '/start']),
        ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    checkV107($status === 200, 'Customer /start failed: ' . $status . ' ' . $raw . ' TG=' . file_get_contents($tgState));
    $sends = array_values(array_filter($tgCalls(), static fn ($c) => $c['method'] === 'sendMessage'));
    $menuJson = json_encode($sends[0]['fields']['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE);
    checkV107(str_contains($menuJson, 'ys:c:0') && str_contains($menuJson, 'ys:v:0') && str_contains($menuJson, 'ys:s:0')
        && !str_contains($menuJson, 'ys:t:') && !str_contains($menuJson, 'section=campaigns')
        && !str_contains($menuJson, 'legacy=1') && !str_contains($menuJson, 'admin'),
        'Customer menu exposed dead/legacy actions: ' . $menuJson);
    [$status] = callV107($origin . '/api/seller-bot.php?channel=shop', $update(2, 420001, ['text' => '/start manage']),
        ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    checkV107($status === 200, 'Owner /start manage failed');
    $ownerSends = array_values(array_filter($tgCalls(), static fn ($c) => $c['method'] === 'sendMessage'));
    $ownerJson = json_encode(end($ownerSends)['fields']['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE);
    $ownerFlat = array_merge(...(end($ownerSends)['fields']['reply_markup']['inline_keyboard'] ?? []));
    $ownerUrls = array_column(array_filter($ownerFlat, static fn ($b) => isset($b['web_app']['url'])), 'web_app', 'text');
    $ownerCallbacks = array_column(array_filter($ownerFlat, static fn ($b) => isset($b['callback_data'])), 'callback_data');
    checkV107(!str_contains($ownerJson, 'legacy=1') && !str_contains($ownerJson, 'دریافت ادمین')
        && !str_contains($ownerJson, 'ownerBot/') && !str_contains($ownerJson, 'plans:list')
        && str_contains($ownerJson, 'v3:')
        && ($ownerUrls['ورود به مدیریت']['url'] ?? '') === 'https://store-fixture.invalid/app/seller.php?channel=shop&section=transfer&workspace=owner/manage'
        && in_array('ys:c:0', $ownerCallbacks, true) && in_array('ys:v:0', $ownerCallbacks, true)
        && in_array('ys:s:0', $ownerCallbacks, true) && in_array('seller:owner', $ownerCallbacks, true)
        && !str_contains($ownerJson, 'section=campaigns'),
        'Owner menu lost management or customer actions: ' . $ownerJson);

    // Owner settings commands and plan callbacks never mutate state in the seller bot; they point to the web app.
    $latestSend = static function () use ($tgCalls): array {
        $sendsNow = array_values(array_filter($tgCalls(), static fn ($c) => $c['method'] === 'sendMessage'));
        return end($sendsNow)['fields'] ?? [];
    };
    $cardBefore = $db->query('SELECT destination,registered_at FROM checkout_transfer_card WHERE tenant_id=22')->fetchAll(PDO::FETCH_COLUMN);
    [$status] = callV107($origin . '/api/seller-bot.php?channel=shop', $update(20, 420001,
        ['text' => '/setcard 4222222222222222 نام دیگر']), ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    $cardMessage = $latestSend();
    $webUrl = static fn (array $message): string => (string) ($message['reply_markup']['inline_keyboard'][0][0]['web_app']['url'] ?? '');
    checkV107($status === 200 && str_ends_with($webUrl($cardMessage), 'workspace=owner/settings')
        && !str_contains(json_encode($cardMessage, JSON_UNESCAPED_UNICODE), '4222')
        && $db->query('SELECT destination,registered_at FROM checkout_transfer_card WHERE tenant_id=22')->fetchAll(PDO::FETCH_COLUMN) === $cardBefore,
        'Seller bot /setcard still mutated a card or did not point to the web app.');
    [$status] = callV107($origin . '/api/seller-bot.php?channel=shop', $update(21, 420001,
        ['text' => '/setsupport EvilFixture']), ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    $supportMessage = $latestSend();
    checkV107($status === 200 && str_ends_with($webUrl($supportMessage), 'workspace=owner/settings')
        && (int) $db->query('SELECT COUNT(*) FROM seller_bot_support')->fetchColumn() === 0,
        'Seller bot /setsupport still mutated support or did not point to the web app.');
    $plansBefore = $db->query('SELECT COUNT(*) FROM seller_plan_catalog')->fetchColumn();
    [$status] = callV107($origin . '/api/seller-bot.php?channel=shop', $update(22, 420001,
        ['text' => '/plans']), ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    $plansMessage = $latestSend();
    $planCallback = json_encode(['update_id' => 23, 'callback_query' => ['id' => '923', 'chat_instance' => 'fixture',
        'from' => ['id' => 420001, 'is_bot' => false], 'data' => 'plans:list:0',
        'message' => ['message_id' => 723, 'date' => time(), 'chat' => ['id' => 420001, 'type' => 'private'],
            'from' => ['id' => 201, 'is_bot' => true], 'text' => 'قدیمی']]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    [$cbStatus] = callV107($origin . '/api/seller-bot.php?channel=shop', $planCallback,
        ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    $callbackMessage = $latestSend();
    checkV107($status === 200 && $cbStatus === 200
        && str_ends_with($webUrl($plansMessage), 'workspace=owner/products')
        && str_ends_with($webUrl($callbackMessage), 'workspace=owner/products')
        && !str_contains(json_encode($plansMessage, JSON_UNESCAPED_UNICODE), 'plans:list')
        && !str_contains(json_encode($callbackMessage, JSON_UNESCAPED_UNICODE), 'plans:list')
        && $db->query('SELECT COUNT(*) FROM seller_plan_catalog')->fetchColumn() == $plansBefore,
        'Seller bot /plans or plan callbacks still mutated plans or lacked the web link.');

    // Direct chat photo receipt on a non-"seller" active channel: one download, one stored photo, one acknowledgement.
    $replyText = "فاکتور $invoiceId\nمبلغ 45,000 تومان\nکارت‌به‌کارت (تأیید دستی)\nعکس رسید را در پاسخ به همین پیام بفرستید.";
    $photoUpdate = $update(3, 420002, [
        'photo' => [
            ['file_id' => 'small', 'width' => 320, 'height' => 240, 'file_size' => 100],
            ['file_id' => 'receipt-photo', 'width' => 640, 'height' => 480, 'file_size' => strlen($photoBytes)],
        ],
        'reply_to_message' => ['message_id' => 703, 'date' => time(),
            'from' => ['id' => 201, 'is_bot' => true, 'username' => 'ShopFixtureBot'],
            'chat' => ['id' => 420002, 'type' => 'private'], 'text' => $replyText],
        'caption' => 'رسید آزمایشی',
    ]);
    [$status] = callV107($origin . '/api/seller-bot.php?channel=shop', $photoUpdate,
        ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    checkV107($status === 200, 'Direct photo receipt returned HTTP ' . $status);
    $calls = $tgCalls();
    checkV107(count(array_filter($calls, static fn ($c) => $c['method'] === 'getFile')) === 1,
        'Direct photo receipt did not download exactly one photo.');
    $sentPhotoAck = array_values(array_filter($calls, static fn ($c) => $c['method'] === 'sendMessage'
        && ($c['fields']['text'] ?? '') === 'رسید ثبت شد و در انتظار بررسی نماینده است. دوباره واریز نکنید.'));
    checkV107(count($sentPhotoAck) === 1, 'Direct photo receipt acknowledgement was not sent once.');
    $receipt = $db->prepare('SELECT LOWER(HEX(receipt_id)) AS receipt,state,photo,photo_hash
        FROM checkout_card_receipt WHERE tenant_id=22 AND invoice_id=UNHEX(?)');
    $receipt->execute([$invoiceId]);
    $stored = $receipt->fetch(PDO::FETCH_ASSOC);
    checkV107(is_array($stored) && $stored['state'] === 'pending' && $stored['photo'] === $photoBytes
        && $stored['photo_hash'] === hash('sha256', $photoBytes, true),
        'Direct chat photo was not stored byte-for-byte on the active channel invoice.');
    $callsBeforeReplay = count($calls);
    [$status] = callV107($origin . '/api/seller-bot.php?channel=shop', $photoUpdate,
        ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    checkV107($status === 200 && count($tgCalls()) === $callsBeforeReplay,
        'Replayed photo update downloaded or acknowledged twice.');
    $seen = (int) $db->query("SELECT COUNT(*) FROM seller_bot_updates WHERE bot_id=201 AND update_id=3")->fetchColumn();
    checkV107($seen === 1, 'Photo receipt update was not recorded once.');
    checkV107((int) $db->query("SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22")->fetchColumn() === 0,
        'Photo receipt alone recorded a payment.');

    // Policy closes manual card for this shop: the complete menu keeps services/orders but stops offering buy.
    $db->prepare("INSERT INTO checkout_local_policy (tenant_id,revision,card_mode,actor,request_id,proof,changed_at)
        VALUES (22,1,'off','fixture',UNHEX(?),UNHEX(?),UTC_TIMESTAMP(6))")
        ->execute([bin2hex(random_bytes(16)), hash('sha256', 'fixture-policy-off')]);
    [$status] = callV107($origin . '/api/seller-bot.php?channel=shop', $update(4, 420002, ['text' => '/start']),
        ['X-Telegram-Bot-Api-Secret-Token: ' . $shopSecret]);
    checkV107($status === 200, 'Policy-closed menu request failed');
    $policySends = array_values(array_filter($tgCalls(), static fn ($c) => $c['method'] === 'sendMessage'));
    $policyJson = json_encode(end($policySends)['fields']['reply_markup'] ?? [], JSON_UNESCAPED_UNICODE);
    checkV107(!str_contains($policyJson, 'ys:c:0') && str_contains($policyJson, 'ys:v:0')
        && str_contains($policyJson, 'ys:s:0') && str_contains($policyJson, 'section=account'),
        'Policy-closed customer menu did not reflect effective store policy: ' . $policyJson);

    echo "V1.07 seller bot passed: policy-based customer menu, web-only owner management/settings, no ticket or dead legacy actions, and direct idempotent chat photo receipts on an active non-seller channel.\n";
} finally {
    proc_terminate($routerProcess); proc_close($routerProcess); if (getenv('V107_DEBUG')) echo file_get_contents($routerLog); @unlink($routerLog);
    proc_terminate($tgProcess); proc_close($tgProcess);
    @unlink($tgState);
}
