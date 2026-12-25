<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Telegram\Runtime\NativeWorkspaceCallbacks;
use Faoxima\Telegram\Runtime\SellerChatMenu;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function checkV101(bool $valid, string $message): void
{
    if (!$valid) throw new RuntimeException($message);
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
checkV101($db->query('SHOW TABLES')->fetchColumn() === false, 'Expected an empty test database');
$db->exec('CREATE TABLE setting (id INT PRIMARY KEY, keyboardmain TEXT, keyboard_styles_all TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$db->exec('CREATE TABLE textbot (id_text VARCHAR(600) PRIMARY KEY, text TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
$db->exec(NativeWorkspaceCallbacks::schema());

$token = static fn (string $prefix): string => $prefix . ':' . bin2hex(random_bytes(24));
$key = static fn (): string => bin2hex(random_bytes(32));
$brand = static fn (string $name): array => ['name' => $name, 'mark' => 'آ', 'accent' => '#155e75'];
$offers = ['standard' => ['target' => 'standard', 'label' => 'اشتراک ۳۰ روزه', 'finalPrice' => 89000]];
$base = [
    'sellerId' => 21, 'botToken' => $token('101'), 'webhookSecret' => $key(),
    'brand' => $brand('اصلی'), 'offers' => $offers,
];
$primary = $base + ['forappAccount' => 'primary-col', 'forappKey' => $key(),
    'paymentSigningKey' => $key(), 'paymentInstructions' => 'راهنمای پرداخت اصلی', 'customerWallet' => true];
$independent = [
    'independentStore' => true, 'sellerId' => 22, 'botToken' => $token('102'),
    'webhookSecret' => $key(), 'brand' => $brand('مستقل'), 'offers' => $offers,
    'forappAccount' => 'independent-col', 'forappKey' => $key(),
    'paymentSigningKey' => $key(), 'paymentInstructions' => 'راهنمای پرداخت مستقل',
];
$seller = [
    'sellerId' => 23, 'botToken' => $token('103'), 'webhookSecret' => $key(),
    'registrationOwner' => 420001, 'identityApp' => 'FixtureShopBot/shop', 'agentSetup' => true,
    'supportKey' => $key(), 'reportKey' => $key(), 'customerWallet' => true,
    'forappAccount' => 'seller-col', 'forappKey' => $key(), 'forappExtra' => 'hidden-value',
    'paymentSigningKey' => $key(),
    'paymentInstructions' => 'راهنمای پرداخت نماینده', 'brand' => $brand('نماینده'), 'offers' => $offers,
];
$slot = [
    'sellerId' => 24, 'webOnly' => true, 'publicationSource' => 'seller',
    'supportKey' => $key(), 'platformSupportKey' => $key(), 'reportKey' => $key(),
    'forappAccount' => 'slot-col', 'forappKey' => $key(), 'paymentSigningKey' => $key(),
    'paymentInstructions' => 'راهنمای پرداخت جایگاه', 'brand' => $brand('جایگاه'), 'offers' => $offers,
];
$second = [
    'sellerId' => 25, 'botToken' => $token('104'), 'webhookSecret' => $key(),
    'registrationOwner' => 420001, 'identityApp' => 'SecondShopBot/shop', 'agentSetup' => true,
    'brand' => $brand('دوم'), 'offers' => $offers,
];

// Standalone installs keep their configured collection and automatic methods.
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL');
$standalone = CheckoutChannels::parse(json_encode(['primary' => $primary, 'independent' => $independent], JSON_THROW_ON_ERROR));
foreach (['primary', 'independent'] as $name) {
    checkV101(empty($standalone[$name]['manualCardOnly'])
        && isset($standalone[$name]['forappAccount'], $standalone[$name]['forappKey'],
            $standalone[$name]['paymentSigningKey'], $standalone[$name]['paymentInstructions'])
        && ($standalone[$name]['customerWallet'] ?? false) === ($name === 'primary'),
        'Standalone store lost its configured payment methods: ' . $name);
}
checkV101(!isset(CheckoutChannels::brand($standalone['primary'])['paymentMethod']),
    'Primary brand was marked manual-only');

// Agent shops and published slots are strictly manual card; no ForUp or automatic keys survive.
putenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL=primary');
$channels = CheckoutChannels::parse(json_encode([
    'primary' => $primary, 'seller' => $seller, 'slot' => $slot, 'second' => $second,
], JSON_THROW_ON_ERROR));
foreach (['primary'] as $name) {
    checkV101(isset($channels[$name]['forappAccount'], $channels[$name]['forappKey'],
        $channels[$name]['paymentSigningKey'], $channels[$name]['paymentInstructions'])
        && empty($channels[$name]['manualCardOnly']), 'Primary payment methods were stripped');
}
foreach (['seller', 'slot'] as $name) {
    checkV101(!empty($channels[$name]['manualCardOnly'])
        && !array_key_exists('forappKey', $channels[$name])
        && !array_key_exists('forappAccount', $channels[$name])
        && !array_key_exists('forappExtra', $channels[$name])
        && !array_key_exists('paymentSigningKey', $channels[$name])
        && !array_key_exists('paymentInstructions', $channels[$name])
        && !array_key_exists('customerWallet', $channels[$name]),
        'Owned store exposed automatic or wallet settings: ' . $name);
    $brand = CheckoutChannels::brand($channels[$name]);
    checkV101(($brand['paymentMethod'] ?? null) === 'manual_card'
        && !str_contains(json_encode($brand, JSON_UNESCAPED_UNICODE), 'forapp')
        && !str_contains(json_encode($brand, JSON_UNESCAPED_UNICODE), 'paymentSigningKey'),
        'Owned brand did not advertise only manual card: ' . $name);
}
checkV101(CheckoutChannels::directSupport($channels['seller']), 'Seller shop is not direct support');

// Main keyboard tokens filtered to safe seller actions, labels, styles and the same shop.
$db->prepare('INSERT INTO setting (id,keyboardmain,keyboard_styles_all) VALUES (1,?,?)')
    ->execute([json_encode(['keyboard' => [
        [['text' => 'text_sell', 'style' => 'danger'], ['text' => 'text_Purchased_services']],
        [['text' => 'text_usertest'], ['text' => 'text_wheel_luck'], ['text' => 'text_affiliates']],
        [['text' => 'accountwallet'], ['text' => 'text_help']],
        [['text' => 'text_support'], ['text' => 'text_Tariff_list']],
    ]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
    json_encode(['_use_defaults' => true, 'home_menu' => [
        'home_myservices' => 'danger', 'home_account' => 'success',
        'helpbtns' => 'danger', 'supportbtns' => 'success',
    ]], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]);
foreach ([
    'text_sell' => '🚀 خرید ویژه', 'text_Purchased_services' => '📦 سرویس‌های من',
    'text_extend' => '🔄 تمدید سریع', 'accountwallet' => '🏦 کیف پول + شارژ',
    'text_help' => '📚 راهنما', 'text_support' => '☎️ پشتیبانی',
    'text_Tariff_list' => '💵 تعرفه اشتراک ها', 'text_usertest' => '🔑 اکانت تست',
    'text_wheel_luck' => '🎲 گردونه شانس', 'text_affiliates' => '👥 زیر مجموعه گیری',
] as $id => $text) {
    $db->prepare('INSERT INTO textbot (id_text,text) VALUES (?,?)')->execute([$id, $text]);
}
$menuChannel = $channels['seller'];
$menuChannel['directSupport'] = 'FixtureSupport';
$link = 'https://store-fixture.invalid/app/seller.php?channel=seller';
[$text, $buttons] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel, 'نماینده',
    $link, 420006, 'menu');
checkV101(str_contains($text, 'نماینده'), 'Seller welcome text missing');
$flat = array_merge(...$buttons);
$labels = array_column($flat, 'text');
$byLabel = array_column($flat, null, 'text');
checkV101($labels === ['🚀 خرید ویژه', '📦 سرویس‌های من', 'حساب', '📚 راهنما', '☎️ پشتیبانی',
        'سوابق', 'خانهٔ فروشگاه', 'ورود به مینی‌اپ'],
    'Seller menu layout/labels: ' . implode('|', $labels));
checkV101(($byLabel['🚀 خرید ویژه']['style'] ?? null) === 'danger'
    && ($byLabel['📦 سرویس‌های من']['style'] ?? null) === 'danger'
    && ($byLabel['حساب']['style'] ?? null) === 'success'
    && ($byLabel['📚 راهنما']['style'] ?? null) === 'danger'
    && ($byLabel['☎️ پشتیبانی']['style'] ?? null) === 'success'
    && ($byLabel['حساب']['web_app']['url'] ?? '') === $link . '&section=account'
    && ($byLabel['📚 راهنما']['web_app']['url'] ?? '') === $link . '&section=guide&view=customer'
    && ($byLabel['☎️ پشتیبانی']['url'] ?? '') === 'https://t.me/FixtureSupport',
    'Seller menu did not reuse textbot labels, styles and scoped links');
$callbacks = array_values(array_filter(array_column($flat, 'callback_data'), 'is_string'));
checkV101(in_array('ys:c:0', $callbacks, true) && in_array('ys:v:0', $callbacks, true)
    && in_array('ys:s:0', $callbacks, true)
    && count(array_filter($callbacks, static fn ($value) => str_starts_with($value, 'v3:'))) === 1
    && !array_intersect($callbacks, ['ys:w:0', 'admin', 'agentpanel', 'requestagent', 'usertestbtn']),
    'Seller menu callbacks were not scoped to buy/services/order/home');
$encoded = json_encode($buttons, JSON_UNESCAPED_UNICODE);
checkV101(!str_contains($encoded, 'owner/') && !str_contains($encoded, 'کیف پول')
    && !str_contains($encoded, 'اکانت تست') && !str_contains($encoded, 'گردونه')
    && !str_contains($encoded, 'زیر مجموعه') && !str_contains($encoded, 'channel=second')
    && !str_contains($encoded, 'SecondShop'),
    'Seller menu leaked forbidden or foreign-shop content');

// A second shop gets its own links, support contact and workspace token; tokens cannot cross.
$secondChannel = $channels['second'];
$secondChannel['directSupport'] = 'SecondSupport';
$secondLink = 'https://store-fixture.invalid/app/seller.php?channel=second';
[, $secondButtons] = SellerChatMenu::render($db, $channels, 'second', $secondChannel, 'دوم',
    $secondLink, 420006, 'menu');
$secondFlat = array_merge(...$secondButtons);
$secondByText = array_column($secondFlat, null, 'text');
$sellerHome = $byLabel['خانهٔ فروشگاه']['callback_data'] ?? '';
$secondHome = $secondByText['خانهٔ فروشگاه']['callback_data'] ?? '';
checkV101(str_contains(json_encode($secondButtons), 'channel=second')
    && !str_contains(json_encode($secondButtons), 'channel=seller')
    && ($secondByText['☎️ پشتیبانی']['url'] ?? '') === 'https://t.me/SecondSupport'
    && preg_match('/\Av3:[a-f0-9]{32}\z/', $sellerHome) === 1
    && preg_match('/\Av3:[a-f0-9]{32}\z/', $secondHome) === 1
    && $sellerHome !== $secondHome
    && NativeWorkspaceCallbacks::consume($db, 'second', $secondChannel, 420006, $sellerHome) === null
    && NativeWorkspaceCallbacks::consume($db, 'seller', $menuChannel, 420006, $secondHome) === null
    && (NativeWorkspaceCallbacks::consume($db, 'seller', $menuChannel, 420006, $sellerHome)['route'] ?? null) === 'sellerBot/chat',
    'Seller menus or tokens crossed shop boundaries');

// Empty, invalid or forbidden-only main layouts keep the existing fallback unchanged.
$fallbackLabels = null;
foreach (['', 'not-json', json_encode(['keyboard' => [
    [['text' => 'text_usertest'], ['text' => 'text_wheel_luck'], ['text' => 'text_affiliates']],
]], JSON_THROW_ON_ERROR)] as $layout) {
    $db->prepare('UPDATE setting SET keyboardmain=?, keyboard_styles_all=? WHERE id=1')->execute([$layout, '{}']);
    [, $fallback] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel, 'نماینده', $link, 420006, 'menu');
    $flatFallback = array_merge(...$fallback);
    $current = array_column($flatFallback, 'text');
    $fallbackLabels ??= $current;
    checkV101($current === ['خرید اشتراک', 'اشتراک‌ها', 'حساب', 'راهنمای اتصال', 'پشتیبانی',
        'سوابق', 'خانهٔ فروشگاه', 'ورود به مینی‌اپ']
        && $current === $fallbackLabels,
        'Fallback seller menu changed for empty/incomplete main layout');
}

// A partial main layout fills missing safe actions from the fallback.
$db->prepare('UPDATE setting SET keyboardmain=?, keyboard_styles_all=? WHERE id=1')
    ->execute(['{"keyboard":[[{"text":"text_help"}]]}', '{}']);
[, $partial] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel, 'نماینده', $link, 420006, 'menu');
$partialLabels = array_column(array_merge(...$partial), 'text');
checkV101($partialLabels[0] === '📚 راهنما'
    && in_array('خرید اشتراک', $partialLabels, true) && in_array('اشتراک‌ها', $partialLabels, true)
    && in_array('حساب', $partialLabels, true) && in_array('سوابق', $partialLabels, true)
    && !in_array('اکانت تست', $partialLabels, true),
    'Partial main layout did not merge safe fallback actions');

// _use_defaults=false leaves unstyled buttons without style unless explicitly selected.
$db->prepare('UPDATE setting SET keyboardmain=?, keyboard_styles_all=? WHERE id=1')
    ->execute(['{"keyboard":[[{"text":"text_sell"},{"text":"text_Purchased_services"},{"text":"text_Tariff_list"}]]}',
        '{"_use_defaults":false,"home_menu":{"home_buy":"danger"}}']);
[, $noDefaults] = SellerChatMenu::render($db, $channels, 'seller', $menuChannel, 'نماینده', $link, 420006, 'menu');
$noDefaultFlat = array_merge(...$noDefaults);
$noDefaultByText = array_column($noDefaultFlat, null, 'text');
checkV101(($noDefaultByText['🚀 خرید ویژه']['style'] ?? null) === 'danger'
    && !array_key_exists('style', $noDefaultByText['📦 سرویس‌های من']),
    'Default style switch was not respected');

echo "V1.01 shop menu and payment policy passed: main keyboard/style scoped per shop, safe fallbacks, manual-only seller, preserved primary/standalone methods.\n";
