<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;

/** Stores the operator's reconciled close and carries its balances into the next period. */
final class SellerPeriodClose
{
    public static function schema(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_seller_period_close (
            tenant_id BIGINT UNSIGNED NOT NULL,
            until_at BIGINT UNSIGNED NOT NULL,
            closed_at BIGINT UNSIGNED NOT NULL,
            statement_json LONGTEXT NOT NULL,
            report_json LONGTEXT NOT NULL,
            PRIMARY KEY (tenant_id, until_at),
            CONSTRAINT fk_seller_period_close_account FOREIGN KEY (tenant_id) REFERENCES checkout_seller_credit(tenant_id)
        ) ENGINE=InnoDB';
    }

    public static function close(PDO $pdo, int $seller, array $statement, int $now): array
    {
        // Use the same read snapshot for the new and preceding reports, even with READ COMMITTED configured.
        $pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        return Store::tx($pdo, static function (PDO $pdo) use ($seller, $statement, $now): array {
            // Serialize closes even before this seller has its first snapshot.
            $lock = $pdo->prepare('SELECT tenant_id FROM checkout_seller_credit WHERE tenant_id = ? FOR UPDATE');
            $lock->execute([$seller]);
            if ($lock->fetchColumn() === false) {
                throw new SellerCreditConflict('credit_terms_unavailable');
            }

            $report = SellerPeriodJournal::reconcile($pdo, $seller, $statement);
            if ($report['until'] > $now) {
                throw new InvalidArgumentException('journal_period_not_finished');
            }
            if (!$report['reconciled']) {
                return ['status' => 'mismatch', 'report' => $report];
            }

            $existing = self::read($pdo, $seller, $report['until']);
            if ($existing !== null) {
                if ($report !== self::decodeReport($existing)) {
                    throw new SellerCreditConflict('closed_journal_changed');
                }
                return ['status' => 'replayed', 'closedAt' => (int) $existing['closed_at'], 'report' => $report];
            }

            $previous = self::read($pdo, $seller, null);
            if ($previous !== null) {
                $priorReport = self::decodeReport($previous);
                if ($priorReport['until'] !== $report['from']) {
                    throw new SellerCreditConflict('journal_period_not_contiguous');
                }
                if ($priorReport['closingRetailFundsToman'] !== $report['openingRetailFundsToman']
                    || $priorReport['closingWholesaleToman'] !== $report['openingWholesaleToman']) {
                    throw new SellerCreditConflict('journal_opening_mismatch');
                }
                $priorStatement = json_decode($previous['statement_json'], true, 16, JSON_THROW_ON_ERROR);
                if (SellerPeriodJournal::reconcile($pdo, $seller, $priorStatement) !== $priorReport) {
                    throw new SellerCreditConflict('closed_journal_changed');
                }
            }

            // Keep only the approved statement fields and movement references needed for the next check.
            $control = array_intersect_key($statement, array_flip([
                'sellerId', 'unit', 'from', 'until', 'openingRetailFundsToman', 'closingRetailFundsToman',
                'openingWholesaleToman', 'closingWholesaleToman',
            ]));
            $control['movements'] = array_map(static fn (array $movement): array => array_intersect_key($movement, [
                'kind' => true, 'referenceHex' => true, 'amountToman' => true,
            ]), $statement['movements']);
            $pdo->prepare('INSERT INTO checkout_seller_period_close (tenant_id, until_at, closed_at, statement_json, report_json)
                VALUES (?, ?, ?, ?, ?)')->execute([
                $seller, $report['until'], $now, json_encode($control, JSON_THROW_ON_ERROR), json_encode($report, JSON_THROW_ON_ERROR),
            ]);
            return ['status' => 'closed', 'closedAt' => $now, 'report' => $report];
        });
    }

    public static function snapshot(PDO $pdo, int $seller, int $until): ?array
    {
        $snapshot = self::read($pdo, $seller, $until);
        return $snapshot === null ? null : [
            'status' => 'closed', 'closedAt' => (int) $snapshot['closed_at'], 'report' => self::decodeReport($snapshot),
        ];
    }

    private static function read(PDO $pdo, int $seller, ?int $until): ?array
    {
        $query = 'SELECT closed_at, statement_json, report_json FROM checkout_seller_period_close WHERE tenant_id = ?';
        $read = $pdo->prepare($query . ($until === null ? ' ORDER BY until_at DESC LIMIT 1' : ' AND until_at = ?'));
        $read->execute($until === null ? [$seller] : [$seller, $until]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function decodeReport(array $snapshot): array
    {
        return json_decode($snapshot['report_json'], true, 16, JSON_THROW_ON_ERROR);
    }
}
