<?php

declare(strict_types=1);

namespace Faoxima\Orders\Presentation;

/** Summarizes one already-authorized page of rows and carries through its paginator total. */
final class OrderOverview
{
    /** @param array<string, string> $statusOptions Existing purchase filter labels. */
    public static function purchases(array $rows, int $total, array $statusOptions): array
    {
        $labels = [
            'attention' => ['در انتظار تحویل یا بررسی', 'review'],
            'unpaid' => ['در انتظار پرداخت', 'waiting'],
            'paid' => ['پرداخت ثبت‌شده', ''],
            'subscription' => ['اشتراک با وضعیت ثبت‌شده', ''],
            'other' => ['سایر وضعیت‌های شناخته‌شده', ''],
            'unknown' => ['وضعیت نامشخص', ''],
        ];
        return self::summarize($rows, $total, 'Status', $labels, static function (?string $state) use ($statusOptions): string {
            return match ($state) {
                'pending', 'processing', 'wallet_pending', 'manual_review', 'nm_refund_pending' => 'attention',
                'unpaid' => 'unpaid',
                'paid' => 'paid',
                'active', 'sendedwarn', 'disabled', 'disablebyadmin', 'end_of_time', 'expired',
                'end_of_volume', 'limited', 'send_on_hold', 'on_hold' => 'subscription',
                default => isset($statusOptions[$state ?? '']) ? 'other' : 'unknown',
            };
        });
    }

    public static function operations(array $rows, int $total): array
    {
        $labels = [
            'processing' => ['در حال پردازش', 'waiting'],
            'review' => ['نیاز به بررسی', 'review'],
            'paid' => ['پرداخت ثبت‌شده', ''],
            'completed' => ['تکمیل‌شده', 'success'],
            'failed' => ['ناموفق یا برگشت داده‌شده', 'failed'],
            'unknown' => ['وضعیت نامشخص', ''],
        ];
        return self::summarize($rows, $total, 'status', $labels, static fn (?string $state): string => match ($state) {
            'pending', 'processing', 'applying' => 'processing',
            'review', 'manual_review' => 'review',
            'paid' => 'paid',
            'done', 'completed' => 'completed',
            'failed' => 'failed',
            default => 'unknown',
        });
    }

    /**
     * @param array<string, array{string, string}> $labels Caption and existing badge tone.
     * @param callable(?string): string $classify
     * @return array{total: int, shown: int, groups: array<string, array{label: string, tone: string, count: int}>}
     */
    private static function summarize(array $rows, int $total, string $column, array $labels, callable $classify): array
    {
        $groups = [];
        foreach ($labels as $key => [$label, $tone]) {
            $groups[$key] = ['label' => $label, 'tone' => $tone, 'count' => 0];
        }
        foreach ($rows as $row) {
            $key = $classify($row[$column] ?? null);
            ++$groups[$key]['count'];
        }

        return ['total' => $total, 'shown' => count($rows), 'groups' => $groups];
    }
}
