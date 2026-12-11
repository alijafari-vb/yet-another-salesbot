<?php

declare(strict_types=1);

namespace Faoxima\Orders\Accounting;

use OverflowException;
use PDO;
use PDOException;

final class RecordedWalletEvidence
{
    public const MAX_ROWS = 100000;

    // Labels come from the admitted ledger writers. An arbitrary stored label stays private.
    private const CATEGORIES = [
        'admin_credit', 'admin_debit', 'admin_gift', 'affiliate_commission', 'agent_request',
        'cashback', 'checkout', 'checkout_credit', 'gift_code', 'lottery', 'purchase',
        'referral_gift', 'refund', 'service_action', 'topup_card', 'topup_crypto', 'topup_gateway',
        'transfer_in', 'transfer_out',
    ];

    private const SCHEMA_SQL = <<<'SQL'
        SELECT c.TABLE_NAME, LOWER(c.COLUMN_NAME) AS column_name, c.COLUMN_TYPE, c.IS_NULLABLE
        FROM information_schema.COLUMNS c
        JOIN information_schema.TABLES t USING (TABLE_SCHEMA, TABLE_NAME)
        WHERE c.TABLE_SCHEMA = DATABASE() AND t.TABLE_TYPE = 'BASE TABLE' AND t.ENGINE = 'InnoDB'
          AND ((BINARY c.TABLE_NAME = 'wallet_ledger'
              AND LOWER(c.COLUMN_NAME) IN ('direction', 'amount', 'balance_after', 'category'))
            OR (BINARY c.TABLE_NAME = 'user' AND LOWER(c.COLUMN_NAME) IN ('id', 'balance')))
        SQL;

    public static function inspect(PDO $pdo, int $maxRows = self::MAX_ROWS): array
    {
        $started = false;
        try {
            if ($maxRows < 1 || $maxRows > self::MAX_ROWS) {
                return self::report('unavailable', 'invalid_row_limit');
            }
            if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'mysql'
                || $pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION || $pdo->inTransaction()) {
                return self::report('unavailable', 'unsupported_connection');
            }
            if (!self::hasReadOnlyGrants($pdo)) {
                return self::report('unavailable', 'read_only_account_required');
            }
            $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY');
            $started = true;
            $result = self::hasKnownSchema($pdo)
                ? self::aggregate($pdo, $maxRows)
                : self::report('unavailable', 'unsupported_snapshot_schema');
        } catch (OverflowException) {
            $result = self::report('unavailable', 'aggregation_overflow');
        } catch (PDOException $error) {
            $reason = ($error->errorInfo[0] ?? null) === '22003' ? 'aggregation_overflow' : 'snapshot_read_failed';
            $result = self::report('unavailable', $reason);
        } finally {
            if ($started) {
                try {
                    if (!$pdo->rollBack()) {
                        $result = self::report('unavailable', 'snapshot_cleanup_failed');
                    }
                } catch (PDOException) {
                    $result = self::report('unavailable', 'snapshot_cleanup_failed');
                }
            }
        }

        return $result;
    }

    private static function hasReadOnlyGrants(PDO $pdo): bool
    {
        $select = false;
        $safeGrant = <<<'REGEX'
            ~\AGRANT (USAGE|SELECT) ON (?:\*|`[A-Za-z0-9_]+`)\.(?:\*|`[A-Za-z0-9_]+`) TO (?:`[A-Za-z0-9_%-]*`|'[A-Za-z0-9_%-]*')@(?:`[A-Za-z0-9_.:%/-]+`|'[A-Za-z0-9_.:%/-]+')(?: IDENTIFIED BY PASSWORD '[*A-Fa-f0-9]+')?\z~
            REGEX;
        foreach ($pdo->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN) as $grant) {
            if (preg_match($safeGrant, $grant, $matches) !== 1) {
                return false;
            }
            $select = $select || $matches[1] === 'SELECT';
        }
        return $select;
    }

    private static function hasKnownSchema(PDO $pdo): bool
    {
        $expected = [
            'wallet_ledger.direction' => ["~\\Aenum\\('credit','debit'\\)\\z~", 'NO'],
            'wallet_ledger.amount' => ['~\Abigint(?:\([0-9]+\))?\z~', 'NO'],
            'wallet_ledger.balance_after' => ['~\Abigint(?:\([0-9]+\))?\z~', 'YES'],
            'wallet_ledger.category' => ['~\Avarchar\(50\)\z~', 'NO'],
            'user.id' => ['~\Avarchar\([0-9]+\)\z~', null],
            'user.balance' => ['~\Aint(?:\([0-9]+\))?\z~', null],
        ];
        foreach ($pdo->query(self::SCHEMA_SQL)->fetchAll(PDO::FETCH_NUM) as [$table, $column, $type, $nullable]) {
            $key = $table . '.' . $column;
            if (!isset($expected[$key])) {
                return false;
            }
            [$pattern, $requiredNullability] = $expected[$key];
            if (preg_match($pattern, $type) !== 1 || ($requiredNullability !== null && $requiredNullability !== $nullable)) {
                return false;
            }
            unset($expected[$key]);
        }
        return $expected === [];
    }

    private static function aggregate(PDO $pdo, int $maxRows): array
    {
        $labels = "'" . implode("','", self::CATEGORIES) . "'";
        $sql = <<<SQL
            SELECT bucket, COUNT(*) AS row_count,
                   SUM(CASE WHEN direction = 'credit' AND amount > 0 THEN amount ELSE 0 END) AS credit,
                   SUM(CASE WHEN direction = 'debit' AND amount > 0 THEN amount ELSE 0 END) AS debit,
                   SUM(CASE WHEN amount <= 0 THEN 0 WHEN direction = 'credit' THEN amount
                            WHEN direction = 'debit' THEN -amount ELSE 0 END) AS net,
                   SUM(balance_after IS NULL) AS missing_balance_after,
                   SUM(CASE WHEN balance_after < -2147483648 OR balance_after > 2147483647
                            THEN 1 ELSE 0 END) AS malformed_balance_after,
                   SUM(amount <= 0 OR direction NOT IN ('credit','debit')) AS malformed_movement
            FROM (
                SELECT CASE WHEN BINARY category IN ($labels) THEN category ELSE 'other' END AS bucket,
                       direction, CAST(amount AS DECIMAL(38,0)) AS amount, balance_after
                FROM wallet_ledger
                LIMIT ?
            ) AS bounded
            GROUP BY bucket WITH ROLLUP
            SQL;
        $query = $pdo->prepare($sql);
        $query->bindValue(1, $maxRows + 1, PDO::PARAM_INT);
        $query->execute();

        $summary = [
            'row_count' => 0, 'credit' => '0', 'debit' => '0', 'net' => '0',
            'missing_balance_after' => 0, 'malformed_balance_after' => 0, 'malformed_movement' => 0,
        ];
        $categories = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $count = (int) $row['row_count'];
            if ($count === 0) {
                continue;
            }
            $name = $row['bucket'];
            $metrics = [
                'row_count' => $count,
                'credit' => self::decimal($row['credit']),
                'debit' => self::decimal($row['debit']),
                'net' => self::decimal($row['net']),
                'missing_balance_after' => (int) $row['missing_balance_after'],
                'malformed_balance_after' => (int) $row['malformed_balance_after'],
                'malformed_movement' => (int) $row['malformed_movement'],
            ];
            if ($name === null) {
                $summary = $metrics;
            } elseif ($name === 'other' || in_array($name, self::CATEGORIES, true)) {
                $categories[$name] = ['category' => $name] + $metrics;
            }
        }
        if ($summary['row_count'] > $maxRows) {
            return self::report('unavailable', 'aggregation_limit');
        }
        ksort($categories, SORT_STRING);
        $gaps = $summary['missing_balance_after'] + $summary['malformed_balance_after'] + $summary['malformed_movement'];
        return self::report(
            $gaps === 0 ? 'available' : 'partial',
            $gaps === 0 ? null : 'incomplete_recorded_evidence',
            $summary,
            array_values($categories),
        );
    }

    private static function decimal(mixed $value): string
    {
        if ((!is_string($value) && !is_int($value)) || preg_match('/\A(?:0|-?[1-9][0-9]{0,23})\z/', (string) $value) !== 1) {
            throw new OverflowException('Recorded movement exceeds the exact report representation.');
        }
        return (string) $value;
    }

    public static function report(string $state, ?string $reason, ?array $summary = null, array $categories = []): array
    {
        return [
            'schema_version' => 1,
            'source' => 'recorded_wallet_ledger',
            'unit' => 'legacy_recorded_units',
            'state' => $state,
            'reason' => $reason,
            'summary' => $summary,
            'categories' => $categories,
        ];
    }
}
