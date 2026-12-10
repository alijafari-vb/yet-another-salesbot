<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

use Faoxima\Admin\Web\Support\Pagination;

/** Builds links and counts from the existing inbox page and resolved filters. */
final class TicketInboxView
{
    public static function build(array $tickets, array $statuses, string $selected, string $query, array $dateParams): array
    {
        $counts = ['unanswered' => 0, 'answered' => 0, 'open' => 0, 'close' => 0];
        foreach ($tickets as $ticket) {
            [, $badge] = TicketsRequestHelpers::tk_status_badge((string) ($ticket['status'] ?? ''));
            $key = match ($badge) {
                'badge-warning' => 'unanswered',
                'badge-active' => 'answered',
                'badge-block' => 'close',
                default => 'open',
            };
            $counts[$key]++;
        }

        $keep = array_intersect_key($dateParams, array_flip(['dpreset', 'ddays', 'dfrom', 'dto']));
        if ($query !== '') {
            $keep['q'] = $query;
        }
        $current = isset($statuses[$selected]) ? $selected : 'all';
        $links = [];
        foreach (['all' => 'همهٔ تیکت‌ها'] + $statuses as $key => $label) {
            $links[] = [
                'label' => $label,
                // Omitting status activates the inbox default. Use an explicit all view.
                'url' => 'tickets.php?' . Pagination::fx_qs($keep, ['status' => $key]),
                'current' => $key === $current,
            ];
        }

        return ['counts' => $counts, 'links' => $links];
    }
}
