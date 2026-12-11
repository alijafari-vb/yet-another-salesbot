<?php

declare(strict_types=1);

namespace Faoxima\Orders\Presentation;

/** Context for a single already-authorized record. The original status label stays with its renderer. */
final class OrderEvidence
{
    /** @return array{state: string, note: string} */
    public static function fromRecord(string $source, mixed $kind, mixed $recordedState): array
    {
        $state = is_string($recordedState) ? strtolower($recordedState) : '';
        $evidence = match ($source) {
            'i' => $kind === 'purchase' ? self::purchase($state) : 'unknown',
            'o' => self::operation($kind, $state),
            'r' => $kind === 'receipt' ? self::receipt($state) : 'unknown',
            default => 'unknown',
        };

        $note = match ($evidence) {
            'purchase_payment' => 'پرداخت در سفارش ثبت شده؛ تسویه و تحویل با این ردیف مشخص نیست.',
            'operation_payment' => 'پرداخت ثبت شده؛ تکمیل عملیات در این ردیف ثبت نشده است.',
            'receipt_payment' => 'پرداخت در گزارش ثبت شده؛ تسویه و نتیجهٔ خدمت با این گزارش مشخص نیست.',
            'operation_complete' => 'تکمیل عملیات در این ردیف ثبت شده است.',
            'subscription' => 'این وضعیت مربوط به چرخهٔ اشتراک است؛ تسویه با این ردیف مشخص نیست.',
            'awaiting_payment' => 'پرداخت نهایی در این ردیف ثبت نشده است.',
            'purchase_pending' => 'نتیجهٔ تحویل هنوز در این ردیف ثبت نشده است.',
            'operation_pending' => 'نتیجهٔ نهایی عملیات هنوز ثبت نشده است.',
            'receipt_pending' => 'نتیجهٔ بررسی پرداخت هنوز ثبت نشده است.',
            'receipt_review' => 'رسید برای بررسی ثبت شده؛ نتیجهٔ بررسی در این ردیف مشخص نیست.',
            'review' => 'نتیجه نیاز به بررسی دارد؛ وضعیت اجرای قبلی مشخص نیست.',
            'refund_review' => 'بازپرداخت در انتظار بررسی است؛ نتیجهٔ آن ثبت نشده است.',
            'closed' => 'این وضعیت به‌تنهایی نتیجهٔ تسویه یا بازپرداخت را مشخص نمی‌کند.',
            default => 'از این نوع یا وضعیت ثبت‌شده نمی‌توان نتیجهٔ پرداخت یا انجام کار را تعیین کرد.',
        };

        return ['state' => $evidence, 'note' => $note];
    }

    private static function purchase(string $state): string
    {
        return match ($state) {
            'paid' => 'purchase_payment',
            'unpaid' => 'awaiting_payment',
            'pending', 'processing', 'wallet_pending', 'applying' => 'purchase_pending',
            'review', 'manual_review', 'reconciling' => 'review',
            'nm_refund_pending' => 'refund_review',
            'active', 'sendedwarn', 'on_hold', 'send_on_hold', 'end_of_time', 'end_of_volume',
            'limited', 'disabled', 'disabledn', 'disablebyadmin', 'expire', 'expired',
            'removebyadmin', 'removebyuser' => 'subscription',
            'failed', 'unsuccessful', 'cancelled', 'canceled', 'refunded' => 'closed',
            default => 'unknown',
        };
    }

    private static function operation(mixed $kind, string $state): string
    {
        if (!in_array($kind, [
            'extend_user', 'wallet_renewal', 'extend_user_by_admin', 'extra_user', 'extra_time_user',
            'transfertouser', 'extends_not_user', 'change_location', 'admin_subscription_status',
        ], true)) {
            return 'unknown';
        }

        return match ($state) {
            'paid' => 'operation_payment',
            'done', 'completed' => 'operation_complete',
            'pending', 'processing', 'applying' => 'operation_pending',
            'review', 'manual_review', 'reconciling' => 'review',
            'failed', 'unsuccessful', 'cancelled', 'canceled', 'refunded' => 'closed',
            default => 'unknown',
        };
    }

    private static function receipt(string $state): string
    {
        return match ($state) {
            'paid' => 'receipt_payment',
            'unpaid', 'awaitinghash' => 'awaiting_payment',
            'waiting', 'manualpending' => 'receipt_review',
            'pending', 'processing' => 'receipt_pending',
            'review', 'manual_review', 'reconciling' => 'review',
            'reject', 'rejected', 'failed', 'unsuccessful', 'expire', 'expired', 'cancelled', 'canceled' => 'closed',
            default => 'unknown',
        };
    }
}
