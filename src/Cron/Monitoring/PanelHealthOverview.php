<?php

declare(strict_types=1);

namespace Faoxima\Cron\Monitoring;

final class PanelHealthOverview
{
    private const PRIORITY = ['failed' => 0, 'stale' => 1, 'waiting' => 2, 'success' => 3];

    /**
     * The listing order is the default view and the final tie-break for local sorts.
     * The two backlog counts describe separate recorded queues.
     */
    public static function present(array $listing, int $snapshot): array
    {
        $totals = ['success' => 0, 'failed' => 0, 'stale' => 0, 'waiting' => 0];
        $panels = [];
        foreach ($listing as $panel) {
            $state = PanelHealth::sampleState($panel, $snapshot);
            $checked = (int) ($panel['checked_at'] ?? 0);
            $panels[] = [
                'panel' => $panel,
                'state' => $state,
                'sample_detail' => match (true) {
                    $state === 'waiting' => 'missing',
                    $state === 'stale' && $checked > $snapshot => 'future',
                    $state === 'stale' => 'aged',
                    $checked > $snapshot => 'clock_skew',
                    default => 'current',
                },
                'sale' => ($panel['status'] ?? '') === 'active' ? 'active' : 'inactive',
                'orders' => (int) ($panel['delivery_waiting'] ?? 0),
                'renewals' => (int) ($panel['renewals'] ?? 0),
                'order_age' => self::backlogAge($panel, 'order', 'delivery_waiting', $snapshot),
                'renewal_age' => self::backlogAge($panel, 'renewal', 'renewals', $snapshot),
                'priority' => self::PRIORITY[$state],
                'position' => count($panels),
            ];
            $totals[$state]++;
        }
        return ['snapshot' => $snapshot, 'totals' => $totals, 'panels' => $panels];
    }

    private static function backlogAge(array $panel, string $prefix, string $count, int $snapshot): array
    {
        $available = isset($panel[$prefix . '_unknown_times']);
        $oldest = $panel[$prefix . '_oldest'] ?? null;
        return [
            'state' => match (true) {
                (int) ($panel[$count] ?? 0) === 0 => 'empty',
                !$available => 'unavailable',
                $oldest === null => 'unknown',
                default => 'known',
            },
            'seconds' => $oldest === null ? null : $snapshot - (int) $oldest,
            'counts' => $available ? [
                'unknown' => (int) $panel[$prefix . '_unknown_times'],
                'invalid' => (int) $panel[$prefix . '_invalid_times'],
                'future' => (int) $panel[$prefix . '_future_times'],
            ] : null,
        ];
    }
}
