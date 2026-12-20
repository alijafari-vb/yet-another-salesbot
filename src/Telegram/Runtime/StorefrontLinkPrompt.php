<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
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
            if ($approve) {
                $link->confirm((string) $user, $challenge);
                return ['تأیید شد. به فروشگاه برگردید.', []];
            }
            $review = $link->review((string) $user, $challenge);
            if ($review['state'] !== 'pending') {
                return ['قبلاً تأیید شده.', []];
            }
            return ["کد تطبیق " . $review['matchCode'] . "\nفقط اگر کد را در حساب وب خودتان می‌بینید، تأیید کنید. سفارش‌ها، اشتراک‌ها و تیکت‌ها مشترک می‌شوند.",
                [[['text' => 'تأیید اتصال', 'callback_data' => 'ys:link:' . $challenge]]]];
        } catch (DomainException) {
            return ['لینک معتبر نیست. از فروشگاه دوباره وصل شوید.', []];
        }
    }
}
