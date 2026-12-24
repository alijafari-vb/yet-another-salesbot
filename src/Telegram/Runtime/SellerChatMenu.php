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
    public static function render(PDO $db, array $channels, string $name, array $channel, string $brand,
        string $link, int $actor, ?string $command): array
    {
        $owner = $actor === $channel['registrationOwner']
            && SellerManagementWorkspace::available($db, $name, $channel, $actor);
        if ($owner && in_array($command, ['start', 'menu'], true)) {
            return self::management($db, $channels, $name, $channel, $brand, $link, $actor);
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
        $buttons = [
            [['text' => 'خرید اشتراک', 'callback_data' => 'ys:c:0'], ['text' => 'اشتراک‌ها', 'callback_data' => 'ys:v:0']],
            [self::app('حساب', $link . '&section=account')],
            [self::app('راهنمای اتصال', $link . '&section=guide&view=customer')],
        ];
        if (!empty($channel['directSupport'])) {
            $buttons[2][] = ['text' => 'پشتیبانی', 'url' => 'https://t.me/' . $channel['directSupport']];
        }
        $buttons[] = [['text' => 'سوابق', 'callback_data' => 'ys:s:0']];
        $buttons[] = [self::bot('خانهٔ فروشگاه', $db, $name, $channel, $actor, 'sellerBot/chat')];
        $buttons[] = [self::app('ورود به مینی‌اپ', $link . '&view=customer')];
        if ($owner) $buttons[] = [['text' => 'بازگشت به مدیریت', 'callback_data' => 'seller:owner']];
        return [$text, $buttons];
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
