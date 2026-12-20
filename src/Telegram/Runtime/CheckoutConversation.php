<?php

declare(strict_types=1);

namespace Faoxima\Telegram\Runtime;

use DomainException;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\CheckoutFunnel;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutOffers;
use Faoxima\Orders\Checkout\CheckoutRenewals;
use Faoxima\Orders\Checkout\SellerCreditConflict;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use PDO;

final class CheckoutConversation
{
    private const PAGE_SIZE = 6;

    public static function miniAppLink(string $url, string $channel): string
    {
        $parts = parse_url($url);
        if (!filter_var($url, FILTER_VALIDATE_URL) || ($parts['scheme'] ?? null) !== 'https'
            || isset($parts['user']) || isset($parts['fragment']) || isset($parts['query'])) {
            throw new \InvalidArgumentException('Seller Mini App requires an HTTPS URL without query or fragment');
        }
        return $url . '?channel=' . rawurlencode($channel);
    }

    public static function action(mixed $data): ?array
    {
        if (is_string($data) && preg_match('/\Ays:v:(0|[1-9][0-9]{0,18}-[ip][a-f0-9]{32})\z/', $data, $match)) {
            return ['v', $match[1]];
        }
        return is_string($data) && preg_match('/\Ays:([cqpors]):([0-9a-f]{1,32})\z/', $data, $match)
            ? [$match[1], $match[2]] : null;
    }

    public static function respond(PDO $pdo, array $channel, string $customer, array $action, int $updateId, ?string $notificationChannel = null, ?string $storefront = null): array
    {
        try {
            $reply = self::reply($pdo, $channel, $customer, $action[0], $action[1], $updateId, $notificationChannel);
            [$text, $buttons] = $reply;
            if ($storefront !== null && isset($reply[2])) {
                $buttons[] = [['text' => 'باز کردن همین سفارش', 'web_app' => [
                    'url' => $storefront . '&section=orders&invoice=' . $reply[2],
                ]]];
            }
            return [$text, $buttons];
        } catch (DomainException | SellerCreditConflict) {
            return ['در حال حاضر صدور این فاکتور ممکن نیست. از بخش سفارش‌ها وضعیت را بررسی کنید.', [self::orderListButton()]];
        }
    }

    private static function reply(PDO $pdo, array $channel, string $customer, string $action, string $value, int $updateId, ?string $notificationChannel): array
    {
        $shop = $channel['sellerId'];
        $now = time();
        $order = null;
        switch ($action) {
            case 'v':
                return self::services($pdo, $shop, $customer, $value);
            case 'c':
                CheckoutFunnel::observe(static fn (): PDO => $pdo, $shop, $customer, 'telegram', true);
                return self::catalog($channel, ctype_digit($value) ? (int) $value : 0);
            case 's':
                $rows = [];
                foreach (CheckoutInvoices::recent($pdo, $shop, $customer) as $entry) {
                    $id = $entry['invoice_id'];
                    $operation = str_starts_with($entry['operation_key'], CheckoutRenewals::KEY) ? 'تمدید' : 'خرید';
                    $rows[] = self::button($operation . ' · ' . substr($id, 0, 8), 'o', $id);
                }
                $rows[] = self::button('فروشگاه', 'c', '0');
                return [count($rows) === 1 ? 'سفارشی در این فروشگاه ندارید.' : 'سفارش‌های اخیر شما', $rows];
            case 'q':
                foreach (CheckoutChannels::catalog($channel) as $offer) {
                    if ($value === self::offerKey($offer['offer'])) {
                        return self::quote($pdo, $channel, $customer, $offer['offer'], null, $updateId, $now);
                    }
                }
                break;
            case 'r':
                $renewal = strlen($value) === 32 ? CheckoutOffers::renewal($pdo, $shop, $customer, $value, $channel) : null;
                if ($renewal !== null) {
                    return self::quote($pdo, $channel, $customer, $renewal['summary']['offer'], $value, $updateId, $now);
                }
                break;
            case 'p':
                $draft = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
                if ($draft !== false) {
                    $order = CheckoutInvoices::issue($pdo, $shop, $customer, $draft, $now, $notificationChannel);
                }
                break;
            case 'o':
                if (strlen($value) === 32) {
                    $order = CheckoutInvoices::find($pdo, $shop, $customer, $value);
                }
                break;
        }
        return $order === null
            ? ['این سفارش یا پیشنهاد در دسترس نیست.', [self::orderListButton(), self::button('فروشگاه', 'c', '0')]]
            : self::order($pdo, $channel, $customer, $order, $now);
    }

    private static function services(PDO $pdo, int $shop, string $customer, string $cursor): array
    {
        $page = CheckoutSubscriptions::page($pdo, $shop, $customer, null, $cursor === '0' ? null : $cursor, self::PAGE_SIZE);
        $lines = ['سرویس‌های من · آخرین وضعیت ثبت‌شده'];
        $buttons = [];
        foreach ($page['items'] as $item) {
            $label = substr($item['service_id'], -8);
            $state = match ($item['status']) {
                'active' => 'فعال', 'expired' => 'منقضی', 'limited' => 'پایان حجم',
                'on_hold' => 'در انتظار شروع', 'disabled' => 'غیرفعال', default => 'وضعیت نامشخص',
            };
            $days = $item['days_remaining'];
            $bytes = $item['remaining_bytes'];
            $time = match ($days) { null => 'نامشخص', -1 => 'نامحدود', default => "$days روز" };
            $volume = match ($bytes) {
                null => 'نامشخص', -1 => 'نامحدود', 0 => 'پایان حجم',
                default => $bytes < 1048576 ? 'کمتر از ۱ مگابایت' : number_format($bytes / 1048576) . ' مگابایت',
            };
            $lines[] = "$label · $state\nزمان باقی‌مانده: $time · حجم: $volume";
            if ($item['invoice_id'] !== null) {
                $buttons[] = self::button("جزئیات سرویس $label", 'o', $item['invoice_id']);
            }
        }
        if (!$page['items']) $lines[] = 'در این صفحه اشتراکی ندارید.';
        if ($page['next']) $buttons[] = self::button('سرویس‌های قدیمی‌تر', 'v', $page['next']);
        if ($cursor !== '0') $buttons[] = self::button('جدیدترین سرویس‌ها', 'v', '0');
        $buttons[] = self::button('خرید اشتراک', 'c', '0');
        $buttons[] = self::orderListButton();
        return [implode("\n\n", $lines), $buttons];
    }

    private static function catalog(array $channel, int $offset): array
    {
        $offers = CheckoutChannels::catalog($channel);
        if ($offset >= count($offers)) {
            $offset = 0;
        }
        $rows = [];
        foreach (array_slice($offers, $offset, self::PAGE_SIZE) as $offer) {
            $label = $offer['label'] . ' · ' . self::money($offer['finalPrice']);
            $rows[] = self::button($label, 'q', self::offerKey($offer['offer']));
        }
        if ($offset > 0) {
            $rows[] = self::button('پیشنهادهای قبلی', 'c', (string) max(0, $offset - self::PAGE_SIZE));
        }
        if ($offset + self::PAGE_SIZE < count($offers)) {
            $rows[] = self::button('پیشنهادهای بعدی', 'c', (string) ($offset + self::PAGE_SIZE));
        }
        $rows[] = self::button('سرویس‌های من و تمدید', 'v', '0');
        $rows[] = self::orderListButton();
        if (isset($channel['supportKey'])) $rows[] = [['text' => 'پشتیبانی', 'callback_data' => 'ys:t:list:0']];
        $brand = CheckoutChannels::brand($channel)['name'] ?? 'فروشگاه اشتراک';
        return [$brand . "\n" . ($offers === [] ? 'فعلاً پیشنهادی برای خرید نداریم.' : 'پلن خود را انتخاب کنید.'), $rows];
    }

    private static function quote(PDO $pdo, array $channel, string $customer, string $offer, ?string $invoice, int $update, int $now): array
    {
        $reference = 'bot:' . explode(':', $channel['botToken'], 2)[0] . ':' . $update;
        $quote = CheckoutOffers::quote($pdo, $channel, $customer, $reference, $offer, $invoice, $now);
        if ($quote['status'] !== 'ok') {
            return ['این پیشنهاد در دسترس نیست. از فروشگاه دوباره انتخاب کنید.', [self::button('فروشگاه', 'c', '0')]];
        }
        $draft = $quote['draft'];
        $label = $channel['offers'][$offer]['label'] ?? 'اشتراک';
        $title = $invoice === null ? 'خرید' : 'تمدید';
        return [
            $title . ' · ' . $label . "\n" . 'مبلغ نهایی ' . self::money((int) $draft['final_price']),
            [self::button('ساخت فاکتور', 'p', (string) $draft['id']), self::orderListButton()],
        ];
    }

    private static function order(PDO $pdo, array $channel, string $customer, array $order, int $now): array
    {
        $id = $order['invoice_id'];
        $seller = $channel['sellerId'];
        $status = $order['state'];
        $text = 'فاکتور ' . $id . "\n" . 'مبلغ ' . self::money((int) $order['final_price']);
        $rows = [self::button('به‌روزرسانی وضعیت', 'o', $id), self::orderListButton()];
        if ($status === 'awaiting_payment' && ($order['expired_at'] !== null || (int) $order['expires_at'] <= $now)) {
            $text .= "\n" . 'مهلت پرداخت پایان یافته است.';
        } elseif ($status === 'awaiting_payment') {
            $text .= "\n" . 'در انتظار پرداخت';
            if (isset($channel['paymentInstructions'])) {
                $text .= "\n\n" . $channel['paymentInstructions'];
            }
        } elseif ($status === 'delivered') {
            $text .= "\n" . 'سرویس تحویل شد.';
            $link = CheckoutInvoices::subscriptionUrl($pdo, $seller, $customer, $id);
            if ($link !== null) {
                $text .= "\n" . $link;
            }
            if (CheckoutOffers::renewal($pdo, $seller, $customer, $id, $channel) !== null) {
                array_unshift($rows, self::button('تمدید اشتراک', 'r', $id));
            }
        } else {
            $text .= "\n" . match ($status) {
                'ready_for_delivery', 'delivering' => 'پرداخت ثبت شد. تحویل در حال انجام است.',
                'review_required' => 'سفارش در حال بررسی است.',
                default => 'وضعیت سفارش را از پشتیبانی پیگیری کنید.',
            };
        }
        if ((int) $order['refunded_toman'] > 0) {
            $text .= "\n" . 'استرداد ثبت‌شده ' . self::money((int) $order['refunded_toman']);
        }
        return [$text, $rows, $id];
    }

    private static function offerKey(string $offer): string
    {
        return substr(hash('sha256', $offer), 0, 32);
    }

    private static function orderListButton(): array
    {
        return self::button('سفارش‌های من', 's', '0');
    }

    private static function button(string $text, string $action, string $value): array
    {
        return [['text' => $text, 'callback_data' => 'ys:' . $action . ':' . $value]];
    }

    private static function money(int $value): string
    {
        return number_format($value) . ' تومان';
    }
}
