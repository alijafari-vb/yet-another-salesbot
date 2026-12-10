<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

final class ProviderDirectoryView
{
    /** Project only the fields already visible in the directory, retaining the read order. */
    public static function present(array $panels): array
    {
        $sales = PanelProviders::OPTIONS['status'][1] + ['unknown' => 'نامشخص'];
        $counts = array_fill_keys(array_keys($sales), 0);
        $types = [];
        $typeIds = [];
        $rows = [];
        foreach ($panels as $panel) {
            $name = trim((string) ($panel['name_panel'] ?? ''));
            $type = trim((string) ($panel['type'] ?? ''));
            $sale = $panel['status'] ?? '';
            if ($sale !== 'active' && $sale !== 'disable') {
                $sale = 'unknown';
            }
            if (!isset($typeIds[$type])) {
                $typeIds[$type] = count($types) + 1;
                $types[$typeIds[$type]] = $type === '' ? 'نوع ثبت نشده' : $type;
            }
            $counts[$sale]++;
            $rows[] = [
                'id' => (int) $panel['id'],
                'name' => $name,
                'type' => $type,
                'type_id' => $typeIds[$type],
                'sale' => $sale,
            ];
        }
        return ['rows' => $rows, 'sales' => $sales, 'counts' => $counts, 'types' => $types];
    }
}
