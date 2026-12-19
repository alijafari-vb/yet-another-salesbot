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
use PDO;

final class PrimaryCheckout
{
    private const PAGE_SIZE = 6;

    public static function ownsUpdate(array $update): bool
    {
        if (!getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true)) {
            return false;
        }
        $data = $update['callback_query']['data'] ?? null;
        return ($update['message']['text'] ?? null) === '/shop'
            || (is_string($data) && str_starts_with($data, 'ys:'));
    }

    /** Called after main-bot webhook authentication, deduplication and customer gates. */
    public static function handle(PDO $pdo, array $update, string $mainToken): bool
    {
        $name = getenv('FAOXIMA_PRIMARY_CHECKOUT_CHANNEL', true);
        $config = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS', true);
        if (!$name || !$config || $mainToken === '') {
            return false;
        }
        $callback = $update['callback_query'] ?? null;
        $message = $callback['message'] ?? $update['message'] ?? [];
        $customer = $callback['from']['id'] ?? $message['from']['id'] ?? null;
        if (!is_int($customer) || $customer <= 0 || ($message['chat']['type'] ?? null) !== 'private'
            || ($message['chat']['id'] ?? null) !== $customer) {
            return false;
        }
        $data = $callback['data'] ?? null;
        if ($callback === null && ($message['text'] ?? null) === '/shop') {
            $data = 'ys:c:0';
        }
        if (!is_string($data) || !preg_match('/\Ays:([cqpors]):([0-9a-f]{1,32})\z/', $data, $match)) {
            return false;
        }
        $updateId = $update['update_id'] ?? null;
        if (!is_int($updateId) || $updateId <= 0) {
            return false;
        }
        $channel = CheckoutChannels::parse($config)[$name] ?? null;
        if ($channel === null || !hash_equals($mainToken, $channel['botToken'])) {
            return false;
        }

        try {
            [$text, $buttons] = self::reply($pdo, $channel, (string) $customer, $match[1], $match[2], $updateId);
        } catch (DomainException | SellerCreditConflict) {
            [$text, $buttons] = ['در حال حاضر صدور این فاکتور ممکن نیست. از بخش سفارش‌ها وضعیت را بررسی کنید.', [self::orderListButton()]];
        }
        $sent = \telegram('sendMessage', [
            'chat_id' => $customer,
            'text' => $text,
            '_rx_no_network_retry' => true,
            'reply_markup' => json_encode(['inline_keyboard' => $buttons], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'link_preview_options' => json_encode(['is_disabled' => true], JSON_THROW_ON_ERROR),
        ]);
        if (($sent['ok'] ?? false) !== true) {
            // Business operations are durable. A retry resolves the same quote or invoice.
            http_response_code(503);
            return true;
        }
        if (is_string($callback['id'] ?? null)) {
            \telegram('answerCallbackQuery', ['callback_query_id' => $callback['id']]);
        }
        return true;
    }

    private static function reply(PDO $pdo, array $channel, string $customer, string $action, string $value, int $updateId): array
    {
        $shop = $channel['sellerId'];
        $now = time();
        $order = null;
        switch ($action) {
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
                    $order = CheckoutInvoices::issue($pdo, $shop, $customer, $draft, $now);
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
        $rows[] = self::orderListButton();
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
        return [$text, $rows];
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
