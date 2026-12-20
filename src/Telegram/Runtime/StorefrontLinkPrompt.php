<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Api\Runtime\StorefrontTelegramAuth;
use Faoxima\Api\Runtime\CustomerIdentityLink;
use Faoxima\Orders\Checkout\StorefrontIdentityLink;
use PDO;

final class StorefrontLinkPrompt
{
    public static function challenge(mixed $message, mixed $callback): ?string
    {
        $value = $callback ?? $message;
        $prefix = $callback === null ? '/start seller_' : 'ys:link:';
        return is_string($value) && str_starts_with($value, $prefix)
            && preg_match('/\A[0-9a-f]{48}\z/', substr($value, strlen($prefix)))
            ? substr($value, strlen($prefix)) : null;
    }

    /** Called only after webhook authentication and private sender verification. */
    public static function respond(PDO $db, string $name, array $channel, int $user, string $challenge, bool $approve): array
    {
        $link = new StorefrontIdentityLink($db, $channel['sellerId'], $name, $channel['botToken']);
        try {
            $shop = $channel['brand']['name'] ?? $name;
            $purpose = (new StorefrontTelegramAuth($db, $name, $channel))->bot((string) $user, $challenge, $approve);
            if ($purpose !== null) {
                $label = $purpose === 'login' ? 'ورود' : 'تغییر رمز';
                if ($approve) {
                    return ["درخواست {$label} تأیید شد. به فروشگاه برگردید.", []];
                }
                $code = CustomerIdentityLink::matchCode($challenge);
                return ["{$shop} · {$label}\nکد دستگاه مقصد {$code}\nفقط اگر خودتان در همان مرورگر این درخواست را شروع کرده‌اید و کد یکسان است، تأیید کنید.",
                    [[['text' => "تأیید {$label}", 'callback_data' => 'ys:link:' . $challenge]]]];
            }
            if ($approve) {
                $link->confirm((string) $user, $challenge, true);
                return ['تأیید شد. به فروشگاه برگردید.', []];
            }
            $review = $link->review((string) $user, $challenge);
            if ($review['state'] !== 'pending') {
                return ['قبلاً تأیید شده.', []];
            }
            $rights = $review['authConsent']
                ? 'این تلگرام اجازهٔ ورود و تغییر رمز همین فروشگاه را نیز می‌گیرد.'
                : 'اجازهٔ ورود یا تغییر رمز داده نمی‌شود.';
            return ["{$shop} · اتصال\nکد تطبیق " . $review['matchCode'] . "\nفقط اگر کد را در حساب وب خودتان می‌بینید، تأیید کنید. سفارش‌ها، اشتراک‌ها و تیکت‌ها مشترک می‌شوند. {$rights}",
                [[['text' => 'تأیید اتصال', 'callback_data' => 'ys:link:' . $challenge]]]];
        } catch (DomainException) {
            return ['لینک معتبر نیست. از فروشگاه دوباره وصل شوید.', []];
        }
    }
}
