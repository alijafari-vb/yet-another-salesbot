<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

/** Directory metadata from an already-loaded shelf and its recorded counts. */
final class StockShelfView
{
    /** @return array{isActive: bool, source: string, activeCount: ?int} */
    public static function describe(array $shelf, array $panelNames, ?array $counts): array
    {
        $source = (string) $shelf['source_codepanel'];

        return [
            'isActive' => $shelf['status'] === 'active',
            'source' => $panelNames[$source] ?? ($source === 'auto' ? 'خودکار' : $source),
            // The grouped query has no row for a shelf without recorded evidence.
            // A recorded total with zero active items is a distinct observation.
            'activeCount' => $counts['active'] ?? null,
        ];
    }
}
