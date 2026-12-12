<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Pages\ConnectionGuides;
use Faoxima\Admin\Web\Pages\DirectCryptoSettings;
use Faoxima\Admin\Web\Pages\FinancePage;
use Faoxima\Admin\Web\Pages\PanelEngagement;
use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Support\Logviewer;
use Faoxima\Admin\Web\Support\PanelAccess;
use Faoxima\Admin\Web\Support\PanelNavigation;
use Faoxima\Admin\Web\Support\SettingsFieldIndex;
use Faoxima\Payments\Crypto\ManualCrypto;
use Faoxima\Payments\Gateways\Credentials;
use Faoxima\Payments\Gateways\Nowpayments\Client as NowPayments;
use Faoxima\Telegram\Keyboard\CatalogMenus;
use Faoxima\Telegram\Routing\ConversationRoutes;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/jdf.php';
restore_exception_handler();

function check(bool $result, string $message): void
{
    if (!$result) {
        throw new RuntimeException($message);
    }
}

function rejects(callable $action, string $message): void
{
    try {
        $action();
    } catch (InvalidArgumentException $expected) {
        return;
    }
    throw new RuntimeException($message);
}

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MariaDB/MySQL database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);
$pdo->exec("SET time_zone = '+03:30'");
$pdo->exec("CREATE TABLE fx_activity (user_id VARCHAR(40), occurred_at BIGINT, kind VARCHAR(40), state VARCHAR(20),
    actor_kind VARCHAR(20), actor_id VARCHAR(40), channel VARCHAR(20), source_table VARCHAR(40), source_id VARCHAR(40),
    phase VARCHAR(2), details TEXT) ENGINE=InnoDB");

$admin = ['id_admin' => '101', 'username' => 'owner', 'rule' => 'administrator',
    'password_hash' => password_hash('owner-fixture-administrator', PASSWORD_DEFAULT), 'iplogin' => null];
$staff = ['id_admin' => '102', 'username' => 'staff', 'rule' => 'support', 'password_hash' => 'fixture-hash'];

check(PanelAccess::allows($admin, 'reports.php') && !PanelAccess::allows($staff, 'reports.php')
    && PanelAccess::allows($staff, 'tickets.php', 'POST', '101', 'reply')
    && !PanelAccess::allows($staff, 'tickets.php', 'POST', '101', 'filter_delete') && !PanelAccess::allows($staff, 'user.php', 'POST'),
    'Report access and staff write access are checked independently');
check(PanelNavigation::search($staff, '101', 'گزارش') === [] && PanelNavigation::search($admin, '101', 'گزارش') !== [],
    'Navigation search follows the same permissions');
$adminAreas = PanelNavigation::areas($admin, '101');
$staffAreas = PanelNavigation::areas($staff, '101');
$routes = array_merge(...array_map(static fn (array $group): array => array_column($group[2], 0), PanelNavigation::groups($admin, '101')));
check(count($routes) === count(array_unique($routes)) && array_diff($routes, array_map('basename', glob(dirname(__DIR__, 2) . '/panel/*.php'))) === [],
    'Each directory page appears once and resolves to an actual panel route');
check(PanelAccess::allows($staff, 'workspace.php') && !PanelAccess::allows($staff, 'workspace.php', 'POST')
    && !isset($staffAreas['monitoring'], $staffAreas['settings']) && isset($adminAreas['monitoring'], $adminAreas['settings']),
    'The directory exposes only usable areas and remains read-only for staff');
check(PanelNavigation::area('productedit.php') === 'sales'
    && PanelNavigation::search($admin, '101', 'آموزش دانلود')[0]['url'] === 'guides.php'
    && PanelNavigation::search($admin, '101', 'آمادگی فروش')[0]['url'] === 'readiness.php'
    && PanelNavigation::search($staff, '101', 'آمادگی فروش') === [], 'Search ranks titles and matches contextual terms without leaking admin pages');
check(PanelNavigation::area('discounts.php') === 'sales' && PanelNavigation::area('agent_requests.php') === 'customers'
    && PanelNavigation::area('trust_channel.php') === 'settings' && PanelNavigation::selected('order.php', 'invoice.php'),
    'Submenu groups and detail pages lead back to the owning tool');
check(PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'https://panel.test', 'HTTP_HOST' => 'panel.test', 'HTTPS' => 'on'])
    && !PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'http://panel.test', 'HTTP_HOST' => 'panel.test', 'HTTPS' => 'on'])
    && !PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'https://sibling.test', 'HTTP_HOST' => 'panel.test', 'HTTP_SEC_FETCH_SITE' => 'same-site']),
    'Origin checks restrict cross-site writes, including sibling domains and mismatched scheme');
$proxied = ['HTTP_ORIGIN' => 'https://panel.test', 'HTTP_HOST' => 'backend.internal:8080'];
check(PanelAccess::sameOriginPost($proxied + ['HTTP_SEC_FETCH_SITE' => 'same-origin'])
    && PanelAccess::sameOriginPost($proxied, 'https://panel.test/')
    && !PanelAccess::sameOriginPost($proxied + ['HTTP_X_FORWARDED_HOST' => 'panel.test'])
    && !PanelAccess::sameOriginPost($proxied + ['HTTP_SEC_FETCH_SITE' => 'cross-site'], 'https://panel.test'),
    'Public origins work behind a proxy without trusting forwarded Host or allowing a cross-site POST');
check(PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'same-origin'])
    && PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'null'])
    && !PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'null', 'HTTP_SEC_FETCH_SITE' => 'cross-site'])
    && !PanelAccess::sameOriginPost(['HTTP_ORIGIN' => 'https://sender.test/path', 'HTTP_SEC_FETCH_SITE' => 'same-origin']),
    'An opaque origin may proceed to the session token check while malformed and cross-site origins are denied');
check(WebAccess::allowsIp('["2001:db8::1"]', '2001:0db8:0:0:0:0:0:1', [\Faoxima\Admin\Web\Support\Csrf::class, 'fx_admin_decode_ip_entries']),
    'Equivalent IPv6 spellings match the IP policy');
$sessionDirectory = sys_get_temp_dir() . '/faoxima-test-session-' . bin2hex(random_bytes(6));
check(mkdir($sessionDirectory, 0700), 'The isolated session directory is available');
session_save_path($sessionDirectory);
check(session_start(), 'The fixture session starts successfully');
PanelAccess::authenticate($admin);
$now = (int) $_SESSION['panel_last_seen'];
check(PanelAccess::sessionValid($_SESSION, $admin, $now) && !PanelAccess::sessionValid($_SESSION, $admin, $now + 1800)
    && !PanelAccess::sessionValid($_SESSION, array_replace($admin, ['rule' => 'support']), $now)
    && !PanelAccess::sessionValid($_SESSION, array_replace($admin, ['password_hash' => 'rotated']), $now),
    'Idle expiry, role changes and password rotation revoke the existing session');
session_destroy();
rmdir($sessionDirectory);

$pdo->exec('CREATE TABLE admin (id_admin VARCHAR(30) PRIMARY KEY, username VARCHAR(70), rule VARCHAR(40),
    password_hash VARCHAR(255), iplogin VARCHAR(200)) ENGINE=InnoDB');
$pdo->prepare('INSERT INTO admin (id_admin, username, rule, password_hash, iplogin) VALUES (?, ?, ?, ?, ?)')
    ->execute(array_values($admin));
$pdo->exec("CREATE TABLE setting (Channel_Report VARCHAR(30), daywarn VARCHAR(20), redis_enabled VARCHAR(20)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO setting VALUES ('-10012345','2','0')");
$pdo->exec("CREATE TABLE topicid (report VARCHAR(30) PRIMARY KEY, idreport VARCHAR(20)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO topicid VALUES ('buyreport','0')");
$pdo->exec("CREATE TABLE departman (id INT AUTO_INCREMENT PRIMARY KEY, name_departman VARCHAR(200), idsupport VARCHAR(40)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO departman (name_departman, idsupport) VALUES ('General','101')");
$sections = PanelSettings::sections();
$settingsEntries = SettingsFieldIndex::entries($adminAreas);
$settingsByUrl = array_column($settingsEntries, null, 'url');
check(count($settingsEntries) === count($settingsByUrl) && SettingsFieldIndex::entries($staffAreas) === [],
    'Settings destinations are unique and available only for roles with access');
$renderSettings = static function (string $selected, array $section, string $sectionUrl): string {
    $values = [];
    foreach ($section[3] as $name => [$type, $label, $limits]) {
        $values[$name] = $type === 'select' ? array_key_first($limits) : '123';
    }
    $sessionKey = 'synthetic-settings-index';
    $sheetNote = $error = '';
    $fieldGroups = [['Synthetic settings', array_keys($values), true]];
    $escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ob_start();
    require dirname(__DIR__, 2) . '/panel/lib/settings-sheet.php';
    return ob_get_clean();
};
$expectedDestinations = 0;
foreach ($sections as $sectionName => $section) {
    [$title, , $store, $fields] = $section;
    $privateSection = in_array($sectionName, ['keys', 'topics'], true);
    $route = ($store === 'payment' ? 'finance.php' : 'settings.php') . '?section=' . $sectionName;
    $sectionAnchor = SettingsFieldIndex::sectionAnchor($sectionName);
    if (!$privateSection) {
        check($sectionAnchor !== null && isset($settingsByUrl["$route#$sectionAnchor"]), "Missing section destination: $sectionName");
        $expectedDestinations++;
        $sheet = $renderSettings($sectionName, $section, $route);
    } else {
        check($sectionAnchor === null, "Excluded section indexed: $sectionName");
    }
    foreach ($fields as $field => [$type, $label]) {
        $anchor = SettingsFieldIndex::fieldAnchor($sectionName, $field, $type);
        $eligible = !$privateSection && in_array($type, ['select', 'number', 'flags', 'role_money'], true)
            && !str_starts_with($field, 'help');
        if ($eligible) {
            $expectedDestinations++;
            check($anchor !== null && ($settingsByUrl["$route#$anchor"]['title'] ?? null) === $label,
                "Missing eligible field destination: $sectionName/$field");
            $rendered = 'id="' . $anchor . '" tabindex="-1" data-settings-anchor';
            check(substr_count($sheet, $rendered) === 1 && preg_match('~' . preg_quote($rendered, '~')
                . '[\s\S]*?name="settings\[' . preg_quote($field, '~') . '\]~', $sheet) === 1,
                "Indexed destination lacks its actual editor control: $sectionName/$field");
        } else {
            check($anchor === null, "Excluded field indexed: $sectionName/$field");
        }
    }
}
check(count($settingsEntries) === $expectedDestinations, 'Only allowlisted section and field metadata enters header search');
$key = 'fixture-key';
$topicsBefore = PanelSettings::revision(PanelSettings::values($pdo, $sections['topics']), $key);
$reportBefore = PanelSettings::revision(PanelSettings::values($pdo, $sections['reporting']), $key);
check(PanelSettings::save($pdo, 'reporting', $sections['reporting'], ['Channel_Report' => '-10068745'], $reportBefore, $key, $admin) === 1,
    'The reporting destination updates transactionally');
rejects(static fn () => PanelSettings::save($pdo, 'topics', $sections['topics'], ['buyreport' => '12'], $topicsBefore, $key, $admin),
    'A topic form for the previous report group remains stale when topic IDs were already empty');
$single = PanelEngagement::rows($pdo, 'departments')[0];
rejects(static fn () => PanelEngagement::save($pdo, 'departments', [
    'id' => (string) $single['id'], 'revision' => PanelEngagement::revision($single, $key), 'action' => 'remove',
], $admin, $key, ''), 'The only ticket department is protected');
PanelEngagement::save($pdo, 'departments', [
    'id' => '', 'revision' => PanelEngagement::revision(null, $key), 'action' => 'save', 'title' => 'Billing', 'target' => '۱۰۱',
], $admin, $key, '');
check(count(PanelEngagement::rows($pdo, 'departments')) === 2
    && (int) $pdo->query("SELECT COUNT(*) FROM fx_activity WHERE source_table = 'panel_settings'")->fetchColumn() === 2,
    'The added department and its activity record are saved together');

$pdo->exec("CREATE TABLE PaySetting (NamePay VARCHAR(150) PRIMARY KEY, ValuePay TEXT NOT NULL)
    ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO PaySetting VALUES ('cartstatus', 'oncard'), ('cardnumber','1111111111111111'),
    ('minbalancecart','25000'), ('maxbalancecart','80000'), ('minbalance','20000'), ('maxbalance','1000000'), ('sbv_status','off')");
$pdo->exec("INSERT INTO PaySetting VALUES ('digistatus','offdigi'), ('minbalancedigitaltron','50000'), ('maxbalancedigitaltron','80000'),
    ('api_nowpayment',' NONE '), ('marchent_tronseller','legacy-fixture-key')");
$pdo->exec("CREATE TABLE crypto_wallets (id INT AUTO_INCREMENT PRIMARY KEY, currency VARCHAR(20) UNIQUE,
    network VARCHAR(20), wallet_address VARCHAR(255) NOT NULL, label VARCHAR(255), enabled TINYINT NOT NULL,
    wallet_memo VARCHAR(255), verification_mode ENUM('automated','manual'), min_irt BIGINT DEFAULT 20000,
    max_irt BIGINT DEFAULT 100000000) ENGINE=InnoDB");
define('RX_APP_RUNTIME_LOADED', true);
check(!Credentials::configured(' NONE ') && !Credentials::configured(' 0 ') && !Credentials::configured('ثبت نشده')
    && Credentials::configured('valid-fixture-key') && NowPayments::apiKey() === 'legacy-fixture-key',
    'Known credential placeholders appear empty and a saved legacy NowPayments key remains usable');
check(ManualCrypto::crypto_payment_label('💵 واریز رمزارز ترون') === '🪙 واریز مستقیم رمزارز'
    && ManualCrypto::crypto_payment_label('متن سفارشی') === 'متن سفارشی',
    'The stock direct-payment label is corrected while custom labels are respected');
check(ManualCrypto::crypto_validate_address('EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDs', 'TON')
    && !ManualCrypto::crypto_validate_address('EQCxE6mUtQJKFnGfaROTKOt1lZbDiiX1kCixRv7Nw2Id_sDa', 'TON'),
    'TON addresses require a valid mainnet checksum');
$cryptoSection = $sections['crypto'];
$cryptoRevision = PanelSettings::revision(PanelSettings::values($pdo, $cryptoSection), $key);
check(!isset($sections['payments'][3]['digistatus'])
    && ManualCrypto::crypto_create_invoice('101', 60000, 'TRX')['error'] === 'payment-disabled',
    'The finance tab and invoice admission honor the single direct-payment switch');
rejects(static fn () => PanelSettings::save($pdo, 'crypto', $cryptoSection, ['digistatus' => 'ondigi'], $cryptoRevision, $key, $admin),
    'Direct crypto cannot be enabled without an eligible wallet');
rejects(static fn () => PanelSettings::save($pdo, 'crypto', $cryptoSection, ['maxbalancedigitaltron' => '40000'], $cryptoRevision, $key, $admin),
    'The crypto global range cannot be reversed');
$wallet = DirectCryptoSettings::wallets($pdo)['USDT_BEP20'];
$walletInput = ['currency' => 'USDT_BEP20', 'address' => '0x' . str_repeat('0', 40), 'enabled' => '1',
    'verification_mode' => 'manual',
    'revision' => PanelSettings::revision($wallet, $key)];
rejects(static fn () => DirectCryptoSettings::save($pdo, $walletInput, $key, $admin), 'The zero BEP20 address is rejected');
$walletInput['address'] = '0x' . str_repeat('a', 40);
DirectCryptoSettings::save($pdo, $walletInput, $key, $admin);
rejects(static fn () => DirectCryptoSettings::save($pdo, $walletInput, $key, $admin), 'An outdated wallet form cannot repeat a write');
check(PanelSettings::save($pdo, 'crypto', $cryptoSection, ['digistatus' => 'ondigi'], $cryptoRevision, $key, $admin) === 1,
    'A saved wallet makes direct crypto eligible for activation');
PanelSettings::clearCache('payment');
check(ManualCrypto::crypto_active_wallets($pdo)[0]['verification_mode'] === 'manual'
    && ManualCrypto::crypto_create_invoice('101', 49999, 'USDT_BEP20')['error'] === 'below-min'
    && ManualCrypto::crypto_create_invoice('101', 80001, 'USDT_BEP20')['error'] === 'above-max',
    'Manual BEP20 uses the global min and max on invoice creation');
$walletInput['revision'] = PanelSettings::revision(DirectCryptoSettings::wallets($pdo)['USDT_BEP20'], $key);
$walletInput['enabled'] = '0';
DirectCryptoSettings::save($pdo, $walletInput, $key, $admin);
check(ManualCrypto::crypto_active_wallets($pdo) === [] && !isset(ManualCrypto::crypto_manual_currencies()['USDT_BEP20'])
    && isset(ManualCrypto::crypto_manual_currencies(true)['USDT_BEP20']),
    'Disabling a wallet stops checkout and keeps old invoices in the manual receipt flow');
$pdo->exec("CREATE TABLE card_number (id INT AUTO_INCREMENT PRIMARY KEY, cardnumber VARCHAR(25) UNIQUE, namecard VARCHAR(160),
    is_active TINYINT NOT NULL, is_visible TINYINT NOT NULL, created_at INT NOT NULL) ENGINE=InnoDB");
$pdo->exec("CREATE TABLE card_whitelist (card_id INT, user_id VARCHAR(40)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO card_number (cardnumber,namecard,is_active,is_visible,created_at)
    VALUES ('2222222222222222','Existing bank card',1,1,1)");
$pdo->exec("INSERT INTO card_whitelist (card_id,user_id) VALUES (1,'102')");
$cardSection = $sections['cards'];
$cardValues = PanelSettings::values($pdo, $cardSection);
check($cardValues['Cartstatus'] === 'oncard' && !array_key_exists('cardnumber', $cardValues),
    'The card payment switch follows the same key lookup as the runtime and omits the unused single-card setting');
$cards = FinancePage::cards($pdo);
check(count($cards) === 1 && $cards[0]['cardnumber'] === '2222222222222222' && (int) $cards[0]['allowed_users'] === 1,
    'The web panel reads cards and restrictions from the checkout tables');
$revision = PanelSettings::revision($cardValues, $key);
rejects(static fn () => PanelSettings::save($pdo, 'cards', $cardSection, ['minbalancecart' => '۹۰۰۰۰'], $revision, $key, $admin),
    'An inconsistent card limit is rejected');
rejects(static fn () => PanelSettings::save($pdo, 'cards', $cardSection, ['sbv_status' => 'on'], $revision, $key, $admin),
    'Forapp activation requires its existing API key');
check(PanelSettings::save($pdo, 'cards', $cardSection, ['Cartstatus' => 'offcard', 'card_display_mode' => 'direct'], $revision, $key, $admin) === 2
    && $pdo->query("SELECT ValuePay FROM PaySetting WHERE NamePay='cartstatus'")->fetchColumn() === 'offcard',
    'Settings update the original PaySetting row and initialize the real card selection option');
$newInput = ['card_id' => '', 'number' => '۳۳۳۳-۳۳۳۳-۳۳۳۳-۳۳۳۳', 'holder' => 'New bank card', 'active' => '0',
    'revision' => FinancePage::cardRevision(null, $key)];
$id = FinancePage::saveCard($pdo, $newInput, $admin, $key);
$created = array_column(FinancePage::cards($pdo), null, 'id')[$id];
check($created['cardnumber'] === '3333333333333333' && (int) $created['is_active'] === 0,
    'A card added in the panel is saved in checkout storage with its requested state');
rejects(static fn () => FinancePage::saveCard($pdo, $newInput, $admin, $key), 'Duplicate card numbers cannot be created');
$editCard = ['card_id' => $id, 'number' => '4444444444444444', 'holder' => 'Updated bank name', 'active' => '1',
    'revision' => FinancePage::cardRevision($created, $key)];
FinancePage::saveCard($pdo, $editCard, $admin, $key);
rejects(static fn () => FinancePage::saveCard($pdo, $editCard, $admin, $key), 'A stale card form cannot repeat a write');
$updated = array_column(FinancePage::cards($pdo), null, 'id')[$id];
check((int) $updated['is_active'] === 1 && $updated['cardnumber'] === $created['cardnumber']
    && !$pdo->query("SELECT 1 FROM fx_activity WHERE details LIKE '%3333333333333333%'")->fetchColumn(),
    'Updating card metadata preserves the payment-card identity and keeps the full number out of the audit');

require_once dirname(__DIR__, 2) . '/panel/lib/logviewer.php';
$log = str_repeat("x\n", 262144) . "latest one\nlatest two\n";
$logPath = tempnam(sys_get_temp_dir(), 'faoxima-log-');
try {
    file_put_contents($logPath, $log);
    check(iterator_count(Logviewer::lv_parse_chunk($log, 0, false)) === 262146, 'Dense logs are parsed without buffering all rows');
    $filters = Logviewer::lv_parse_filters([]);
    $logs = Logviewer::lv_read_page(['abs' => $logPath, 'rel' => 'logs/test.log'], null, 2, $filters, LV_PAGE_BUDGET);
    check(array_column($logs['events'], 'msg') === ['latest two', 'latest one'] && $logs['next'] === 524288,
        'Dense log pagination returns the latest matching events in reverse order');
    $older = Logviewer::lv_read_page(['abs' => $logPath, 'rel' => 'logs/test.log'], $logs['next'], 1, $filters, LV_PAGE_BUDGET);
    check($older['events'][0]['msg'] === 'x', 'The next cursor leads to older events without skipping or repeating the boundary');
    file_put_contents($logPath, '');
    $empty = Logviewer::lv_read_page(['abs' => $logPath, 'rel' => 'logs/test.log'], $logs['next'], 2, $filters, LV_PAGE_BUDGET);
    check($empty['events'] === [] && $empty['reset'] === true, 'An emptied or rotated file is handled without a read error');
} finally {
    unlink($logPath);
}

$pdo->exec("CREATE TABLE Payment_report (id INT PRIMARY KEY, \x60time\x60 VARCHAR(60), at_updated VARCHAR(60), id_user VARCHAR(30),
    payment_Status VARCHAR(30), Payment_Method VARCHAR(50), price VARCHAR(30)) ENGINE=InnoDB");
$pdo->exec("INSERT INTO Payment_report VALUES
       (1,'2025/03/20 23:59:58','2025/03/21 00:00:00','101','paid','cart to cart','45000'),
       (2,'2025/03/21 23:59:59',NULL,'102','Unpaid','cart to cart','66000'),
       (3,'2025/03/22 00:00:00',NULL,'103','paid','cart to cart','80000'),
       (4,'2025/03/21 12:00:00',NULL,'104','paid','add balance by admin','120000'),
       (5,'2025/03/21 10:00:00',NULL,'105','paid','زرین‌پال','20000')");
$paymentDay = ['tab' => 'payments', 'period' => 'custom', 'from' => '۱۴۰۴/۰۱/۰۱', 'to' => '2025-03-21'];
$matched = PanelReport::load($pdo, PanelReport::filters($paymentDay + ['dimension' => 'cart to cart']));
check((int) $matched['all']['quantity'] === 2 && (int) $matched['all']['net'] === 45000
    && $matched['trend'][0]['bucket'] === '2025-03-21', 'Local day includes both endpoints correctly and records receipts on settlement day');
$records = PanelReport::load($pdo, PanelReport::filters($paymentDay + ['dimension' => 'cart to cart']), 10)['records'];
check($records['page'] === 1 && array_column($records['rows'], 'reference') == [2, 1]
    && array_sum(array_column($records['rows'], 'amount')) == 45000, 'Drill-down rows match the filtered total and settlement dates');
$members = PanelReport::load($pdo, PanelReport::filters($paymentDay + ['dimension' => 'cart to cart']), 1, 'members')['records'];
check($members['total'] === 2 && array_column($members['rows'], 'reference') == [102, 101], 'Unique user drill-down returns exactly one row per user');
check(PanelReport::load($pdo, PanelReport::filters($paymentDay), 1, 'outgoing')['records']['total'] === 0, 'Outgoing drill-down keeps the filter and excludes non-debits');
$unpaid = PanelReport::load($pdo, PanelReport::filters($paymentDay + ['kind' => 'unpaid', 'dimension' => 'cart to cart']));
check((int) $unpaid['all']['quantity'] === 1 && (int) $unpaid['all']['net'] === 0, 'Status and method compose and unpaid amounts do not become income');
$all = PanelReport::load($pdo, PanelReport::filters($paymentDay));
check((int) $all['all']['net'] === 65000, 'Administrative wallet credit is excluded from external receipts');
rejects(static fn () => PanelReport::filters(['period' => 'custom', 'from' => '۱۴۰۴/۱۲/۳۱', 'to' => '۱۴۰۴/۱۲/۳۱']), 'Invalid Jalali dates are rejected');
$cohort = PanelReport::filters(['tab' => 'cohorts', 'kind' => 'staff', 'dimension' => 'example']);
check($cohort['tab'] === 'cohorts' && $cohort['kind'] === '' && $cohort['dimension'] === '',
    'Cohorts reuse report dates without accepting personal segmentation dimensions');
check(array_keys(PanelReport::TABS) === ['sales', 'manual_sales', 'payments', 'wallet', 'users', 'activity', 'cohorts',
    'repeat_purchases', 'purchase_recency', 'wallet_accounting', 'purchase_retention'],
    'All legacy tabs are preserved and retention is linked');
rejects(static fn () => PanelReport::load($pdo, $cohort, 1, 'members'), 'Cohorts do not provide underlying records');
rejects(static fn () => PanelReport::downloadRecords($pdo, $cohort, 'members'), 'Cohorts cannot export underlying records');
rejects(static fn () => PanelReport::downloadCsv($cohort, []), 'Cohorts have no CSV export');
$repeat = PanelReport::filters(['tab' => 'repeat_purchases', 'kind' => ['forged'], 'dimension' => 'example']);
check($repeat['tab'] === 'repeat_purchases' && $repeat['kind'] === '' && $repeat['dimension'] === '',
    'Repeat purchases use period filters only');
rejects(static fn () => PanelReport::load($pdo, $repeat, 1, 'members'), 'Repeat purchases reject the underlying records view');
rejects(static fn () => PanelReport::downloadRecords($pdo, $repeat, 'members'), 'Repeat purchases reject records export');
rejects(static fn () => PanelReport::downloadCsv($repeat, []), 'Repeat purchases reject summary export');

$recency = PanelReport::filters(['tab' => 'purchase_recency', 'kind' => ['forged'], 'dimension' => 'example']);
check($recency['tab'] === 'purchase_recency' && $recency['kind'] === '' && $recency['dimension'] === '',
    'Purchase recency uses period filters only');
rejects(static fn () => PanelReport::load($pdo, $recency, 1, 'members'), 'Purchase recency rejects the underlying records view');
rejects(static fn () => PanelReport::downloadRecords($pdo, $recency, 'members'), 'Purchase recency rejects records export');
rejects(static fn () => PanelReport::downloadCsv($recency, []), 'Purchase recency rejects summary export');

$walletAccounting = PanelReport::filters(['tab' => 'wallet_accounting', 'kind' => 'forged', 'dimension' => ['forged']]);
check($walletAccounting['kind'] === '' && $walletAccounting['dimension'] === ''
    && \Faoxima\Admin\Reporting\ReportViewContext::activeFilters($walletAccounting) === ['tab' => 'wallet_accounting'],
    'Wallet accounting accepts only aggregate temporal scope');
rejects(static fn () => PanelReport::load($pdo, $walletAccounting, 1, 'members'), 'Wallet accounting rejects the underlying records view');
rejects(static fn () => PanelReport::downloadRecords($pdo, $walletAccounting, ''), 'Wallet accounting rejects records export');
rejects(static fn () => PanelReport::downloadCsv($walletAccounting, []), 'Wallet accounting rejects summary export');
check(PanelReport::load($pdo, $walletAccounting)['wallet_accounting']['state'] === 'unavailable',
    'Missing accounting source is unavailable alongside unchanged payment results');

$retention = PanelReport::filters(['tab' => 'purchase_retention', 'kind' => 'forged', 'dimension' => ['forged']]);
check($retention['kind'] === '' && $retention['dimension'] === ''
    && \Faoxima\Admin\Reporting\ReportViewContext::activeFilters($retention) === ['tab' => 'purchase_retention'],
    'Purchase retention accepts only aggregate temporal scope');
rejects(static fn () => PanelReport::filters(['tab' => 'purchase_retention', 'period' => ['forged']]), 'Purchase retention rejects malformed periods');
rejects(static fn () => PanelReport::load($pdo, $retention, 1, 'members'), 'Purchase retention rejects the underlying records view');
rejects(static fn () => PanelReport::downloadRecords($pdo, $retention, 'members'), 'Purchase retention rejects records export');
rejects(static fn () => PanelReport::downloadCsv($retention, []), 'Purchase retention rejects summary export');

$pdo->exec('CREATE TABLE help (id INT AUTO_INCREMENT PRIMARY KEY, name_os VARCHAR(149), category VARCHAR(149),
    Description_os TEXT, Media_os VARCHAR(1000), type_Media_os VARCHAR(20), app_title VARCHAR(200), app_link TEXT) ENGINE=InnoDB');
$newGuide = ['id' => '', 'action' => 'save', 'revision' => PanelSettings::revision([], $key), 'name_os' => 'راهنمای آزمون',
    'category' => 'اندروید', 'Description_os' => 'تنظیمات اتصال', 'type_Media_os' => 'photo',
    'Media_os' => 'TEST_PRIVATE_FILE_ID', 'app_link' => 'https://downloads.example.test/setup'];
rejects(static fn () => ConnectionGuides::save($pdo, array_replace($newGuide, ['app_link' => 'file:///etc/hosts']), $key, '101'),
    'Guide links cannot use file URLs');
ConnectionGuides::save($pdo, $newGuide, $key, '101');
$guide = ConnectionGuides::listing($pdo, 'اندروید', 1)['rows'][0];
check($guide['name_os'] === 'راهنمای آزمون' && $guide['Media_os'] === 'TEST_PRIVATE_FILE_ID'
    && ConnectionGuides::listing($pdo, '%', 1)['count'] === 0, 'Guide rows use the bot schema and literal search terms');
$longCategory = str_repeat('آموزش', 9);
$pdo->prepare('UPDATE help SET category = ? WHERE id = ?')->execute([$longCategory, $guide['id']]);
$keyboard = json_decode(CatalogMenus::help($pdo, 'بازگشت'), true, flags: JSON_THROW_ON_ERROR);
$button = $keyboard['inline_keyboard'][0][0];
$matched = [];
check($button['text'] === $longCategory && strlen($button['callback_data']) <= 64
    && ConversationRoutes::help($button['callback_data'], '', [], $matched) === 'help_category_id'
    && $matched[1] === (string) $guide['id']
    && ConversationRoutes::help('helpctgoryـاندروید', '', [], $matched) === 'help_category',
    'Long guide categories fit Telegram callback limits while existing buttons remain routable');
$pdo->prepare('UPDATE help SET category = ? WHERE id = ?')->execute([$guide['category'], $guide['id']]);
rejects(static fn () => ConnectionGuides::save($pdo, $newGuide, $key, '101'), 'A duplicate guide title is rejected');
$edit = array_replace($newGuide, ['id' => (string) $guide['id'], 'revision' => PanelSettings::revision($guide, $key),
    'name_os' => 'راهنمای جدید']);
ConnectionGuides::save($pdo, $edit, $key, '101');
rejects(static fn () => ConnectionGuides::save($pdo, $edit, $key, '101'), 'A stale version cannot overwrite a guide');
$currentGuide = ConnectionGuides::find($pdo, (string) $guide['id']);
$remove = ['id' => (string) $guide['id'], 'action' => 'remove', 'revision' => PanelSettings::revision($currentGuide, $key)];
rejects(static fn () => ConnectionGuides::save($pdo, $remove, $key, '101'), 'Deleting a guide requires confirmation');
ConnectionGuides::save($pdo, $remove + ['confirm_remove' => '1'], $key, '101');
check(ConnectionGuides::listing($pdo, '', 1)['count'] === 0
    && !$pdo->query("SELECT 1 FROM fx_activity WHERE details LIKE '%TEST_PRIVATE_FILE_ID%'")->fetchColumn(), 'Guide audit records omit media values');

echo "Admin directory access and search, guide editing, credential revocation, guarded settings, payment cards, logs and reports passed.\n";
