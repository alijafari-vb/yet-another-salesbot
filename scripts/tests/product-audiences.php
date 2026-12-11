<?php

declare(strict_types=1);

use Faoxima\Admin\Telegram\AgentCashbackKeyboards;
use Faoxima\Admin\Web\Pages\ProducteditRequestHelpers;
use Faoxima\Admin\Web\Pages\ProductPage;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Orders\Catalog\CatalogCoverage;
use Faoxima\Orders\Catalog\Products;
use Faoxima\Orders\Pricing\ExchangePricing;
use Faoxima\Orders\Pricing\CostPricePreview;
use Faoxima\Services\Subscriptions\ExtraVolumeLimits;
use Faoxima\Telegram\Keyboard\CatalogKeyboard;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();
$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Set FAOXIMA_TEST_DSN to a disposable MySQL/MariaDB database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

function check(bool $outcome, string $message): void
{
    if (!$outcome) {
        throw new RuntimeException($message);
    }
}

if ($pdo->query('SHOW TABLES')->fetchColumn() !== false) {
    throw new RuntimeException('Run this test against a fresh, empty database.');
}

$pdo->exec("CREATE TABLE product (id INT PRIMARY KEY AUTO_INCREMENT, name_product VARCHAR(100), code_product VARCHAR(80),
    price_product VARCHAR(100), Volume_constraint VARCHAR(50), Service_time VARCHAR(50), Location VARCHAR(200), agent VARCHAR(20),
    data_limit_reset VARCHAR(20), note TEXT, category VARCHAR(100), hide_panel TEXT, one_buy_status VARCHAR(10), ip_limit VARCHAR(10),
    hwid_limit VARCHAR(10), symbolic_limit_enabled VARCHAR(10), symbolic_limit_users VARCHAR(10), position INT DEFAULT 0)");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(20))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TABLE category (id INT AUTO_INCREMENT PRIMARY KEY, remark VARCHAR(100), position INT DEFAULT 0)");
$pdo->exec("CREATE TABLE marzban_panel (name_panel VARCHAR(100), type VARCHAR(30), shop_features TEXT, status VARCHAR(20), position INT DEFAULT 0)");
$pdo->exec("INSERT INTO marzban_panel VALUES ('east', 'rebecca', '{\"showprice\":\"1\"}', 'active', 0)");

$base = ['price_product' => '180000', 'namepanel_csv' => 'east', 'volume_product' => '20', 'time_product' => '45',
    'role_price' => ['n' => '150000', 'n2' => '130000']];
check(ProductPage::create($pdo, $base + ['purchase_groups' => ['', 'f', 'n', 'n2']], 'shared') === null, 'The web form saves one plan for all three audiences');
check(ProductPage::create($pdo, $base + ['purchase_groups' => ['', 'n2', 'f']], 'subset') === null, 'The web form supports a subset of groups');
check(ProductPage::create($pdo, $base + ['purchase_groups' => ['', 'n']], 'reseller only') === null, 'The web form supports one group');
check(ProductPage::create($pdo, $base + ['purchase_groups' => ['']], 'empty') !== null, 'The web form rejects an empty audience');
check((int) $pdo->query('SELECT COUNT(*) FROM product')->fetchColumn() === 3, 'One record for each plan');
$plans = $pdo->query('SELECT * FROM product ORDER BY id')->fetchAll();
check($plans[0]['agent'] === 'all' && $plans[1]['agent'] === 'f,n2' && $plans[2]['agent'] === 'n', 'Storage matches the purchase and renewal lookups');
$coverage = CatalogCoverage::summarize($plans, [], ['east' => 'rebecca']);
check($coverage['tiers'] === [
    'f' => ['offered' => 2, 'override' => 0, 'base' => 2, 'unknown' => 0],
    'n' => ['offered' => 2, 'override' => 2, 'base' => 0, 'unknown' => 0],
    'n2' => ['offered' => 2, 'override' => 2, 'base' => 0, 'unknown' => 0],
] && $coverage['location']['matched'] === 1, 'Coverage follows stored audiences and sources on each tier');


$texts = ['users' => ['stateus' => ['backinfo' => 'بازگشت']], 'Admin' => ['month' => ['unlimited' => 'نامحدود']]];
$query = "SELECT * FROM product WHERE (FIND_IN_SET(:location, Location) > 0 OR Location = '/all')
    AND (FIND_IN_SET(:agent, REPLACE(agent, ' ', '')) > 0 OR agent IN ('all', 'allusers'))";
foreach (['f' => 180000, 'n' => 150000, 'n2' => 130000] as $role => $amount) {
    $product = Products::nmProductByCodeForPanel($pdo, $plans[0]['code_product'], 'east', $role);
    check($product && (int) ExchangePricing::fxApplyToProduct($product, [], $role)['price_product'] === $amount,
        'A shared plan is selectable and quoted for ' . $role);
    $available = Products::nmProductsForPanelCategory($pdo, ['name_panel' => 'east'], $role);
    $expected = $role === 'n' ? ['shared', 'reseller only'] : ['shared', 'subset'];
    check(array_diff($expected, array_column($available, 'name_product')) === [] && count($available) === 2,
        'Web app catalog includes exactly the plans for ' . $role);
    $buttons = json_decode(CatalogKeyboard::products($pdo, $texts, 42, 'east', $query, 0, 'buy_', agentFilter: $role,
        params: [':location' => 'east', ':agent' => $role]), true)['inline_keyboard'];
    check(count($buttons) === 4 && $buttons[1][2]['text'] === number_format($amount) . ' تومان',
        'Telegram shows the charged price and shared product for ' . $role);
}
check(!AgentCashbackKeyboards::rx_product_allows_agent($plans[2], 'n2'), 'Excluded tiers cannot open a restricted offer');
check(AgentCashbackKeyboards::rx_product_allows_agent(['agent' => 'allusers'], 'n2'), 'Legacy all-groups value remains valid');

[$error] = ProducteditRequestHelpers::fx_product_edit_save($pdo, $plans[1], (string) $plans[1]['id'], [
    'name_product' => 'subset', 'price_product' => '170000', 'role_price' => ['n' => '0', 'n2' => ''],
    'Volume_constraint' => '20', 'Service_time' => '45', 'purchase_groups' => ['', 'n', 'n2'], 'Location_csv' => 'east', 'note' => '',
]);
check(!$error, 'Editing updates tier prices and audience together');
$updated = Products::nmProductByCodeForPanel($pdo, $plans[1]['code_product'], 'east', 'n');
check($updated && (int) ExchangePricing::fxApplyToProduct($updated, [], 'n')['price_product'] === 0, 'Explicit zero is free for a selected group');
check((int) ExchangePricing::fxApplyToProduct($updated, [], 'n2')['price_product'] === 170000, 'Blank group price inherits the new base');
$editedCoverage = CatalogCoverage::summarize([$updated], [], ['east' => 'rebecca']);
check($editedCoverage['tiers']['n']['override'] === 1 && $editedCoverage['tiers']['n2']['base'] === 1
    && $editedCoverage['tiers']['f']['offered'] === 0 && $editedCoverage['override_review'] === 0,
    'Edited zero stays an override while the omitted tier price inherits');

check(!Products::nmProductByCodeForPanel($pdo, $updated['code_product'], 'east', 'f'), 'Existing products leave the excluded group immediately on edit');
[$error] = ProducteditRequestHelpers::fx_product_edit_save($pdo, $updated, (string) $updated['id'], [
    'name_product' => 'subset', 'price_product' => '999', 'role_price' => ['n' => '10'],
    'Volume_constraint' => '20', 'Service_time' => '-1', 'purchase_groups' => ['f'], 'Location_csv' => 'east', 'note' => '',
]);
$afterInvalidEdit = $pdo->query('SELECT price_product, role_prices, agent FROM product WHERE id = ' . (int) $updated['id'])->fetch();
check($error && (int) $afterInvalidEdit['price_product'] === 170000 && $afterInvalidEdit['agent'] === 'n,n2'
    && (int) json_decode($afterInvalidEdit['role_prices'], true)['n'] === 0, 'An invalid product edit leaves all prices and audiences intact');
check(str_contains(CatalogKeyboard::timeCategories($pdo, $texts, 'east', 'n2'), 'producttime_45'),
    'Telegram duration filters include arbitrary configured plan periods');

$panel = ['mainvolume' => '{"f":1,"n":5,"n2":20}', 'maxvolume' => '{"f":20,"n":100,"n2":300}'];
check(ExtraVolumeLimits::forRole($panel, 'n2') === [20, 300], 'Volume limits use the advanced reseller settings');
foreach ([19, 20, 300, 301] as $amount) {
    check((ExtraVolumeLimits::error($panel, 'n2', $amount) === null) === in_array($amount, [20, 300], true), 'Extra traffic boundary ' . $amount);
}
check(ExtraVolumeLimits::error($panel, 'n', 5) === null && ExtraVolumeLimits::error($panel, 'f', 21) !== null,
    'Customer and reseller settings are independent');
check(ProductPage::create($pdo, $base + ['purchase_groups' => ['f']], '') === null, 'Blank product names can still be generated');
$generated = $pdo->query("SELECT name_product FROM product ORDER BY id DESC LIMIT 1")->fetchColumn();
check((bool) preg_match('/^پیش‌فرض 20 گیگ 45 روز \[[0-9a-f]{16}\]$/uD', $generated), 'Generated catalog names retain their own storage format');

$beforePreview = $pdo->query('SELECT * FROM product ORDER BY id')->fetchAll();
$scenario = CostPricePreview::calculate('۱۰۰۰۰', '٢٥٠٠', 'margin', '۲۰۰۰', '۵۰۰');
check($scenario['total_toman'] === '12500' && $scenario['price_toman'] === '16000'
    && $scenario['difference_toman'] === '3500' && $scenario['achieved_margin_bp'] === '2188', 'Manual scenario has exact independent inputs');
check($beforePreview === $pdo->query('SELECT * FROM product ORDER BY id')->fetchAll(),
    'A scenario preserves every persisted catalog field');
foreach (['administrator', 'support', 'seller'] as $role) {
    $actor = ['id_admin' => '999', 'rule' => $role];
    check(PanelAccess::allows($actor, 'product.php') && PanelAccess::allows($actor, 'subscriptions.php') === ($role === 'administrator')
        && PanelAccess::allows($actor, 'product.php', 'POST') === ($role === 'administrator'),
        'The existing product management permission stays distinct from catalog visibility for ' . $role);
}
echo "Product creation and edits, role catalogs and extra traffic boundary checks passed.\n";
