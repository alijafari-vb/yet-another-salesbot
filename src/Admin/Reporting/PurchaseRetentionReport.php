<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

final class PurchaseRetentionReport
{
    public const WINDOWS = [7, 30];
    public const MAX_EVIDENCE_ROWS = 100000;
    private const DAY_SECONDS = 86400;
    private const LEGACY_OFFSET_SECONDS = 12600;
    private const QUERY_SECONDS = 2;

    /** In-period first observed purchases grouped by month, with complete-window denominators. */
    public static function load(PDO $pdo, DateTimeImmutable $from, DateTimeImmutable $to, ?int $observedUntil = null): ?array
    {
        if ($from > $to || $from->diff($to)->days > 365) {
            throw new InvalidArgumentException('یک بازهٔ معتبر حداکثر ۳۶۶ روز انتخاب کنید.');
        }
        $end = $to->modify('+1 day')->getTimestamp();
        $until = min($observedUntil ?? time(), $end + max(self::WINDOWS) * self::DAY_SECONDS);
        $empty = ['buyers' => 0, 'windows' => array_fill_keys(self::WINDOWS, ['observed' => 0, 'repeated' => 0])];
        $rows = $months = $boundaries = [];
        for ($start = $from; $start <= $to; $start = $last->modify('+1 day')) {
            $last = min($start->modify('last day of this month'), $to);
            $index = count($rows);
            $rows[] = ['from' => $start, 'to' => $last] + $empty;
            $months[] = "WHEN first_at < CAST(? AS SIGNED) THEN $index";
            $boundaries[] = $last->modify('+1 day')->getTimestamp();
        }
        $buckets = implode(' ', $months);
        $windows = [];
        foreach (self::WINDOWS as $days) {
            $windowEnd = 'first_at + ' . ($days * self::DAY_SECONDS);
            $windows[] = "COUNT(CASE WHEN $windowEnd <= cutoff THEN buyer END) AS observed_$days,
                COUNT(CASE WHEN $windowEnd <= cutoff AND next_at < $windowEnd THEN buyer END) AS repeated_$days";
        }
        $windowCounts = implode(', ', $windows);
        $limit = self::MAX_EVIDENCE_ROWS + 1;

        try {
            $hasManual = self::hasManualLedger($pdo);
            $excludeManual = static fn (string $alias): string => !$hasManual ? '' :
                " AND NOT EXISTS (SELECT 1 FROM admin_manual_sale m WHERE m.id = CONVERT($alias.id_invoice USING ascii) COLLATE ascii_bin)";
            $historyTime = self::eventTime('COALESCE(h.settled_at, h.time_sell)');
            $invoiceTime = self::eventTime('i.time_sell');
            $eligible = Statistics::rx_stats_historical_sale_predicate('i');
            $within = 'BETWEEN CAST(? AS SIGNED) AND (CAST(? AS DECIMAL(20, 0)) - 1)';
            $valid = 'event_at IS NOT NULL AND OCTET_LENGTH(TRIM(buyer_id)) > 0 AND OCTET_LENGTH(TRIM(invoice_id)) > 0';
            $seconds = self::QUERY_SECONDS;
            $milliseconds = $seconds * 1000;
            $isMaria = stripos($pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;
            $select = $isMaria ? "SET STATEMENT max_statement_time=$seconds FOR SELECT" : "SELECT /*+ MAX_EXECUTION_TIME($milliseconds) */";
            // Precedence is applied even when the archive row itself cannot enter the report.
            // Collapse repeated purchase identities before ranking distinct timestamps per buyer.
            $sql = "$select CASE WHEN buyer IS NULL OR first_at >= CAST(? AS SIGNED) THEN NULL $buckets END AS cohort,
                    COUNT(buyer) AS buyers, $windowCounts, SUM(evidence_rows) AS evidence_rows,
                    SUM(CASE WHEN buyer IS NULL THEN dated ELSE 0 END) AS invalid_dated, SUM(undated) AS undated
                FROM (
                    SELECT buyer, MIN(event_at) AS first_at, MIN(CASE WHEN moment = 2 THEN event_at END) AS next_at,
                        SUM(evidence_rows) AS evidence_rows, SUM(dated) AS dated, SUM(undated) AS undated
                    FROM (
                        SELECT purchases.*, DENSE_RANK() OVER (PARTITION BY buyer ORDER BY event_at) AS moment
                        FROM (
                            SELECT CASE WHEN $valid THEN buyer_id END AS buyer,
                                CASE WHEN $valid THEN invoice_id END AS purchase,
                                MIN(event_at) AS event_at, COUNT(*) AS evidence_rows,
                                SUM(event_at IS NOT NULL) AS dated, SUM(event_at IS NULL) AS undated
                            FROM (
                                SELECT BINARY h.id_user AS buyer_id, BINARY h.id_invoice AS invoice_id, $historyTime AS event_at
                                FROM invoice_sales_history h WHERE h.name_product <> 'سرویس تست'
                                    AND COALESCE($historyTime $within, 1)" . $excludeManual('h') . "
                                UNION ALL
                                SELECT BINARY i.id_user, BINARY i.id_invoice, $invoiceTime
                                FROM invoice i LEFT JOIN invoice_sales_history snapshot
                                    ON snapshot.id_invoice = CONVERT(i.id_invoice USING utf8mb4) COLLATE utf8mb4_unicode_ci
                                WHERE snapshot.id_invoice IS NULL AND $eligible
                                    AND COALESCE($invoiceTime $within, 1)" . $excludeManual('i') . "
                                LIMIT $limit
                            ) evidence GROUP BY buyer, purchase
                        ) purchases
                    ) ranked GROUP BY buyer
                ) buyer_windows CROSS JOIN (SELECT CAST(? AS SIGNED) AS cutoff) observation
                GROUP BY cohort";
            $statement = $pdo->prepare($sql);
            $start = $from->getTimestamp();
            $statement->execute([$end, ...$boundaries, $start, $until, $start, $until, $until]);
            $counts = $statement->fetchAll(PDO::FETCH_ASSOC);
            $statement->closeCursor();
        } catch (PDOException $error) {
            if (in_array((int) ($error->errorInfo[1] ?? 0), [1969, 3024], true)) {
                return ['state' => 'query_budget', 'until' => $until];
            }
            if (in_array((string) $error->getCode(), ['42S02', '42S22'], true)) {
                return null;
            }
            throw $error;
        }

        if (array_sum(array_column($counts, 'evidence_rows')) > self::MAX_EVIDENCE_ROWS) {
            return ['state' => 'over_limit', 'until' => $until];
        }
        $totals = $empty;
        $invalidDated = $undated = 0;
        foreach ($counts as $count) {
            if ($count['cohort'] === null) {
                $invalidDated = (int) $count['invalid_dated'];
                $undated = (int) $count['undated'];
                continue;
            }
            $row = &$rows[(int) $count['cohort']];
            $row['buyers'] = (int) $count['buyers'];
            $totals['buyers'] += $row['buyers'];
            foreach (self::WINDOWS as $days) {
                $row['windows'][$days] = ['observed' => (int) $count['observed_' . $days], 'repeated' => (int) $count['repeated_' . $days]];
                $totals['windows'][$days]['observed'] += $row['windows'][$days]['observed'];
                $totals['windows'][$days]['repeated'] += $row['windows'][$days]['repeated'];
            }
            unset($row);
        }
        return ['state' => 'available', 'rows' => $rows, 'totals' => $totals, 'until' => $until,
            'invalidDated' => $invalidDated, 'undated' => $undated];
    }

    private static function hasManualLedger(PDO $pdo): bool
    {
        try {
            $pdo->query('SELECT id FROM admin_manual_sale LIMIT 0')->closeCursor();
            return true;
        } catch (PDOException $error) {
            // Legacy installs may lack this table. Denied access or schema drift is not absence.
            if ((int) ($error->errorInfo[1] ?? 0) === 1146) {
                return false;
            }
            throw $error;
        }
    }

    /** The recorded whole-second and legacy wall-clock formats used by EXP-032. */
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
