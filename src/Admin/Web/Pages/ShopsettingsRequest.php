<?php

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Security\WebAccess;
use Faoxima\Admin\Web\Support\PanelSensitive;
use Faoxima\Api\Runtime\SellerEnrollment;
use Faoxima\Api\Runtime\SellerReview;
use Faoxima\Api\Runtime\StorefrontAccounts;
use Faoxima\Api\Runtime\StorefrontLogin;
use Faoxima\Orders\Checkout\CheckoutChannels;
use PDO;
use Faoxima\Telegram\Runtime\SellerBotRegistry;
use Faoxima\Orders\Checkout\SellerMembership;

/**
 * Handler stage. Inherited by value: $pdo.
 * Inherited or exported by reference: $SHOP_GROUPS, $_csrf, $query, $r, $row, $savedNum, $shopRows, $showSaved, $tableMissing.
 * Returns true to continue the request pipeline, anything else stops it.
 */
final class ShopsettingsRequest
{
    public static function groups(array $channels): array
    {
        $SHOP_GROUPS = [
            'capabilities' => [
                'title' => 'قابلیت‌های فروشگاه',
                'icon'  => 'package',
                'fields' => [
                    ['type' => 'toggle', 'name' => 'statusextra',        'label' => 'فعال‌سازی خرید حجم اضافه',          'on' => 'onextra',         'off' => 'offextra'],
                    ['type' => 'toggle', 'name' => 'statustimeextra',    'label' => 'فعال‌سازی خرید زمان اضافه',         'on' => 'ontimeextraa',    'off' => 'offtimeextraa'],
                    ['type' => 'toggle', 'name' => 'statusdirectpabuy',  'label' => 'پرداخت مستقیم (بدون شارژ کیف پول)','on' => 'ondirectbuy',     'off' => 'offdirectbuy'],
                    ['type' => 'toggle', 'name' => 'statusdisorder',     'label' => 'حالت غیرفعال‌سازی فروش (Disorder)', 'on' => 'ondisorder',      'off' => 'offdisorder'],
                    ['type' => 'toggle', 'name' => 'statuschangeservice','label' => 'اجازه‌ی تغییر سرویس',                'on' => 'onstatus',        'off' => 'offstatus'],
                    ['type' => 'toggle', 'name' => 'statusshowprice',    'label' => 'نمایش قیمت روی محصولات',            'on' => 'onshowprice',     'off' => 'offshowprice'],
                    ['type' => 'toggle', 'name' => 'configshow',         'label' => 'نمایش کانفیگ به کاربر',              'on' => 'onconfig',        'off' => 'offconfig'],
                    ['type' => 'toggle', 'name' => 'backserviecstatus',  'label' => 'دکمه بازگشت در منوی سرویس',          'on' => 'on',              'off' => 'off'],
                ],
            ],

        ];
        foreach ($channels as $channel => $config) {
            $SHOP_GROUPS['capabilities']['fields'][] = [
                'type' => 'toggle', 'name' => StorefrontAccounts::setting($channel, $config['sellerId']),
                'label' => 'ورود وب با نام کاربری و رمز برای ' . ($config['brand']['name'] ?? $channel) . ' (' . $channel . ')',
                'on' => 'on', 'off' => 'off',
            ];
            if (!getenv('YASB_WEB_LOGIN_SOCKET', true)) {
                continue;
            }
            $SHOP_GROUPS['capabilities']['fields'][] = [
                'type' => 'toggle', 'name' => StorefrontLogin::setting($channel, $config['sellerId']),
                'label' => 'ورود وب با کد ایمیلی برای ' . ($config['brand']['name'] ?? $channel) . ' (' . $channel . ')',
                'on' => 'on', 'off' => 'off',
            ];
        }
        return $SHOP_GROUPS;
    }

    public static function handle(
        &$SHOP_GROUPS,
        &$_csrf,
        $pdo,
        &$query,
        &$r,
        &$row,
        &$savedNum,
        &$shopRows,
        &$showSaved,
        &$tableMissing,
        &$sellerReviews = null,
        &$sellerMemberships = null,
        &$botRegistrations = null
    ) {
        $query = $pdo->prepare("SELECT * FROM admin WHERE username=:username");
        $query->bindValue(":username", $_SESSION["user"] ?? '', PDO::PARAM_STR);
        $query->execute();
        $adminRow = $query->fetch(PDO::FETCH_ASSOC);
        if (!isset($_SESSION["user"]) || !$adminRow) {
            header('Location: login.php');
            exit;
        }
        if (!WebAccess::allowsRole($adminRow, ['administrator'], $GLOBALS['adminnumber'] ?? null)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            exit('دسترسی غیرمجاز');
        }

        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        $_csrf = $_SESSION['csrf_token'];
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $incoming = $_POST['_csrf'] ?? '';
            if (!is_string($incoming) || !hash_equals($_SESSION['csrf_token'], $incoming)) {
                http_response_code(403);
                exit('درخواست نامعتبر — توکن CSRF اشتباه است');
            }
        }


        $tableMissing = false;
        try {
            $check = $pdo->query("SHOW TABLES LIKE 'shopSetting'");
            if ($check && $check->fetchColumn() === false) $tableMissing = true;
        } catch (\Throwable $e) {
            $tableMissing = true;
        }


        try {
            $channels = CheckoutChannels::parse(\Faoxima\Orders\Checkout\CheckoutChannelStore::config($pdo) ?: '{}');
        } catch (\InvalidArgumentException | \JsonException) {
            error_log('[shopsettings] Web login requires valid checkout channels');
            $channels = [];
        }
        $sellerReviews = [];
        $sellerMemberships = [];
        $memberSource = $reviewSource = null;
        $admin = (string) $adminRow['username'];
        $botRegistrations = [];
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['reauth_action'])) {
            $action = $_POST['reauth_action'] ?? '';
            $channelName = $_POST['reauth_channel'] ?? '';
            $proof = $_POST['reauth_proof'] ?? '';
            $fields = array_keys($_POST);
            sort($fields);
            if (!is_string($action) || !in_array($action, ['suspend_bot', 'restore_bot'], true)
                || !is_string($channelName) || !isset($channels[$channelName])
                || $fields !== ['_csrf', 'reauth_action', 'reauth_channel', 'reauth_proof']
                || !PanelSensitive::consume($pdo, $adminRow, session_id(), $action, 'bot:' . $channelName, $proof)) {
                http_response_code(403);
                header('Content-Type: text/plain; charset=utf-8');
                exit('احراز دوباره لازم است یا درخواست منقضی شده است.');
            }
            try {
                $changed = $action === 'suspend_bot'
                    ? SellerBotRegistry::suspend($pdo, $channelName, $channels[$channelName], $admin)
                    : SellerBotRegistry::restore($pdo, $channelName, $channels[$channelName], $admin);
                if (!$changed) throw new \DomainException();
                $_SESSION['shop_save_notice'] = $action === 'suspend_bot'
                    ? 'اتصال ربات معلق شد و دریافت پیام‌های آن متوقف است.'
                    : 'اتصال ربات بازیابی شد.';
            } catch (\DomainException | \PDOException) {
                $_SESSION['shop_save_error'] = 'وضعیت اتصال ربات تغییر نکرد. وضعیت فعلی و تنظیمات کانال را بررسی کنید.';
            }
            header('Location: shopsettings.php#seller-bots', true, 303);
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['register_bot']) || isset($_POST['revoke_bot']))) {
            $name = $_POST['register_bot'] ?? $_POST['revoke_bot'];
            try {
                if (!is_string($name) || !isset($channels[$name]) || count($_POST) !== 2) throw new \DomainException();
                if (isset($_POST['revoke_bot'])) {
                    if (!SellerBotRegistry::revoke($pdo, $name, $channels[$name], $admin)) throw new \DomainException();
                    unset($_SESSION['bot_command']);
                } else {
                    $command = SellerBotRegistry::issue($pdo, $name, $channels[$name], $admin);
                    $_SESSION['bot_command'] = [$name, $command, time() + 300];
                }
            } catch (\DomainException | \PDOException) {
                $_SESSION['shop_save_error'] = 'درخواست انجام نشد. شناسه و مالک را بررسی کنید. پس از قطع اتصال، توکن و کلید وب‌هوک هر دو باید تازه باشند.';
            }
            header('Location: shopsettings.php#seller-bots', true, 303);
            exit;
        }
        $pending = $_SESSION['bot_command'] ?? null;
        unset($_SESSION['bot_command']);
        foreach ($channels as $name => $config) {
            if (!isset($config['registrationOwner'])) continue;
            header('Cache-Control: private, no-store');
            try {
                $status = SellerBotRegistry::status($pdo, $name, $config);
                $active = $status === 'active';
                $botRegistrations[$name] = [
                    'name' => $config['brand']['name'], 'id' => strstr($config['botToken'], ':', true),
                    'changed' => $status === 'changed', 'active' => $active, 'suspended' => $status === 'suspended',
                    'command' => $status === 'inactive' && $pending && $pending[0] === $name
                        && $pending[2] > time() ? $pending[1] : null,
                ];
            } catch (\PDOException) {
                $botRegistrations = [];
                $_SESSION['shop_save_error'] = 'جدول ثبت ربات‌ها در دسترس نیست.';
                break;
            }
        }
        if (SellerReview::authorized($admin)) {
            foreach ($channels as $channel => $config) {
                $policy = SellerEnrollment::policy(getenv('FAOXIMA_STOREFRONT_WEB_ORIGIN', true) ?: '', $channel, $config['sellerId']);
                if ($policy !== null) {
                    $memberSource = $policy['source'];
                    if (!empty($policy['manual'])) $reviewSource = $memberSource;
                    break;
                }
            }
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['seller_membership'])) {
            if (!$memberSource) {
                http_response_code(403);
                exit;
            }
            foreach (['seller_membership', 'revision', 'operation', 'reason'] as $field) {
                if (!is_string($_POST[$field] ?? null)) {
                    http_response_code(400);
                    exit;
                }
            }
            try {
                if (!preg_match('/^[1-9][0-9]{0,17}$/D', $_POST['revision'])) throw new \DomainException();
                SellerMembership::change($pdo, $memberSource, $_POST['seller_membership'], (int) $_POST['revision'],
                    $_POST['operation'], $_POST['reason'], $admin);
            } catch (\DomainException) {
                $_SESSION['shop_save_error'] = 'عضویت تغییر نکرد. وضعیت فعلی و دلیل تغییر را بررسی کنید.';
            }
            header('Location: shopsettings.php#seller-memberships', true, 303);
            exit;
        }
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['seller_review'])) {
            if (!$reviewSource) {
                http_response_code(403);
                exit;
            }
            foreach (['seller_review', 'decision', 'reason'] as $field) {
                if (!is_string($_POST[$field] ?? null)) {
                    http_response_code(400);
                    exit;
                }
            }
            try {
                SellerReview::decide($pdo, $reviewSource, $_POST['seller_review'], $_POST['decision'], $_POST['reason'], $admin);
            } catch (\DomainException) {
                $_SESSION['shop_save_error'] = 'درخواست تغییر کرده یا دلیل تصمیم معتبر نیست. صف را دوباره بررسی کنید.';
            }
            header('Location: shopsettings.php#seller-reviews', true, 303);
            exit;
        }
        if ($memberSource) {
            header('Cache-Control: private, no-store');
            $sellerMemberships = SellerMembership::listing($pdo, $memberSource);
        }
        if ($reviewSource) {
            $sellerReviews = SellerReview::queue($pdo, $reviewSource);
        }
        $SHOP_GROUPS = self::groups($channels);
        $shopRows = [];
        if (!$tableMissing) {
            try {
                $r = $pdo->query("SELECT Namevalue, value FROM shopSetting");
                if ($r) {
                    foreach ($r->fetchAll(PDO::FETCH_ASSOC) as $row) {
                        $shopRows[(string)$row['Namevalue']] = (string)$row['value'];
                    }
                }
            } catch (\Throwable $e) {
                $tableMissing = true;
                error_log('[panel/shopsettings] load failed: ' . $e->getMessage());
            }
        }




        $savedCount = 0;
        if (!$tableMissing && $_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST['_save'])) {
            try {
                $savedCount = ShopsettingsRequestHelpers::fx_shop_save_settings($pdo, $SHOP_GROUPS, $_POST);
                $redirect = 'shopsettings.php?saved=' . $savedCount;
            } catch (\DomainException $error) {
                $_SESSION['shop_save_error'] = $error->getMessage();
                $redirect = 'shopsettings.php';
            } catch (\Throwable $error) {
                error_log('[panel/shopsettings] save failed: ' . $error->getCode());
                $_SESSION['shop_save_error'] = 'ذخیرهٔ تنظیمات انجام نشد. دوباره تلاش کنید.';
                $redirect = 'shopsettings.php';
            }
            header('Location: ' . $redirect, true, 303);
            exit;
        }

        $showSaved = isset($_GET['saved']);
        $savedNum  = isset($_GET['saved']) ? (int)$_GET['saved'] : 0;



        return true;
    }
}
