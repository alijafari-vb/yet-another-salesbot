<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\Pagination;

/** Presentation over the archive's existing links and already-authorized page rows. */
final class FinancialRequestReviewView
{
    /** @return array{counts: array<string, array{label: string, count: int}>, destinations: list<array{group: string, label: string, href: ?string}>} */
    public static function summarize(array $rows): array
    {
        $counts = [
            'receipt' => ['label' => 'مدیریت رسید بانکی', 'count' => 0],
            'forapp' => ['label' => 'تطبیق فوراپ', 'count' => 0],
            'payment' => ['label' => 'گردش پرداخت', 'count' => 0],
            'refund' => ['label' => 'بررسی استرداد', 'count' => 0],
            'none' => ['label' => 'بدون مسیر بررسی وب', 'count' => 0],
        ];
        $destinations = [];
        foreach ($rows as $row) {
            $destination = self::destination($row);
            ++$counts[$destination['group']]['count'];
            $destinations[] = $destination;
        }

        return ['counts' => $counts, 'destinations' => $destinations];
    }

    /** @return array{group: string, label: string, href: ?string} */
    public static function destination(array $row): array
    {
        // Keep the existing precedence and identifiers, including the distinction
        // between a receipt archive kind and a row linked to manual receipt review.
        if (!empty($row['order'])) {
            $order = rawurlencode($row['order']);
            return match (true) {
                ($row['kind'] ?? '') === 'forapp' => ['group' => 'forapp', 'label' => 'تطبیق فوراپ', 'href' => 'forapp.php?order=' . $order],
                !empty($row['manual_receipt']) => ['group' => 'receipt', 'label' => 'مدیریت رسید بانکی', 'href' => 'receipts.php?order=' . $order],
                default => ['group' => 'payment', 'label' => 'گردش پرداخت', 'href' => 'payment.php?q=' . $order],
            };
        }
        if (!empty($row['review'])) {
            return ['group' => 'refund', 'label' => 'بررسی استرداد اشتراک', 'href' => 'refund_review.php?id=' . rawurlencode((string) $row['review'])];
        }
        if (!empty($row['national_order'])) {
            return ['group' => 'refund', 'label' => 'بررسی استرداد شبکهٔ ملی', 'href' => 'refund_review.php?national=' . rawurlencode((string) $row['national_order'])];
        }

        return [
            'group' => 'none',
            'label' => ($row['stKey'] ?? '') === 'wait' ? 'بررسی در ربات مدیر' : 'بدون مسیر بررسی وب',
            'href' => null,
        ];
    }

    /** @return array<string, array{label: string, href: string}> */
    public static function shortcutFilters(array $validatedFilters): array
    {
        $keep = array_filter(
            array_intersect_key($validatedFilters, array_flip(['q', 'status', 'dpreset', 'ddays', 'dfrom', 'dto'])),
            static fn ($value): bool => is_string($value) && $value !== '',
        );
        $links = [];
        foreach (['receipt', 'refund', 'national'] as $type) {
            $links[$type] = [
                'label' => FinancialRequestIndex::TYPES[$type],
                'href' => 'cancelService.php?' . Pagination::fx_qs($keep, ['type' => $type]),
            ];
        }

        return $links;
    }
}
