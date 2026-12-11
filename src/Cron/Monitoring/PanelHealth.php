<?php

declare(strict_types=1);

namespace Faoxima\Cron\Monitoring;

use PDO;
use PDOException;
use Throwable;

final class PanelHealth
{
    /** Display horizon for a network sample, in seconds. */
    public const FRESH_SECONDS = 900;
    private const TEHRAN_OFFSET = 12600;
    private const LAST_TEHRAN_SECOND = 253402288199;

    public static function sampleState(array $sample, int $now): string
    {
        $checked = (int)($sample['checked_at'] ?? 0);
        if ($checked <= 0) return 'waiting';
        if ($checked > $now + 60 || $now - $checked > self::FRESH_SECONDS) return 'stale';
        return (int)$sample['reachable'] === 1 ? 'success' : 'failed';
    }

    public static function record(PDO $pdo, string $panel, bool $reachable): void
    {
        try {
            $now = time();
            $stmt = $pdo->prepare('INSERT INTO panel_health (panel_code, checked_at, successful_at, reachable)
                VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE checked_at = VALUES(checked_at),
                successful_at = IF(VALUES(reachable) = 1, VALUES(successful_at), successful_at), reachable = VALUES(reachable)');
            $stmt->execute([$panel, $now, $reachable ? $now : null, $reachable ? 1 : 0]);
        } catch (Throwable $error) {
            error_log('[panel health] probe could not be recorded: ' . $error::class);
        }
    }

    public static function listing(PDO $pdo, ?int $snapshot = null): array
    {
        $snapshot ??= time();
        try {
            return self::readListing($pdo, $snapshot, true, true);
        } catch (PDOException $error) {
            if ((string) $error->getCode() !== '42S22') {
                throw $error;
            }
            // Old installations may lack only the columns needed for time evidence.
            $columns = $pdo->query("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND ((TABLE_NAME = 'queued_renewal' AND COLUMN_NAME IN ('created_at', 'legacy', 'payment_ref'))
                    OR (TABLE_NAME = 'invoice' AND COLUMN_NAME = 'time_sell'))")->fetchAll(PDO::FETCH_NUM);
            $available = [];
            foreach ($columns as [$table, $column]) {
                $available[$table][$column] = true;
            }
            $renewalAge = isset($available['queued_renewal']['created_at'], $available['queued_renewal']['legacy'], $available['queued_renewal']['payment_ref']);
            $orderAge = isset($available['invoice']['time_sell']);
            if ($renewalAge && $orderAge) {
                throw $error;
            }
            return self::readListing($pdo, $snapshot, $renewalAge, $orderAge);
        }
    }

    private static function readListing(PDO $pdo, int $snapshot, bool $renewalAge, bool $orderAge): array
    {
        $statuses = \Faoxima\Services\Renewal\ReservationStore::unresolvedSql();
        $renewal = self::backlogSource('queued_renewal', 'code_panel', 'renewals', "status IN ($statuses)",
            $renewalAge ? self::renewalQuality($snapshot) : null, 'created_at', self::tehranTimestamp('oldest_recorded'));
        $order = self::backlogSource('invoice', 'Service_location', 'delivery_waiting', "Status IN ('unpaid', 'pending')",
            $orderAge ? self::orderQuality($snapshot) : null, "LPAD(time_sell, 10, '0')", 'CAST(oldest_recorded AS SIGNED)');
        $age = ($renewalAge ? self::ageColumns('q', 'renewal') : '') . ($orderAge ? self::ageColumns('i', 'order') : '');
        return $pdo->query("SELECT p.code_panel, p.name_panel, p.type, p.status, h.checked_at, h.successful_at, h.reachable,
            COALESCE(q.renewals, 0) AS renewals, COALESCE(i.delivery_waiting, 0) AS delivery_waiting$age
            FROM marzban_panel p
            LEFT JOIN panel_health h ON h.panel_code = CONVERT(p.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            LEFT JOIN ($renewal) q
                ON CONVERT(q.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.code_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            LEFT JOIN ($order) i
                ON CONVERT(i.Service_location USING utf8mb4) COLLATE utf8mb4_unicode_ci = CONVERT(p.name_panel USING utf8mb4) COLLATE utf8mb4_unicode_ci
            ORDER BY p.status = 'active' DESC, p.name_panel")->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function backlogSource(
        string $table, string $key, string $count, string $predicate, ?string $quality, string $recorded, string $oldest,
    ): string {
        if ($quality === null) {
            return "SELECT $key, COUNT(*) AS $count FROM $table WHERE $predicate GROUP BY $key";
        }
        // Quality codes 0 through 3 stand for unknown, invalid, future and known.
        // Intermediate groups are bounded by those four codes per existing queue key.
        return "SELECT $key, CAST(SUM(entries) AS SIGNED) AS $count,
                MIN(CASE WHEN quality = 3 THEN $oldest END) AS oldest,
                SUM(CASE WHEN quality = 0 THEN entries ELSE 0 END) AS unknown_times,
                SUM(CASE WHEN quality = 1 THEN entries ELSE 0 END) AS invalid_times,
                SUM(CASE WHEN quality = 2 THEN entries ELSE 0 END) AS future_times
            FROM (SELECT $key, $quality AS quality, COUNT(*) AS entries, MIN($recorded) AS oldest_recorded
                  FROM $table WHERE $predicate GROUP BY $key, quality) backlog
            GROUP BY $key";
    }

    private static function ageColumns(string $source, string $prefix): string
    {
        return ", $source.oldest AS {$prefix}_oldest,
            COALESCE($source.unknown_times, 0) AS {$prefix}_unknown_times,
            COALESCE($source.invalid_times, 0) AS {$prefix}_invalid_times,
            COALESCE($source.future_times, 0) AS {$prefix}_future_times";
    }

    private static function renewalQuality(int $snapshot): string
    {
        // The current bot/API writer emits Gregorian Tehran wall time. Older records and the web writer
        // without an explicit clock have no reliable zone. Never use updated_at as creation evidence.
        // Clamp outside the supported wall-clock range before formatting the four-digit year.
        // The ASCII shape makes byte length sufficient, and days 01–28 need no month-length check.
        $clock = gmdate('Y/m/d H:i:s', min(max($snapshot, 0), self::LAST_TEHRAN_SECOND) + self::TEHRAN_OFFSET);
        return "CASE WHEN legacy IS NULL OR legacy <> 0 OR payment_ref LIKE 'web-admin:%' THEN 0
            WHEN OCTET_LENGTH(created_at) = 19 AND created_at REGEXP
                '^[2-9][0-9]{3}/(0[1-9]|1[0-2])/(0[1-9]|[12][0-9]|3[01]) ([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$'
                THEN CASE WHEN SUBSTRING(created_at, 9, 2) > '28'
                    AND CAST(SUBSTRING(created_at, 9, 2) AS UNSIGNED)
                        > DAY(LAST_DAY(CONCAT(REPLACE(LEFT(created_at, 7), '/', '-'), '-01'))) THEN 1
                    WHEN created_at < '2023/01/01 00:00:00' THEN 0
                    WHEN created_at > '$clock' THEN 2 ELSE 3 END
            WHEN created_at IS NULL OR OCTET_LENGTH(TRIM(created_at)) = 0
                OR (OCTET_LENGTH(TRIM(created_at)) = 1 AND ASCII(TRIM(created_at)) = 48) THEN 0
            ELSE 1 END";
    }

    private static function tehranTimestamp(string $column): string
    {
        return "TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', REPLACE($column, '/', '-')) - " . self::TEHRAN_OFFSET;
    }

    private static function orderQuality(int $snapshot): string
    {
        // The admitted pending/unpaid order writers supply time(). Other spellings cannot establish this clock.
        return "CASE WHEN OCTET_LENGTH(time_sell) IN (9, 10) AND ASCII(time_sell) BETWEEN 49 AND 57 AND time_sell NOT REGEXP '[^0-9]'
                THEN CASE WHEN CAST(time_sell AS SIGNED) > $snapshot THEN 2 ELSE 3 END
            WHEN time_sell IS NULL OR OCTET_LENGTH(TRIM(time_sell)) = 0
                OR (OCTET_LENGTH(TRIM(time_sell)) = 1 AND ASCII(TRIM(time_sell)) = 48) THEN 0
            ELSE 1 END";
    }
}
