<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use Faoxima\Api\Runtime\BankFundingWorkspace;
use Faoxima\Api\Runtime\SellerManagementWorkspace;
use Faoxima\Orders\Checkout\BankFunding;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerTransfer;
use PDO;

/** Published sellerBot/chat and ownerBot/chat for an active, privately addressed agent shop. */
final class SellerChatMenu
{
    /**
     * Main-keyboard tokens the shop bot may reuse. Wallets, trials, referrals and
     * affiliate entry points stay on the main bot and are never copied here.
     */
    private const TOKEN_ACTIONS = [
        'text_sell' => ['buy', 'home_buy'],
        'text_Tariff_list' => ['buy', 'home_tariff'],
        'text_extend' => ['services', 'extendbtn'],
        'text_Purchased_services' => ['services', 'home_myservices'],
        'accountwallet' => ['account', 'home_account'],
        'text_help' => ['help', 'helpbtns'],
        'text_support' => ['support', 'supportbtns'],
        'text_miniapp_button' => ['miniapp', 'home_account'],
    ];

    private const FALLBACK_LABELS = [
        'text_sell' => 'خرید اشتراک',
        'text_extend' => 'تمدید',
        'text_Purchased_services' => 'اشتراک‌ها',
        'accountwallet' => 'حساب',
        'text_help' => 'راهنمای اتصال',
        'text_Tariff_list' => 'پلن‌ها',
        'text_support' => 'پشتیبانی',
        'text_miniapp_button' => 'ورود به مینی‌اپ',
    ];

    /** Mirrors the main bot's default home_menu colours when defaults are enabled. */
    private const DEFAULT_STYLES = [
        'home_buy' => 'success',
        'home_myservices' => 'primary',
        'home_account' => 'success',
        'home_tariff' => 'primary',
        'extendbtn' => 'success',
        'helpbtns' => 'primary',
        'supportbtns' => 'primary',
    ];

    public static function render(PDO $db, array $channels, string $name, array $channel, string $brand,
        string $link, int $actor, ?string $command): array
    {
        $owner = $actor === $channel['registrationOwner']
            && SellerManagementWorkspace::available($db, $name, $channel, $actor);
        if ($owner && in_array($command, ['start', 'menu'], true)) {
            [$text, $buttons] = self::management($db, $channels, $name, $channel, $brand, $link, $actor);
            return [$text, self::styleRows($db, $buttons)];
        }

        $text = match ($command) {
            'account' => "$brand\nشناسهٔ مشتری: $actor\nبرای مشاهدهٔ جزئیات «حساب» را باز کنید.",
            'support' => empty($channel['directSupport']) ? 'آیدی پشتیبانی هنوز ثبت نشده است.'
                : 'برای گفت‌وگو با نماینده روی پشتیبانی بزنید.',
            'help' => "خرید اشتراک: /shop\nمصرف و تمدید: /services\nوضعیت پرداخت: /orders\nحساب: /account\nپشتیبانی: /support",
            default => "به $brand خوش آمدید.",
        };
        if ($owner && in_array($command, ['help', 'support'], true)) {
            if ($channel['allowCardSetup']) $text .= "\nثبت یک‌باره کارت و نام صاحب حساب\n/setcard شماره‌کارت نام صاحب حساب";
            $text .= "\nتنظیم آیدی پشتیبانی\n/setsupport @username\nحذف آیدی\n/setsupport -";
        }

        // Seller policy disables customer wallets and trials. Do not expose the main shop's facilities.
        return [$text, self::customerButtons($db, $name, $channel, $link, $actor, $owner)];
    }

    /**
     * Allowed main-keyboard rows, already scoped to this shop link and styled with
     * the same setting.keyboard_styles_all map. Returns [] when the main layout is
     * absent, invalid, or has no seller-safe token so callers keep their fallback.
     */
    public static function keyboardRows(PDO $db, array $channel, string $link): array
    {
        $settings = self::settings($db);
        return self::buildKeyboardRows($db, $channel, $link, $settings);
    }

    /** Apply keyboard_styles_all/main-button styles to arbitrary inline rows. */
    public static function styleRows(PDO $db, array $rows, ?array $settings = null): array
    {
        if ($rows === []) return [];
        $settings ??= self::settings($db);
        $styles = self::styles($settings);
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row)) continue;
            $clean = [];
            foreach ($row as $button) {
                if (!is_array($button)) continue;
                $sk = isset($button['_rxsk']) ? (string) $button['_rxsk'] : '';
                unset($button['_rxsk'], $button['_rxap'], $button['_rxkeep'], $button['_rxck'], $button['_rxcolor']);
                if (isset($button['style'])) {
                    if (!in_array($button['style'], ['primary', 'success', 'danger'], true)) {
                        unset($button['style']);
                    }
                } elseif ($sk !== '' && isset($styles['map'][$sk])) {
                    if ($styles['map'][$sk] !== 'none') $button['style'] = $styles['map'][$sk];
                } elseif ($sk !== '' && $styles['defaults'] && isset(self::DEFAULT_STYLES[$sk])) {
                    $button['style'] = self::DEFAULT_STYLES[$sk];
                }
                $clean[] = $button;
            }
            if ($clean !== []) $result[] = $clean;
        }
        return $result;
    }

    private static function customerButtons(PDO $db, string $name, array $channel, string $link, int $actor, bool $owner): array
    {
        $settings = self::settings($db);
        $rows = self::buildKeyboardRows($db, $channel, $link, $settings);
        if ($rows === []) {
            $buttons = [
                [self::buyButton('خرید اشتراک', 'home_buy'), self::servicesButton('اشتراک‌ها', 'home_myservices')],
                [self::accountButton('حساب', $link)],
                [self::helpButton('راهنمای اتصال', $link)],
            ];
            if (!empty($channel['directSupport'])) {
                $buttons[2][] = self::supportButton('پشتیبانی', $channel['directSupport']);
            }
            $buttons[] = [['text' => 'سوابق', 'callback_data' => 'ys:s:0']];
            $buttons[] = [self::bot('خانهٔ فروشگاه', $db, $name, $channel, $actor, 'sellerBot/chat')];
            $buttons[] = [self::app('ورود به مینی‌اپ', $link . '&view=customer')];
            if ($owner) $buttons[] = [['text' => 'بازگشت به مدیریت', 'callback_data' => 'seller:owner']];
            return self::styleRows($db, $buttons, $settings);
        }

        $seen = [];
        foreach ($rows as $row) {
            foreach ($row as $button) {
                $action = self::buttonAction($button);
                if ($action !== null) $seen[$action] = true;
            }
        }
        $missing = [];
        if (!isset($seen['buy']) || !isset($seen['services'])) {
            $pair = [];
            if (!isset($seen['buy'])) $pair[] = self::buyButton('خرید اشتراک', 'home_buy');
            if (!isset($seen['services'])) $pair[] = self::servicesButton('اشتراک‌ها', 'home_myservices');
            if ($pair !== []) $missing[] = $pair;
        }
        if (!isset($seen['account'])) $missing[] = [self::accountButton('حساب', $link)];
        $helpRow = [];
        if (!isset($seen['help'])) $helpRow[] = self::helpButton('راهنمای اتصال', $link);
        if (!empty($channel['directSupport']) && !isset($seen['support'])) {
            $helpRow[] = self::supportButton('پشتیبانی', $channel['directSupport']);
        }
        if ($helpRow !== []) $missing[] = $helpRow;
        if (!isset($seen['orders'])) $missing[] = [['text' => 'سوابق', 'callback_data' => 'ys:s:0']];
        $missing[] = [self::bot('خانهٔ فروشگاه', $db, $name, $channel, $actor, 'sellerBot/chat')];
        if (!isset($seen['miniapp'])) $missing[] = [self::app('ورود به مینی‌اپ', $link . '&view=customer')];
        if ($owner) $missing[] = [['text' => 'بازگشت به مدیریت', 'callback_data' => 'seller:owner']];
        return self::styleRows($db, array_merge($rows, $missing), $settings);
    }

    private static function buildKeyboardRows(PDO $db, array $channel, string $link, array $settings): array
    {
        $raw = $settings['keyboardmain'] ?? '';
        if (!is_string($raw) || trim($raw) === '') return [];
        $layout = json_decode($raw, true);
        $layoutRows = is_array($layout) && isset($layout['keyboard']) && is_array($layout['keyboard'])
            ? $layout['keyboard'] : [];
        if ($layoutRows === []) return [];

        $allowed = [];
        foreach ($layoutRows as $row) {
            if (!is_array($row)) continue;
            foreach ($row as $button) {
                $token = is_string($button) ? trim($button)
                    : (is_array($button) && is_string($button['text'] ?? null) ? trim($button['text']) : '');
                if ($token !== '' && isset(self::TOKEN_ACTIONS[$token])) $allowed[$token] = true;
            }
        }
        if ($allowed === []) return [];
        $labels = self::textbotLabels($db, array_keys($allowed));
        $seen = [];
        $rows = [];
        foreach ($layoutRows as $row) {
            if (!is_array($row)) continue;
            $cleanRow = [];
            foreach ($row as $rawButton) {
                $token = is_string($rawButton) ? trim($rawButton)
                    : (is_array($rawButton) && is_string($rawButton['text'] ?? null) ? trim($rawButton['text']) : '');
                if ($token === '' || !isset(self::TOKEN_ACTIONS[$token])) continue;
                [$action, $styleKey] = self::TOKEN_ACTIONS[$token];
                if ($action === 'support' && empty($channel['directSupport'])) continue;
                if (isset($seen[$action])) continue;
                $label = self::label($token, $labels);
                $button = match ($action) {
                    'buy' => self::buyButton($label, $styleKey),
                    'services' => self::servicesButton($label, $styleKey),
                    'account' => self::accountButton($label, $link, $styleKey),
                    'help' => self::helpButton($label, $link, $styleKey),
                    'miniapp' => self::app($label, $link . '&view=customer'),
                    'support' => self::supportButton($label, (string) $channel['directSupport'], $styleKey),
                };
                if (is_array($rawButton) && isset($rawButton['style'])
                    && in_array($rawButton['style'], ['primary', 'success', 'danger', 'none'], true)) {
                    $button['style'] = $rawButton['style'];
                    unset($button['_rxsk']);
                } elseif ($action === 'miniapp') {
                    $button['_rxsk'] = $styleKey;
                }
                $cleanRow[] = $button;
                $seen[$action] = true;
            }
            if ($cleanRow !== []) $rows[] = $cleanRow;
        }
        if ($rows === []) return [];
        return self::styleRows($db, $rows, $settings);
    }

    private static function settings(PDO $db): array
    {
        try {
            $stmt = $db->query('SELECT keyboardmain, keyboard_styles_all FROM setting LIMIT 1');
            $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : null;
            return is_array($row) ? $row : [];
        } catch (\Throwable) {
            return [];
        }
    }

    private static function textbotLabels(PDO $db, array $tokens): array
    {
        if ($tokens === []) return [];
        try {
            $marks = implode(',', array_fill(0, count($tokens), '?'));
            $stmt = $db->prepare("SELECT id_text, text FROM textbot WHERE id_text IN ($marks)");
            $stmt->execute(array_values($tokens));
            $labels = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $value = is_string($row['text'] ?? null) ? trim($row['text']) : '';
                if ($value !== '') $labels[(string) $row['id_text']] = $value;
            }
            return $labels;
        } catch (\Throwable) {
            return [];
        }
    }

    private static function label(string $token, array $labels): string
    {
        $label = $labels[$token] ?? self::FALLBACK_LABELS[$token];
        if ($token === 'accountwallet'
            && (str_contains($label, 'کیف پول') || str_contains($label, 'شارژ') || stripos($label, 'wallet') !== false)) {
            return self::FALLBACK_LABELS[$token];
        }
        return $label;
    }

    private static function styles(array $settings): array
    {
        $defaults = true;
        $map = [];
        $raw = $settings['keyboard_styles_all'] ?? '';
        if (is_string($raw) && trim($raw) !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                if (array_key_exists('_use_defaults', $decoded)) $defaults = (bool) $decoded['_use_defaults'];
                foreach ($decoded as $section => $pairs) {
                    if ($section === '_use_defaults' || !is_array($pairs)) continue;
                    foreach ($pairs as $key => $style) {
                        if (is_string($style) && in_array($style, ['primary', 'success', 'danger', 'none'], true)) {
                            $map[(string) $key] = $style;
                        }
                    }
                }
            }
        }
        return ['map' => $map, 'defaults' => $defaults];
    }

    public static function buttonAction(array $button): ?string
    {
        $callback = (string) ($button['callback_data'] ?? '');
        if (str_starts_with($callback, 'ys:c:')) return 'buy';
        if (str_starts_with($callback, 'ys:v:')) return 'services';
        if (str_starts_with($callback, 'ys:s:')) return 'orders';
        if (str_starts_with($callback, 'v3:')) return 'home';
        $url = (string) ($button['web_app']['url'] ?? '');
        if ($url !== '') {
            if (str_contains($url, 'section=guide')) return 'help';
            if (str_contains($url, 'section=account')) return 'account';
            if (str_contains($url, 'view=customer')) return 'miniapp';
        }
        if (str_starts_with((string) ($button['url'] ?? ''), 'https://t.me/')) return 'support';
        return null;
    }

    private static function buyButton(string $label, string $styleKey): array
    {
        return ['text' => $label, 'callback_data' => 'ys:c:0', '_rxsk' => $styleKey];
    }

    private static function servicesButton(string $label, string $styleKey): array
    {
        return ['text' => $label, 'callback_data' => 'ys:v:0', '_rxsk' => $styleKey];
    }

    private static function accountButton(string $label, string $link, string $styleKey = 'home_account'): array
    {
        return ['text' => $label, 'web_app' => ['url' => $link . '&section=account'], '_rxsk' => $styleKey];
    }

    private static function helpButton(string $label, string $link, string $styleKey = 'helpbtns'): array
    {
        return ['text' => $label, 'web_app' => ['url' => $link . '&section=guide&view=customer'], '_rxsk' => $styleKey];
    }

    private static function supportButton(string $label, string $username, string $styleKey = 'supportbtns'): array
    {
        return ['text' => $label, 'url' => 'https://t.me/' . $username, '_rxsk' => $styleKey];
    }

    private static function management(PDO $db, array $channels, string $name, array $channel, string $brand,
        string $link, int $actor): array
    {
        $text = "مدیریت $brand";
        $buttons = [];
        $workspace = $link . '&section=transfer&workspace=owner/';
        $plans = $channel['allowPlans'];
        $view = ['text' => 'دید مشتری', 'callback_data' => 'seller:view'];
        if (!$channel['allowCardSetup']) {
            if ($plans) $buttons[] = [['text' => 'پلن‌ها', 'callback_data' => 'plans:list:0']];
            $buttons[] = [$view];
            return [$text, $buttons];
        }

        $seller = $channel['sellerId'];
        $credit = SellerCredit::statement($db, $seller);
        $capacity = $credit && $credit['reconciled'] && !$credit['suspended'] ? $credit['purchaseCapacityToman'] : 0;
        if ($credit) {
            $text .= !$credit['reconciled'] ? "\nمانده نیازمند تطبیق مالی مرکز است."
                : "\nاعتبار قابل استفاده: $capacity تومان\nرزرو: {$credit['reservedToman']} تومان";
            if ($credit['suspended']) $text .= "\nمصرف اعتبار معلق است.";
            $routes = BankFundingWorkspace::routes($db, $name, $channels, (string) $actor, null, $actor);
            if ($credit['reconciled'] && !$credit['suspended'] && in_array(BankFunding::AGENCY, $routes, true)) {
                $buttons[] = [self::app('شارژ حساب نمایندگی', $workspace . 'agencyFund')];
                if (in_array(BankFunding::FUND_OWNER, $routes, true)) {
                    $buttons[] = [self::app('پیگیری شارژ نمایندگی', $workspace . 'fundStatus')];
                }
            }
        }
        $text .= "\nواریزهای منتظر بررسی: " . SellerTransfer::pending($db, $seller);
        $buttons[] = [self::bot('خانهٔ مدیریت', $db, $name, $channel, $actor, 'ownerBot/chat'),
            self::bot('اعتبار نمایندگی (بات)', $db, $name, $channel, $actor, 'ownerBot/creditHub')];
        $buttons[] = [self::bot('شارژ حساب نمایندگی (بات)', $db, $name, $channel, $actor, 'ownerBot/agencyFund'),
            self::bot('پیگیری شارژ (بات)', $db, $name, $channel, $actor, 'ownerBot/fundStatus')];
        $buttons[] = [self::bot('مصرف و هزینه (بات)', $db, $name, $channel, $actor, 'ownerBot/payg')];
        $buttons[] = [self::app('سفارش و واریز', $workspace . 'inbox')];
        if (\Faoxima\Api\Runtime\OwnerCustomerWorkspace::available($db, $seller)) {
            $buttons[] = [self::app('مشتریان', $workspace . 'people')];
        }
        if ($plans) $buttons[] = [self::app('پلن‌ها', $workspace . 'products')];
        $tools = [];
        if ($credit) $tools[] = self::app('اعتبار نمایندگی', $workspace . 'creditHub');
        $tools[] = self::app('تنظیمات', $workspace . 'settings');
        $buttons[] = $tools;
        $shortcuts = [];
        foreach ($channel['offers'] as $offer) {
            $cost = $offer['wholesalePrice'] ?? 0;
            if ($cost > 0 && $capacity >= $cost) {
                $shortcuts[] = self::app('دریافت ادمین', $link . '&legacy=1&section=shop&ownerReturn=manage');
                break;
            }
        }
        $shortcuts[] = $view;
        $buttons[] = $shortcuts;
        $buttons[] = [self::app('ورود به مدیریت', $workspace . 'manage')];
        return [$text, $buttons];
    }

    private static function app(string $text, string $url): array
    {
        return ['text' => $text, 'web_app' => ['url' => $url]];
    }

    private static function bot(string $text, PDO $db, string $name, array $channel, int $actor, string $route): array
    {
        return ['text' => $text, 'callback_data' => NativeWorkspaceCallbacks::issue($db, $name, $channel, $actor, $route)];
    }
}
