<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

final class PurchaseRecencyReport
{
    private const DAY_SECONDS = 86400;
    private const LEGACY_OFFSET_SECONDS = 12600;

    /** Cross-tab in-period buyers by completed 24-hour periods since their latest qualifying purchase. */
    public static function load(PDO $pdo, DateTimeImmutable $from, DateTimeImmutable $to, ?int $observedUntil = null): ?array
    {
        if ($from > $to || $from->diff($to)->days > 365) {
            throw new InvalidArgumentException('یک بازهٔ معتبر حداکثر ۳۶۶ روز انتخاب کنید.');
        }
        $until = min($observedUntil ?? time(), $to->modify('+1 day')->getTimestamp());

        try {
            $metadata = $pdo->query("SELECT EXISTS (SELECT 1 FROM information_schema.TABLES
                WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'admin_manual_sale') AS present,
                EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                    AND TABLE_NAME = 'admin_manual_sale' AND COLUMN_NAME = 'id') AS has_id");
            $manual = $metadata->fetch(PDO::FETCH_ASSOC);
            $metadata->closeCursor();
            if ((int) $manual['present'] && !(int) $manual['has_id']) {
                return null;
            }
            $excludeManual = static fn (string $alias): string => !(int) $manual['has_id'] ? '' :
                " AND NOT EXISTS (SELECT 1 FROM admin_manual_sale m WHERE m.id = CONVERT($alias.id_invoice USING ascii) COLLATE ascii_bin)";
            $historyTime = self::eventTime('COALESCE(h.settled_at, h.time_sell)');
            $invoiceTime = self::eventTime('i.time_sell');
            $eligible = Statistics::rx_stats_historical_sale_predicate('i');
            $valid = 'event_at IS NOT NULL AND OCTET_LENGTH(TRIM(buyer_id)) > 0 AND OCTET_LENGTH(TRIM(invoice_id)) > 0';
            $within = 'BETWEEN CAST(? AS SIGNED) AND (CAST(? AS DECIMAL(20, 0)) - 1)';
            // EXP-032 evidence rules. Archive precedence and manual exclusion apply before the period filter.
            $sql = "SELECT CASE WHEN buyer IS NULL THEN NULL
                        WHEN latest_at > CAST(? AS SIGNED) THEN 0
                        WHEN latest_at > CAST(? AS SIGNED) THEN 7
                        ELSE 30 END AS age_band,
                    LEAST(purchases, 3) AS frequency, COUNT(*) AS buyers,
                    SUM(CASE WHEN buyer IS NULL THEN dated ELSE 0 END) AS invalid_dated,
                    SUM(undated) AS undated
                FROM (
                    SELECT CASE WHEN $valid THEN buyer_id END AS buyer,
                        COUNT(DISTINCT CASE WHEN $valid THEN invoice_id END) AS purchases,
                        MAX(CASE WHEN $valid THEN event_at END) AS latest_at,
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
                    ) purchase_evidence
                    GROUP BY buyer
                ) buyer_counts GROUP BY age_band, frequency";
            $statement = $pdo->prepare($sql);
            $start = $from->getTimestamp();
            // At the signed lower limit no whole-second recorded purchase can qualify.
            $month = 30 * self::DAY_SECONDS;
            $recencyCutoff = max($until, PHP_INT_MIN + $month);
            $statement->execute([$recencyCutoff - 7 * self::DAY_SECONDS, $recencyCutoff - $month, $start, $until, $start, $until]);
            $counts = $statement->fetchAll(PDO::FETCH_ASSOC);
            $statement->closeCursor();
        } catch (PDOException $error) {
            if (in_array((string) $error->getCode(), ['42S02', '42S22'], true)) {
                return null;
            }
            throw $error;
        }

        $matrix = array_fill_keys([0, 7, 30], [1 => 0, 2 => 0, 3 => 0]);
        $groups = [1 => 0, 2 => 0, 3 => 0];
        $invalidDated = $undated = 0;
        foreach ($counts as $row) {
            if ($row['age_band'] === null) {
                $invalidDated = (int) $row['invalid_dated'];
                $undated = (int) $row['undated'];
                continue;
            }
            $frequency = (int) $row['frequency'];
            $matrix[(int) $row['age_band']][$frequency] = (int) $row['buyers'];
            $groups[$frequency] += (int) $row['buyers'];
        }

        return [
            'matrix' => $matrix, 'groups' => $groups, 'buyers' => array_sum($groups), 'until' => $until,
            'invalidDated' => $invalidDated, 'undated' => $undated,
        ];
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
