<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutOffers;
use Faoxima\Orders\Checkout\SellerPlans;
use Faoxima\Orders\Pricing\CustomDuration;
use Faoxima\Orders\Pricing\ExchangePricing;
use Faoxima\Orders\Pricing\ExchangeRates;
use Faoxima\Orders\Pricing\PriceBreakdown;
use Faoxima\Api\Runtime\SellerPlanWorkspace;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Telegram\Runtime\SellerBot;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function c01check(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function c01proof(int $id, string $token): string
{
    $fields = ['auth_date' => time(), 'user' => json_encode(['id' => $id], JSON_THROW_ON_ERROR)];
    $secret = hash_hmac('sha256', $token, 'WebAppData', true);
    $fields['hash'] = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nuser={$fields['user']}", $secret);
    return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
}

$root = dirname(__DIR__, 2);
$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Set FAOXIMA_TEST_DSN to a disposable MySQL/MariaDB database.');
$db = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$GLOBALS['pdo'] = $db;

// ---------- Isolated schema ----------
$schema = [CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema(), SellerBot::schema(),
    SellerBotRegistry::schema(), SellerBotRegistry::credentialSchema(), SellerPlans::schema()];
foreach ($schema as $ddl) $db->exec($ddl);
$db->exec('CREATE TABLE IF NOT EXISTS seller_membership (tenant_id BIGINT UNSIGNED PRIMARY KEY, application_id BIGINT UNSIGNED NOT NULL)');
$db->exec('CREATE TABLE IF NOT EXISTS user (id BIGINT UNSIGNED PRIMARY KEY, agent VARCHAR(5), expire BIGINT NULL, User_Status VARCHAR(20), Balance BIGINT UNSIGNED NOT NULL DEFAULT 0)');
$db->exec("INSERT INTO user (id,agent,expire,User_Status,Balance) VALUES (101,'n',NULL,'Active',0),(102,'n',NULL,'Active',0)");
$db->exec("CREATE TABLE IF NOT EXISTS DiscountSell (
    id INT AUTO_INCREMENT PRIMARY KEY, codeDiscount VARCHAR(60) NOT NULL, price VARCHAR(40) NOT NULL,
    value_type VARCHAR(20) NOT NULL, section VARCHAR(20) NULL, type VARCHAR(20) NULL, status VARCHAR(20) NULL,
    agent VARCHAR(40) NULL, targeting_mode VARCHAR(20) NULL, code_product VARCHAR(80) NULL,
    code_panel VARCHAR(200) NULL, code_category VARCHAR(200) NULL, time VARCHAR(30) NULL,
    limitDiscount VARCHAR(20) NULL, usedDiscount VARCHAR(20) NULL, useuser VARCHAR(20) NULL,
    usefirst VARCHAR(10) NULL, target_user VARCHAR(60) NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$db->exec("INSERT INTO DiscountSell (codeDiscount,price,value_type,section,type,status,agent,targeting_mode,
    code_product,code_panel,code_category,time,limitDiscount,usedDiscount,useuser,usefirst,target_user)
    VALUES ('OFF10','10','percent','all','all','active','all','none','all','/all','all','0','0','0','0','0',NULL)");
$db->exec('CREATE TABLE IF NOT EXISTS Giftcodeconsumed (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), code VARCHAR(60), released TINYINT NOT NULL DEFAULT 0) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');

// ---------- C01.02: custom duration, volume, IP, versioned currency, discounts, explanation ----------
$rawPanel = [
    'type' => 'rebecca', 'code_panel' => 'p1', 'name_panel' => 'P1',
    'shop_features' => json_encode(['custom_ip_limit' => 2]),
    'customvolume' => json_encode(['f' => 1, 'n' => 1, 'n2' => 1]),
    'mainvolume' => json_encode(['f' => 1, 'n' => 1, 'n2' => 1]),
    'maxvolume' => json_encode(['f' => 100, 'n' => 100, 'n2' => 100]),
    'maintime' => json_encode(['f' => 1, 'n' => 1, 'n2' => 1]),
    'maxtime' => json_encode(['f' => 365, 'n' => 365, 'n2' => 365]),
    'pricecustomvolume' => json_encode(['f' => 5000, 'n' => 4000, 'n2' => 3000]),
    'pricecustomtime' => json_encode(['f' => 1000, 'n' => 800, 'n2' => 600]),
    'pricecustomip' => json_encode(['f' => 20000, 'n' => 15000, 'n2' => 10000]),
];
$expectedRole = ['f' => 120000.0, 'n' => 94000.0, 'n2' => 68000.0];
foreach ($expectedRole as $role => $expected) {
    $resolved = CustomDuration::fx_custom_resolve($rawPanel, $role, 10, 30);
    c01check($resolved['price'] === $expected && $resolved['ip_limit'] === 2
        && $resolved['ip_price'] === ['f' => 20000.0, 'n' => 15000.0, 'n2' => 10000.0][$role],
        "Custom role $role rate mismatch: " . json_encode($resolved));
}
foreach ([-1, '10.5', 'abc', true, 400] as $invalid) {
    $rejected = false;
    try { CustomDuration::fx_custom_resolve($rawPanel, 'f', 10, $invalid); } catch (InvalidArgumentException) { $rejected = true; }
    c01check($rejected, 'Invalid duration input was accepted: ' . var_export($invalid, true));
}
foreach ([-1, '0.5', 'x', 101] as $invalid) {
    $rejected = false;
    try { CustomDuration::fx_custom_resolve($rawPanel, 'f', $invalid, 30); } catch (InvalidArgumentException) { $rejected = true; }
    c01check($rejected, 'Invalid volume input was accepted');
}

ExchangePricing::fxEnsureSchema($db);
$fxPanel = $rawPanel + ['fx_pricing_config' => json_encode([
    'enabled' => '1', 'pair' => 'USDT/IRT', 'base_rate' => 50000, 'manual_rate' => 60000,
    'markup_percent' => 0, 'round_step' => 1000, 'stale_after_minutes' => 360, 'max_jump_percent' => 15,
])];
ExchangeRates::fxRateMemoReset();
$GLOBALS['__fx_context_memo'] = [];
$fxResolved = CustomDuration::fx_custom_resolve($fxPanel, 'f', 10, 30);
c01check((int) $fxResolved['price'] === 144000 && $fxResolved['rate_version'] !== '',
    'Versioned currency conversion mismatch: ' . json_encode($fxResolved));

$legacyUser = ['id' => '9001', 'agent' => 'f', 'pricediscount' => 20];
$legacyProduct = ['price_product' => $fxResolved['price'], 'code_product' => 'customvolume',
    'Volume_constraint' => 10, 'Service_time' => 30, 'category' => ''];
$quotedPanel = CustomDuration::fx_custom_api_quote_panel($fxPanel, $legacyUser, $legacyProduct, 'buy', 'OFF10');
$breakdown = $quotedPanel['_custom_quote_breakdown'];
c01check((int) $quotedPanel['_custom_quote_total'] === 104000, 'Combined discount final mismatch');
c01check($breakdown['volume']['amount'] === 50000.0 && $breakdown['time']['amount'] === 30000.0
    && $breakdown['ip']['amount'] === 40000.0 && $breakdown['subtotal_before_currency'] === 120000.0
    && $breakdown['subtotal'] === 144000.0 && $breakdown['currency']['adjustment'] === 24000.0,
    'Line items mismatch: ' . json_encode($breakdown));
c01check(count($breakdown['discounts']) === 2
    && $breakdown['discounts'][0]['source'] === 'code' && $breakdown['discounts'][0]['amount'] === 14400.0
    && $breakdown['discounts'][1]['source'] === 'level' && $breakdown['discounts'][1]['amount'] === 25920.0
    && $breakdown['total_discount'] === 40320.0 && $breakdown['final'] === 104000.0
    && $breakdown['rounding'] === 320.0 && $breakdown['rate_version'] === $fxResolved['rate_version'],
    'Combined discount order/cap mismatch: ' . json_encode($breakdown['discounts']));

$overCap = CustomDuration::fx_custom_api_quote_panel($fxPanel,
    ['id' => '9001', 'agent' => 'f', 'pricediscount' => 100],
    ['price_product' => $fxResolved['price'], 'code_product' => 'customvolume', 'Volume_constraint' => 10, 'Service_time' => 30, 'category' => ''],
    'buy', 'OFF10');
c01check((int) $overCap['_custom_quote_total'] === 0
    && $overCap['_custom_quote_breakdown']['total_discount'] <= $fxResolved['price'],
    'Discounts below zero or above the base');

$explanation = PriceBreakdown::explain($breakdown);
foreach (['توضیح محاسبه', 'پایه:', 'حجم:', 'زمان:', 'IP:', 'ارز:', 'تخفیف', 'مبلغ نهایی: 104,000 تومان', 'نسخهٔ نرخ'] as $needle) {
    c01check(str_contains($explanation, $needle), 'Explanation line missing: ' . $needle);
}
$text = CustomDuration::fx_custom_price_text($fxPanel, 'f', 10, 30, 104000);
foreach (['توضیح محاسبه', 'حجم:', 'زمان:', 'IP:', 'ارز:', 'تخفیف', 'مبلغ نهایی: 104,000 تومان'] as $needle) {
    c01check(str_contains($text, $needle), 'Bot price text missing: ' . $needle);
}

$snapshotOld = CustomDuration::fx_custom_snapshot($quotedPanel, 'f', 10, 30, 104000,
    ExchangePricing::fxPricingSnapshot($quotedPanel, ['custom_volume', 'custom_time', 'custom_ip'], 120000, 104000, 16000));
c01check(is_array($snapshotOld) && $snapshotOld['rate_version'] === $fxResolved['rate_version']
    && isset($snapshotOld['breakdown']['final']) && $snapshotOld['breakdown']['final'] === 104000.0,
    'Custom pricing snapshot missing breakdown or rate version');

$fxPanelNext = $fxPanel;
$fxPanelNext['fx_pricing_config'] = json_encode([
    'enabled' => '1', 'pair' => 'USDT/IRT', 'base_rate' => 50000, 'manual_rate' => 65000,
    'markup_percent' => 0, 'round_step' => 1000, 'stale_after_minutes' => 360, 'max_jump_percent' => 15,
]);
ExchangeRates::fxRateMemoReset();
$GLOBALS['__fx_context_memo'] = [];
$nextResolved = CustomDuration::fx_custom_resolve($fxPanelNext, 'f', 10, 30);
c01check($nextResolved['rate_version'] !== $fxResolved['rate_version']
    && (int) $nextResolved['price'] > (int) $fxResolved['price'],
    'Currency version did not change with the rate');
c01check($snapshotOld['rate_version'] === $fxResolved['rate_version'], 'Old snapshot rate version changed');

echo "C01.02 custom duration, volume, IP, versioned currency, combined discounts and explanation passed.\n";

// ---------- C01.03/C01.04: seller plans, independent stores, names, rate version, loss protection ----------
$tokenA = '302:' . bin2hex(random_bytes(20));
$secretA = bin2hex(random_bytes(32));
$tokenB = '303:' . bin2hex(random_bytes(20));
$secretB = bin2hex(random_bytes(32));
$tokenP = '301:' . bin2hex(random_bytes(20));
$makeChannels = static function (int $costA = 60000, int $renewCostA = 50000) use ($tokenP, $tokenA, $secretA, $tokenB, $secretB): array {
    return [
        'primary' => ['sellerId' => 31, 'botToken' => $tokenP,
            'offers' => ['standard' => ['target' => 'primary-standard', 'label' => 'پلن ۱۰ گیگ ۳۰ روزه',
                'finalPrice' => 100000, 'wholesalePrice' => 50000, 'renewalPrice' => 100000, 'renewalWholesalePrice' => 50000]]],
        'shopa' => ['sellerId' => 32, 'registrationOwner' => 101, 'botToken' => $tokenA, 'webhookSecret' => $secretA,
            'identityApp' => 'C01ShopA', 'agentSetup' => true,
            'brand' => ['name' => 'فروشگاه الف', 'mark' => 'ا', 'accent' => '#155e75'],
            'offers' => ['standard' => ['target' => 'a-standard', 'label' => 'اشتراک الف',
                'finalPrice' => 110000, 'wholesalePrice' => $costA, 'renewalPrice' => 110000, 'renewalWholesalePrice' => $renewCostA]]],
        'shopb' => ['sellerId' => 33, 'registrationOwner' => 102, 'botToken' => $tokenB, 'webhookSecret' => $secretB,
            'identityApp' => 'C01ShopB', 'agentSetup' => true,
            'brand' => ['name' => 'فروشگاه ب', 'mark' => 'ب', 'accent' => '#19805e'],
            'offers' => ['standard' => ['target' => 'b-standard', 'label' => 'اشتراک ب',
                'finalPrice' => 120000, 'wholesalePrice' => 65000, 'renewalPrice' => 120000, 'renewalWholesalePrice' => 55000]]],
    ];
};
$routes = [
    31 => ['primary-standard' => ['driver' => 'rebecca', 'panelCode' => 'c01-p', 'rebeccaAdminId' => 51,
        'serviceId' => 71, 'dataLimitBytes' => 10 * 1073741824, 'durationDays' => 30]],
    32 => ['a-standard' => ['driver' => 'rebecca', 'panelCode' => 'c01-a', 'rebeccaAdminId' => 52,
        'serviceId' => 72, 'dataLimitBytes' => 10 * 1073741824, 'durationDays' => 30]],
    33 => ['b-standard' => ['driver' => 'rebecca', 'panelCode' => 'c01-b', 'rebeccaAdminId' => 53,
        'serviceId' => 73, 'dataLimitBytes' => 10 * 1073741824, 'durationDays' => 30]],
];
putenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES=' . json_encode($routes, JSON_THROW_ON_ERROR));
$lab = sys_get_temp_dir() . '/yasb-c01-' . bin2hex(random_bytes(8));
mkdir($lab, 0700);
$channelFile = $lab . '/channels.json';
$writeChannels = static function (array $channels) use ($channelFile): void {
    file_put_contents($channelFile, json_encode($channels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
};
$writeChannels($makeChannels());
$parsed = CheckoutChannels::parse(file_get_contents($channelFile));
$db->prepare("INSERT INTO seller_bot_registry (bot_id,tenant_id,channel,owner_id,requested_by,confirmed_at,profile_confirmed)
    VALUES (302,32,'shopa',101,'fixture',UTC_TIMESTAMP(),1),(303,33,'shopb',102,'fixture',UTC_TIMESTAMP(),1)")->execute();
$db->prepare('INSERT INTO seller_bot_credential (bot_id,token_hash,webhook_hash,activated_at) VALUES
    (302,UNHEX(?),UNHEX(?),UTC_TIMESTAMP()),(303,UNHEX(?),UNHEX(?),UTC_TIMESTAMP())')
    ->execute([hash('sha256', $tokenA), hash('sha256', $secretA), hash('sha256', $tokenB), hash('sha256', $secretB)]);

$stateA = SellerPlans::handle($db, 'shopa', $parsed['shopa'], '101', ['planAction' => 'list']);
$savedA = SellerPlans::handle($db, 'shopa', $parsed['shopa'], '101', [
    'planAction' => 'save', 'version' => $stateA['version'], 'id' => 'standard',
    'gb' => 10, 'days' => 30, 'price' => 110000,
]);
c01check($savedA['items'][0]['label'] === '۱۰ گیگابایت · ۳۰ روزه' && $savedA['items'][0]['name'] === ''
    && $savedA['items'][0]['cost'] === 60000 && $savedA['items'][0]['profit'] === 50000
    && $savedA['items'][0]['renewPrice'] === 110000,
    'Auto plan name, cost or profit mismatch: ' . json_encode($savedA['items'][0], JSON_UNESCAPED_UNICODE));

$stateB = SellerPlans::handle($db, 'shopb', $parsed['shopb'], '102', ['planAction' => 'list']);
$savedB = SellerPlans::handle($db, 'shopb', $parsed['shopb'], '102', [
    'planAction' => 'save', 'version' => $stateB['version'], 'id' => 'standard',
    'gb' => 10, 'days' => 30, 'price' => 120000,
]);
c01check($savedB['items'][0]['label'] === '۱۰ گیگابایت · ۳۰ روزه' && $savedB['items'][0]['cost'] === 65000,
    'Second seller auto plan mismatch');

$router = $lab . '/router.php';
file_put_contents($router, "<?php\nrequire " . var_export($root . '/src/bootstrap.php', true) . ";\n"
    . "\$_SERVER['HTTPS'] = 'on';\n"
    . "\$pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '');\n"
    . "\$config = file_get_contents(getenv('C01_CHANNELS_FILE'));\n"
    . "\\Faoxima\\Api\\Endpoints\\CheckoutDraft::run(\$config, static fn () => \$pdo);\n");
$log = $lab . '/http.log';
$serverEnv = array_replace(getenv(), [
    'C01_CHANNELS_FILE' => $channelFile,
    'FAOXIMA_CHECKOUT_DELIVERY_ROUTES' => json_encode($routes, JSON_THROW_ON_ERROR),
]);
$server = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=1', '-S', '127.0.0.1:0', '-t', $root, $router],
    [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, $serverEnv);
c01check(is_resource($server), 'Could not start C01 HTTP fixture');
$address = null;
for ($i = 0; $i < 100; $i++) {
    if (preg_match('~http://127\.0\.0\.1:[0-9]+~', (string) @file_get_contents($log), $m)) { $address = $m[0]; break; }
    usleep(50000);
}
if ($address === null) { proc_terminate($server); throw new RuntimeException('C01 HTTP fixture did not start'); }
$http = static function (string $channel, string $proof, int $expected, ?array $body = null, string $query = '') use ($address): array {
    $url = $address . '/api/checkout-draft.php?channel=' . rawurlencode($channel) . $query;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_NOPROXY => '127.0.0.1,localhost',
        CURLOPT_HTTPHEADER => ['X-Telegram-Init-Data: ' . $proof, 'Content-Type: application/json'],
        CURLOPT_CUSTOMREQUEST => $body === null ? 'GET' : 'POST',
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    $raw = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    if ($status !== $expected) throw new RuntimeException("C01 HTTP expected $expected got $status: $raw");
    return json_decode((string) $raw, true, 16, JSON_THROW_ON_ERROR);
};
try {
    $buyer = 420002;
    $proofBy = ['primary' => c01proof($buyer, $tokenP), 'shopa' => c01proof($buyer, $tokenA), 'shopb' => c01proof($buyer, $tokenB)];
    $offersBy = [];
    foreach (['primary', 'shopa', 'shopb'] as $name) {
        $response = $http($name, $proofBy[$name], 200, null, '&view=offers');
        $offersBy[$name] = $response['obj'];
        $json = json_encode($offersBy[$name], JSON_UNESCAPED_UNICODE);
        c01check(!str_contains($json, 'cost') && !str_contains($json, 'profit')
            && !str_contains($json, 'هزینه') && !str_contains($json, 'سود'),
            "Customer catalog leaked cost/profit for $name: $json");
        foreach ($offersBy[$name] as $offer) {
            $keys = array_keys($offer); sort($keys);
            c01check($keys === ['finalPrice', 'label', 'offer'], "Unexpected customer offer fields for $name");
        }
    }
    c01check($offersBy['primary'][0]['finalPrice'] === 100000
        && $offersBy['shopa'][0]['finalPrice'] === 110000 && $offersBy['shopa'][0]['label'] === '۱۰ گیگابایت · ۳۰ روزه'
        && $offersBy['shopb'][0]['finalPrice'] === 120000 && $offersBy['shopb'][0]['label'] === '۱۰ گیگابایت · ۳۰ روزه',
        'Independent store prices or automatic names mismatch');
    $quote = static function (string $name, string $ref, ?string $version) use ($http, $proofBy): array {
        $body = ['requestReference' => $ref, 'offer' => 'standard'];
        if ($version !== null) $body['rateVersion'] = $version;
        return $http($name, $proofBy[$name], 200, $body)['obj'];
    };
    $quoteP = $quote('primary', 'c01-primary-1', null);
    $quoteA = $quote('shopa', 'c01-a-1', $savedA['version']);
    $quoteB = $quote('shopb', 'c01-b-1', $savedB['version']);
    c01check($quoteP['finalPrice'] === 100000 && !isset($quoteP['rateVersion'])
        && $quoteA['finalPrice'] === 110000 && $quoteA['rateVersion'] === $savedA['version']
        && $quoteB['finalPrice'] === 120000 && $quoteB['rateVersion'] === $savedB['version'],
        'Four-entry quote price or rate version mismatch');

    // Edit only seller A sale price to 115000 and renewal to 95000.
    $editedA = SellerPlans::handle($db, 'shopa', $parsed['shopa'], '101', [
        'planAction' => 'save', 'version' => $savedA['version'], 'id' => 'standard',
        'gb' => 10, 'days' => 30, 'price' => 115000, 'renewPrice' => 95000,
    ]);
    $channelA = SellerPlans::channel($db, $parsed['shopa']);
    $channelB = SellerPlans::channel($db, $parsed['shopb']);
    c01check($editedA['items'][0]['price'] === 115000 && $editedA['items'][0]['renewPrice'] === 95000
        && $channelA['offers']['standard']['finalPrice'] === 115000
        && $channelA['offers']['standard']['renewalPrice'] === 95000
        && $channelB['offers']['standard']['finalPrice'] === 120000
        && $channelB['offers']['standard']['renewalPrice'] === 120000
        && CheckoutChannels::catalog($parsed['primary'])[0]['finalPrice'] === 100000,
        'Changing seller A affected another store');
    $quoteA2 = $quote('shopa', 'c01-a-2', $editedA['version']);
    $quoteB2 = $quote('shopb', 'c01-b-2', $savedB['version']);
    $quoteP2 = $quote('primary', 'c01-primary-2', null);
    c01check($quoteA2['finalPrice'] === 115000 && $quoteB2['finalPrice'] === 120000 && $quoteP2['finalPrice'] === 100000,
        'Independent store quote prices changed incorrectly');
    $stateBAfterA = SellerPlans::handle($db, 'shopb', $parsed['shopb'], '102', ['planAction' => 'list']);
    c01check($stateBAfterA['version'] === $savedB['version'], 'Seller B version changed when only A changed');

    // Web/PWA owner editor model: optional name, rate version, live cost/profit estimate.
    $workspaceRead = SellerPlanWorkspace::handle($db, 'shopb', $parsed['shopb'], '102',
        ['route' => 'owner/editor', 'phase' => 'read', 'context' => ['id' => 'standard']]);
    c01check($workspaceRead['rateVersion'] === $savedB['version']
        && isset($workspaceRead['inputs']['name']) && $workspaceRead['inputs']['name']['required'] === false
        && $workspaceRead['inputs']['vol']['value'] === 10 && $workspaceRead['inputs']['days']['value'] === 30
        && $workspaceRead['inputs']['sale']['value'] === 120000
        && isset($workspaceRead['plan']['item']['profit']) && $workspaceRead['plan']['item']['profit'] === 55000,
        'Owner plan editor model missing rate version or live margin');
    $productsRead = SellerPlanWorkspace::handle($db, 'shopb', $parsed['shopb'], '102',
        ['route' => 'owner/products', 'phase' => 'read', 'context' => []]);
    c01check($productsRead['rateVersion'] === $savedB['version']
        && str_contains($productsRead['repeat']['n9'][0]['values']['t2'], 'سود')
        && str_contains($productsRead['repeat']['n9'][0]['values']['t2'], 'هزینه'),
        'Owner plan list missing cost/profit');
    $wsRef = '11111111-1111-4111-8111-111111111111';
    $review = SellerPlanWorkspace::handle($db, 'shopb', $parsed['shopb'], '102', [
        'route' => 'owner/editor', 'phase' => 'review', 'context' => ['id' => 'standard'],
        'slot' => 'n23', 'intent' => 'savePlan', 'id' => $savedB['version'], 'reference' => $wsRef,
        'values' => ['vol' => 10, 'days' => 30, 'sale' => 120000, 'name' => 'پلن ویژه ب'],
    ]);
    c01check(isset($review['token']) && is_string($review['token']), 'Owner plan review failed');
    $commit = SellerPlanWorkspace::handle($db, 'shopb', $parsed['shopb'], '102', [
        'route' => 'owner/editor', 'phase' => 'commit', 'context' => ['id' => 'standard'],
        'reference' => $wsRef, 'token' => $review['token'],
    ]);
    $afterName = SellerPlans::handle($db, 'shopb', $parsed['shopb'], '102', ['planAction' => 'list']);
    $offersB2 = $http('shopb', $proofBy['shopb'], 200, null, '&view=offers')['obj'];
    c01check($commit['version'] === $afterName['version'] && $afterName['items'][0]['name'] === 'پلن ویژه ب'
        && $offersB2[0]['label'] === 'پلن ویژه ب' && $offersB2[0]['finalPrice'] === 120000
        && SellerPlans::handle($db, 'shopa', $parsed['shopa'], '101', ['planAction' => 'list'])['version'] === $editedA['version'],
        'Optional custom plan name or isolation failed');

    // C01.04: cost 120000 -> 130000 changes profit 60000 -> 50000; versioned drafts.
    $channelsCost120 = $makeChannels(120000, 100000);
    $writeChannels($channelsCost120);
    $parsedA = CheckoutChannels::parse(file_get_contents($channelFile));
    $listA = SellerPlans::handle($db, 'shopa', $parsedA['shopa'], '101', ['planAction' => 'list']);
    c01check($listA['items'][0]['cost'] === 120000 && $listA['items'][0]['active'] === false
        && $listA['items'][0]['needsReview'] === true, 'Loss-making plan was not paused');
    $priced180 = SellerPlans::handle($db, 'shopa', $parsedA['shopa'], '101', [
        'planAction' => 'save', 'version' => $listA['version'], 'id' => 'standard',
        'gb' => 10, 'days' => 30, 'price' => 180000, 'renewPrice' => 180000,
    ]);
    c01check($priced180['items'][0]['cost'] === 120000 && $priced180['items'][0]['profit'] === 60000
        && $priced180['items'][0]['active'] === true, 'Profit at cost 120000 must be 60000');
    $v120 = $priced180['version'];
    $oldDraft = $quote('shopa', 'c01-cost-old', $v120);
    c01check($oldDraft['finalPrice'] === 180000 && $oldDraft['rateVersion'] === $v120, 'Cost-120 draft mismatch');
    $draftRow = $db->prepare('SELECT * FROM checkout_draft WHERE id = ?');
    $draftRow->execute([(int) $oldDraft['draftId']]);
    $draftData = $draftRow->fetch();
    $terms = json_decode($draftData['delivery_terms'], true, 8, JSON_THROW_ON_ERROR);
    c01check($terms['rateVersion'] === $v120 && $terms['costToman'] === 120000 && (int) $draftData['wholesale_toman'] === 120000,
        'Draft does not carry its rate version and cost snapshot');

    // Synthetic delivered invoice row to verify the order carries the quote rate version.
    $invoiceHex = bin2hex(random_bytes(16));
    $db->prepare('INSERT INTO checkout_seller_invoice (id,draft_id,issued_at) VALUES (UNHEX(?),?,?)')
        ->execute([$invoiceHex, (int) $oldDraft['draftId'], time()]);
    $db->prepare("INSERT INTO checkout_seller_delivery (invoice_id,state,delivered_at) VALUES (UNHEX(?),'delivered',?)")
        ->execute([$invoiceHex, time()]);
    $ch = curl_init($address . '/api/checkout-draft.php?channel=shopa&invoiceId=' . $invoiceHex);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_NOPROXY => '127.0.0.1,localhost',
        CURLOPT_HTTPHEADER => ['X-Telegram-Init-Data: ' . $proofBy['shopa']]]);
    $rawInvoice = curl_exec($ch);
    $invoiceStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    $invoiceBody = json_decode((string) $rawInvoice, true, 16, JSON_THROW_ON_ERROR);
    c01check($invoiceStatus === 200 && ($invoiceBody['obj']['rateVersion'] ?? null) === $v120
        && ($invoiceBody['obj']['finalPrice'] ?? null) === 180000,
        'Order response lost its rate version: ' . $rawInvoice);

    $channelsCost130 = $makeChannels(130000, 100000);
    $writeChannels($channelsCost130);
    $parsedA2 = CheckoutChannels::parse(file_get_contents($channelFile));
    $listA2 = SellerPlans::handle($db, 'shopa', $parsedA2['shopa'], '101', ['planAction' => 'list']);
    $v130 = $listA2['version'];
    c01check($v130 !== $v120 && $listA2['items'][0]['cost'] === 130000
        && $listA2['items'][0]['profit'] === 50000 && $listA2['items'][0]['active'] === true,
        'Profit at cost 130000 must be 50000 with a new rate version');

    $stale = $http('shopa', $proofBy['shopa'], 409, [
        'requestReference' => 'c01-stale', 'offer' => 'standard', 'rateVersion' => $v120,
    ]);
    c01check(($stale['obj']['code'] ?? null) === 'stale_rate_version'
        && ($stale['obj']['rateVersion'] ?? null) === $v130, 'Stale rate version was not rejected with 409');
    $staleAlias = $http('shopa', $proofBy['shopa'], 409, [
        'requestReference' => 'c01-stale-alias', 'offer' => 'standard', 'version' => $v120,
    ]);
    c01check(($staleAlias['obj']['code'] ?? null) === 'stale_rate_version', 'Stale version alias was not rejected');
    $ch = curl_init($address . '/api/checkout-draft.php?channel=shopa&draftId=' . $oldDraft['draftId']);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_NOPROXY => '127.0.0.1,localhost',
        CURLOPT_HTTPHEADER => ['X-Telegram-Init-Data: ' . $proofBy['shopa']]]);
    $rawOld = curl_exec($ch);
    $oldStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    $oldBody = json_decode((string) $rawOld, true, 16, JSON_THROW_ON_ERROR);
    c01check($oldStatus === 200 && $oldBody['obj']['finalPrice'] === 180000
        && $oldBody['obj']['rateVersion'] === $v120, 'Valid pre-invoice did not survive cost change');
    $newQuote = $quote('shopa', 'c01-new', $v130);
    c01check($newQuote['finalPrice'] === 180000 && $newQuote['rateVersion'] === $v130
        && ($newQuote['version'] ?? null) === $v130,
        'Fresh quote did not use the new rate version');
    $noVersionQuote = $quote('shopa', 'c01-no-version', null);
    c01check(($noVersionQuote['finalPrice'] ?? null) === 180000
        && $noVersionQuote['rateVersion'] === $v130, 'Quote without explicit version failed');

    // Reject below-cost prices and stop loss-making plans until repriced.
    foreach ([
        ['price' => 129000, 'renewPrice' => 180000],
        ['price' => 180000, 'renewPrice' => 90000],
    ] as $invalidSave) {
        $rejected = false;
        try {
            SellerPlans::handle($db, 'shopa', $parsedA2['shopa'], '101', [
                'planAction' => 'save', 'version' => $v130, 'id' => 'standard',
                'gb' => 10, 'days' => 30,
            ] + $invalidSave);
        } catch (DomainException) { $rejected = true; }
        c01check($rejected, 'Below-cost rate was accepted: ' . json_encode($invalidSave));
    }
    $afterRejects = SellerPlans::handle($db, 'shopa', $parsedA2['shopa'], '101', ['planAction' => 'list']);
    c01check($afterRejects['version'] === $v130, 'Rejected loss rate changed the catalog');

    $channelsLoss = $makeChannels(200000, 100000);
    $writeChannels($channelsLoss);
    $parsedLoss = CheckoutChannels::parse(file_get_contents($channelFile));
    $lossList = SellerPlans::handle($db, 'shopa', $parsedLoss['shopa'], '101', ['planAction' => 'list']);
    $vLoss = $lossList['version'];
    c01check($lossList['items'][0]['active'] === false && $lossList['items'][0]['loss'] === true
        && $lossList['items'][0]['needsReview'] === true, 'Loss-making plan was not stopped for review');
    $emptyOffers = $http('shopa', $proofBy['shopa'], 200, null, '&view=offers')['obj'];
    c01check($emptyOffers === [], 'Loss-making plan was still offered to customers');
    $http('shopa', $proofBy['shopa'], 404, ['requestReference' => 'c01-loss', 'offer' => 'standard']);
    $ch = curl_init($address . '/api/checkout-draft.php?channel=shopa&draftId=' . $oldDraft['draftId']);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_NOPROXY => '127.0.0.1,localhost',
        CURLOPT_HTTPHEADER => ['X-Telegram-Init-Data: ' . $proofBy['shopa']]]);
    $rawStill = curl_exec($ch);
    $stillStatus = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    unset($ch);
    $stillBody = json_decode((string) $rawStill, true, 16, JSON_THROW_ON_ERROR);
    c01check($stillStatus === 200 && $stillBody['obj']['finalPrice'] === 180000 && $stillBody['obj']['rateVersion'] === $v120,
        'Valid old pre-invoice was lost when the plan became loss-making');
    $rejected = false;
    try {
        SellerPlans::handle($db, 'shopa', $parsedLoss['shopa'], '101', [
            'planAction' => 'save', 'version' => $vLoss, 'id' => 'standard',
            'gb' => 10, 'days' => 30, 'price' => 180000, 'renewPrice' => 180000,
        ]);
    } catch (DomainException) { $rejected = true; }
    c01check($rejected, 'Loss-making rate saved below the new server cost');
    $recovered = SellerPlans::handle($db, 'shopa', $parsedLoss['shopa'], '101', [
        'planAction' => 'save', 'version' => $vLoss, 'id' => 'standard',
        'gb' => 10, 'days' => 30, 'price' => 205000, 'renewPrice' => 180000,
    ]);
    c01check($recovered['items'][0]['active'] === true && $recovered['items'][0]['profit'] === 5000
        && $recovered['items'][0]['renewProfit'] === 80000,
        'Repriced plan did not recover after review');
    $finalQuote = $quote('shopa', 'c01-recovered', $recovered['version']);
    c01check($finalQuote['finalPrice'] === 205000 && $finalQuote['rateVersion'] === $recovered['version'],
        'Recovered plan quote mismatch');
    $finalB = SellerPlans::handle($db, 'shopb', $parsed['shopb'], '102', ['planAction' => 'list']);
    $finalPrimary = CheckoutChannels::catalog($parsed['primary'])[0]['finalPrice'];
    c01check($finalB['items'][0]['price'] === 120000 && $finalB['items'][0]['name'] === 'پلن ویژه ب'
        && $finalPrimary === 100000, 'Seller A review/cost changes leaked into B or primary');
} finally {
    proc_terminate($server);
    proc_close($server);
    @unlink($channelFile); @unlink($router); @unlink($log); @rmdir($lab);
}

echo "C01.03 independent seller rates, auto/custom names, live cost/profit, customer privacy and web/PWA plan model passed.\n";
echo "C01.04 server rate version, valid pre-invoice preservation, stale 409, loss rejection and review stop passed.\n";
