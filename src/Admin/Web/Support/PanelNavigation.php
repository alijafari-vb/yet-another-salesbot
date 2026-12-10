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

    private const ALIASES = [
        'tickets.php' => ['درخواست پشتیبانی'],
        'engagement.php' => ['عضویت اجباری', 'دپارتمان پشتیبانی'],
        'broadcast.php' => ['اعلان عمومی', 'ارسال گروهی'],
        'invoice.php' => ['سفارش', 'فاکتور خرید'],
        'product.php' => ['تعرفه', 'کاتالوگ'],
        'discounts.php' => ['کد تخفیف', 'کد هدیه'],
        'receipts.php' => ['بررسی رسید', 'تأیید رسید'],
        'finance.php' => ['درگاه', 'درگاه پرداخت', 'کارت به کارت'],
        'service_health.php' => ['وضعیت پنل', 'پایش اتصال'],
        'maintenance.php' => ['بکاپ', 'backup', 'زمان‌بندی'],
        'logviewer.php' => ['لاگ', 'log'],
        'providers.php' => ['اتصال پنل', 'موقعیت فروش', 'ربکا'],
        'operators.php' => ['گذرواژه', 'رمز عبور'],
        'settings.php' => ['تنظیمات مینی اپ', 'mini app', 'احراز هویت'],
        'shopsettings.php' => ['تنظیمات فروشگاه', 'قابلیت خرید'],
        'guides.php' => ['آموزش دانلود', 'راهنمای نصب'],
        'filenaming.php' => ['نام فایل', 'الگوی فایل'],
        'textbot.php' => ['متن پیام', 'پیام خوشامد'],
        'layout.php' => ['کیبورد', 'منوی ربات', 'دکمه‌های بات'],
        'appearance.php' => ['تم', 'حالت تاریک', 'رنگ پنل', 'تم پنل'],
        'banner.php' => ['تصویر بنر', 'بنر خرید'],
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

    // Both web discovery surfaces receive this index from the already filtered areas.
    public static function searchIndex(array $areas): array
    {
        $index = [];
        foreach ($areas as [$group, , $sections]) {
            foreach ($sections as $section => $items) {
                foreach ($items as [$url, $title, , $description]) {
                    $index[] = [
                        'url' => $url, 'title' => $title, 'group' => $group, 'section' => $section,
                        'description' => $description, 'aliases' => self::ALIASES[$url] ?? [],
                    ];
                }
            }
        }
        return $index;
    }

    public static function search(array $admin, int|string|null $owner, string $query): array
    {
        $query = self::searchText($query);
        if ($query === '') {
            return [];
        }
        $tokens = array_unique(explode(' ', $query));
        $matches = [];
        foreach (self::searchIndex(self::areas($admin, $owner)) as $position => $item) {
            $label = self::searchText($item['title']);
            $text = self::searchText(implode(' ', [$item['group'], $item['section'], $item['title'],
                $item['description'], $item['url'], ...$item['aliases']]));
            $score = 0;
            foreach ($tokens as $token) {
                if (!str_contains($text, $token)) {
                    continue 2;
                }
                $score += str_contains($label, $token) ? 3 : 1;
            }
            $rank = match (true) {
                $label === $query => 4,
                in_array($query, array_map(self::searchText(...), $item['aliases']), true) => 3,
                str_starts_with($label, $query) => 2,
                str_contains($label, $query) => 1,
                default => 0,
            };
            $matches[] = ['title' => $item['title'], 'sub' => $item['group'], 'url' => $item['url'],
                'rank' => $rank, 'score' => $score, 'position' => $position];
        }
        usort($matches, static fn (array $a, array $b): int =>
            ($b['rank'] <=> $a['rank']) ?: ($b['score'] <=> $a['score']) ?: ($a['position'] <=> $b['position']));
        return array_map(static fn (array $item): array => array_intersect_key($item, ['title' => true, 'sub' => true, 'url' => true]),
            array_slice($matches, 0, 6));
    }

    private static function searchText(string $value): string
    {
        $value = strtr(strtolower($value), [
            'ي' => 'ی', 'ى' => 'ی', 'ك' => 'ک', 'آ' => 'ا', 'أ' => 'ا', 'إ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ۀ' => 'ه',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        $value = preg_replace('/[\x{0640}\x{064B}-\x{065F}\x{0670}\x{200B}-\x{200F}]/u', '', $value) ?? '';
        return trim(preg_replace('/[^\p{L}\p{N}]+/u', ' ', $value) ?? '');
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
