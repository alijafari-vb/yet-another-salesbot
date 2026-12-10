<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

final class SalesReadinessView
{
    private const VERDICTS = [
        'ready' => ['ok', 'آمادهٔ فروش'],
        'not_ready' => ['fail', 'مسیر فروش کامل نیست'],
        'unknown' => ['pending', 'در انتظار تأیید'],
    ];

    private const STATES = [
        'ok' => [3, 'آماده'],
        'fail' => [0, 'نیاز به اصلاح'],
        'pending' => [1, 'تأیید نشده'],
        'unknown' => [2, 'نامشخص'],
    ];

    private const LINKS = [
        1 => ['providers.php', 'مدیریت موقعیت‌ها'],
        2 => ['service_health.php', 'سلامت موقعیت‌ها'],
        3 => ['product.php', 'مدیریت پلن‌ها'],
        4 => ['providers.php', 'تنظیمات تحویل'],
        5 => ['finance.php', 'تنظیمات پرداخت'],
        6 => ['settings.php', 'تنظیمات دسترسی'],
    ];

    public static function present(array $result): array
    {
        $checks = $result['checks'] ?? [];
        $paths = [];
        foreach ($result['paths'] ?? [] as $path) {
            $paths[] = [
                'panel' => $path['panel'] ?? '',
                'type' => $path['type'] ?? '',
                'stages' => self::stages($path['stages'] ?? [], $checks),
            ];
        }

        $time = $result['time'] ?? null;
        $time = is_int($time) || is_string($time)
            ? filter_var($time, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])
            : false;
        $source = match ($result['live'] ?? null) {
            true => 'recorded',
            false => 'configuration',
            default => 'unknown',
        };

        return [
            'verdict' => self::VERDICTS[$result['verdict'] ?? 'unknown'] ?? self::VERDICTS['unknown'],
            'source' => $source,
            'time' => $time === false ? null : $time,
            'ready_paths' => $result['ready_paths'] ?? 0,
            'active' => $result['active'] ?? 0,
            'checks' => self::stages($checks),
            'paths' => $paths,
        ];
    }

    private static function stages(array $checks, ?array $overall = null): array
    {
        $stages = [];
        foreach ($checks as $number => $check) {
            $state = $check['s'] ?? 'unknown';
            if (!is_string($state) || !isset(self::STATES[$state])) {
                $state = 'unknown';
            }
            [$priority, $label] = self::STATES[$state];
            $stages[] = [
                'name' => ($overall ?? $checks)[$number]['label'] ?? 'مرحلهٔ نامشخص',
                'message' => $check['m'] ?? '',
                'lines' => is_array($check['lines'] ?? null) ? $check['lines'] : [],
                'state' => $state,
                'status' => $label,
                'position' => count($stages),
                'priority' => $priority,
                'link' => $overall === null ? (self::LINKS[$number] ?? null) : null,
            ];
        }
        // PHP's stable sort preserves the original sequence within each status.
        usort($stages, static fn (array $a, array $b): int => $a['priority'] <=> $b['priority']);
        return $stages;
    }
}
