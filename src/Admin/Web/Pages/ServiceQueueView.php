<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\Pagination;
use Faoxima\Orders\Presentation\OrderDisplay;
use Faoxima\Services\Subscriptions\ServiceSearch;

final class ServiceQueueView
{
    /** Builds navigation from the handler's resolved inputs and reads only the visible page. */
    public static function present(array $rows, array $filters, bool $open): array
    {
        $search = (string) ($filters['q'] ?? '');
        $carrySearch = strlen($search) <= ServiceSearch::MAX_QUERY_LENGTH && !ServiceSearch::isPrivate($search);
        $date = self::dateParams($filters);
        $keep = ['q' => $carrySearch && $search !== '' ? $search : null, 'status' => $filters['status'] ?? null] + $date;
        $allQuery = Pagination::fx_qs($keep);
        $openQuery = Pagination::fx_qs($keep, ['state' => 'open']);

        $displays = [];
        $types = [];
        foreach ($rows as $index => $row) {
            $display = OrderDisplay::webOperation($row['type'], $row['status'], $row['price']);
            $displays[$index] = $display;
            $key = $display['kind_marker'] . ':' . $display['kind_label'];
            $types[$key] ??= ['label' => $display['kind_label'], 'marker' => $display['kind_marker'], 'count' => 0];
            ++$types[$key]['count'];
        }

        return [
            'all_href' => 'service.php' . ($allQuery === '' ? '' : '?' . $allQuery),
            'open_href' => 'service.php?' . $openQuery,
            'reset_href' => $open ? 'service.php?state=open' : 'service.php',
            'search' => $carrySearch ? $search : '',
            'search_omitted' => !$carrySearch,
            'date' => $date,
            'types' => array_values($types),
            'displays' => $displays,
        ];
    }

    /** Retain the effective date inputs using the existing resolver's precedence. */
    private static function dateParams(array $filters): array
    {
        if (isset($filters['dfrom'], $filters['dto'])) {
            return ['dfrom' => $filters['dfrom'], 'dto' => $filters['dto']];
        }
        $days = (int) ($filters['ddays'] ?? 0);
        if ($days > 0) {
            return ['ddays' => $days];
        }
        return isset($filters['dpreset']) ? ['dpreset' => $filters['dpreset']] : [];
    }
}
