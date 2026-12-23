<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Support;

final class PanelNavigation
{
    private const AREAS = [
        'customers' => ['کاربران و پشتیبانی', 'users', [
            'کاربران و نمایندگان' => [
                ['users.php', 'کاربران', 'users', 'جست‌وجوی کاربر، نمایندگان، کیف پول و اشتراک‌های شخصی'],
                ['agent_requests.php', 'درخواست‌های نمایندگی', 'user-shield', 'صف نمایندگی، هزینهٔ ثبت‌شده، بررسی و اعلام نتیجه'],
            ],
            'پشتیبانی و ارتباطات' => [
                ['tickets.php', 'تیکت‌ها', 'message', 'صف درخواست‌های پشتیبانی و پاسخ به کاربران'],
                ['engagement.php', 'کانال‌های عضویت و دپارتمان‌ها', 'users', 'عضویت اجباری، گروه‌های پاسخ‌گو و پشتیبانی'],
                ['broadcast.php', 'پیام همگانی', 'paper-plane', 'ارسال اطلاعیه و پیگیری ارسال'],
            ],
        ]],
        'sales' => ['فروش و اشتراک‌ها', 'package', [
            'فروش و خدمات' => [
                ['subscriptions.php', 'اشتراک‌ها', 'package', 'مدیریت، تمدید و مشاهدهٔ اشتراک‌های آنلاین'],
                ['invoice.php', 'سفارش‌های خرید', 'receipt', 'پیگیری خرید، شمارهٔ سفارش و وضعیت تحویل'],
                ['service.php', 'عملیات اشتراک', 'sliders', 'پیگیری تغییرات و عملیات تمدید یا خرید حجم'],
                ['manual_sales.php', 'فروش دستی مدیریت', 'cart-check', 'ساخت یا اتصال اشتراک و ثبت تمدید و تسویهٔ دستی'],
                ['manual_sales_people.php', 'پرونده مشتریان', 'users', 'مشاهده مانده سفارش‌ها و اشتراک‌های فعلی مشتری'],
            ],
            'کاتالوگ و موجودی' => [
                ['product.php', 'پلن‌ها و قیمت‌گذاری', 'cart-shopping', 'محصولات، پلن‌ها و قیمت سطوح کاربری'],
                ['category.php', 'دسته‌بندی پلن‌ها', 'folder', 'گروه‌های قابل انتخاب هنگام خرید'],
                ['discounts.php', 'تخفیف و هدیه', 'gift', 'مدیریت کدها و مشوق‌های خرید'],
            ],
            'انبار و تحویل تخصصی' => [
                ['manual_service.php', 'موجودی فروش دستی', 'package', 'موجودی اشتراک‌های از پیش ساخته‌شده'],
                ['stock.php', 'انبار شبکهٔ ملی', 'package', 'موجودی تحویل در حالت شبکهٔ ملی'],
            ],
        ]],
        'finance' => ['مالی و پرداخت', 'wallet', [
            'رسید و تراکنش' => [
                ['payment.php', 'تراکنش‌ها', 'credit-card', 'سوابق پرداخت و واریزهای کیف پول'],
                ['cancelService.php', 'درخواست‌های مالی', 'rotate-left', 'پیگیری پرداخت‌ها، رسیدها و درخواست‌های بازگشت وجه'],
                ['receipts.php', 'رسیدهای پرداخت', 'receipt', 'بررسی و تصمیم‌گیری دربارهٔ رسیدها'],
                ['forapp.php', 'تطبیق فوراپ', 'credit-card', 'تطبیق پیامک و رسید بانکی'],
            ],
            'پیکربندی' => [
                ['reseller_credit.php', 'اعتبار نمایندگی', 'wallet', 'سقف بدهی نمایندگان در بات و مینی‌اپ'],
                ['finance.php', 'تنظیمات پرداخت', 'wallet', 'کارت بانکی، درگاه پرداخت، ارز دیجیتال و کیف پول'],
            ],
        ]],
        'monitoring' => ['گزارش و نظارت', 'chart-bar', [
            'گزارش‌ها و سوابق' => [
                ['reports.php', 'گزارش‌ها و تحلیل', 'chart-bar', 'آمار فروش، درآمد، تراکنش و خروجی گزارش'],
                ['activity.php', 'سوابق فعالیت‌ها', 'clock', 'سوابق اقدام مدیر و کاربر در حساب و اشتراک'],
            ],
            'سلامت و عیب‌یابی' => [
                ['readiness.php', 'آمادگی فروش', 'circle-check', 'بررسی مسیر خرید، تحویل، پرداخت و دسترسی مشتری'],
                ['service_health.php', 'سلامت موقعیت‌ها', 'server', 'پایش وضعیت اتصال پنل‌ها'],
                ['maintenance.php', 'کرون و پشتیبان‌گیری', 'clock', 'پایش کارهای زمان‌بندی‌شده، خطای اجرا و تحویل نسخهٔ پشتیبان'],
                ['logviewer.php', 'گزارش خطاها', 'folder', 'مشاهدهٔ گزارش‌های اجرایی و خطاها'],
            ],
        ]],
        'settings' => ['تنظیمات', 'gear', [
            'پنل‌ها و دسترسی' => [
                ['providers.php', 'موقعیت‌ها و پنل‌ها', 'server', 'اتصال ربکا و سایر پنل‌ها، ظرفیت و محدودیت اشتراک'],
                ['operators.php', 'حساب‌های مدیریتی', 'user-shield', 'مدیران، تغییر رمز و دسترسی‌های پنل وب'],
            ],
            'تنظیمات اختصاصی پنل‌ها' => [
                ['inbound.php', 'اینباندها', 'list', 'مدیریت مسیرهای اتصال'],
                ['seeting_x_ui.php', 'پیکربندی X-UI', 'sliders', 'تنظیمات اختصاصی پنل X-UI'],
            ],
            'رفتار و دسترسی' => [
                ['settings.php', 'تنظیمات ربات و مینی‌اپ', 'gear', 'ثبت‌نام، احراز هویت، ضد هرزنامه، کرون و گروه گزارش'],
                ['shopsettings.php', 'قابلیت‌های فروشگاه', 'cart-shopping', 'فروش، خرید حجم و زمان و تنظیمات اشتراک‌ها'],
                ['guides.php', 'راهنماهای اتصال', 'circle-info', 'مدیریت آموزش سیستم‌عامل، متن، رسانه و لینک دانلود'],
                ['filenaming.php', 'نام‌گذاری فایل‌ها', 'folder', 'الگوی نام پرونده‌های تحویلی'],
            ],
            'ظاهر و پیام‌ها' => [
                ['textbot.php', 'متن‌های ربات', 'text', 'پیام‌ها و متن‌های قابل ویرایش بات'],
                ['layout.php', 'چیدمان ربات', 'keyboard', 'ویرایش کیبورد اصلی، چیدمان حساب و دکمه‌های بخش‌های ربات، شامل اشتراک، پشتیبانی و پرداخت'],
                ['trust_channel.php', 'کانال اعتماد', 'shield-halved', 'گزارش عمومی خرید و تمدید'],
                ['appearance.php', 'ظاهر پنل من', 'sparkles', 'پوستهٔ روشن و تیره و رنگ پنل وب در همین مرورگر'],
                ['banner.php', 'بنرهای ربات', 'image', 'تصاویر شروع، کارت‌به‌کارت و خرید اشتراک'],
            ],
        ]],
    ];

    private const PARENTS = [
        'keyboard.php' => 'layout.php', 'account_layout.php' => 'layout.php', 'service_keyboard.php' => 'layout.php',
        'refund_review.php' => 'cancelservice.php', 'subscription_bulk.php' => 'subscriptions.php', 'user.php' => 'users.php', 'productedit.php' => 'product.php', 'miscsettings.php' => 'settings.php',
        'bulk_price.php' => 'product.php', 'order.php' => 'invoice.php', 'text.php' => 'textbot.php',
    ];

    public static function areas(array $admin, int|string|null $owner): array
    {
        $visible = [];
        foreach (self::AREAS as $key => [$title, $icon, $sections]) {
            $available = [];
            foreach ($sections as $section => $items) {
                $items = array_filter($items, static fn (array $item): bool => PanelAccess::allows($admin, $item[0], 'GET', $owner));
                foreach ($items as $index => $item) {
                    if ($item[0] === 'operators.php' && !PanelAccess::allows($admin, 'settings.php', 'GET', $owner)) {
                        $items[$index][1] = 'حساب من';
                        $items[$index][3] = 'تغییر رمز حساب مدیریتی خودم';
                    }
                }
                if ($items !== []) {
                    $available[$section] = array_values($items);
                }
            }
            if ($available !== []) {
                $visible[$key] = [$title, $icon, $available];
            }
        }
        return $visible;
    }

    public static function groups(array $admin, int|string|null $owner): array
    {
        return array_map(static fn (array $area): array => [$area[0], $area[1], array_merge(...array_values($area[2]))],
            array_values(self::areas($admin, $owner)));
    }

    public static function shortcuts(array $admin, int|string|null $owner): array
    {
        $links = ['users.php', 'subscriptions.php', 'invoice.php', 'tickets.php'];
        $items = [];
        foreach (self::groups($admin, $owner) as [, , $group]) {
            foreach ($group as $item) {
                if (in_array($item[0], $links, true)) {
                    $items[$item[0]] = $item;
                }
            }
        }
        return array_replace(array_intersect_key(array_flip($links), $items), $items);
    }

    public static function search(array $admin, int|string|null $owner, string $query, ?\PDO $db = null): array
    {
        $query = self::searchText($query);
        if ($query === '') {
            return [];
        }
        $tokens = array_unique(explode(' ', $query));
        $matches = [];
        $stores = [];
        foreach (self::areas($admin, $owner) as $key => [$group, , $sections]) {
            $items = array_merge(...array_values($sections));
            if ($key === 'settings' && PanelAccess::allows($admin, 'settings.php', 'GET', $owner)) {
                $items[] = ['settings.php?section=schedule#cleanup-settings', 'مهلت حذف خودکار اشتراک', 'clock',
                    'پاک‌سازی، پاک سازی پس از انقضا یا اتمام حجم'];
            }
            if ($key === 'settings') {
                foreach (SettingSearch::items($admin, $owner) as $entry) $items[] = $entry;
            }
            foreach ($items as $item) {
                [$url, $title, , $description] = $item;
                $section = $item[4] ?? $group;
                $name = self::searchText($title);
                $haystack = self::searchText("$group $section $title $description " . (isset($item[4]) ? '' : $url));
                $aliases = isset($item[4]) ? explode(' | ', self::searchText($description)) : [];
                $score = 0;
                foreach ($tokens as $token) {
                    if (!str_contains($haystack, $token)) {
                        continue 2;
                    }
                    $score += str_contains($name, $token) ? 2 : 1;
                }
                if ($db && isset($item[5])) {
                    $store = $item[5];
                    $stores[$store] ??= SettingSearch::available($db, $store);
                    if (!isset($stores[$store][$item[6]])) continue;
                }
                if (in_array($query, $aliases, true)) $score += 16;
                if (in_array($query, ['حذف', 'پاکسازی', 'پاک سازی', 'انقضا'], true) && str_ends_with($url, '#cleanup-settings')) $score += 25;
                $matches[] = ['title' => $title, 'sub' => $section, 'url' => $url,
                    'score' => $score + ($name === $query ? 20 : (str_contains($name, $query) ? 6 : 0))];
            }
        }
        usort($matches, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);
        return array_map(static fn (array $item): array => array_diff_key($item, ['score' => true]), array_slice($matches, 0, 6));
    }

    private static function searchText(string $value): string
    {
        $value = strtr(strtolower($value), ['ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'أ' => 'ا', 'إ' => 'ا', '‌' => '', 'ٔ' => '']);
        return trim(preg_replace('/[\s_\-]+/u', ' ', preg_replace('/[\x{064B}-\x{065F}\x{0640}]/u', '', $value) ?? '') ?? '');
    }

    public static function selected(string $page, string $link): bool
    {
        return (self::PARENTS[$page] ?? $page) === strtolower($link);
    }

    public static function area(string $page): ?string
    {
        foreach (self::AREAS as $key => [, , $sections]) {
            foreach (array_merge(...array_values($sections)) as [$link]) {
                if (self::selected($page, $link)) {
                    return $key;
                }
            }
        }
        return null;
    }

    public static function title(string $page): string
    {
        foreach (self::AREAS as [, , $sections]) {
            foreach (array_merge(...array_values($sections)) as [$link, $label]) {
                if (self::selected($page, $link)) {
                    return $label;
                }
            }
        }
        return $page === 'workspace.php' ? 'ابزارهای مدیریت' : 'نمای کلی';
    }
}
