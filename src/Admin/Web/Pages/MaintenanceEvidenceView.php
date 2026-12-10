<?php

declare(strict_types=1);

namespace Faoxima\Admin\Web\Pages;

final class MaintenanceEvidenceView
{
    private const JOB_STATES = [
        'failed' => ['ناموفق', 'fail'],
        'uncertain' => ['نیاز به بررسی', 'pending'],
        'pending' => ['در صف', 'pending'],
        'claimed' => ['در حال آماده‌سازی', 'pending'],
        'running' => ['در حال اجرا', 'pending'],
        'completed' => ['پایان‌یافته', 'ok'],
        'unknown' => ['نامشخص', 'unknown'],
    ];

    private const DELIVERY_STATES = [
        'sent' => ['تحویل‌شده', 'ok'],
        'pending' => ['در صف ارسال', 'pending'],
        'sending' => ['در حال ارسال', 'pending'],
        'failed' => ['ارسال ناموفق', 'fail'],
        'uncertain' => ['نیاز به بررسی', 'pending'],
        'superseded' => ['جایگزین‌شده', 'unknown'],
    ];

    /** Keep the existing page clamp, including page one when the count cannot be read. */
    public static function jobPage(int $requested, ?int $total): array
    {
        $size = 15;
        $pages = max(1, (int) ceil(($total ?? 0) / $size));
        $page = min(max(1, $requested), $pages);
        return ['page' => $page, 'pages' => $pages, 'perPage' => $size, 'offset' => ($page - 1) * $size];
    }

    /** Null denotes an unsuccessful read. An empty array denotes a successful read without records. */
    public static function jobs(?array $rows, ?array $successes, array $definitions, int $observed): array
    {
        $shown = [];
        $counts = array_fill_keys(array_keys(self::JOB_STATES), 0);
        $expired = 0;
        foreach ($rows ?? [] as $row) {
            $state = $row['state'] ?? 'unknown';
            if (!isset(self::JOB_STATES[$state])) {
                $state = 'unknown';
            }
            [$label, $tone] = self::JOB_STATES[$state];
            $counts[$state]++;

            $lease = null;
            $deadline = null;
            if ($state === 'claimed' || $state === 'running') {
                $deadline = self::timestamp($row['lease_expires'] ?? null);
                $lease = match (true) {
                    $deadline === null => 'unknown',
                    $deadline < $observed => 'expired',
                    $deadline === $observed => 'boundary',
                    default => 'remaining',
                };
                $expired += (int) ($lease === 'expired');
            }
            $jobKey = $row['job_key'];
            $worker = $row['worker'];
            $shown[] = [
                'name' => $definitions[$jobKey]['admin_label'] ?? $jobKey,
                'worker' => $row['workers'] > 1 ? $worker : null,
                'state' => $state,
                'label' => $label,
                'tone' => $tone,
                'lease' => $lease,
                'deadline' => $deadline,
                'changed' => self::timestamp($row['changed'] ?? null),
                'success' => self::timestamp($successes[$jobKey . '#' . $worker] ?? null),
                'next' => self::timestamp($row['next_attempt_at'] ?? null),
            ];
        }
        $groups = [];
        foreach ($counts as $state => $count) {
            if ($count > 0) {
                $groups[$state] = ['label' => self::JOB_STATES[$state][0], 'count' => $count];
            }
        }
        return ['rows' => $rows === null ? null : $shown, 'groups' => $groups, 'expired' => $expired];
    }

    public static function backups(?array $rows): ?array
    {
        if ($rows === null) {
            return null;
        }
        return array_map(static function (array $row): array {
            [$label, $tone] = self::DELIVERY_STATES[$row['state'] ?? ''] ?? ['نامشخص', 'unknown'];
            return [
                'label' => $label,
                'tone' => $tone,
                'occurrence' => self::timestamp($row['occurrence'] ?? null),
                'changed' => self::timestamp($row['changed'] ?? null),
                'attempts' => $row['attempts'],
            ];
        }, $rows);
    }

    public static function timestamp(mixed $value): ?int
    {
        if (!is_int($value) && !is_string($value)) {
            return null;
        }
        $time = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return $time === false ? null : $time;
    }
}
