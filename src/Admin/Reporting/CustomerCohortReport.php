<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

final class CustomerCohortReport
{
    public const SHORT_OBSERVATION_DAYS = 7;
    public const OBSERVATION_DAYS = 30;
    // The existing application connection interprets legacy wall-clock values at +03:30.
    private const LEGACY_OFFSET_SECONDS = 12600;

    /**
     * The selected range applies to registration, and the observation cutoff is exclusive.
     * Return null when a required source is missing. This report never initializes sales history.
     */
    public static function load(PDO $pdo, DateTimeImmutable $from, DateTimeImmutable $to, ?int $observedUntil = null): ?array
    {
        if ($from > $to || $from->diff($to)->days > 365) {
            throw new InvalidArgumentException('بازهٔ ثبت‌نام حداکثر ۳۶۶ روز است.');
        }
        $observedUntil ??= time();
        $monthly = $from->diff($to)->days > 45;
        $rows = [];
        $empty = ['registered' => 0, 'withEvidence' => 0, 'fullyObserved' => 0, 'mature' => [
            self::SHORT_OBSERVATION_DAYS => ['registered' => 0, 'withEvidence' => 0],
            self::OBSERVATION_DAYS => ['registered' => 0, 'withEvidence' => 0],
        ]];
        $totals = $empty;
        $boundaryTests = [];
        $boundaries = [];
        for ($start = $from; $start <= $to; $start = $end->modify('+1 day')) {
            $end = $monthly ? min($start->modify('last day of this month'), $to) : $start;
            $index = count($rows);
            $rows[] = ['from' => $start, 'to' => $end] + $empty;
            $boundaryTests[] = "WHEN r.registered_at < ? THEN $index";
            $boundaries[] = $end->modify('+1 day')->getTimestamp();
        }

        try {
            $columns = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_manual_sale' AND COLUMN_NAME = 'id'");
            $hasManualSales = $columns->fetchColumn() !== false;
            $columns->closeCursor();
            $excludeManual = static fn (string $alias): string => !$hasManualSales ? '' :
                " AND NOT EXISTS (SELECT 1 FROM admin_manual_sale m WHERE m.id = CONVERT($alias.id_invoice USING ascii) COLLATE ascii_bin)";
            $historyTime = self::eventTime('COALESCE(h.settled_at, h.time_sell)');
            $invoiceTime = self::eventTime('i.time_sell');
            $registration = self::eventTime('u.register');
            $invoiceEligible = Statistics::rx_stats_historical_sale_predicate('i');
            $shortDays = self::SHORT_OBSERVATION_DAYS;
            $longDays = self::OBSERVATION_DAYS;
            $shortWindow = $shortDays * 86400;
            $longWindow = $longDays * 86400;
            $bucket = implode(' ', $boundaryTests);
            $evidence = static fn (string $until): string => "(EXISTS (
                        SELECT 1 FROM invoice_sales_history h
                        WHERE h.id_user = r.id AND BINARY h.id_user = BINARY r.id
                            AND h.name_product <> 'سرویس تست'
                            AND $historyTime BETWEEN r.registered_at AND ($until)"
                            . $excludeManual('h') . "
                    ) OR EXISTS (
                        SELECT 1 FROM invoice i
                        WHERE i.id_user = r.id AND BINARY i.id_user = BINARY r.id
                            AND $invoiceEligible
                            AND $invoiceTime BETWEEN r.registered_at AND ($until)
                            AND NOT EXISTS (SELECT 1 FROM invoice_sales_history snapshot
                                WHERE snapshot.id_invoice = i.id_invoice)"
                            . $excludeManual('i') . '))';
            // All admitted timestamps are whole seconds. An inclusive upper bound avoids parsing each sale twice.
            $knownEvidence = $evidence("LEAST(r.registered_at + $longWindow - 1, clock.observed_through)");
            $shortEvidence = $evidence("r.registered_at + $shortWindow - 1");
            // DECIMAL can represent the second before the minimum signed observation cutoff.
            // Group by maturity so the legacy evidence count also supplies the mature 30-day numerator.
            $sql = "SELECT CASE $bucket END AS bucket_key,
                    CASE WHEN r.registered_at + $longWindow <= clock.observed_until THEN $longDays
                        WHEN r.registered_at + $shortWindow <= clock.observed_until THEN $shortDays
                        ELSE 0 END AS maturity,
                    COUNT(*) AS registered,
                    SUM(CASE WHEN $knownEvidence THEN 1 ELSE 0 END) AS with_evidence,
                    SUM(CASE WHEN r.registered_at + $shortWindow <= clock.observed_until AND $shortEvidence
                        THEN 1 ELSE 0 END) AS short_evidence
                FROM (SELECT u.id, $registration AS registered_at FROM user u) r
                CROSS JOIN (SELECT CAST(? AS SIGNED) AS observed_until, CAST(? AS DECIMAL(20, 0)) - 1 AS observed_through) clock
                WHERE r.id <> '' AND r.registered_at BETWEEN CAST(? AS SIGNED) AND (CAST(? AS DECIMAL(20, 0)) - 1)
                GROUP BY bucket_key, maturity";
            $statement = $pdo->prepare($sql);
            $statement->execute([
                ...$boundaries, $observedUntil, $observedUntil,
                $from->getTimestamp(), min($observedUntil, $boundaries[array_key_last($boundaries)]),
            ]);
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $result) {
                $index = (int) $result['bucket_key'];
                self::addCounts($rows[$index], $result);
                self::addCounts($totals, $result);
            }
        } catch (PDOException $error) {
            if (in_array((string) $error->getCode(), ['42S02', '42S22'], true)) {
                return null;
            }
            throw $error;
        }

        return compact('rows', 'totals', 'monthly', 'observedUntil');
    }

    private static function addCounts(array &$bucket, array $result): void
    {
        $registered = (int) $result['registered'];
        $evidence = (int) $result['with_evidence'];
        $maturity = (int) $result['maturity'];
        $bucket['registered'] += $registered;
        $bucket['withEvidence'] += $evidence;
        if ($maturity >= self::SHORT_OBSERVATION_DAYS) {
            $bucket['mature'][self::SHORT_OBSERVATION_DAYS]['registered'] += $registered;
            $bucket['mature'][self::SHORT_OBSERVATION_DAYS]['withEvidence'] += (int) $result['short_evidence'];
        }
        if ($maturity === self::OBSERVATION_DAYS) {
            $bucket['fullyObserved'] += $registered;
            $bucket['mature'][self::OBSERVATION_DAYS]['registered'] += $registered;
            $bucket['mature'][self::OBSERVATION_DAYS]['withEvidence'] += $evidence;
        }
    }

    private static function eventTime(string $column): string
    {
        $date = "REPLACE($column, '/', '-')";
        $offset = self::LEGACY_OFFSET_SECONDS;
        return "CASE WHEN CHAR_LENGTH($column) IN (9,10) AND $column REGEXP '^[1-9][0-9]{8,9}$'
            THEN CAST($column AS SIGNED)
            WHEN CHAR_LENGTH($column) = 19 AND $column REGEXP
                '^[1-9][0-9]{3}[-/](0[1-9]|1[0-2])[-/](0[1-9]|[12][0-9]|3[01]) ([01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$'
            THEN CASE WHEN CAST(SUBSTRING($column, 9, 2) AS UNSIGNED)
                <= DAY(LAST_DAY(CONCAT(LEFT($date, 7), '-01')))
                THEN TIMESTAMPDIFF(SECOND, '1970-01-01 00:00:00', $date) - $offset END
            END";
    }
}
