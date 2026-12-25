<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Support;

use Faoxima\Admin\Web\Pages\PanelSettings;
use Faoxima\Admin\Web\Pages\ShopsettingsRequest;
use Faoxima\Orders\Checkout\CheckoutChannels;
use PDO;

final class SettingSearch
{
    private const ALIASES = [
        'Bot_Status' => 'bot status | bot service | وضعیت بات',
        'roll_Status' => 'terms acceptance | rules | تایید مقررات',
        'get_number' => 'phone request | mobile number | دریافت موبایل',
        'iran_number' => 'iran phone | شماره ایرانی',
        'auth_scope' => 'authentication scope | verification scope | دامنه احراز',
        'verifystart' => 'start verification | تایید شروع',
        'verifybucodeuser' => 'purchase verification | احراز خرید',
        'statusnewuser' => 'signup notification | new user | اعلان عضو جدید',
        'limit_usertest_all' => 'trial limit | سقف آزمایشی',
        'statusagentrequest' => 'reseller request | agent application | تقاضای نماینده',
        'agentreqprice' => 'reseller fee | هزینه نمایندگی',
        'affiliatesstatus' => 'referral program | affiliate | دعوت دوستان',
        'affiliatespercentage' => 'commission percentage | درصد معرف',
        'statussupportpv' => 'direct support | پشتیبانی خصوصی',
        'id_support' => 'support username | support id | آیدی پشتیبان',
        'antispam_status' => 'anti spam | antispam | ضد اسپم',
        'antispam_msg_count' => 'spam message limit | تعداد پیام اسپم',
        'antispam_seconds' => 'spam window | بازه ضد اسپم',
        'antispam_mute_seconds' => 'mute duration | مدت سکوت',
        'forced_miniapp_mode' => 'force mini app | اجبار مینی اپ',
        'miniapp_ticket_mode' => 'mini app ticket | تیکت مینی اپ',
        'categoryhelp' => 'help categories | گروه آموزش',
        'auto_remove_reply_keyboard' => 'remove keyboard | حذف صفحه کلید',
        'statusnamecustom' => 'display name | نام مستعار',
        'subscription_link_button' => 'subscription link | لینک ساب',
        'premium_emoji_status' => 'premium emoji | شکلک ویژه',
        'languageen' => 'english language | زبان لاتین',
        'languageru' => 'russian language | روسی',
        'status_keyboard_config' => 'config buttons | دکمه کانفیگ',
        'daywarn' => 'expiry warning | expiration alert | هشدار پایان زمان',
        'volumewarn' => 'traffic warning | volume alert | هشدار ترافیک',
        'removedayc' => 'expiry grace period | حذف پس از انقضا',
        'cronvolumere' => 'volume grace period | حذف پس از اتمام ترافیک',
        'on_hold_day' => 'first connection deadline | مهلت اتصال اولیه',
        'panel_curl_timeout' => 'panel timeout | زمان انتظار پنل',
        'cron_status' => 'cron jobs | scheduled tasks | زمان بندی کرون',
        'cron_status-test' => 'expired trial cleanup | حذف تست',
        'cron_status-day' => 'time reminder | یادآوری زمان',
        'cron_status-volume' => 'volume reminder | یادآوری حجم',
        'cron_status-remove' => 'expiry cleanup | پاک سازی زمان',
        'cron_status-remove_volume' => 'traffic cleanup | پاک سازی حجم',
        'cron_status-uptime_node' => 'node uptime | مانیتورینگ نود',
        'cron_status-uptime_panel' => 'panel uptime | مانیتورینگ پنل',
        'cron_status-on_hold' => 'first connection reminder | یادآور اتصال',
        'Cartstatus' => 'card transfer | کارت به کارت',
        'card_display_mode' => 'card display mode | نحوه نمایش کارت',
        'Cartstatuspv' => 'private receipt | رسید خصوصی',
        'CartDirect' => 'receipt username | گیرنده رسید',
        'minbalancecart' => 'minimum card payment | کف کارت',
        'maxbalancecart' => 'maximum card payment | سقف کارت',
        'checkpaycartfirst' => 'first card check | بررسی اولین کارت',
        'sbv_status' => 'forapp matching | تطبیق فوراپ',
        'autoconfirmcart' => 'automatic receipt approval | تایید رسید',
        'statuscardautoconfirm' => 'legacy card approval | تایید قدیمی کارت',
        'helpcart' => 'card help | راهنمای کارت',
        'chashbackcart' => 'card cashback | کش بک کارت',
        'digistatus' => 'crypto deposit | واریز ارز دیجیتال',
        'minbalancedigitaltron' => 'minimum crypto deposit | کف رمزارز',
        'maxbalancedigitaltron' => 'maximum crypto deposit | سقف رمزارز',
        'minbalance' => 'minimum wallet top up | کف شارژ',
        'maxbalance' => 'maximum wallet top up | سقف شارژ',
        'sbv_api_key' => 'forapp api key | کلید فوراپ',
        'merchant_zarinpal' => 'zarinpal merchant | مرچنت زرین پال',
        'marchent_tronseller' => 'legacy tronseller | کلید ترون سلر',
        'Channel_Report' => 'report group id | گروه گزارش',
        'receipt_topic_reporting' => 'receipt forwarding | ارسال رسید گروه',
        'buyreport' => 'purchase topic | موضوع خرید',
        'otherservice' => 'subscription topic | موضوع اشتراک',
        'reporttest' => 'trial topic | موضوع تست',
        'otherreport' => 'other events topic | موضوع سایر',
        'errorreport' => 'error topic | موضوع خطا',
        'paymentreport' => 'payment topic | موضوع پرداخت',
        'receiptreport' => 'receipt topic | موضوع رسید',
        'porsantreport' => 'commission topic | موضوع پورسانت',
        'reportnight' => 'nightly topic | گزارش شب',
        'reportcron' => 'cron topic | موضوع کرون',
        'backupfile' => 'backup topic | موضوع بکاپ',
        'statusextra' => 'extra traffic | حجم اضافی',
        'statustimeextra' => 'extra time | زمان اضافی',
        'statusdirectpabuy' => 'direct purchase | خرید مستقیم',
        'statusdisorder' => 'disable sales | توقف فروش',
        'statuschangeservice' => 'change service | تعویض سرویس',
        'statusshowprice' => 'show price | نمایش مبلغ',
        'configshow' => 'show config | نمایش تنظیم اتصال',
        'backserviecstatus' => 'service back button | برگشت سرویس',
    ];

    private const PROVIDERS = [
        'زرین‌پال' => ['zarinpal', 'زرین پال'], 'Plisio' => ['plisio', 'پلیسیو'], 'NowPayments' => ['nowpayments', 'ناوپیمنت'],
        'Tronado' => ['tronado', 'ترونادو'], 'TonPay' => ['tonpay', 'تون پی'], 'ریالیت' => ['rialit', 'ریالیت'],
        'Tetraminator' => ['tetraminator', 'تترامیناتور'], 'CubePay' => ['cubepay', 'کیوب پی'], 'بلوپال' => ['blupal', 'بلو پال'],
        'واریزا' => ['variza', 'واریزا'], 'آبان‌گیت‌وی' => ['abangateway', 'آبان گیت وی'], 'AtlasPay' => ['atlaspay', 'اطلس پی'],
        'استارز' => ['stars', 'استارز'], 'ایران‌پی' => ['iranpay', 'ایران پی'], 'پرفکت مانی' => ['perfect money', 'پرفکت مانی'],
    ];

    private static function aliases(string $id, string $label, string $section): string
    {
        if (isset(self::ALIASES[$id])) return self::ALIASES[$id];
        foreach (self::PROVIDERS as $name => $pair) {
            if (!str_contains($label, $name)) continue;
            [$en, $fa] = $pair;
            $kind = match ($section) {
                'limits' => str_starts_with($id, 'min') ? ['minimum', 'کف مبلغ'] : ['maximum', 'سقف مبلغ'],
                'keys' => str_starts_with($label, 'امضای') ? ['webhook signature', 'امضای وب هوک'] : ['api key', 'کلید اتصال'],
                'extras' => str_starts_with($id, 'help') ? ['help', 'راهنما'] : ['cashback', 'کش بک'],
                default => ['gateway', 'درگاه'],
            };
            return "$en $kind[0] | $kind[1] $fa";
        }
        return '';
    }

    /** Read identifiers only. Never fetch payment credentials or account values. */
    public static function available(PDO $db, string $store): array
    {
        $sql = match ($store) {
            'payment' => 'SELECT NamePay FROM PaySetting',
            'topic' => 'SELECT report FROM topicid',
            'shop' => 'SELECT 1 FROM shopSetting LIMIT 0',
            default => 'SHOW COLUMNS FROM setting',
        };
        try {
            $keys = $db->query($sql)->fetchAll(PDO::FETCH_COLUMN);
            if ($store === 'payment') array_push($keys, 'card_display_mode', 'sbv_api_key');
            if ($store === 'shop') return ['shop' => true];
            return array_fill_keys(array_map(static fn ($key) => strtolower(rtrim((string) $key)), $keys), true);
        } catch (\PDOException) {
            return [];
        }
    }

    public static function items(array $admin, int|string|null $owner): iterable
    {
        foreach (PanelSettings::sections() as $section => [$group, , $store, $fields]) {
            $page = $store === 'payment' ? 'finance.php' : 'settings.php';
            if (!PanelAccess::allows($admin, $page, 'GET', $owner)) continue;
            foreach ($fields as $id => [$type, $label, $options]) {
                $url = "$page?section=$section#setting-";
                yield [$url . $id, $label, '', self::aliases($id, $label, $section), $group, $store, strtolower($id)];
                $children = match ($type) {
                    'flags' => $options, 'role_money' => PanelSettings::ROLES, default => [],
                };
                foreach ($children as $key => $title) {
                    $child = "$id-$key";
                    $aliases = self::ALIASES[$child] ?? '';
                    if ($type === 'role_money') {
                        $role = ['f' => 'customer', 'n' => 'seller', 'n2' => 'advanced reseller'][$key];
                        $aliases = ($id === 'minbalance' ? "minimum wallet $role | کف شارژ " : "maximum wallet $role | سقف شارژ ") . $title;
                        $title = "$label $title";
                    }
                    yield [$url . $child, $title, '', $aliases, $group, $store, strtolower($id)];
                }
            }
        }
        if (!PanelAccess::allows($admin, 'shopsettings.php', 'GET', $owner)) return;
        try {
            $channels = CheckoutChannels::parse(\Faoxima\Orders\Checkout\CheckoutChannelStore::config() ?: '{}');
        } catch (\InvalidArgumentException | \JsonException) {
            $channels = [];
        }
        foreach (ShopsettingsRequest::groups($channels)['capabilities']['fields'] as $field) {
            $id = $field['name'];
            $aliases = self::ALIASES[$id] ?? '';
            if (preg_match('/^web_(email|password)_\d+_(.+)$/', $id, $m)) {
                $aliases = $m[1] === 'email' ? "email login $m[2] | کد ایمیل $m[2]" : "password login $m[2] | ورود رمز $m[2]";
            }
            yield ['shopsettings.php#setting-' . $id, $field['label'], '', $aliases, 'قابلیت‌های فروشگاه', 'shop', 'shop'];
        }
    }
}
