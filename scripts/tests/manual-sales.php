<?php

declare(strict_types=1);

use Faoxima\Admin\Keyboard\AdminBackButton;
use Faoxima\Admin\Keyboard\AdminDashboardMenu;
use Faoxima\Admin\Keyboard\SettingsMenus;
use Faoxima\Admin\Reporting\ManualSaleProvisioning;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSubscriptionRename;
use Faoxima\Admin\Reporting\PanelReport;
use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Admin\Security\TelegramAccess;
use Faoxima\Admin\Telegram\DashboardSummary;
use Faoxima\Admin\Telegram\Handlers\ManualSaleConversation;
use Faoxima\Admin\Telegram\Runtime\Dispatcher;
use Faoxima\Services\Panels\Drivers\Rebecca;
use Faoxima\Services\Panels\PanelRenewal;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\AdminSubscriptions;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Telegram\Navigation\NavParents;
use Faoxima\Telegram\Runtime\Webhook;
use Faoxima\Telegram\Support\Transport;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
require_once dirname(__DIR__, 2) . '/jdf.php';
require_once dirname(__DIR__, 2) . '/vendor/autoload.php';
require_once __DIR__ . '/core-041-rebecca-id-read.php';
restore_exception_handler();
date_default_timezone_set('Asia/Tehran');
define('RX_RN_VERIFY_DELAYS', '0');
define('RX_APP_RUNTIME_LOADED', true);
define('REFACTORED_LEGACY_ROOT', dirname(__DIR__, 2));

function checkSale(bool $ok, string $test): void
{
    if (!$ok) {
        throw new RuntimeException($test);
    }
}

function sendmessage($owner, $message, $keyboard = null, ...$args): array
{
    $GLOBALS['manualReplies'][] = [$owner, $message, $keyboard];
    return ['ok' => true];
}

function telegram($method, $args): array
{
    return ['ok' => true];
}

function Editmessagetext($owner, $messageId, $message, $keyboard, ...$args): array
{
    return sendmessage($owner, $message, $keyboard);
}

function deletemessage($chat, $message): array
{
    return ['ok' => true];
}

function sendphoto($owner, CURLFile $photo, string $caption, ?array &$delivery = null): array
{
    $path = $photo->getFilename();
    $GLOBALS['manualPhotos'][] = ['owner' => $owner, 'caption' => $caption, 'path' => $path, 'image' => file_get_contents($path)];
    $ok = empty($GLOBALS['rejectManualPhoto']);
    $delivery = ['delivery_status' => $ok ? 'completed' : 'failed'];
    return ['ok' => $ok];
}

final class FixtureManualSalePanel
{
    use PanelRenewal;

    public int $calls = 0;
    public int $renewals = 0;
    public int $resets = 0;
    public int $removals = 0;
    public bool $uncertainRemoval = false;
    public bool $softRemoval = false;
    public bool $routeMissing = false;
    public bool $uncertainRenewal = false;
    public bool $uncertain = false;
    public bool $onHold = false;
    public array $unavailableReads = [];
    public array $users = [];
    public ?Core041RebeccaFixture $rebeccaHttp = null;
    public array $rebeccaList = [];
    public ?array $rebeccaListAfterModify = null;
    public int $rebeccaListDelay = 0;
    public bool $rebeccaHideDetailId = false;
    public static array $webhookUsers = [];
    public static bool $webhookPanelUnavailable = false;

    public function __construct()
    {
        $this->users = self::$webhookUsers;
        $this->routeMissing = self::$webhookPanelUnavailable;
    }

    public function DataUser(string $panel, string $username): array
    {
        if ($panel === 'Rebecca CORE-041' && $this->rebeccaHttp !== null) {
            $wire = $this->users[$username];
            if (!$this->rebeccaHideDetailId) {
                $wire['id'] = $wire['panel_user_id'];
            }
            unset($wire['panel_user_id']);
            $this->rebeccaHttp->set([
                '/api/user/' . $username => [200, json_encode($wire, JSON_THROW_ON_ERROR)],
                '/api/users?limit=2&links=false&username=' . $username . '&offset=0'
                    => [200, json_encode($this->rebeccaList, JSON_THROW_ON_ERROR), $this->rebeccaListDelay],
            ]);
            $result = Rebecca::rebeccaGetUser($panel, $username);
            return $result['status'] ? $result['data'] + ['panel_user_id' => $result['data']['id'] ?? null]
                : ['status' => 'Unsuccessful', 'msg' => $result['msg']];
        }
        if ($this->routeMissing) {
            return ['status' => 'Unsuccessful', 'msg' => '404', 'http_code' => 404];
        }
        if (!empty($this->unavailableReads[$username])) {
            $this->unavailableReads[$username]--;
            return ['status' => 'Unsuccessful', 'msg' => 'User not found'];
        }
        return $this->users[$username] ?? ['status' => 'Unsuccessful', 'msg' => 'User not found', 'http_code' => 404];
    }

    public function createUser(string $panel, string $code, string $username, array $data, bool $rename): array
    {
        $this->calls++;
        checkSale($code === 'customvolume' && !$rename && $data['manual_management'] && $data['ip_limit'] === 2, 'The same custom IP limit and exact name reach the provider');
        $this->users[$username] = ['status' => 'active', 'username' => $username, 'data_limit' => $data['data_limit'],
            'expire' => $data['expire'], 'used_traffic' => 0, 'subscription_url' => 'https://fixture.invalid/sub/' . $username,
            'panel_user_id' => (string) (100 + $this->calls), 'note' => $data['from_id'] . ' |  | ' . $data['type']];
        if ($this->onHold) {
            $this->users[$username]['status'] = 'on_hold';
            $this->users[$username]['expire'] = null;
            $this->users[$username]['on_hold_expire_duration'] = $data['expire'] - time();
        }
        if ($this->uncertain) {
            $this->unavailableReads[$username] = 1;
            throw new RuntimeException('fixture provider timeout after creating the account');
        }
        return ['status' => 'successful', 'username' => $username, 'subscription_url' => $this->users[$username]['subscription_url']];
    }

    public function Modifyuser(string $username, string $panel, array $update): array
    {
        $this->renewals++;
        if ($panel === 'Rebecca CORE-041') {
            $this->rebeccaHttp?->append(['modify', $username, $panel]);
            if ($this->rebeccaListAfterModify !== null) {
                $this->rebeccaList = $this->rebeccaListAfterModify;
            }
        }
        $this->users[$username] = array_replace($this->users[$username], $update);
        if ($this->uncertainRenewal) {
            throw new RuntimeException('fixture timed out after the mutation');
        }
        return ['status' => true];
    }

    public function ResetUserDataUsage(string $username, string $panel): array
    {
        $this->resets++;
        if ($panel === 'Rebecca CORE-041') {
            $this->rebeccaHttp?->append(['reset', $username, $panel]);
        }
        $this->users[$username]['used_traffic'] = 0;
        return ['status' => true];
    }

    public function isPasarGuardDialect(array $panel): bool
    {
        return false;
    }

    public function RemoveUser(string $panel, string $username): array
    {
        $this->removals++;
        if ($this->uncertainRemoval) {
            return ['status' => 'successful'];
        }
        if ($this->softRemoval) {
            $this->users[$username]['status'] = 'deleted';
            return ['status' => 'successful'];
        }
        unset($this->users[$username]);
        return ['status' => 'successful'];
    }

}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MySQL or MariaDB database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$pdo->exec("CREATE TABLE user (id VARCHAR(32) PRIMARY KEY, Balance BIGINT, step VARCHAR(50), Processing_value TEXT,
    nav_state VARCHAR(64) DEFAULT 'home', step_stack TEXT,
    username VARCHAR(32) DEFAULT 'fixture', register BIGINT DEFAULT 1, codeInvitation VARCHAR(16) DEFAULT 'fixture',
    agent VARCHAR(5) DEFAULT 'f', User_Status VARCHAR(16) DEFAULT 'Active', verify INT DEFAULT 1,
    cardpayment VARCHAR(16) DEFAULT '1', affiliatescount VARCHAR(16) DEFAULT '0',
    last_message_time BIGINT DEFAULT 0, message_count INT DEFAULT 0) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO user (id, Balance, step, Processing_value) VALUES ('10',0,'home','0'),('11',0,'home','0'),('20',25000,'home','0')");
$pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(10), keyboardmain TEXT, Channel_Report VARCHAR(32),
    inlinebtnmain VARCHAR(16), roll_Status VARCHAR(16), Bot_Status VARCHAR(16))");
$pdo->exec("INSERT INTO setting VALUES ('off','','-100123','oninline','rolleoff','botstatuson')");
$pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(32), value VARCHAR(32))");
$pdo->exec("CREATE TABLE admin (id_admin VARCHAR(32), rule VARCHAR(20))");
$pdo->exec("INSERT INTO admin VALUES ('10','administrator'),('11','support')");
$pdo->exec("CREATE TABLE topicid (report VARCHAR(32), idreport INT)");
$pdo->exec("INSERT INTO topicid VALUES ('otherreport',0)");
$pdo->exec("CREATE TABLE textbot (id_text VARCHAR(32), text TEXT)");
$pdo->exec("CREATE TABLE channels (link VARCHAR(32))");
$pdo->exec("CREATE TABLE marzban_panel (id INT PRIMARY KEY, code_panel VARCHAR(20), name_panel VARCHAR(70), type VARCHAR(20),
    limit_panel VARCHAR(20), position INT, status VARCHAR(16), shop_features TEXT, conecton VARCHAR(20),
    pricecustomvolume TEXT, pricecustomtime TEXT, custom_duration_pricing TEXT,
    mainvolume TEXT, maxvolume TEXT, maintime TEXT, maxtime TEXT, fx_pricing_config TEXT)");
$pdo->exec("INSERT INTO marzban_panel (id,code_panel,name_panel,type,limit_panel,position,status,shop_features)
    VALUES (1,'r1','Rebecca Fixture','rebecca','unlimited',1,'active','{\"custom_ip_limit\":2}'),
    (2,'r2','Receipt Only','Manualsale','unlimited',2,'active',NULL)");
$volumePrices = '{"f":2000,"n":1500,"n2":1000}';
$timePrices = '{"f":1000,"n":500,"n2":0}';
$pdo->prepare("UPDATE marzban_panel SET pricecustomvolume=?, pricecustomtime=? WHERE id=1")->execute([$volumePrices, $timePrices]);
$pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(70), Service_location VARCHAR(70),
    time_sell VARCHAR(30), name_product VARCHAR(70), price_product VARCHAR(20), Volume VARCHAR(16), Service_time VARCHAR(16), Volume_unit VARCHAR(10) DEFAULT 'GB',
    Status VARCHAR(20), uuid VARCHAR(40), bottype VARCHAR(20), notifctions TEXT, ip_limit VARCHAR(20), user_info TEXT, discount_amount VARCHAR(20), discount_code VARCHAR(20))
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE Payment_report (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(32),
    id_order VARCHAR(70), id_invoice VARCHAR(100), payment_Status VARCHAR(24), Payment_Method VARCHAR(40), time VARCHAR(30),
    at_updated VARCHAR(30), price VARCHAR(20), dec_not_confirmed TEXT, direct_payment_done TINYINT)
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE service_other (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(32), username VARCHAR(70),
    type VARCHAR(40), price VARCHAR(30), value TEXT, output TEXT, status VARCHAR(20), time VARCHAR(30))
    DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TABLE cancel_service (id_invoice VARCHAR(200), id_user VARCHAR(32), status VARCHAR(20), refund_amount BIGINT, resolved_at VARCHAR(30))");

        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale (
            id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin PRIMARY KEY,
            admin_id VARCHAR(32) NOT NULL, customer_id VARCHAR(32) NULL,
            panel_code VARCHAR(64) NOT NULL, panel_name VARCHAR(300) NOT NULL, username VARCHAR(40) NOT NULL,
            gigabytes INT UNSIGNED NOT NULL, days SMALLINT UNSIGNED NOT NULL, amount BIGINT UNSIGNED NOT NULL,
            ip_limit SMALLINT UNSIGNED NOT NULL, state VARCHAR(20) NOT NULL, created_at BIGINT UNSIGNED NOT NULL,
            delivery_at BIGINT UNSIGNED NULL, paid_at BIGINT UNSIGNED NULL, payment_revision INT UNSIGNED NOT NULL DEFAULT 0,
            KEY idx_ms_admin (admin_id, created_at), KEY idx_ms_customer (customer_id, created_at),
            KEY idx_ms_outstanding (state, paid_at, created_at), KEY idx_ms_panel_user (panel_code, username)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        $pdo->exec("CREATE TABLE IF NOT EXISTS admin_manual_sale_payment (
            id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, sale_id CHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
            revision INT UNSIGNED NOT NULL, actor_id VARCHAR(32) NOT NULL, occurred_at BIGINT UNSIGNED NOT NULL,
            action VARCHAR(12) NOT NULL, amount BIGINT NOT NULL, reason VARCHAR(250) NOT NULL,
            UNIQUE KEY uniq_ms_payment (sale_id, revision), KEY idx_ms_payment_time (occurred_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
$legacy = '1111111111111111';
$regular = 'Normal-Order';
$now = time();
$knownLink = 'https://fixture.invalid/sub/legacy';
$pdo->prepare("INSERT INTO admin_manual_sale (id,admin_id,customer_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at)
    VALUES (?,'10','20','r1','Rebecca Fixture','legacy',10,10,12000,2,'delivered',?)")->execute([$legacy, $now]);
$pdo->prepare("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
    VALUES (?,1,'10',?,'received',12000,'legacy reference')")->execute([$legacy, $now]);
$pdo->prepare('UPDATE admin_manual_sale SET paid_at=?,payment_revision=1 WHERE id=?')->execute([$now, $legacy]);
$invoiceInsert = $pdo->prepare('INSERT INTO invoice (id_invoice,id_user,username,Service_location,time_sell,name_product,price_product,Volume,Service_time,Status,bottype,user_info) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
$invoiceInsert->execute([$legacy,'20','legacy','Rebecca Fixture',$now,'custom',12000,10,10,'active','admin_manual_sale',
    json_encode(['username' => 'legacy', 'subscription_url' => $knownLink, 'panel_user_id' => '201'])]);
$invoiceInsert->execute([$regular,'20','normal-svc','Rebecca Fixture',$now,'Regular plan',10000,10,10,'active','user',
    json_encode(['username' => 'normal-svc', 'subscription_url' => 'https://fixture.invalid/sub/normal-svc', 'panel_user_id' => '202'])]);

checkSale(!ManualSales::available($pdo), 'A previous installation has no manual sales');
ManualSales::install($pdo);
ManualSales::install($pdo);
checkSale(ManualSales::available($pdo) && count(ManualSaleProvisioning::panels($pdo)) === 1, 'Installation is repeatable and lists live provisioning panels only');

$APIKEY = 'local-manual-sale-fixture';
$_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] = Transport::getTelegramExpectedSecretToken();
class_alias(FixtureManualSalePanel::class, 'ManagePanel');
$webhookClick = static function (string $callback, string $sender = '10', bool $isText = false, string $chatType = 'private'): array {
    global $update, $from_id, $datain, $text, $callback_query_id, $message_id, $Chat_type, $domainhosts,
        $username, $first_name, $last_name, $admin_ids, $adminrulecheck, $rx_admin_instant_deleted, $manualReplies;
    $from_id = $sender;
    $datain = $isText ? '' : $callback;
    $text = $isText ? $callback : '';
    $Chat_type = $chatType;
    $domainhosts = 'fixture.invalid';
    $first_name = $last_name = $username = 'fixture';
    $callback_query_id = $isText ? '' : 'fixture-callback';
    $message_id = 1;
    $adminrulecheck = ['rule' => $sender === '11' ? 'support' : 'administrator'];
    $rx_admin_instant_deleted = null;
    $manualReplies = [];
    $chat = ['id' => $Chat_type === 'private' ? $sender : '-100123', 'type' => $Chat_type];
    $update = $isText ? ['message' => ['chat' => $chat, 'text' => $text]] : [
        'callback_query' => ['id' => $callback_query_id, 'data' => $callback, 'message' => ['chat' => $chat]]
    ];
    if (Webhook::run() === true && in_array($sender, $admin_ids, true)) {
        Dispatcher::run();
    }
    return $manualReplies[0] ?? [];
};
$textbotlang = json_decode(file_get_contents(dirname(__DIR__, 2) . '/text.json'), true)['fa'];
$setting = ['inlinebtnmain' => 'oninline', 'Channel_Report' => '-100123'];
$keyboardadmin = AdminDashboardMenu::build('administrator', $textbotlang, ['__rxplain__' => 1], null);
[$setting_panel, $adminPanelsMenu, $adminChannelMenu, $adminUsersMenu] = SettingsMenus::build($textbotlang, ['__rxplain__' => 1], ['__rxplain__' => 1]);
$keyboardRows = static fn ($value) => is_array($value) ? $value['inline_keyboard'] : json_decode($value, true)['inline_keyboard'];
$mainRows = $keyboardRows($keyboardadmin);
$menuCallback = $mainRows[0][0]['callback_data'];
checkSale(array_map(static fn ($row) => array_column($row, 'callback_data'), $mainRows) === [
    ['adminsale:menu'], ['admin_usershub'], ['subadmin', 'adm_orders'], ['admin_panels'], ['admin_status', 'adm_settings_hub'], ['backuser'],
] && $mainRows[0][0]['style'] === 'success' && $mainRows[5][0]['style'] === 'primary', 'The dashboard matches the requested layout and preserves the fixed colors');
$settingsReply = $webhookClick('adm_settings_hub');
$settingsRows = $keyboardRows($settingsReply[2]);
checkSale(array_column(array_merge(...$settingsRows), 'callback_data') === [
    'admin_readiness', 'admin_finance', 'admin_shop', 'admin_help', 'admin_support', 'admin_channelhub', 'admin_settings', 'set_adminmgr', 'adm_hub_main',
] && end($settingsRows)[0]['style'] === 'primary', 'The live settings callback groups the admin configuration and existing settings sections');
foreach (['finance', 'shop', 'help', 'support', 'channelhub', 'settings'] as $state) {
    checkSale(NavParents::rxNavParent($state) === 'settings_hub', 'The parent of a settings subpage is the settings hub');
}
$rootReply = $webhookClick('adm_hub_main');
checkSale(str_contains($rootReply[1] ?? '', 'خلاصهٔ هفتگی ربات') && str_contains($rootReply[1], 'این هفته')
    && !str_contains($rootReply[1], 'امروز') && !str_contains($rootReply[1], 'این ماه')
    && !str_contains($rootReply[1], 'مینی‌اپ'), 'The administrative landing page shows only this week');
$entryReply = $webhookClick('admin');
checkSale(str_contains($entryReply[1] ?? '', 'خلاصهٔ هفتگی ربات') && count($manualReplies) === 1,
    'Entering admin opens a single dashboard without the promotional and mini-app messages');
$channelsReply = $webhookClick('admin_channelhub');
$channelRows = $keyboardRows($channelsReply[2]);
checkSale(str_contains($channelsReply[1], 'تنظیمات کانال') && end($channelRows)[0]['callback_data'] === 'adm_settings_hub'
    && end($channelRows)[0]['style'] === 'primary', 'Channel settings return directly to the new settings hub');
$technicalReply = $webhookClick('admin_settings');
checkSale(str_contains($technicalReply[1], 'تنظیمات فنی') && str_contains($webhookClick('backmenu')[1] ?? '', 'تنظیمات ربات'),
    'The existing generic back callback also resolves the immediate settings parent');
$statsReply = $webhookClick('admin_status');
$statsRows = $keyboardRows($statsReply[2]);
checkSale(str_contains($statsReply[1], 'خلاصه عملکرد ربات') && str_contains($statsReply[1], 'امروز')
    && str_contains($statsReply[1], 'این ماه') && end($statsRows)[0]['callback_data'] === 'adm_hub_main',
    'Statistics retains the historical report menu and links back to the dashboard');
$legacyReturn = AdminBackButton::ensure(['inline_keyboard' => [[['text' => '🏠 بازگشت به منوی مدیریت', 'callback_data' => 'adm_hub_main']]]]);
checkSale(count($legacyReturn['inline_keyboard']) === 2 && $legacyReturn['inline_keyboard'][1][0]['callback_data'] === 'backmenu'
    && AdminBackButton::isBack(['text' => '↩️ مرحلهٔ قبل']) && !AdminBackButton::isBack(['text' => 'بازگشت وجه']),
    'Management home shortcuts retain a separate previous-step button and payment actions are preserved');

$fixtureNow = new DateTimeImmutable('2026-12-08 13:15:00 Asia/Tehran');
$periods = DashboardSummary::periods($fixtureNow);
checkSale(array_map(static fn ($time) => $time->format('Y-m-d H:i T'), $periods) === [
    'day' => '2026-12-08 00:00 +0330', 'week' => '2026-12-05 00:00 +0330', 'month' => '2026-11-22 00:00 +0330',
], 'Calendar boundaries use Tehran time, Saturday and the Jalali month');
Statistics::rx_stats_ensure_sales_history($pdo);
$pdo->beginTransaction();
$pdo->prepare("UPDATE user SET register=? WHERE id='20'")->execute([$periods['week']->getTimestamp()]);
$pdo->prepare('UPDATE invoice SET time_sell=? WHERE id_invoice=?')->execute([$periods['month']->getTimestamp(), $regular]);
$pdo->prepare('UPDATE admin_manual_sale_payment SET occurred_at=? WHERE sale_id=?')->execute([$periods['day']->getTimestamp(), $legacy]);
$paymentFixture = $pdo->prepare('INSERT INTO Payment_report (id_user,payment_Status,Payment_Method,time,at_updated,price) VALUES (?,?,?,?,?,?)');
$paymentFixture->execute(['20', 'paid', 'fixture gateway', (string) $periods['week']->getTimestamp(), null, '12345']);
$paymentFixture->execute(['20', 'paid', 'add balance by admin', (string) $periods['week']->getTimestamp(), null, '99999']);
$paymentFixture->execute(['20', 'waiting', 'fixture gateway', (string) $periods['day']->getTimestamp(), null, '11999']);
$pdo->prepare("INSERT INTO service_other (id_user,type,price,status,time) VALUES ('20','extend_user','50000','paid',?)")
    ->execute([(string) $periods['day']->getTimestamp()]);
$pdo->prepare("INSERT INTO cancel_service (id_invoice,id_user,status,refund_amount,resolved_at) VALUES (?,'20','accept',1000,?)")
    ->execute([$regular, (string) $fixtureNow->getTimestamp()]);
$dashboardReport = PanelReport::dashboardSummary($pdo, array_map(static fn ($time) => $time->getTimestamp(), $periods), $fixtureNow->getTimestamp() + 1);
checkSale((int) $dashboardReport['day']['users'] === 0 && (int) $dashboardReport['week']['users'] === 1
    && (int) $dashboardReport['month']['purchases'] === 1 && (int) $dashboardReport['week']['purchases'] === 0
    && (int) $dashboardReport['day']['renewals'] === 1 && (int) $dashboardReport['day']['net_sales'] === 49000
    && (int) $dashboardReport['month']['net_sales'] === 59000 && (int) $dashboardReport['week']['payments'] === 12345
    && (int) $dashboardReport['day']['manual_collected'] === 12000 && (int) $dashboardReport['day']['payments'] === 0,
    'Overview reconciles the distinct reporting periods and keeps receipts separate from sales, adjustments and manual collections');
$weekly = DashboardSummary::message($pdo, 'administrator', true, $fixtureNow, weeklyOnly: true);
checkSale(str_contains($weekly, '۱۴ آذر تا ۱۷ آذر') && str_contains($weekly, 'کاربر جدید <b>۱</b>')
    && str_contains($weekly, 'خرید <b>۰</b>') && str_contains($weekly, 'تمدید <b>۱</b>')
    && str_contains($weekly, '<b>۴۹,۰۰۰</b>') && str_contains($weekly, '<b>۱۲,۳۴۵</b>')
    && str_contains($weekly, '<b>۱۲,۰۰۰</b>') && !str_contains($weekly, '۵۹,۰۰۰'),
    'The weekly card contains the Tehran date range, weekly totals only and separate financial metrics');
$pdo->rollBack();
checkSale(!str_contains(DashboardSummary::message($pdo, 'support', true, $fixtureNow), 'فروش خالص')
    && !str_contains(DashboardSummary::message($pdo, 'administrator', false, $fixtureNow), 'فروش خالص'),
    'Financial dashboard values are restricted to administrators in private chat');
$pdo->exec("UPDATE user SET step='getprice' WHERE id='10'");
foreach ([$menuCallback, 'ms:menu'] as $callback) {
    $reply = $webhookClick($callback);
    $actions = array_column(array_merge(...($reply[2]['inline_keyboard'] ?? [])), 'callback_data');
    checkSale(str_contains($reply[1] ?? '', 'فروش دستی مدیریت') && in_array('adminsale:new', $actions, true)
        && in_array('adm_hub_main', $actions, true), 'New and previously sent dashboard buttons open manual sales through the webhook');
}
checkSale(str_contains($webhookClick('ms:new:20')[1] ?? '', 'نام'), 'A previously sent button opens the isolated sale');
$webhookClick($menuCallback);
foreach (['10', '20'] as $sender) {
    foreach (['myst:username:a:1', 'ms:username:a:1'] as $callback) {
        checkSale(str_contains($webhookClick($callback, $sender)[1] ?? '', 'اشتراک‌های من'), 'Subscription table navigation works for admins and customers');
    }
}

$ManagePanel = new FixtureManualSalePanel();
$access = TelegramAccess::forSender('10', ['10', '11']);
$staffAccess = TelegramAccess::forSender('11', ['10', '11']);
$command = static function (string $input, bool $callback = true, string $role = 'administrator', string $type = 'private') use ($pdo, $access, $staffAccess): void {
    $id = $role === 'support' ? '11' : '10';
    $message = ['chat' => ['type' => $type, 'id' => $id]];
    $update = $callback ? ['callback_query' => ['data' => $input, 'message' => $message, 'id' => 'test']]
        : ['message' => $message + ['text' => $input]];
    $statement = $pdo->prepare('SELECT * FROM user WHERE id=?');
    $statement->execute([$id]);
    checkSale(ManualSaleConversation::handle($pdo, $role === 'support' ? $staffAccess : $access, $role, $update, $statement->fetch(PDO::FETCH_ASSOC)),
        'Manual sale actions are handled by their isolated conversation');
};
$draft = static fn (): array => json_decode($pdo->query("SELECT Processing_value FROM user WHERE id='10'")->fetchColumn(), true) ?: [];
$findInvoice = static fn (string $id): array|false => $pdo->query("SELECT * FROM invoice WHERE id_invoice=" . $pdo->quote($id))->fetch(PDO::FETCH_ASSOC);

$pdo->prepare("UPDATE marzban_panel SET pricecustomvolume=?,pricecustomtime=?,custom_duration_pricing=?,
    mainvolume=?,maxvolume=?,maintime=?,maxtime=?,fx_pricing_config=? WHERE id=1")->execute([
    '{"n":0,"n2":1000}', '{"n":0}', '{"f":{"enabled":true,"tariffs":{"20":2100}}}',
    '{"f":1}', '{"f":100}', '{"f":1}', '{"f":30}', '{"enabled":true,"base_rate":50000,"manual_rate":60000,"round_step":1000}',
]);
checkSale(ManualSaleProvisioning::suggestedPrices($pdo, ['panel' => 'r1', 'volume' => 30, 'days' => 20])
    === ['f' => 76000, 'n' => 0, 'n2' => null], 'Suggested prices respect duration tariffs, FX rounding, configured zero and missing rates');
checkSale(ManualSaleProvisioning::suggestedPrices($pdo, ['panel' => 'r1', 'volume' => 30, 'days' => 21])['f'] === null,
    'An undefined duration does not invent a recommendation');
$pdo->prepare("UPDATE marzban_panel SET pricecustomvolume=?, pricecustomtime=?, custom_duration_pricing=NULL, fx_pricing_config=NULL WHERE id=1")
    ->execute([$volumePrices, $timePrices]);

$command('adminsale:new', true, 'support');
$command('adminsale:new', true, 'administrator', 'group');
checkSale($draft() === [], 'Staff and groups cannot create manual orders');
$command('adminsale:new');
$id = $draft()['id'];
$command('abc name', false);
checkSale($draft()['stage'] === 'name', 'Invalid text does not advance the wizard');
$command('Mehdi', false);
$command('۳۰', false);
$command('۲۰', false);
$quote = end($manualReplies)[1];
checkSale($draft()['stage'] === 'price' && !isset($draft()['price']) && ManualSales::find($pdo, $id) === null
    && str_contains($quote, 'مشتری · <b>80,000</b> تومان') && str_contains($quote, 'نماینده · <b>55,000</b> تومان')
    && str_contains($quote, 'نمایندهٔ پیشرفته · <b>30,000</b> تومان'), 'Telegram quotes all three configured rates and waits for the manual amount');
$command('۲۰۰٬۰۰۰', false);
$command('adminsale:status:' . $id . ':unpaid');
$manualPhotos = [];
$command('adminsale:finish:' . $id);
$command('adminsale:finish:' . $id);
$photo = $manualPhotos[0] ?? [];
$link = 'https://fixture.invalid/sub/mehdi';
checkSale(count($manualPhotos) === 1 && ($photo['owner'] ?? null) === '10' && str_contains($photo['caption'] ?? '', $link)
    && str_contains($photo['caption'] ?? '', 'شناسه اشتراک <code>101</code>') && str_contains($photo['caption'] ?? '', '30 گیگابایت')
    && str_contains($photo['caption'] ?? '', '20 روز') && str_contains($photo['caption'] ?? '', "\n\u{200F}🔗")
    && !str_contains($photo['caption'] ?? '', '200,000') && getimagesizefromstring($photo['image'])[2] === IMAGETYPE_PNG && !is_file($photo['path']),
    'A shareable photo has the right link, subscriber and terms but no financial details, and duplicate clicks do not resend it');
checkSale(ManualSales::find($pdo, $id)['state'] === 'delivered' && (int) ManualSales::subscription($pdo, $id)['debt'] === 200000
    && $ManagePanel->calls === 1 && !$findInvoice($id), 'Standalone issue records debt without writing a customer invoice');
checkSale((int) ManualSales::subscription($pdo, $legacy)['collected'] === 12000 && ManualSales::subscription($pdo, $legacy)['link'] === $knownLink
    && count(ManualSales::history($pdo, $legacy)) === 1, 'Migration preserves legacy links, receipts, and bindings when repeated');

$command('adminsale:lookup:renew');
$command($link, false);
$lookup = $draft();
checkSale(count($lookup['matches']) === 1 && $lookup['matches'][0]['key'] === $id, 'Renewal can locate a private subscription link');
$command('adminsale:pick:' . $lookup['id'] . ':0');
$renewal = $draft()['id'];
$ManagePanel->users['mehdi']['used_traffic'] = 30 * RX_PF_GIB;
$ManagePanel->users['mehdi']['status'] = 'expired';
$ManagePanel->users['mehdi']['expire'] = time() - 10;
$command('50', false);
$command('30', false);
$quote = end($manualReplies)[1];
checkSale($draft()['stage'] === 'price' && !isset($draft()['price']) && str_contains($quote, '50 گیگ · 30 روز')
    && str_contains($quote, '130,000') && str_contains($quote, '90,000') && str_contains($quote, '50,000'),
    'Manual renewal displays recommendations based on the panel of the selected subscription');
$command('500000', false);
$command('adminsale:status:' . $renewal . ':unpaid');
$rejectManualPhoto = true;
$command('adminsale:finish:' . $renewal);
$rejectManualPhoto = false;
checkSale(str_contains(end($manualReplies)[1], $link), 'When Telegram rejects the image the confirmed link is still shown');
$renewed = ManualSales::find($pdo, $renewal);
$state = $ManagePanel->users['mehdi'];
checkSale($renewed['subscription_id'] === $id && $renewed['order_kind'] === 'renew' && $renewed['state'] === 'delivered'
    && (int) ManualSales::subscription($pdo, $id)['debt'] === 700000 && $state['subscription_url'] === $link
    && $state['data_limit'] === 50 * RX_PF_GIB && $state['used_traffic'] === 0 && $state['status'] === 'active'
    && abs($state['expire'] - (time() + 30 * 86400)) < 10 && $ManagePanel->renewals === 1 && $ManagePanel->resets === 1,
    'Full renewal replaces volume and expiry on the same account, retains the link and creates one debt entry');
checkSale(count(ManualSales::listing($pdo, 'unpaid', 0, 'mehdi')) === 2 && count(ManualSales::listing($pdo, 'all', 0, $id)) === 2
    && ManualSales::subscriptions($pdo, '101', 'debt', 0, true)[0]['id'] === $id
    && ManualSales::subscriptions($pdo, '', 'debt', 0)[0]['id'] === $id
    && ManualSales::listing($pdo, 'renew', 0, 'mehdi', sort: 'amount')[0]['id'] === $renewal,
    'Order lookup accepts a subscription ID/name, and the subscription list supports the provider ID and debt filter');

$command('adminsale:pay:' . $id);
$command('bank-1122', false);
checkSale((int) ManualSales::subscription($pdo, $id)['debt'] === 500000 && ManualSales::history($pdo, $id)[0]['reason'] === 'bank-1122',
    'Receipts are recorded against individual orders');
checkSale(array_column(ManualSales::listing($pdo, 'all', 0, '', $id, 'status'), 'id') === [$renewal, $id]
    && array_column(ManualSales::listing($pdo, 'all', 0, '', $id, 'status_desc'), 'id') === [$id, $renewal],
    'Both status sort directions keep the paid and unpaid rows separate');
$command('adminsale:amount:' . $id);
$command('180000', false);
$command('اصلاح قیمت توافقی', false);
$history = ManualSales::history($pdo, $id);
checkSale((int) ManualSales::subscription($pdo, $id)['debt'] === 680000 && count($history) === 3
    && $history[0]['action'] === 'price' && (int) $history[0]['old_amount'] === 200000 && (int) $history[0]['new_amount'] === 180000
    && $history[1]['action'] === 'reversed' && $history[2]['action'] === 'received', 'Changing a paid amount records and reverses the old receipt before reopening the debt');
try {
    ManualSales::changePayment($pdo, $id, '10', 1, true);
    throw new RuntimeException('A stale receipt update succeeded');
} catch (InvalidArgumentException $expected) {
    checkSale((int) ManualSales::subscription($pdo, $id)['debt'] === 680000, 'Stale finance entries cannot overwrite later revisions');
}

$historical = 'a0a0a0a0a0a0a034';
$pdo->prepare("INSERT INTO admin_manual_sale
    (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,delivery_at)
    VALUES (?,?,'10','r1','Synthetic','historical-fixture',1,30,'18446744073709551615',0,'delivered',100,100)")
    ->execute([$historical, $id]);
try {
    $historyBefore = ManualSales::find($pdo, $historical);
    $walletBefore = $pdo->query("SELECT Balance FROM user WHERE id='20'")->fetchColumn();
    $command('adminsale:view:' . $historical);
    $reply = end($manualReplies);
    $buttons = array_column(array_merge(...$reply[2]['inline_keyboard']), 'callback_data');
    checkSale(str_contains($reply[1], '18,446,744,073,709,551,615')
        && str_contains($reply[1], ManualSales::AMOUNT_REVIEW_REQUIRED)
        && !in_array('adminsale:pay:' . $historical, $buttons, true)
        && !in_array('adminsale:amount:' . $historical, $buttons, true), 'Exact Telegram order detail offers no impossible action');
    foreach (['pay' => 'pay_note', 'amount' => 'edit_reason'] as $action => $stage) {
        $command('adminsale:' . $action . ':' . $historical);
        checkSale(str_contains(end($manualReplies)[1], ManualSales::AMOUNT_REVIEW_REQUIRED), 'Old callback denies before an action prompt');
        $pdo->prepare("UPDATE user SET step='admin_manual_sale', Processing_value=? WHERE id='10'")
            ->execute([json_encode(['stage' => $stage, 'order' => $historical, 'revision' => 0, 'paid' => true,
                'new_amount' => 500, 'expires' => time() + 60], JSON_THROW_ON_ERROR)]);
        $command('Synthetic boundary note', false);
        checkSale(str_contains(end($manualReplies)[1], ManualSales::AMOUNT_REVIEW_REQUIRED), 'In-flight draft also rejects at the writer');
    }
    checkSale(ManualSales::find($pdo, $historical) === $historyBefore && ManualSales::history($pdo, $historical) === []
        && $pdo->query("SELECT Balance FROM user WHERE id='20'")->fetchColumn() === $walletBefore,
        'Telegram settlement and correction reject the original out-of-range amount without changing the order, receipts or wallet');
    $pdo->prepare("INSERT INTO admin_manual_sale_payment (sale_id,revision,actor_id,occurred_at,action,amount,reason)
        VALUES (?,1,'10',100,'reversed','-9223372036854775808','Synthetic original reversal')")->execute([$historical]);
    $command('adminsale:history:' . $historical . ':0');
    checkSale(str_contains(end($manualReplies)[1], '9,223,372,036,854,775,808'), 'Telegram shows signed minimum reversal magnitude exactly');
} finally {
    $pdo->prepare('DELETE FROM admin_manual_sale_payment WHERE sale_id=?')->execute([$historical]);
    $pdo->prepare('DELETE FROM admin_manual_sale WHERE id=?')->execute([$historical]);
}

$ManagePanel->uncertain = true;
$reviewSale = str_repeat('b', 16);
$saleDraft = ['id' => $reviewSale, 'username' => 'timeout-user', 'volume' => 3, 'days' => 15, 'price' => 100000, 'paid' => true, 'panel' => 'r1'];
checkSale(ManualSaleProvisioning::submit($pdo, $ManagePanel, '10', $saleDraft)['state'] === 'review' && ManualSales::history($pdo, $reviewSale) === [],
    'Unverified issuance never posts a receipt');
$evidence = json_decode(ManualSales::find($pdo, $reviewSale)['evidence'], true);
$ManagePanel->users['timeout-user']['expire'] += 86400;
checkSale(ManualSaleProvisioning::verify($pdo, $ManagePanel, $reviewSale)['state'] === 'review', 'Recovery rejects incorrect terms');
$ManagePanel->users['timeout-user']['expire'] = $evidence['expires'];
checkSale(ManualSaleProvisioning::verify($pdo, $ManagePanel, $reviewSale)['state'] === 'delivered'
    && count(ManualSales::history($pdo, $reviewSale)) === 1 && $ManagePanel->calls === 2, 'Read-only sale recovery posts the receipt once');

$ManagePanel->uncertainRenewal = true;
$reviewRenewal = str_repeat('c', 16);
$renewDraft = ['id' => $reviewRenewal, 'target' => $id, 'volume' => 7, 'days' => 21, 'price' => 90000, 'paid' => false];
checkSale(ManualSaleProvisioning::submit($pdo, $ManagePanel, '10', $renewDraft)['state'] === 'review'
    && (int) ManualSales::subscription($pdo, $id)['debt'] === 680000, 'Uncertain renewals never accrue debt');
$pdo->prepare('UPDATE admin_manual_sale SET created_at=? WHERE id=?')->execute([$now - 61, $reviewRenewal]);
$ManagePanel->users['mehdi']['panel_user_id'] = '777';
checkSale(ManualSaleProvisioning::verify($pdo, $ManagePanel, $reviewRenewal)['state'] === 'review', 'Recovery rejects a replaced provider identity');
$ManagePanel->users['mehdi']['panel_user_id'] = '101';
checkSale(ManualSaleProvisioning::verify($pdo, $ManagePanel, $reviewRenewal)['state'] === 'delivered'
    && ManualSaleProvisioning::verify($pdo, $ManagePanel, $reviewRenewal)['state'] === 'delivered'
    && (int) ManualSales::subscription($pdo, $id)['debt'] === 770000 && $ManagePanel->renewals === 2, 'Read-only renewal recovery posts confirmed debt once');

$ManagePanel->uncertainRenewal = false;
$ManagePanel->users['normal-svc'] = ['status' => 'expired', 'username' => 'normal-svc', 'data_limit' => 10 * RX_PF_GIB,
    'used_traffic' => 10, 'expire' => time() - 10, 'subscription_url' => 'https://fixture.invalid/sub/normal-svc', 'panel_user_id' => '202'];
$normalBefore = $findInvoice($regular);
$ordinaryCandidates = ManualSaleProvisioning::renewalCandidates($pdo, $regular);
checkSale($ordinaryCandidates[0]['key'] === 'invoice:' . $regular, 'An explicit renewal search can select an existing bot subscription');
$invoiceRenewal = str_repeat('d', 16);
checkSale(ManualSaleProvisioning::submit($pdo, $ManagePanel, '10', ['id' => $invoiceRenewal, 'target' => 'invoice:' . $regular,
    'volume' => 3, 'days' => 30, 'price' => 2500, 'paid' => false])['state'] === 'delivered'
    && $findInvoice($regular) === $normalBefore, 'Renewing a bot subscription through management leaves its ordinary invoice unchanged');
checkSale((int) $pdo->query('SELECT SUM(Balance) FROM user')->fetchColumn() === 25000
    && (int) $pdo->query('SELECT COUNT(*) FROM Payment_report')->fetchColumn() === 0
    && (int) $pdo->query('SELECT COUNT(*) FROM service_other')->fetchColumn() === 0, 'Standalone accounting does not touch wallet, user payments or ordinary extension records');

$pdo->prepare("INSERT INTO Payment_report (id_user,payment_Status,Payment_Method,time,at_updated,price) VALUES ('20','paid','fixture',?,NULL,'10000')")->execute([(string) $now]);
$payments = PanelReport::load($pdo, PanelReport::filters(['tab' => 'payments']));
$grouped = array_column(Statistics::rx_stats_real_payment_totals($pdo), null, 'Payment_Method');
Statistics::snapshotPurchase($pdo, $legacy, $now);
$sales = PanelReport::load($pdo, PanelReport::filters(['tab' => 'sales']));
$manual = static fn (string $mode): int => (int) PanelReport::load($pdo, PanelReport::filters(['tab' => 'manual_sales', 'manual_view' => $mode]))['all']['net'];
checkSale((int) $payments['all']['net'] === 10000 && !isset($grouped['فروش دستی']) && (int) $sales['all']['net'] === 10000,
    'Ordinary sales and real payment reports exclude standalone accounting and previously integrated manual invoices');
checkSale($manual('unpaid') === 772500 && $manual('collected') === 112000 && $manual('booked') === 884500,
    'Dedicated reports include creation, renewals, correction, and older manual receipts');

$command('adminsale:orders:renew:0');
$buttons = end($manualReplies)[2]['inline_keyboard'];
$visibleButtons = implode(' ', array_column(array_merge(...$buttons), 'text'));
checkSale(count($buttons[0]) === 3 && str_contains($buttons[0][0]['text'], 'نام') && str_contains($buttons[0][1]['text'], 'مبلغ')
    && str_contains($buttons[0][2]['text'], 'وضعیت') && $buttons[0][2]['callback_data'] === 'adminsale:orders:renew:0.status'
    && $buttons[1][2]['text'] === '❌' && preg_match('/^\d[\d,]*$/D', $buttons[1][1]['text']) === 1
    && $buttons[0][0]['style'] === 'primary' && $buttons[1][0]['style'] === 'none'
    && !str_contains($visibleButtons, $renewal) && !str_contains($visibleButtons, $id), 'Order headings are first and colored, and list rows omit IDs');
$command('adminsale:view:' . $renewal);
$viewButtons = array_column(array_merge(...end($manualReplies)[2]['inline_keyboard']), 'callback_data');
checkSale(in_array('adminsale:orders:renew:0.recent', $viewButtons, true), 'Order detail links back to the filtered result');
$command('adminsale:orders:sale:0');
checkSale(str_starts_with(end($manualReplies)[2]['inline_keyboard'][1][0]['text'], '🆕 '), 'Manual issues display the new-sale icon');
$command('adminsale:sub:' . $id);
checkSale(end($manualReplies)[2]['inline_keyboard'][0][0]['text'] === '🔄 تمدید اشتراک', 'Manual subscription detail has the renewal action');
$command('adminsale:subs:debt:0');
$buttons = end($manualReplies)[2]['inline_keyboard'];
checkSale(str_contains($buttons[0][1]['text'], 'روز/حجم') && str_contains($buttons[1][0]['text'], '🟢')
    && !str_contains($buttons[1][0]['text'], '101'), 'Subscription list displays status and usage without identifiers');
$limits = ManualSales::remaining(['debt' => 1000001, 'snapshot' => json_encode(['status' => 'active', 'expire' => $now + 4 * 86400,
    'data_limit' => 2 * RX_PF_GIB, 'used_traffic' => 2 * RX_PF_GIB - 500])], $now);
checkSale($limits['low_days'] && $limits['low_traffic'] && $limits['high_debt'] && $limits['state'] === 'active', 'Colour thresholds select low traffic, low validity and debts above a million');
$edge = ManualSales::remaining(['debt' => 1000000, 'snapshot' => json_encode(['status' => 'active', 'expire' => $now + 5 * 86400,
    'data_limit' => RX_PF_GIB, 'used_traffic' => 0])], $now);
checkSale(!$edge['low_days'] && !$edge['low_traffic'] && !$edge['high_debt'], 'Equal thresholds are not highlighted');
checkSale(ManualSales::remaining(['snapshot' => '{"status":"active","expire":1,"data_limit":0,"used_traffic":0}'], $now)['state'] === 'expired',
    'Expiry time overrides a previously active cached status');

$command('adminsale:new');
$backDraft = $draft()['id'];
$command('backtest', false);
$command('30', false);
$command('adminsale:stepback:' . $backDraft);
checkSale($draft()['stage'] === 'volume', 'Returning one wizard step reopens the prior input');
$command('adminsale:menu');

$before = $ManagePanel->users['mehdi'];
$command('adminsale:delorder:' . $renewal);
$confirmed = end($manualReplies)[2]['inline_keyboard'][0][0]['callback_data'];
checkSale(ManualSales::find($pdo, $renewal) !== null, 'Opening confirmation cannot remove an order');
$command($confirmed);
checkSale(ManualSales::find($pdo, $renewal) === null && $ManagePanel->users['mehdi'] === $before
    && (int) ManualSales::subscription($pdo, $id)['debt'] === 270000 && $manual('unpaid') === 272500, 'Order removal clears financial impact without changing the service');
try {
    ManualSaleProvisioning::submit($pdo, $ManagePanel, '10', ['id' => $renewal]);
    throw new RuntimeException('An old button resurrected a deleted order');
} catch (InvalidArgumentException $expected) {
    checkSale(ManualSales::find($pdo, $renewal) === null, 'Archived IDs prevent a duplicate or stale creation');
}

$command('adminsale:delsub:' . $legacy);
$choices = array_column(array_merge(...end($manualReplies)[2]['inline_keyboard']), 'callback_data');
checkSale(in_array('adminsale:delsub:' . $legacy . ':full', $choices, true) && in_array('adminsale:delsub:' . $legacy . ':ledger', $choices, true), 'Manual services offer both removal modes');
$command('adminsale:delsub:' . $legacy . ':ledger');
$command(end($manualReplies)[2]['inline_keyboard'][0][0]['callback_data']);
checkSale(ManualSales::subscription($pdo, $legacy) === null && $findInvoice($legacy)['Status'] === 'active'
    && $manual('collected') === 100000 && (int) PanelReport::load($pdo, PanelReport::filters(['tab' => 'sales']))['all']['net'] === 10000,
    'Ledger-only removal drops receipts from manual totals without touching the old invoice or reintroducing it into ordinary reports');

try {
    ManualSaleProvisioning::deleteSubscription($pdo, $invoiceRenewal, $ManagePanel);
    throw new RuntimeException('The manual desk removed a service from ordinary sales');
} catch (InvalidArgumentException $expected) {
    checkSale($findInvoice($regular) === $normalBefore && $ManagePanel->removals === 0, 'Full deletion cannot remove an ordinary service');
}
$ManagePanel->uncertainRemoval = true;
try {
    ManualSaleProvisioning::deleteSubscription($pdo, $id, $ManagePanel);
    throw new RuntimeException('Unconfirmed service removal removed the ledger');
} catch (InvalidArgumentException $expected) {
    checkSale((int) ManualSales::subscription($pdo, $id)['debt'] === 270000, 'A failed provider removal keeps the account and its ledger');
}
$ManagePanel->uncertainRemoval = false;
ManualSaleProvisioning::deleteSubscription($pdo, $id, $ManagePanel);
checkSale(ManualSales::subscription($pdo, $id) === null && !isset($ManagePanel->users['mehdi'])
    && ManualSales::listing($pdo, 'all', 0, 'mehdi') === [] && $manual('unpaid') === 2500, 'Verified full deletion removes both the provider account and its manual financial effect');

$pdo->exec("UPDATE marzban_panel SET conecton='onconecton' WHERE id=1");
$ManagePanel->onHold = true;
$ManagePanel->uncertain = false;
$command('adminsale:new');
$onHold = $draft()['id'];
foreach (['first-connection', '4', '10', '5000'] as $value) {
    $command($value, false);
}
$command('adminsale:status:' . $onHold . ':unpaid');
$manualPhotos = [];
$command('adminsale:finish:' . $onHold);
$onHoldOrder = ManualSales::find($pdo, $onHold);
$onHoldSub = ManualSales::subscription($pdo, $onHold);
$caption = $manualPhotos[0]['caption'] ?? '';
checkSale($onHoldOrder['state'] === 'delivered' && $onHoldSub['provider_id'] === $ManagePanel->users['first-connection']['panel_user_id']
    && str_contains($caption, '10 روز از اولین اتصال') && str_contains($caption, $onHoldSub['link'])
    && str_contains($caption, '<code>' . $onHoldSub['provider_id'] . '</code>')
    && !str_contains($caption, $onHold), 'An on-hold Rebecca service is delivered immediately with its real numeric ID and QR');
$command('adminsale:view:' . $onHold);
checkSale(!in_array('🔗 ارسال لینک و QR', array_column(array_merge(...end($manualReplies)[2]['inline_keyboard']), 'text'), true),
    'Sharing is absent from the order details');
$command('adminsale:sub:' . $onHold);
checkSale(in_array('adminsale:subshare:' . $onHold, array_column(array_merge(...end($manualReplies)[2]['inline_keyboard']), 'callback_data'), true),
    'The subscription screen contains the separate sharing action');
$manualPhotos = [];
$command('adminsale:subshare:' . $onHold);
checkSale(count($manualPhotos) === 1 && str_contains($manualPhotos[0]['caption'], 'لینک اتصال')
    && !str_contains($manualPhotos[0]['caption'], 'بدهی') && !str_contains($manualPhotos[0]['caption'], $onHold),
    'The shareable receipt contains the QR without ledger details');
$ManagePanel->routeMissing = true;
$manualPhotos = [];
$command('adminsale:subshare:' . $onHold);
checkSale($manualPhotos === [] && str_contains(end($manualReplies)[1], 'تأیید نشد')
    && !str_contains(end($manualReplies)[1], $onHoldSub['link'])
    && ManualSales::subscription($pdo, $onHold)['link'] === $onHoldSub['link'],
    'An unavailable Rebecca detail read keeps the previous link in storage without sharing it.');
$ManagePanel->routeMissing = false;
$command('adminsale:subshare:' . $onHold);
checkSale(count($manualPhotos) === 1 && str_contains($manualPhotos[0]['caption'], $onHoldSub['link']),
    'A new explicit request can share the same verified legacy account when the panel recovers.');
$ManagePanel->routeMissing = true;
try {
    ManualSaleProvisioning::deleteSubscription($pdo, $onHold, $ManagePanel);
    throw new RuntimeException('An unrelated HTTP 404 confirmed deletion');
} catch (InvalidArgumentException $expected) {
    checkSale(ManualSales::subscription($pdo, $onHold) !== null, 'A generic 404 cannot delete the ledger');
}
$ManagePanel->routeMissing = false;
$ManagePanel->softRemoval = true;
ManualSaleProvisioning::deleteSubscription($pdo, $onHold, $ManagePanel);
checkSale($ManagePanel->users['first-connection']['status'] === 'deleted' && ManualSales::subscription($pdo, $onHold) === null,
    'Rebecca soft deletion of the correctly identified account is accepted');
$ManagePanel->softRemoval = false;

$ManagePanel->uncertain = true;
$olderSale = str_repeat('e', 16);
$olderDraft = ['id' => $olderSale, 'username' => 'older-pending', 'volume' => 4, 'days' => 10, 'price' => 5000, 'paid' => true, 'panel' => 'r1'];
$pending = ManualSaleProvisioning::submit($pdo, $ManagePanel, '10', $olderDraft);
checkSale($pending['state'] === 'review', 'An ambiguous creation remains pending while the account is invisible');
$created = $pdo->prepare('UPDATE admin_manual_sale SET created_at=? WHERE id=?');
$created->execute([time() - RX_RN_LOCK_SECONDS - 1, $olderSale]);
$ManagePanel->unavailableReads['older-pending'] = 1;
checkSale(ManualSaleProvisioning::verify($pdo, $ManagePanel, $olderSale)['state'] === 'review'
    && ManualSales::history($pdo, $olderSale) === [],
    'A later alias absence cannot resolve whether an earlier Rebecca creation changed the provider.');
$created->execute([$pending['created_at'], $olderSale]);
$pdo->prepare('UPDATE admin_manual_sale SET evidence=? WHERE id=?')
    ->execute([json_encode(['expires' => time() + 10 * 86400]), $olderSale]);
$pdo->exec("UPDATE marzban_panel SET conecton='offconecton' WHERE id=1");
$duration = $ManagePanel->users['older-pending']['on_hold_expire_duration'];
$ManagePanel->users['older-pending']['on_hold_expire_duration'] += 86400;
$manualPhotos = [];
$command('adminsale:verify:' . $olderSale);
$message = end($manualReplies)[1];
checkSale($manualPhotos === [] && !str_contains($message, 'شناسه اشتراک') && substr_count($message, $olderSale) === 1
    && str_contains($message, 'مطابقت ندارد'), 'Unverified orders explain the mismatch and display their reference only as an order code');
$ManagePanel->users['older-pending']['on_hold_expire_duration'] = $duration;
$calls = $ManagePanel->calls;
$command('adminsale:verify:' . $olderSale);
$command('adminsale:verify:' . $olderSale);
checkSale(ManualSales::find($pdo, $olderSale)['state'] === 'delivered' && count($manualPhotos) === 1 && $ManagePanel->calls === $calls
    && count(ManualSales::history($pdo, $olderSale)) === 1, 'The same legacy pending order is recovered immediately with a single receipt and QR');

$oldInvoice = 'Old-Debt-Order';
$oldUrl = 'https://provider.fixture.invalid/sub/old-debt';
$oldData = ['username' => 'old-debt', 'panel_user_id' => '555', 'subscription_url' => $oldUrl];
$invoiceInsert->execute([$oldInvoice, '20', 'old-debt', 'Rebecca Fixture', $now, 'Previous plan', 10000, 50, 30, 'active', 'user', json_encode($oldData)]);
$ManagePanel->users['old-debt'] = $oldData + ['status' => 'active', 'data_limit' => 50 * RX_PF_GIB, 'used_traffic' => 15, 'expire' => time() + 86400];
foreach (['old-debt', '۵۵۵', $oldUrl] as $term) {
    checkSale((ManualSaleProvisioning::debtCandidates($pdo, $term)[0]['key'] ?? null) === 'invoice:' . $oldInvoice,
        'An ordinary subscription is selectable by name, numeric ID or link: ' . $term);
}
$oldBefore = $findInvoice($oldInvoice);
$oldRemote = $ManagePanel->users['old-debt'];
$command('adminsale:lookup:debt_attach');
$command('۵۵۵', false);
$debtOrder = $draft()['id'];
$command('adminsale:pick:' . $debtOrder . ':0');
$command('۳۰۰٬۰۰۰', false);
checkSale($draft()['stage'] === 'debt_preview' && ManualSales::find($pdo, $debtOrder) === null, 'Debt requires an explicit confirmation');
$command('adminsale:debtadd:' . $debtOrder);
$order = ManualSales::find($pdo, $debtOrder);
$subscription = ManualSales::subscription($pdo, $order['subscription_id']);
checkSale($order['order_kind'] === 'debt' && (int) $subscription['debt'] === 300000 && $order['paid_at'] === null
    && $subscription['source_invoice'] === $oldInvoice && $oldBefore === $findInvoice($oldInvoice)
    && $oldRemote === $ManagePanel->users['old-debt'] && !ManualSaleProvisioning::mayRemoveService($pdo, $subscription),
    'Opening debt adopts an ordinary account with no external mutation');
checkSale(ManualSaleProvisioning::registerDebt($pdo, $ManagePanel, '10', $debtOrder, 'invoice:' . $oldInvoice, 300000)['id'] === $debtOrder,
    'Retrying the same confirmation cannot post the balance twice');
try {
    ManualSaleProvisioning::registerDebt($pdo, $ManagePanel, '10', str_repeat('f', 16), 'invoice:' . $oldInvoice, 300000);
    throw new RuntimeException('The opening balance was registered twice');
} catch (InvalidArgumentException $expected) {
    checkSale((int) ManualSales::subscription($pdo, $subscription['id'])['debt'] === 300000, 'A second opening balance is rejected');
}
$ManagePanel->uncertain = false;
$manualRenewal = 'ab0123456789abcd';
checkSale(ManualSaleProvisioning::submit($pdo, $ManagePanel, '10', ['id' => $manualRenewal, 'target' => $subscription['id'],
    'volume' => 10, 'days' => 30, 'price' => 120000, 'paid' => false])['state'] === 'delivered'
    && (int) ManualSales::subscription($pdo, $subscription['id'])['debt'] === 420000
    && $findInvoice($oldInvoice) === $oldBefore, 'A later real renewal stacks its debt on the same subscription without touching the old invoice');
$pdo->exec("UPDATE user SET username='customer', agent='n2', User_Status='block', Balance=-1500, affiliatescount='2' WHERE id='20'");
$pdo->exec("INSERT INTO user (id, username, Balance, step, Processing_value, agent, cardpayment) VALUES
    ('100','example_name',10500,'home','0','n','0'),('9','exampleXname',500,'home','0','f','0')");
$pdo->exec("UPDATE user SET username=CONCAT('test_',id), cardpayment='0' WHERE id IN ('10','11')");
for ($id = 101; $id < 110; $id++) {
    $pdo->prepare("INSERT INTO user (id, username, Balance, step, Processing_value, cardpayment) VALUES (?, ?, ?, 'home', '0','0')")
        ->execute([(string) $id, "page$id", $id]);
}
$types = static fn (array $keyboard) => array_column(array_merge(...$keyboard), 'callback_data');
$fetchKeyboard = static function (string $callback) use ($webhookClick, $keyboardRows): array {
    $reply = $webhookClick($callback);
    checkSale(isset($reply[2]), "No Telegram response to $callback");
    return $keyboardRows($reply[2]);
};
$users = $fetchKeyboard('admin_usershub');
checkSale(in_array('uadm_find', $types($users), true) && in_array('systemsms', $types($users), true)
    && !in_array('voloume_or_day_all', $types($users), true) && !in_array('admin_users', $types($users), true),
    'The first users screen has the operational menus and no duplicate hub or gift control');
$agents = $fetchKeyboard('uadm:agent:i:d:1');
checkSale($agents[1][1]['text'] === '100' && $agents[2][1]['text'] === '20'
    && str_starts_with($agents[1][0]['text'], '🟢') && str_starts_with($agents[2][0]['text'], '🔴')
    && !isset($agents[2][0]['style'], $agents[2][1]['style']) && $agents[2][2]['style'] === 'danger'
    && !isset($agents[1][2]['style']) && $agents[0][1]['style'] === 'primary', 'Directory sorts Telegram IDs numerically and colors only negative amounts');
$reversed = $fetchKeyboard($agents[0][1]['callback_data']);
checkSale($reversed[1][1]['text'] === '20' && end($reversed)[0]['callback_data'] === 'admin_usershub'
    && end($reversed)[0]['style'] === 'primary', 'Sortable headers reverse the ordering and blue Back opens Users');
$all = $fetchKeyboard('uadm:all:i:d:1');
checkSale($all[9][0]['style'] === 'primary' && $all[9][0]['callback_data'] === 'uadm:all:i:d:2', 'Page controls are blue');
$next = $fetchKeyboard($all[9][0]['callback_data']);
checkSale($next[1][1]['text'] === '101', 'Pagination keeps a deterministic numeric order');
checkSale(\Faoxima\Admin\Telegram\Handlers\ManagementDirectory::userReturn($agents[2][1]['callback_data']) === 'uadm:agent:i:d:1',
    'Opening the user profile retains its list context');
foreach (['debt', 'active', 'ref', 'card', 'block'] as $filter) {
    $filtered = $fetchKeyboard("uadm:$filter:i:d:1");
    checkSale($filtered[1][1]['text'] === '20' && count($filtered) === 4, "Correct directory filter: $filter");
}
$webhookClick('uadm_find');
$searchReply = $webhookClick('@example_', '10', true);
$searched = $keyboardRows($searchReply[2]);
checkSale($searched[1][1]['text'] === '100' && count($searched) === 4, 'Username search escapes literal underscores');
checkSale($fetchKeyboard($searched[0][1]['callback_data'])[1][1]['text'] === '100', 'User search persists for sorting');
$webhookClick('uadm_find');
checkSale($keyboardRows($webhookClick('۲۰', '10', true)[2])[1][1]['text'] === '20', 'Persian Telegram ID searches match the numeric record');
checkSale(!str_contains($webhookClick('uadm:all:i:d:1', '11')[1] ?? '', 'همهٔ کاربران')
    && !str_contains($webhookClick('uadm:all:i:d:1', '10', false, 'supergroup')[1] ?? '', 'همهٔ کاربران'),
    'Support and group updates cannot open private administration directories');
$admins = $fetchKeyboard('set_adminmgr');
checkSale(end($admins)[0]['callback_data'] === 'adm_settings_hub', 'Admin settings moved under settings');

foreach ([
    ['Filter-Ending', 'ending-svc', $now + 5 * 86400 - 60, 10 * RX_PF_GIB, 0],
    ['Filter-Volume', 'volume-svc', $now + 30 * 86400, RX_PF_GIB, 1],
    ['Filter-Expired', 'expired-svc', $now - 100, 10 * RX_PF_GIB, 0],
    ['Filter-Empty', 'depleted-svc', $now + 1000000, RX_PF_GIB, RX_PF_GIB],
    ['Filter-Unlimited', 'unlimited-svc', 0, 0, 0],
] as [$key, $label, $expires, $limit, $usage]) {
    $invoiceInsert->execute([$key, '20', $label, 'Rebecca Fixture', $now, 'Regular plan', 10000, 10, 10, 'active', 'user',
        json_encode(['expire' => $expires, 'data_limit' => $limit, 'used_traffic' => $usage])]);
}
$sub = $fetchKeyboard('subadmin');
checkSale(in_array('voloume_or_day_all', $types($sub), true) && end($sub)[0]['style'] === 'primary', 'Bulk volume/time is accessible under subscriptions');
$gift = $webhookClick('voloume_or_day_all');
checkSale(str_contains($gift[1] ?? '', 'هدیه') && str_contains($webhookClick('backmenu')[1] ?? '', 'مدیریت اشتراک‌ها'),
    'Back from the first bulk-gift step returns to subscriptions without a charge or gift');
$ending = $types($fetchKeyboard('sadm:ending:days_remaining:a:1'));
$expired = $types($fetchKeyboard('sadm:expired:recent:d:1'));
$hasInvoice = static fn (array $callbacks, string $id) => (bool) array_filter($callbacks, static fn ($value) => str_starts_with($value, "manageinvoice_$id:"));
checkSale($hasInvoice($ending, 'Filter-Ending') && $hasInvoice($ending, 'Filter-Volume')
    && !$hasInvoice($ending, 'Filter-Expired') && !$hasInvoice($ending, 'Filter-Unlimited')
    && $hasInvoice($expired, 'Filter-Expired') && $hasInvoice($expired, 'Filter-Empty'),
    'Subscription expiry filters detect deadline and exhausted quota and exclude unlimited subscriptions');

$invoiceInsert->execute(['OpenOrder', '20', 'pending-svc', 'Rebecca Fixture', $now, 'Regular plan', 3500, 15, 30, 'unpaid', 'user', '{}']);
$longCode = str_repeat('z', 55);
$invoiceInsert->execute([$longCode, '20', 'long-code', 'Rebecca Fixture', $now, 'Regular plan', 3600, 15, 30, 'unpaid', 'user', '{}']);
$pdo->prepare("INSERT INTO service_other (id_user,username,type,price,status,time) VALUES
    ('20','normal-svc','extra_user','1200','done',?), ('20','normal-svc','wallet_renewal','9000','done',?),
    ('20','normal-svc','extend_user','50000','paid',?)")
    ->execute(array_fill(0, 3, date('Y/m/d H:i:s', $now)));
$pdo->prepare("INSERT INTO Payment_report (id_user,id_order,id_invoice,payment_Status,Payment_Method,time,price)
    VALUES ('20','pay-unique','getconfigafterpay|pending-svc','waiting','cart to cart',?,'3500')")->execute([$now]);
$receiptId = (string) $pdo->lastInsertId();

$ordersMenu = $fetchKeyboard('adm_orders');
checkSale(in_array('oadm:receipts:t:d:1', $types($ordersMenu), true) && in_array('oadm_find', $types($ordersMenu), true)
    && end($ordersMenu)[0]['style'] === 'primary', 'The orders menu contains order lookup and pending receipts');
$orders = $fetchKeyboard('oadm:open:a:a:1');
checkSale($orders[1][1]['text'] === '3,500' && $orders[1][2]['text'] === '⏳'
    && $orders[2][1]['text'] === '3,600' && strlen($orders[2][0]['callback_data']) <= 64,
    'Open orders are sortable by price and long stored codes fit Telegram callbacks');
$orderDetail = $webhookClick($orders[2][0]['callback_data']);
$orderDetails = $keyboardRows($orderDetail[2]);
checkSale(str_contains($orderDetail[1], $longCode) && str_contains($orderDetail[1], '15 GB')
    && end($orderDetails)[0]['callback_data'] === 'oadm:open:a:a:1', 'The order opens with its real code, plan details and exact return page');
$complete = $fetchKeyboard('oadm:extra:t:d:1');
checkSale($complete[1][1]['text'] === '1,200' && $complete[1][2]['text'] === '✅', 'Completed traffic orders are listed from service history');
$renewals = $fetchKeyboard('oadm:renew:t:d:1');
checkSale($renewals[1][1]['text'] === '50,000' && count($renewals) === 4,
    'Completed wallet renewal reservations do not duplicate the paid order');
$webhookClick('oadm_find');
$searchReply = $webhookClick('order:pay-unique', '10', true);
$searched = $keyboardRows($searchReply[2]);
checkSale(str_contains($searched[1][0]['text'], 'pay-unique'), 'Order search finds payment codes');
$receiptTable = $fetchKeyboard('admin_invoices');
$detail = $receiptTable[1][0]['callback_data'];
$receipt = $fetchKeyboard($detail);
checkSale($receipt[0][0]['callback_data'] === "oadm_r:c:$receiptId:receipts:t:d:1" && end($receipt)[0]['callback_data'] === 'oadm:receipts:t:d:1',
    'Pending receipt detail links to confirmation, rejection and the precise list');
$reject = $receipt[0][1]['callback_data'];
$prompt = $fetchKeyboard($reject);
checkSale($prompt[0][0]['callback_data'] === $detail && $pdo->query("SELECT payment_Status FROM Payment_report WHERE id_order='pay-unique'")->fetchColumn() === 'waiting',
    'Opening the reason prompt does not reject the receipt');
$webhookClick($detail);
checkSale($pdo->query("SELECT payment_Status FROM Payment_report WHERE id_order='pay-unique'")->fetchColumn() === 'waiting', 'Back cancels the receipt draft');
$webhookClick($reject);
$webhookClick('رسید خوانا نیست', '10', true);
checkSale($pdo->query("SELECT dec_not_confirmed FROM Payment_report WHERE id_order='pay-unique' AND payment_Status='reject'")->fetchColumn()
    === 'رسید خوانا نیست', 'Submitting the rejection uses the existing atomic receipt workflow');
$webhookClick("oadm_r:d:$receiptId:receipts:t:d:1");
checkSale($pdo->query("SELECT COUNT(*) FROM Payment_report WHERE id_order='pay-unique'")->fetchColumn() == 1, 'A stale delete action leaves decided receipts intact');
FixtureManualSalePanel::$webhookUsers['normal-svc'] = ['status'=>'active', 'expire'=>time()+86400, 'data_limit'=>5 * RX_PF_GIB,
    'used_traffic'=>20, 'subscription_url'=>'https://fixture.invalid/sub/previous', 'panel_user_id'=>'202'];
$ordinary = $fetchKeyboard('manageinvoice_' . $regular . ':sadm:all:recent:d:1');
$linkCallback = AdminSubscriptions::linkCallback($regular);
checkSale(in_array($linkCallback, $types($ordinary), true)
    && str_contains(json_encode($ordinary, JSON_UNESCAPED_UNICODE), 'دریافت لینک اشتراک')
    && !str_contains(json_encode($ordinary), 'copy_text'), 'Private admin subscription details offer delivery instead of the copy-only button');

$currentLink = 'https://fixture.invalid/sub/rotated?a=1&b=2';
FixtureManualSalePanel::$webhookUsers['normal-svc']['subscription_url'] = str_replace('/sub/', ':443/sub/', $currentLink);
$manualPhotos = [];
$reply = $webhookClick($linkCallback);
$expectedQr = \Faoxima\Telegram\Support\QrAndKeys::createqrcode($currentLink, margin: 100)->getString();
checkSale($reply === [] && count($manualPhotos) === 1 && (string) $manualPhotos[0]['owner'] === '10'
    && str_contains($manualPhotos[0]['caption'], 'normal-svc')
    && str_contains($manualPhotos[0]['caption'], 'rotated?a=1&amp;b=2')
    && $manualPhotos[0]['image'] === $expectedQr && !is_file($manualPhotos[0]['path']),
    'The callback sends the normalized current link in the caption and QR, with its temporary image removed');
$webhookClick($linkCallback, '11');
$webhookClick($linkCallback, '10', false, 'supergroup');
checkSale(count($manualPhotos) === 1, 'Support and group clicks cannot deliver a subscription link');

$rejectManualPhoto = true;
$reply = $webhookClick($linkCallback);
checkSale(str_contains($reply[1] ?? '', 'rotated?a=1&amp;b=2') && str_contains($reply[1], 'ارسال کیوآرکد کامل نشد'),
    'Failed Telegram photo uploads fall back to the link and a retry notice');
$rejectManualPhoto = false;
$pdo->exec("INSERT INTO shopSetting VALUES ('qr_disabled','1')");
\Faoxima\Core\Database\SelectCache::clearSelectCache('shopSetting');
$photosBefore = count($manualPhotos);
$reply = $webhookClick($linkCallback);
checkSale(count($manualPhotos) === $photosBefore && str_contains($reply[1] ?? '', 'کیوآرکد در تنظیمات ربات غیرفعال است.'),
    'Explicit delivery respects the general QR setting');
$pdo->exec("DELETE FROM shopSetting WHERE Namevalue='qr_disabled'");
\Faoxima\Core\Database\SelectCache::clearSelectCache('shopSetting');

FixtureManualSalePanel::$webhookPanelUnavailable = true;
$reply = $webhookClick($linkCallback);
checkSale($photosBefore === count($manualPhotos) && str_contains($reply[1] ?? '', 'لینک فعلی از پنل دریافت نشد')
    && !str_contains($reply[1], 'fixture.invalid'), 'A provider outage does not send an obsolete link or QR');
FixtureManualSalePanel::$webhookPanelUnavailable = false;
$longDeliveryCallback = AdminSubscriptions::linkCallback($longCode);
$reply = $webhookClick($longDeliveryCallback);
checkSale(strlen($longDeliveryCallback) <= 64 && str_contains($reply[1] ?? '', 'اشتراک در دسترس نیست'),
    'Long identifiers fit Telegram callbacks and pending invoices cannot be used for delivery');
echo "Admin weekly dashboard and private subscription link and QR delivery passed.\n";

echo "Telegram user and order directories, sorting, filters, expiry and receipt navigation passed.\n";

echo "Manual management access, migration, issuance and QR, renewal, independent accounting, tables, navigation, recovery and both removal modes passed.\n";

$rebecca = new Core041RebeccaFixture();
try {
    // The existing fixture injects mutations. These additional cases use the real driver for HTTP reads.
    $provider = new FixtureManualSalePanel();
    $provider->rebeccaHttp = $rebecca;
    $pdo->exec('ALTER TABLE marzban_panel ADD url_panel VARCHAR(240), ADD api_key VARCHAR(40)');
    $pdo->prepare("INSERT INTO marzban_panel (id,code_panel,name_panel,type,limit_panel,position,status,url_panel,api_key) VALUES
        (41,'r41','Rebecca CORE-041','rebecca','unlimited',41,'active',?,'fixture-only'),
        (42,'m41','Marzban CORE-041','marzban','unlimited',42,'active',NULL,NULL)")->execute([$rebecca->origin]);
    $seedRenewal = static function (string $name, int $sequence, string $panel = 'Rebecca CORE-041') use ($invoiceInsert, $provider): array {
        $invoiceId = 'CORE-041-' . $sequence;
        $id = str_pad(dechex($sequence), 16, '0', STR_PAD_LEFT);
        $providerId = '9007199254740993';
        $link = 'https://fixture.invalid/sub/' . $name;
        $invoiceInsert->execute([$invoiceId, '20', $name, $panel, time(), 'Fixture', 14000, 10, 10, 'active', 'user',
            json_encode(['username' => $name, 'panel_user_id' => $providerId, 'subscription_url' => $link], JSON_THROW_ON_ERROR)]);
        $provider->users[$name] = ['username' => $name, 'status' => 'active', 'panel_user_id' => $providerId,
            'data_limit' => 10 * RX_PF_GIB, 'used_traffic' => 32, 'expire' => time() + 86400, 'subscription_url' => $link];
        $provider->rebeccaList = ['total' => 1, 'users' => [['id' => 9007199254740993, 'username' => $name, 'status' => 'active']]];
        $provider->rebeccaListDelay = 0;
        return ['id' => $id, 'target' => 'invoice:' . $invoiceId, 'volume' => 3, 'days' => 30, 'price' => 23000, 'paid' => true];
    };
    $get = static fn (string $name): array => ['GET', '/api/user/' . $name];
    $list = static fn (string $name): array => ['GET', '/api/users?limit=2&links=false&username=' . $name . '&offset=0'];
    $moneyBefore = $pdo->query('SELECT SUM(Balance) FROM user')->fetchColumn();
    $gatewayRows = $pdo->query('SELECT COUNT(*) FROM Payment_report')->fetchColumn();

    $successfulRenewals = 0;
    $durationMs = [];
    foreach ([true, false] as $hasDetailId) {
        $name = $hasDetailId ? 'r41-current' : 'r41-legacy';
        $draft = $seedRenewal($name, $hasDetailId ? 4101 : 4102);
        $provider->rebeccaHideDetailId = !$hasDetailId;
        $rebecca->clearCalls();
        $start = hrtime(true);
        $order = ManualSaleProvisioning::submit($pdo, $provider, '10', $draft);
        $durationMs[] = (hrtime(true) - $start) / 1e6;
        $op = ReservationStore::opFind($pdo, $draft['id']);
        $sub = ManualSales::subscription($pdo, $order['subscription_id']);
        checkSale($order['id'] === $draft['id'] && $order['state'] === 'delivered' && (int) $order['amount'] === 23000
            && $op['state'] === 'verified' && $op['stage'] === 'done' && $op['ref'] === $draft['id']
            && $sub['provider_id'] === '9007199254740993' && count(ManualSales::history($pdo, $order['id'])) === 1,
            "Confirmed $name renewal retains exact stable ID, original order and receipt.");
        $initial = $hasDetailId ? [$get($name)] : [$get($name), $list($name)];
        $expected = [...$initial, ['reset', $name, 'Rebecca CORE-041'], ['modify', $name, 'Rebecca CORE-041'],
            $get($name), $get($name)];
        if (!$hasDetailId) {
            $expected[] = $list($name);
        }
        checkSale($rebecca->calls() === $expected, "$name used the existing mutation route and only necessary evidence reads: "
            . json_encode($rebecca->calls(), JSON_THROW_ON_ERROR));
        checkSale(ManualSaleProvisioning::submit($pdo, $provider, '10', $draft)['state'] === 'delivered'
            && $rebecca->calls() === $expected && count(ManualSales::history($pdo, $order['id'])) === 1,
            'Repeat submission returns the existing result without provider calls or receipts.');
        ++$successfulRenewals;
    }

    $deniedCases = ['wrong-id', 'wrong-list-id', 'duplicate', 'truncated', 'malformed', 'case-alias', 'unknown', 'timeout', 'panel-conflict'];
    foreach ($deniedCases as $index => $case) {
        $name = 'r41-denied-' . $index;
        $draft = $seedRenewal($name, 4110 + $index);
        $provider->rebeccaHideDetailId = !in_array($case, ['wrong-id', 'panel-conflict'], true);
        $entry = $provider->rebeccaList['users'][0];
        switch ($case) {
            case 'wrong-id':
                $provider->users[$name]['panel_user_id'] = '9007199254740994';
                break;
            case 'wrong-list-id':
                $provider->rebeccaList['users'][0]['id'] = 9007199254740994;
                break;
            case 'duplicate':
                $provider->rebeccaList = ['total' => 2, 'users' => [$entry, ['id' => 7] + $entry]];
                break;
            case 'truncated':
                $provider->rebeccaList['total'] = 2;
                break;
            case 'malformed':
                $provider->rebeccaList['users'] = (object) [0 => $entry];
                break;
            case 'case-alias':
                $provider->rebeccaList['users'][0]['username'] = strtoupper($name);
                break;
            case 'unknown':
                $provider->rebeccaList = ['users' => []];
                break;
            case 'timeout':
                $provider->rebeccaListDelay = 2_250_000;
                break;
            case 'panel-conflict':
                $pdo->prepare("INSERT INTO admin_manual_subscription
                    (id,panel_code,panel_name,username,source_invoice,created_at,provider_id)
                    VALUES (?,'m41','Marzban CORE-041',?,?,?,'9007199254740993')")
                    ->execute([str_pad(dechex(4199), 16, '0', STR_PAD_LEFT), $name, substr($draft['target'], 8), time()]);
                break;
        }
        $rebecca->clearCalls();
        try {
            ManualSaleProvisioning::submit($pdo, $provider, '10', $draft);
            throw new RuntimeException("$case incorrectly renewed the account.");
        } catch (InvalidArgumentException $error) {
            checkSale(str_contains($error->getMessage(), 'هویت'), "$case expected an account-evidence denial.");
        }
        $expected = $provider->rebeccaHideDetailId ? [$get($name), $list($name)] : [$get($name)];
        checkSale($rebecca->calls() === $expected && ManualSales::find($pdo, $draft['id']) === null
            && ReservationStore::opFind($pdo, $draft['id']) === null && ManualSales::history($pdo, $draft['id']) === [],
            "$case made no mutation, order, renewal operation or receipt.");
    }

    $name = 'r41-recovery';
    $draft = $seedRenewal($name, 4130);
    $provider->rebeccaHideDetailId = true;
    $provider->uncertainRenewal = true;
    $rebecca->clearCalls();
    checkSale(ManualSaleProvisioning::submit($pdo, $provider, '10', $draft)['state'] === 'review'
        && ManualSales::history($pdo, $draft['id']) === []
        && ReservationStore::opFind($pdo, $draft['id'])['stage'] === 'modify_sent'
        && $rebecca->calls() === [$get($name), $list($name), ['reset', $name, 'Rebecca CORE-041'],
            ['modify', $name, 'Rebecca CORE-041'], $get($name), $list($name)], 'Uncertain mutation remains in review with no receipt or alternate mutation.');
    $provider->rebeccaList['users'][0]['id'] = 9007199254740994;
    $rebecca->clearCalls();
    checkSale(ManualSaleProvisioning::verify($pdo, $provider, $draft['id'])['state'] === 'review'
        && ManualSales::history($pdo, $draft['id']) === [] && $rebecca->calls() === [$get($name), $list($name)],
        'Read-only verification rejects a different provider ID.');
    $provider->rebeccaList['users'][0]['id'] = 9007199254740993;
    $rebecca->clearCalls();
    checkSale(ManualSaleProvisioning::verify($pdo, $provider, $draft['id'])['state'] === 'delivered'
        && ManualSaleProvisioning::verify($pdo, $provider, $draft['id'])['state'] === 'delivered'
        && ReservationStore::opFind($pdo, $draft['id'])['stage'] === 'reconciled'
        && count(ManualSales::history($pdo, $draft['id'])) === 1 && $rebecca->calls() === [$get($name), $list($name)],
        'Resolved identity and exact terms reconcile once without any mutation.');

    $provider->uncertainRenewal = false;
    $name = 'r41-post-conflict';
    $post = $seedRenewal($name, 4132);
    $provider->rebeccaListAfterModify = ['total' => 1,
        'users' => [['username' => $name, 'id' => 9007199254740994, 'status' => 'active']]];
    $rebecca->clearCalls();
    checkSale(ManualSaleProvisioning::submit($pdo, $provider, '10', $post)['state'] === 'review'
        && ReservationStore::opFind($pdo, $post['id'])['stage'] === 'done'
        && ManualSales::history($pdo, $post['id']) === []
        && $rebecca->calls() === [$get($name), $list($name), ['reset', $name, 'Rebecca CORE-041'],
            ['modify', $name, 'Rebecca CORE-041'], $get($name), $get($name), $list($name)],
        'Provider term verification does not post a receipt when the post-mutation ID is different.');
    $provider->rebeccaListAfterModify = null;
    $other = $seedRenewal('m41-parity', 4131, 'Marzban CORE-041');
    $rebecca->clearCalls();
    $otherOrder = ManualSaleProvisioning::submit($pdo, $provider, '10', $other);
    $otherHistory = ManualSales::history($pdo, $other['id']);
    checkSale($otherOrder['state'] === 'delivered' && (string) $otherOrder['amount'] === '23000'
        && count($otherHistory) === 1 && (string) $otherHistory[0]['amount'] === '23000'
        && ManualSaleProvisioning::submit($pdo, $provider, '10', $other) === $otherOrder
        && ManualSaleProvisioning::verify($pdo, $provider, $other['id']) === $otherOrder
        && ManualSales::history($pdo, $other['id']) === $otherHistory && $rebecca->calls() === [],
        'Other providers retain their renewal path and replay the exact original order and receipt.');
    checkSale($provider->renewals === $successfulRenewals + 3 && $provider->resets === $successfulRenewals + 3
        && $pdo->query('SELECT SUM(Balance) FROM user')->fetchColumn() === $moneyBefore
        && $pdo->query('SELECT COUNT(*) FROM Payment_report')->fetchColumn() === $gatewayRows,
        'Only the five intended renewals reset and modify, and wallet and gateway rows retain parity.');
    printf("CORE-041 manual renewal: existing and omitted ID, nine denials, read-only reconciliation and other-panel parity passed (%.2f/%.2f ms).\n",
        ...$durationMs);

    $renameSub = 'abcdefabcdef0001';
    $renewId = 'abcdefabcdef0002';
    $debtId = 'abcdefabcdef0003';
    $saleId = 'abcdefabcdef0004';
    ManualSubscriptionRename::install($pdo);
    $pdo->prepare("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at,provider_id)
        VALUES (?,'r41','Rebecca CORE-041','r41-rename-old',?,'321')")->execute([$renameSub, time()]);
    $pdo->prepare("INSERT INTO admin_manual_subscription_rename
        (id,subscription_id,actor_id,panel_id,panel_code,panel_name,binding,provider_id,old_name,new_name,state,outcome,updated_by,created_at,updated_at)
        VALUES (?,?, '10','41','r41','Rebecca CORE-041',?,'321','r41-rename-old','r41-rename-new','attempted','pending','10',?,?)")
        ->execute([str_repeat('a', 32), $renameSub, str_repeat('b', 64), time(), time()]);
    $renameBlocks = static function (callable $call, string $test) use ($rebecca): void {
        $rebecca->clearCalls();
        try {
            $call();
        } catch (InvalidArgumentException $error) {
            checkSale($error->getMessage() === 'ابتدا وضعیت تغییر نام این اشتراک را تعیین تکلیف کنید.'
                && $rebecca->calls() === [], "$test blocked before touching the provider.");
            return;
        }
        throw new RuntimeException("$test allowed a writer during unresolved rename.");
    };
    $renameBlocks(static fn () => ManualSaleProvisioning::submit($pdo, $provider, '10',
        ['id' => $renewId, 'target' => $renameSub, 'volume' => 3, 'days' => 30, 'price' => 23000, 'paid' => true]), 'Renewal');
    $renameBlocks(static fn () => ManualSaleProvisioning::registerDebt($pdo, $provider, '10', $debtId, $renameSub, 5000), 'Ledger debt attach');
    $renameBlocks(static fn () => ManualSaleProvisioning::registerDebt($pdo, $provider, '10', $debtId, 'rebecca:r41:321:r41-rename-new', 5000),
        'Provider alias debt attach');
    $renameBlocks(static fn () => ManualSaleProvisioning::submit($pdo, $provider, '10',
        ['id' => $saleId, 'panel' => 'r41', 'username' => 'r41-rename-new', 'volume' => 3, 'days' => 30, 'price' => 23000, 'paid' => true]), 'Sale using intended alias');
    $renameBlocks(static fn () => ManualSaleProvisioning::deleteSubscription($pdo, $renameSub, $provider), 'Provider removal');
    $renameBlocks(static fn () => ManualSaleProvisioning::deleteSubscription($pdo, $renameSub), 'Ledger-only removal');

    $pdo->prepare("INSERT INTO admin_manual_sale (id,subscription_id,admin_id,panel_code,panel_name,username,gigabytes,days,
        amount,ip_limit,state,created_at,order_kind,evidence)
        VALUES (?,?,'10','r41','Rebecca CORE-041','r41-rename-old',3,30,23000,0,'review',?,'renew','{}')")
        ->execute([$renewId, $renameSub, time()]);
    $renameBlocks(static fn () => ManualSaleProvisioning::verify($pdo, $provider, $renewId), 'Renewal reconciliation');
    $pdo->prepare("UPDATE admin_manual_sale SET order_kind='sale' WHERE id=?")->execute([$renewId]);
    $renameBlocks(static fn () => ManualSaleProvisioning::verify($pdo, $provider, $renewId), 'Sale reconciliation');
    checkSale($pdo->query("SELECT COUNT(*) FROM renewal_lock WHERE service_key='inv:$renameSub'")->fetchColumn() == 0
        && ManualSales::subscription($pdo, $renameSub)['username'] === 'r41-rename-old'
        && ManualSales::find($pdo, $renewId)['state'] === 'review', 'Shared guards release their own locks and preserve local history.');
    echo "CORE-043 existing manual sale, renew, debt, removal and reconciliation guards passed.\n";

    $pdo->exec("ALTER TABLE marzban_panel ADD rebecca_service_id VARCHAR(19) DEFAULT '7'");
    RebeccaAccountClaims::install($pdo);
    $unknownId = 'abcdefabcdef0005';
    $unknownName = 'r41-existing-unknown';
    $rebecca->set(['/api/user/' . $unknownName => [200, '{"id":333,"username":"r41-existing-unknown","status":"active"}']]);
    $rebecca->clearCalls();
    $unknown = ManualSaleProvisioning::submit($pdo, $provider, '10',
        ['id' => $unknownId, 'panel' => 'r41', 'username' => $unknownName, 'volume' => 3, 'days' => 30, 'price' => 23000, 'paid' => true]);
    checkSale($unknown['state'] === 'review' && ManualSales::history($pdo, $unknownId) === []
        && ManualSales::subscription($pdo, $unknownId)['provider_id'] === null && $rebecca->calls() === [['GET', '/api/user/' . $unknownName]],
        'Staged manual sale retains an unknown existing account for review without provider mutation or receipt.');
    checkSale(ManualSaleProvisioning::submit($pdo, $provider, '10',
        ['id' => $unknownId, 'panel' => 'r41', 'username' => $unknownName, 'volume' => 3, 'days' => 30, 'price' => 23000, 'paid' => true])['state'] === 'review'
        && $rebecca->calls() === [['GET', '/api/user/' . $unknownName]], 'Replay remains idempotent while identity is unresolved.');
    echo "CORE-044 staged manual sale preserves unresolved identity without a second write.\n";
} finally {
    $rebecca->stop();
}
