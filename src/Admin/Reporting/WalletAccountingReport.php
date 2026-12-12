<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use DateTimeImmutable;
use Faoxima\Orders\Accounting\RecordedWalletEvidence;
use InvalidArgumentException;
use OverflowException;
use PDO;
use PDOException;

final class WalletAccountingReport
{
    private const QUERY_SECONDS = 1;

    // CORE-034's private allowlist. The native parity fixture checks every category against the CLI.
    private const LABELS = [
        'admin_credit' => 'افزایش توسط مدیر', 'admin_debit' => 'کاهش توسط مدیر', 'admin_gift' => 'هدیهٔ مدیر',
        'affiliate_commission' => 'پورسانت معرفی', 'agent_request' => 'درخواست نمایندگی',
        'cashback' => 'بازگشت وجه خرید', 'checkout' => 'کسر بابت سفارش', 'checkout_credit' => 'واریز مرتبط با سفارش',
        'gift_code' => 'کد هدیه', 'lottery' => 'جایزهٔ قرعه‌کشی', 'purchase' => 'خرید', 'referral_gift' => 'هدیهٔ معرفی',
        'refund' => 'عودت وجه', 'service_action' => 'عملیات سرویس', 'topup_card' => 'شارژ کارت‌به‌کارت',
        'topup_crypto' => 'شارژ رمزارزی', 'topup_gateway' => 'شارژ درگاه', 'transfer_in' => 'انتقال ورودی',
        'transfer_out' => 'انتقال خروجی', 'other' => 'سایر دسته‌ها',
    ];

    private const SCHEMA_SQL = <<<'SQL'
        SELECT c.TABLE_NAME, LOWER(c.COLUMN_NAME), c.COLUMN_TYPE, c.IS_NULLABLE, @@session.time_zone
        FROM information_schema.COLUMNS c
        JOIN information_schema.TABLES t USING (TABLE_SCHEMA, TABLE_NAME)
        WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND t.ENGINE = 'InnoDB'
          AND ((BINARY c.TABLE_NAME = 'wallet_ledger'
              AND LOWER(c.COLUMN_NAME) IN ('direction', 'amount', 'balance_after', 'category', 'created_at'))
            OR (BINARY c.TABLE_NAME = 'user' AND LOWER(c.COLUMN_NAME) IN ('id', 'balance')))
        SQL;

    public static function categoryLabel(string $key): string
    {
        return self::LABELS[$key] ?? self::LABELS['other'];
    }

    /** The caller authorizes the administrator. This runs only metadata and aggregate SELECTs. */
    public static function load(
        PDO $pdo,
        DateTimeImmutable $from,
        DateTimeImmutable $to,
        ?int $observedUntil = null,
        int $maxRows = RecordedWalletEvidence::MAX_ROWS,
    ): array {
        if ($from > $to || $from->diff($to)->days > 365 || $maxRows < 1 || $maxRows > RecordedWalletEvidence::MAX_ROWS) {
            throw new InvalidArgumentException('یک بازهٔ معتبر حداکثر ۳۶۶ روز انتخاب کنید.');
        }
        $start = $from->getTimestamp();
        $until = min($observedUntil ?? time(), $to->modify('+1 day')->getTimestamp());
        $report = ['until' => $until];

        try {
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
                || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
                return $report + RecordedWalletEvidence::report('unavailable', 'unsupported_connection');
            }
            $zone = self::knownSchemaZone($pdo);
            if ($zone === null) {
                return $report + RecordedWalletEvidence::report('unavailable', 'unsupported_snapshot_schema');
            }

            $summary = [
                'row_count' => 0, 'credit' => '0', 'debit' => '0', 'net' => '0',
                'missing_balance_after' => 0, 'malformed_balance_after' => 0, 'malformed_movement' => 0,
            ];
            $categories = [];
            if ($until > $start) {
                // CORE-034's canonical TIMESTAMP is an instant. A fixed session offset permits a direct
                // range scan without ambiguous local times. Other sessions use the exact legacy epoch expression.
                $useNativeRange = preg_match('/\A[+-][0-9]{2}:[0-9]{2}\z/', $zone) === 1
                    && $start >= 946684800 && $until <= 2147483647;
                $statement = $pdo->prepare(self::aggregateSql($pdo, $useNativeRange));
                $statement->bindValue(1, $start, PDO::PARAM_INT);
                $statement->bindValue(2, $until, PDO::PARAM_INT);
                $statement->bindValue(3, $maxRows + 1, PDO::PARAM_INT);
                $statement->execute();
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
                $statement->closeCursor();

                foreach ($rows as $row) {
                    $count = (int) $row['row_count'];
                    if ($count === 0) {
                        continue;
                    }
                    $category = $row['bucket'];
                    $metrics = [
                        'row_count' => $count, 'credit' => self::decimal($row['credit']),
                        'debit' => self::decimal($row['debit']), 'net' => self::decimal($row['net']),
                        'missing_balance_after' => (int) $row['missing_balance_after'],
                        'malformed_balance_after' => (int) $row['malformed_balance_after'],
                        'malformed_movement' => (int) $row['malformed_movement'],
                    ];
                    if ($category === null) {
                        $summary = $metrics;
                    } elseif (isset(self::LABELS[$category])) {
                        $categories[$category] = ['category' => $category] + $metrics;
                    }
                }
            }

            if ($summary['row_count'] > $maxRows) {
                return $report + RecordedWalletEvidence::report('unavailable', 'aggregation_limit');
            }
            ksort($categories, SORT_STRING);
            $gaps = $summary['missing_balance_after'] + $summary['malformed_balance_after'] + $summary['malformed_movement'];
            return $report + RecordedWalletEvidence::report(
                $gaps === 0 ? 'available' : 'partial',
                $gaps === 0 ? null : 'incomplete_recorded_evidence',
                $summary,
                array_values($categories),
            );
        } catch (OverflowException) {
            return $report + RecordedWalletEvidence::report('unavailable', 'aggregation_overflow');
        } catch (PDOException $error) {
            $reason = match ((int) ($error->errorInfo[1] ?? 0)) {
                1969, 3024 => 'query_budget',
                default => ($error->errorInfo[0] ?? null) === '22003' ? 'aggregation_overflow' : 'snapshot_read_failed',
            };
            return $report + RecordedWalletEvidence::report('unavailable', $reason);
        }
    }

    private static function knownSchemaZone(PDO $pdo): ?string
    {
        $columns = [
            'wallet_ledger.direction' => ["~\\Aenum\\('credit','debit'\\)\\z~", 'NO'],
            'wallet_ledger.amount' => ['~\Abigint(?:\([0-9]+\))?\z~', 'NO'],
            'wallet_ledger.balance_after' => ['~\Abigint(?:\([0-9]+\))?\z~', 'YES'],
            'wallet_ledger.category' => ['~\Avarchar\(50\)\z~', 'NO'],
            'wallet_ledger.created_at' => ['~\Atimestamp(?:\([0-6]\))?\z~', 'NO'],
            'user.id' => ['~\Avarchar\([0-9]+\)\z~', null],
            'user.balance' => ['~\Aint(?:\([0-9]+\))?\z~', null],
        ];
        $zone = null;
        $query = $pdo->query(self::SCHEMA_SQL);
        $rows = $query->fetchAll(PDO::FETCH_NUM);
        $query->closeCursor();
        foreach ($rows as [$table, $column, $type, $nullable, $zone]) {
            $key = $table . '.' . $column;
            if (!isset($columns[$key])) {
                return null;
            }
            [$pattern, $requiredNullability] = $columns[$key];
            if (preg_match($pattern, $type) !== 1 || ($requiredNullability !== null && $requiredNullability !== $nullable)) {
                return null;
            }
            unset($columns[$key]);
        }
        return $columns === [] ? $zone : null;
    }

    private static function aggregateSql(PDO $pdo, bool $useNativeRange): string
    {
        $labels = "'" . implode("','", array_keys(self::LABELS)) . "'";
        $where = $useNativeRange
            ? 'created_at >= FROM_UNIXTIME(?) AND created_at < FROM_UNIXTIME(?)'
            : 'UNIX_TIMESTAMP(created_at) >= CAST(? AS SIGNED) AND UNIX_TIMESTAMP(created_at) < CAST(? AS SIGNED)';
        // The admitted schema has no date-leading index. Limit qualifying rows and cap scan time, including sparse periods.
        $maria = stripos((string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), 'mariadb') !== false;
        $seconds = self::QUERY_SECONDS;
        $milliseconds = $seconds * 1000;
        $prefix = $maria ? "SET STATEMENT max_statement_time=$seconds FOR SELECT" : "SELECT /*+ MAX_EXECUTION_TIME($milliseconds) */";
        return <<<SQL
            $prefix bucket, COUNT(*) AS row_count,
                   SUM(CASE WHEN direction = 'credit' AND amount > 0 THEN amount ELSE 0 END) AS credit,
                   SUM(CASE WHEN direction = 'debit' AND amount > 0 THEN amount ELSE 0 END) AS debit,
                   SUM(CASE WHEN amount <= 0 THEN 0 WHEN direction = 'credit' THEN amount
                            WHEN direction = 'debit' THEN -amount ELSE 0 END) AS net,
                   SUM(balance_after IS NULL) AS missing_balance_after,
                   SUM(CASE WHEN balance_after < -2147483648 OR balance_after > 2147483647
                            THEN 1 ELSE 0 END) AS malformed_balance_after,
                   SUM(amount <= 0 OR direction NOT IN ('credit','debit')) AS malformed_movement
            FROM (
                SELECT CASE WHEN BINARY category IN ($labels) THEN BINARY category ELSE 'other' END AS bucket,
                       direction, CAST(amount AS DECIMAL(38,0)) AS amount, balance_after
                FROM wallet_ledger
                WHERE $where
                LIMIT ?
            ) AS bounded
            GROUP BY bucket WITH ROLLUP
            SQL;
    }

    private static function decimal(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value)) || preg_match('/\A(?:0|-?[1-9][0-9]{0,23})\z/', (string) $value) !== 1) {
            throw new OverflowException('Recorded movement exceeds the exact report representation.');
        }
        return (string) $value;
    }
}
