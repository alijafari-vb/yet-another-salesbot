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
use Faoxima\Orders\Checkout\SellerCheckoutReadiness;
use Faoxima\Orders\Checkout\SellerPaymentUnavailable;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use Faoxima\Orders\Checkout\CustomerWallet;
use PDO;

final class CheckoutConversation
{
    private const PAGE_SIZE = 6;
    /** Neutral reply for a blocked customer; never reveals that the account was blocked. */
    public const UNAVAILABLE = 'این بخش در حال حاضر برای حساب شما در دسترس نیست. برای ادامه با پشتیبانی فروشگاه تماس بگیرید.';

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
        if (is_string($data) && preg_match('/\Ays:v:(0|[1-9][0-9]{0,18}-[ipt][a-f0-9]{32})\z/', $data, $match)) {
            return ['v', $match[1]];
        }
        if (is_string($data) && preg_match('/\Ays:y:([a-f0-9]{32}:[A-Za-z0-9_-]{26})\z/', $data, $match)) {
            return ['y', $match[1]];
        }
        return is_string($data) && preg_match('/\Ays:([cqporswx]):([0-9a-f]{1,32})\z/', $data, $match)
            ? [$match[1], $match[2]] : null;
    }

    public static function respond(PDO $pdo, array $channel, string $customer, array $action, int $updateId, ?string $notificationChannel = null, ?string $storefront = null): array
    {
        if (\Faoxima\Orders\Checkout\OwnerCustomers::blocked($pdo, (int) $channel['sellerId'], $customer)) {
            return [self::UNAVAILABLE, []];
        }
        try {
            $reply = self::reply($pdo, $channel, $customer, $action[0], $action[1], $updateId, $notificationChannel);
            [$text, $buttons] = $reply;
            if ($storefront !== null && isset($reply[2])) {
                $buttons[] = [['text' => !empty($channel['manualCardOnly']) && str_contains($text, 'در انتظار پرداخت') ? 'ارسال یا پیگیری رسید' : 'باز کردن همین سفارش', 'web_app' => [
                    'url' => $storefront . '&section=orders&invoice=' . $reply[2],
                ]]];
            }
            return [$text, $buttons];
        } catch (SellerPaymentUnavailable) {
            return ['پرداخت این سفارش فعلاً ممکن نیست. واریز نکنید و با نماینده تماس بگیرید.', [self::orderListButton()]];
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
            case 'w':
                if (($channel['customerWallet'] ?? false) !== true || $value !== '0') break;
                return ["موجودی کیف پول این فروشگاه\n" . self::money(CustomerWallet::balance($pdo, $shop, $customer)),
                    [self::orderListButton(), self::button('فروشگاه', 'c', '0')]];
            case 'x':
            case 'y':
                [$value, $proof] = array_pad(explode(':', $value, 2), 2, null);
                if (($channel['customerWallet'] ?? false) !== true || strlen($value) !== 32) break;
                $order = CheckoutInvoices::find($pdo, $shop, $customer, $value);
                if (!$order || $order['state'] !== 'awaiting_payment' || $order['expired_at'] !== null
                    || (int) $order['expires_at'] <= $now) break;
                $amount = (int) $order['final_price'];
                $back = self::button('بازگشت به فاکتور', 'o', $value);
                if ($action === 'x') {
                    $balance = CustomerWallet::balance($pdo, $shop, $customer);
                    $summary = "فاکتور $value\nموجودی: " . self::money($balance) . "\nمبلغ خرید: " . self::money($amount);
                    if ($balance < $amount) return [$summary . "\nموجودی کافی نیست.", [$back]];
                    return [$summary . "\nپس از پرداخت: " . self::money($balance - $amount)
                        . "\nاگر قبلاً واریز کرده‌اید، دوباره پرداخت نکنید.",
                        [self::button('تأیید پرداخت از کیف پول', 'y', $value . ':' . self::confirmation($channel, $customer, $value, $amount, $now)), $back]];
                }
                $raw = base64_decode(strtr($proof ?? '', '-_', '+/'), true);
                $issued = is_string($raw) && strlen($raw) === 19 ? unpack('N', $raw)[1] : 0;
                if ($issued > $now || $issued < $now - 300
                    || !hash_equals(self::confirmation($channel, $customer, $value, $amount, $issued), $proof ?? '')) {
                    return ['تأیید معتبر نیست. مبلغ را دوباره بررسی کنید.', [$back]];
                }
                $result = CustomerWallet::pay($pdo, $shop, $customer, $value);
                if ($result === 'insufficient') return ['موجودی کافی نیست.', [$back]];
                $order = CheckoutInvoices::find($pdo, $shop, $customer, $value);
                break;
            case 'v':
                return self::services($pdo, $shop, $customer, $value, $channel['registrationOwner'] ?? null);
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
                    $order = SellerCheckoutReadiness::issue($pdo, $channel, $customer, $draft, $now, $notificationChannel);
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

    // Telegram limits callback_data to 64 bytes. Bind each five-minute approval
    // to the server's quote, authenticated customer, store and current bot.
    private static function confirmation(array $channel, string $customer, string $invoice, int $amount, int $issued): string
    {
        $scope = json_encode(['store-wallet-v1', $channel['sellerId'], $customer, $invoice, $amount, $issued], JSON_THROW_ON_ERROR);
        $tag = substr(hash_hmac('sha256', $scope, $channel['botToken'], true), 0, 15);
        return rtrim(strtr(base64_encode(pack('N', $issued) . $tag), '+/', '-_'), '=');
    }

    private static function services(PDO $pdo, int $shop, string $customer, string $cursor, ?int $registeredOwner): array
    {
        $page = CheckoutSubscriptions::page($pdo, $shop, $customer, null, $cursor === '0' ? null : $cursor, self::PAGE_SIZE, $registeredOwner);
        $lines = ['سرویس‌های من · آخرین وضعیت ثبت‌شده'];
        $buttons = [];
        foreach ($page['items'] as $item) {
            $label = substr($item['service_id'], -8);
            if (!empty($item['transferred'])) $lines[] = 'اشتراک دریافتی · لینک در بخش اشتراک‌های مینی‌اپ';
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
        if (($channel['customerWallet'] ?? false) === true) $rows[] = self::button('کیف پول این فروشگاه', 'w', '0');
        if (!empty($channel['directSupport'])) $rows[] = [['text' => 'پشتیبانی', 'url' => 'https://t.me/' . $channel['directSupport']]];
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
        $buttons = [self::button('ساخت فاکتور', 'p', (string) $draft['id']), self::orderListButton()];
        if ($invoice === null && (string) ($channel['registrationOwner'] ?? '') === $customer
            && isset($channel['offers'][$offer]['wholesalePrice'])) {
            array_unshift($buttons, self::button('نام و تعداد اشتراک', 'an', self::offerKey($offer)));
        }
        return [$title . ' · ' . $label . "\n" . 'مبلغ نهایی ' . self::money((int) $draft['final_price']), $buttons];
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
            if (CheckoutChannels::directSupport($channel)) {
                $receipt = \Faoxima\Orders\Checkout\SellerTransfer::status($pdo, $seller, $id);
                $text .= "\nدوباره واریز نکنید. ";
                if ($receipt === 'pending') {
                    $text .= 'در حال بررسی واریز هستیم.';
                } elseif (!empty($channel['chatReceipts'])) {
                    $text .= 'اگر قبلاً پرداخت کرده‌اید، عکس رسید را در پاسخ به همین پیام بفرستید.';
                } else {
                    $text .= 'واریز قبلی را از همین سفارش در فروشگاه پیگیری کنید.';
                }
            }
        } elseif ($status === 'awaiting_payment') {
            $text .= "\n" . 'در انتظار پرداخت';
            if (($channel['customerWallet'] ?? false) === true) {
                array_unshift($rows, self::button('بررسی پرداخت از کیف پول', 'x', $id));
            }
            $instructions = \Faoxima\Orders\Checkout\SellerTransfer::instructions($pdo, $channel, $destination, invoice: $id);
            if ($instructions !== null) {
                $receipt = !empty($channel['manualCardOnly'])
                    ? \Faoxima\Orders\Checkout\SellerTransfer::status($pdo, $seller, $id) : null;
                $blocked = $receipt === null && CheckoutChannels::directSupport($channel)
                    && !SellerCheckoutReadiness::payable($pdo, $seller, $order);
                if ($blocked) {
                    $instructions = 'واریز نکنید. اگر پرداخت کرده‌اید، رسید را در همین سفارش بفرستید.';
                }
                $text .= "\n\n" . match ($receipt) {
                    'pending' => 'عکس رسید در انتظار تأیید نماینده است. دوباره واریز نکنید.',
                    'rejected' => 'رسید رد شد. عکس درست را در همین سفارش بفرستید. دوباره واریز نکنید.',
                    default => $instructions,
                };
                if (!$blocked && $destination && $receipt === null && isset($channel['directSupport'])) {
                    $rows[] = [
                        ['text' => 'کپی شماره کارت', 'copy_text' => ['text' => $destination]],
                        ['text' => 'کپی مبلغ به تومان', 'copy_text' => ['text' => (string) $order['final_price']]],
                    ];
                }
                if ($destination && ($channel['chatReceipts'] ?? false) === true && \Faoxima\Orders\Checkout\CheckoutChannels::directSupport($channel)
                    && in_array($receipt, [null, 'rejected'], true)) {
                    $text .= "\nعکس رسید را در پاسخ به همین پیام بفرستید.";
                }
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
        if (isset($channel['directSupport'])) {
            $contact = [['text' => 'کپی شماره سفارش', 'copy_text' => ['text' => $id]]];
            if ($channel['directSupport']) $contact[] = ['text' => 'پشتیبانی', 'url' => 'https://t.me/' . $channel['directSupport']];
            $rows[] = $contact;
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
