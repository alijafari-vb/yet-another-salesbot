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
                return ['تأیید شد. برای بررسی سوابق و تکمیل پیوند به همان صفحهٔ وب برگردید.', []];
            }
            $review = $link->review((string) $user, $challenge);
            if ($review['state'] !== 'pending') {
                return ['این درخواست پیش‌تر تأیید شده است.', []];
            }
            return ["کد تطبیق " . $review['matchCode'] . "\nفقط اگر خودتان در وب درخواست داده‌اید و کد یکسان است تأیید کنید. پس از تأیید، خلاصهٔ سوابق نمایش داده می‌شود و با تکمیل پیوند، هر دو حساب به سفارش‌ها، اشتراک‌ها و تیکت‌ها دسترسی خواهند داشت.",
                [[['text' => 'تأیید پیوند', 'callback_data' => 'ys:link:' . $challenge]]]];
        } catch (DomainException) {
            return ['درخواست معتبر نیست. از حساب وب خود درخواست تازه بسازید.', []];
        }
    }
}
