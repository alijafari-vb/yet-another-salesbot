<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Admin\Web\Support\Pagination;

/** Context for already validated report filters and already loaded evidence. */
final class ReportViewContext
{
    /** Preserve the existing query keys for active evidence and export links. */
    public static function activeFilters(array $filter): array
    {
        if (in_array($filter['tab'], ['wallet_accounting', 'purchase_retention'], true)) {
            return ['tab' => $filter['tab']];
        }
        $params = ['tab' => $filter['tab'], 'kind' => $filter['kind'], 'dimension' => $filter['dimension']];
        if ($filter['tab'] === 'sales') {
            $params['group_by'] = $filter['group_by'];
        }
        if ($filter['tab'] === 'manual_sales') {
            $params['manual_view'] = $filter['manual_view'];
        }
        return $params;
    }

    public static function periodParams(array $filter): array
    {
        return ['period' => $filter['period'], 'from' => $filter['from']->format('Y-m-d'), 'to' => $filter['to']->format('Y-m-d')];
    }

    public static function returnHref(array $filter): string
    {
        return 'reports.php?' . http_build_query(self::activeFilters($filter) + self::periodParams($filter)) . '#report-summary';
    }

    public static function unavailable(array $filter, array $data): bool
    {
        return match ($filter['tab']) {
            'cohorts' => $data['cohorts'] === null,
            'repeat_purchases' => $data['repeat_purchases'] === null,
            'purchase_recency' => $data['purchase_recency'] === null,
            'wallet_accounting' => ($data['wallet_accounting']['state'] ?? 'unavailable') === 'unavailable',
            'purchase_retention' => $data['purchase_retention'] === null,
            // The unavailable manual source has no labels; all available manual sources
            // supply fixed labels even when the selected range contains no records.
            'manual_sales' => $data['kindOptions'] === [],
            default => false,
        };
    }

    public static function groupLabel(array $filter, ?array $data): string
    {
        return match ($filter['tab']) {
            'sales' => $filter['group_by'] === 'product' ? 'پلن' : 'موقعیت فعلی اشتراک',
            'manual_sales' => 'موقعیت',
            'repeat_purchases' => 'تعداد خرید هر خریدار',
            'purchase_recency' => 'زمان آخرین خرید و تعداد خرید هر خریدار',
            'wallet_accounting' => 'دستهٔ ثبت‌شدهٔ گردش',
            'purchase_retention' => 'ماه اولین خرید مشاهده‌شده در بازه',
            'cohorts' => !isset($data['cohorts']) ? '—'
                : ($data['cohorts']['monthly'] ? 'ثبت‌نام ماهانهٔ میلادی' : 'ثبت‌نام روزانه'),
            default => $data['dimensionLabel'] ?? '—',
        };
    }

    public static function walletAmount(string $decimal): string
    {
        $grouped = preg_replace('/\B(?=(?:[0-9]{3})+\z)/', '٬', $decimal);
        return Pagination::fx_persian_num(str_replace('-', '−', $grouped));
    }

    public static function recordScopeLabel(string $scope): string
    {
        return match ($scope) {
            'members' => 'کاربران یکتای گزارش',
            'outgoing' => 'ردیف‌های مبالغ کاهشی',
            'unassigned' => 'ردیف‌های فاقد گروه',
            default => 'ردیف‌های گزارش',
        };
    }
}
