<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\OwnerOrder;
use Faoxima\Orders\Checkout\OwnerQuote;
use Faoxima\Orders\Checkout\SellerCreditConflict;
use PDO;

/** Owner branch of the regular seller checkout. A reply is only a preview, never consent to a debit. */
final class OwnerConversation
{
    private const PAGE = 10;

    public static function action(array $update, array $channel): ?array
    {
        $callback = $update['callback_query']['data'] ?? null;
        if (is_string($callback) && preg_match('/\Ays:(an|ac|as|al|ar|ai):([a-f0-9]{32})(?::([0-9]{1,16}))?\z/', $callback, $m)) {
            if (($m[1] === 'ai' && !isset($m[3])) || ($m[1] === 'ar' && isset($m[3]))) return null;
            return [$m[1], $m[2], (int) ($m[3] ?? 0)];
        }
        $reply = $update['message']['reply_to_message'] ?? [];
        if (($reply['from']['is_bot'] ?? false) !== true
            || (string) ($reply['from']['id'] ?? '') !== strstr($channel['botToken'], ':', true)
            || !is_int($reply['message_id'] ?? null) || !is_string($reply['text'] ?? null)
            || !is_string($update['message']['text'] ?? null)) return null;
        foreach (CheckoutChannels::catalog($channel) as $plan) {
            if ($reply['text'] === self::prompt($plan)) return ['reply', hash('sha256', $plan['offer']), $reply['message_id']];
        }
        return null;
    }

    private static function prompt(array $plan): string
    {
        return "نام اشتراک و تعداد را در پاسخ به همین پیام بفرستید.\nپلن «{$plan['label']}» · "
            . substr(hash('sha256', $plan['offer']), 0, 8)
            . "\nبرای یک اشتراک بنویسید ali و برای پنج اشتراک بنویسید office 5. نام می‌تواند شامل حروف انگلیسی، عدد و خط تیره باشد.";
    }

    public static function reply(PDO $db, string $channel, array $config, int $actor, array $action, ?string $input): array
    {
        [$op, $id, $index] = $action;
        try {
            if ($op === 'an' || $op === 'reply') {
                foreach (CheckoutChannels::catalog($config) as $plan) {
                    if ($id !== hash('sha256', $plan['offer']) && $id !== substr(hash('sha256', $plan['offer']), 0, 32)) continue;
                    $value = strtolower(strtr(trim((string) $input), array_combine(mb_str_split('۰۱۲۳۴۵۶۷۸۹'), str_split('0123456789'))));
                    if ($op === 'an' || !preg_match('/\A([a-z0-9]+(?:-[a-z0-9]+)*)(?:\s+([1-9][0-9]*))?\z/', $value, $parts)
                        || strlen($parts[1]) > 64 || !filter_var($parts[2] ?? '1', FILTER_VALIDATE_INT)) {
                        return [self::prompt($plan), ['force_reply' => true, 'input_field_placeholder' => 'office 5']];
                    }
                    $data = OwnerQuote::open($db, $channel, $actor, 'chat:' . $index, $plan['offer'], $parts[1], (int) ($parts[2] ?? 1));
                    return self::summary($data, $plan['label'], 0);
                }
                throw new DomainException();
            }
            if ($op === 'ar' || $op === 'ai') {
                $data = OwnerQuote::renew($db, $channel, $actor, $id, $op === 'ai' ? $index : null);
                return self::summary($data, $config['offers'][$data['offer']]['label'] ?? 'اشتراک', 0);
            }
            $data = $op === 'ac' ? OwnerOrder::confirm($db, $channel, $actor, $id) : OwnerOrder::status($db, $channel, $actor, $id);
            if ($op === 'al') {
                $item = $data['items'][$index] ?? null;
                if (($item['state'] ?? '') !== 'delivered' || empty($item['link'])) throw new DomainException();
                $amounts = 'فروش ' . number_format($item['sale']) . ' · هزینه ' . number_format($item['cost'])
                    . ' · سود ' . number_format($item['profit']) . ' تومان';
                return [implode("\n", [$item['name'], $amounts, $item['link']]), ['inline_keyboard' => [
                    ...($item['renewable'] ? [self::button('تمدید همین اشتراک', 'ai', "$id:$index")] : []),
                    self::button('بازگشت به سفارش', 'as', $id . ':' . (intdiv($index, self::PAGE) * self::PAGE)),
                ]]];
            }
            return self::summary($data, $config['offers'][$data['offer']]['label'] ?? 'اشتراک', $index);
        } catch (DomainException | SellerCreditConflict) {
            return ['درخواست قابل انجام نیست. موجودی عمده و وضعیت سفارش را بررسی کنید.',
                ['inline_keyboard' => [self::button('سفارش‌های من', 's', '0'), self::button('انتخاب پلن', 'c', '0')]]];
        }
    }

    private static function button(string $label, string $op, string $id): array
    {
        return [['text' => $label, 'callback_data' => "ys:$op:$id"]];
    }

    private static function summary(array $data, string $label, int $offset): array
    {
        $id = $data['reference'];
        $count = $data['quantity'];
        $confirmed = !empty($data['confirmed']);
        if ($offset >= $count) throw new DomainException();
        $renewal = !empty($data['renewal']);
        $title = $renewal ? 'تمدید ادمین' : 'دریافت ادمین';
        $lines = [($confirmed ? $title : ($renewal ? 'پیش‌فاکتور تمدید' : 'پیش‌فاکتور')) . ' · ' . $label . ' · ' . $count . ' اشتراک'];
        if ($confirmed) {
            $lines[] = "تحویل‌شده {$data['delivered']} از $count";
            $lines[] = 'مبالغ ثبت‌شده برای اشتراک‌های تحویل‌شده';
        } else {
            if ($renewal) $lines[] = 'فقط زمان تمدید می‌شود. مصرف حجم صفر نمی‌شود.';
            $lines[] = $data['durationDays'] . ' روز · ' . round($data['dataLimitBytes'] / 1073741824, 2) . ' گیگابایت';
            $lines[] = 'فروش هر اشتراک ' . number_format($data['unitPrice']) . ' · هزینهٔ شما ' . number_format($data['unitCost']) . ' تومان';
        }
        $lines[] = 'جمع فروش ' . number_format($data['sale']) . ' · هزینه ' . number_format($data['cost'])
            . ' · سود ' . number_format($data['profit']) . ' تومان';
        $buttons = [];
        foreach (array_slice($data['items'], $offset, self::PAGE, true) as $i => $item) {
            $status = match ($item['state'] ?? null) {
                'delivered' => 'تحویل شد', 'queued' => 'در صف', default => 'در حال پیگیری',
            };
            $status = match ($item['transfer'] ?? null) {
                'offered' => 'منتظر پذیرش مشتری', 'rotating' => 'در حال انتقال', 'received' => 'به مشتری منتقل شد',
                default => $status,
            };
            $lines[] = $item['name'] . ($confirmed ? ' · ' . $status : '');
            if (!empty($item['link'])) $buttons[] = self::button('لینک ' . mb_substr($item['name'], 0, 48), 'al', "$id:$i");
        }
        if ($offset >= self::PAGE) $buttons[] = self::button('قبلی', 'as', $id . ':' . ($offset - self::PAGE));
        if ($offset + self::PAGE < $count) $buttons[] = self::button('بعدی', 'as', $id . ':' . ($offset + self::PAGE));
        if (!$confirmed) {
            $lines[] = 'با تأیید، هزینه از اعتبار عمده رزرو می‌شود. نیازی به واریز یا رسید نیست.';
            $buttons[] = self::button($renewal ? 'تأیید تمدید' : 'دریافت ادمین', 'ac', $id);
        } else {
            if (!in_array(false, array_column($data['items'], 'renewable'), true)) {
                $buttons[] = self::button($count > 1 ? 'تمدید همه' : 'تمدید اشتراک', 'ar', $id);
            }
            $buttons[] = self::button('به‌روزرسانی وضعیت', 'as', "$id:$offset");
        }
        $buttons[] = self::button('سفارش‌های من', 's', '0');
        return [implode("\n", $lines), ['inline_keyboard' => $buttons]];
    }
}
