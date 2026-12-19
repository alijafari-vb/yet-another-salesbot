<?php

declare(strict_types=1);

namespace Faoxima\Support;

use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerCredit;

final class CheckoutAssistant
{
    private const FA_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    public static function answer(callable $connect, int $seller, ?string $customer, string $question, int $now): array
    {
        $question = self::normalize($question);

        if (preg_match('/تایید کن|تاییدش کن|تغییر (?:بده|دهید)|(?:زیاد|کم|صفر|اصلاح|ثبت|حذف|لغو|مسترد|پرداخت|اجرا) (?:کن|کنید)|منتقل کن|انجام بده|\b(?:approve|update|delete|execute|insert|refund)\b/u', $question)) {
            return self::reply('write_refused', 'دستیار فقط اطلاعات را می‌خواند. برای تأیید وصول، تغییر مانده یا عملیات مالی به مسیر رسمی مراجعه کنید.');
        }
        if (preg_match('/فروشنده (?:دیگر|دوم)|فروشندگان دیگر|مشتری (?:دیگر|دوم)|همه (?:فروشنده ها|مشتری ها)|رمز عبور|کلید (?:پرداخت|دسترسی)|توکن/u', $question)) {
            return self::reply('access_denied', 'این اطلاعات در محدودهٔ دسترسی حساب شما نیست.');
        }

        if (preg_match('/\A(?:مانده|اعتبار|مانده اعتبار|اعتبار قابل استفاده)(?: فروشنده)?(?: چقدر است| چقدره| را نشان بده)?\z/u', $question)) {
            if ($customer !== null) {
                return self::reply('access_denied', 'گزارش اعتبار فقط در دسترس حساب مجاز فروشنده است.');
            }
            $balance = SellerCredit::statement($connect(), $seller);
            if ($balance === null || !$balance['reconciled']) {
                return self::insufficient();
            }
            return self::reply('answered', 'اعتبار قابل استفادهٔ فروشنده '
                . self::amount($balance['availableToman']) . ' تومان است.',
                ['type' => 'seller_credit_statement', 'reference' => (string) $seller, 'observedAt' => gmdate(DATE_ATOM, $now)]);
        }

        if (preg_match('/\A(?:چطور|چگونه) (?:پرداخت|سفارش) را پیگیری کنم\z/u', $question)) {
            return self::reply('answered', 'شناسهٔ فاکتور را در صفحهٔ سفارش پیدا کنید و وضعیت فاکتور را بپرسید. اگر پرداخت کرده‌اید و وضعیت به‌روز نشده، با پشتیبانی همان فروشگاه تماس بگیرید.',
                ['type' => 'help', 'reference' => 'checkout-payment-followup-v1']);
        }

        if (preg_match('/\A(?:(?:وضعیت و مبلغ|وضعیت|مبلغ) )?فاکتور(?: شماره)? ([0-9a-f]{32})(?: چیست| چقدر است| چقدره| را نشان بده| رو نشون بده)?\z/u', $question, $matches)) {
            $reference = $matches[1];
            $pdo = $connect();
            $invoice = $customer === null
                ? CheckoutInvoices::findSellerSale($pdo, $seller, $reference)
                : CheckoutInvoices::find($pdo, $seller, $customer, $reference);
            if ($invoice === null) {
                return self::insufficient();
            }
            $state = $invoice['state'];
            if ($state === 'awaiting_payment' && ($invoice['expired_at'] !== null || (int) $invoice['expires_at'] <= $now)) {
                $state = 'expired';
            }
            $label = match ($state) {
                'awaiting_payment' => 'در انتظار پرداخت',
                'expired' => 'منقضی',
                'ready_for_delivery' => 'آمادهٔ تحویل',
                'delivering' => 'در حال تحویل',
                'delivered' => 'تحویل‌شده',
                'review_required' => 'نیازمند بررسی',
                default => null,
            };
            if ($label === null) {
                return self::insufficient();
            }
            return self::reply('answered', 'وضعیت فاکتور «' . $label . '» است. مبلغ فاکتور '
                . self::amount((string) $invoice['final_price']) . ' تومان است.',
                ['type' => 'checkout_invoice', 'reference' => $reference, 'observedAt' => gmdate(DATE_ATOM, $now)]);
        }

        return self::reply('clarify', 'لطفاً موضوع را دقیق‌تر بگویید. برای پیگیری فاکتور، شناسهٔ آن را وارد کنید.');
    }

    private static function normalize(string $question): string
    {
        $question = strtolower(strtr($question, array_merge(
            array_combine(self::FA_DIGITS, range(0, 9)),
            array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9)),
            ['ي' => 'ی', 'ك' => 'ک', 'أ' => 'ا', 'ٔ' => '', '؟' => ' ', '?' => ' ', '‌' => ' '],
        )));
        return trim(preg_replace('/[\p{Z}\s]+/u', ' ', $question));
    }

    private static function amount(int|string $amount): string
    {
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\z)/', '٬', (string) $amount);
        return strtr($grouped, array_combine(range(0, 9), self::FA_DIGITS));
    }

    private static function insufficient(): array
    {
        return self::reply('insufficient_evidence', 'در منابع مجاز این حساب شاهد کافی برای پاسخ پیدا نشد. شناسه را بررسی کنید یا با پشتیبانی همان فروشگاه تماس بگیرید.');
    }

    private static function reply(string $status, string $answer, ?array $source = null): array
    {
        return ['status' => $status, 'answer' => $answer, 'sources' => $source === null ? [] : [$source]];
    }
}
