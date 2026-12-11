<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;

final class RepeatPurchaseReport
{
    private const LEGACY_OFFSET_SECONDS = 12600;

    /** Aggregate qualifying invoice identities within the selected Tehran dates and the exclusive observation cutoff. */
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
            $valid = "event_at IS NOT NULL AND OCTET_LENGTH(TRIM(buyer_id)) > 0 AND OCTET_LENGTH(TRIM(invoice_id)) > 0";
            // Undated evidence cannot be assigned to any period. Keep it only for the quality count.
            $within = 'BETWEEN CAST(? AS SIGNED) AND (CAST(? AS DECIMAL(20, 0)) - 1)';
            // Precedence applies before the date filter, even if the snapshot is outside the period or corrupted.
            $sql = "SELECT COUNT(CASE WHEN buyer IS NOT NULL THEN 1 END) AS buyers,
                    COUNT(CASE WHEN buyer IS NOT NULL AND purchases = 1 THEN 1 END) AS once_only,
                    COUNT(CASE WHEN buyer IS NOT NULL AND purchases = 2 THEN 1 END) AS twice,
                    COUNT(CASE WHEN buyer IS NOT NULL AND purchases >= 3 THEN 1 END) AS three_plus,
                    COALESCE(SUM(CASE WHEN buyer IS NULL THEN dated ELSE 0 END), 0) AS invalid_dated,
                    COALESCE(SUM(undated), 0) AS undated
                FROM (
                    SELECT CASE WHEN $valid THEN buyer_id END AS buyer,
                        COUNT(DISTINCT CASE WHEN $valid THEN invoice_id END) AS purchases,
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
                ) buyer_counts";
            $statement = $pdo->prepare($sql);
            $start = $from->getTimestamp();
            $statement->execute([$start, $until, $start, $until]);
            $counts = $statement->fetch(PDO::FETCH_ASSOC);
            $statement->closeCursor();
        } catch (PDOException $error) {
            if (in_array((string) $error->getCode(), ['42S02', '42S22'], true)) {
                return null;
            }
            throw $error;
        }

        $groups = [1 => (int) $counts['once_only'], 2 => (int) $counts['twice'], 3 => (int) $counts['three_plus']];
        $buyers = (int) $counts['buyers'];
        return [
            'buyers' => $buyers, 'groups' => $groups, 'repeatBuyers' => $groups[2] + $groups[3], 'until' => $until,
            'invalidDated' => (int) $counts['invalid_dated'], 'undated' => (int) $counts['undated'],
        ];
    }

    /** Match CustomerCohortReport's whole-second epoch and validated legacy wall-clock formats. */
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
