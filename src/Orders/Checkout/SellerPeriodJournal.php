<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use InvalidArgumentException;
use PDO;
use PDOStatement;

/** Read-side checkout postings and reconciliation against an independent seller statement. */
final class SellerPeriodJournal
{
    private const ACCOUNTS = [
        'capture' => ['seller_receivable', 'wholesale_sales'],
        // The wholesale control account carries net debt less prepaid, including older postings.
        'deposit' => ['settlement_clearing', 'seller_receivable'],
        'settlement' => ['settlement_clearing', 'seller_receivable'],
        'refund' => ['wholesale_returns', 'seller_receivable'],
        'retail_receipt' => ['retail_funds', 'retail_receipts_clearing'],
        'retail_refund' => ['retail_receipts_clearing', 'retail_funds'],
        'opening_retail' => ['retail_funds', 'retail_opening_balance'],
        'opening_wholesale' => ['seller_receivable', 'wholesale_opening_balance'],
    ];

    private const FUND_MOVEMENTS = ['retail_receipt', 'retail_refund', 'settlement', 'deposit'];

    public static function lines(string $kind, string $amount): array
    {
        [$debit, $credit] = self::ACCOUNTS[$kind];
        if (str_starts_with($amount, '-')) {
            [$debit, $credit] = [$credit, $debit];
            $amount = substr($amount, 1);
        }
        return [
            ['account' => $debit, 'side' => 'debit', 'amountToman' => $amount],
            ['account' => $credit, 'side' => 'credit', 'amountToman' => $amount],
        ];
    }

    public static function reconcile(PDO $pdo, int $seller, array $statement): array
    {
        $expected = self::statementMovements($seller, $statement);
        $rows = self::readPeriod($pdo, $seller, $statement);
        $summary = $rows->fetch(PDO::FETCH_ASSOC);
        $documents = [];
        $openingBalances = [
            'opening_retail' => $statement['openingRetailFundsToman'],
            'opening_wholesale' => (string) $summary['opening_wholesale'],
        ];
        foreach ($openingBalances as $kind => $amount) {
            if ($amount !== '0') {
                $documents[] = [
                    'kind' => $kind, 'referenceHex' => null, 'invoiceId' => null,
                    'recordedAt' => $statement['from'], 'lines' => self::lines($kind, $amount),
                ];
            }
        }

        $observed = [];
        for ($row = $summary; $row !== false && $row['kind'] !== null; $row = $rows->fetch(PDO::FETCH_ASSOC)) {
            $kind = $row['kind'];
            $amount = (string) $row['amount'];
            $reference = $row['reference_hex'];
            $documents[] = [
                'kind' => $kind, 'referenceHex' => $reference, 'invoiceId' => $row['invoice'],
                'recordedAt' => (int) $row['occurred_at'], 'lines' => self::lines($kind, $amount),
            ];
            if (in_array($kind, self::FUND_MOVEMENTS, true)) {
                $observed[$kind . ':' . $reference] = $amount;
            }
        }

        $movementDifferences = self::movementDifferences($expected, $observed);
        $checks = [
            'closingRetailFundsToman' => (string) $summary['retail_difference'],
            'openingWholesaleToman' => (string) $summary['opening_wholesale_difference'],
            'closingWholesaleToman' => (string) $summary['closing_wholesale_difference'],
        ];
        return [
            'sellerId' => $seller,
            'unit' => 'whole_toman',
            'from' => $statement['from'],
            'until' => $statement['until'],
            'openingRetailFundsToman' => $statement['openingRetailFundsToman'],
            'retailReceiptsToman' => (string) $summary['retail_receipts'],
            'retailRefundsToman' => (string) $summary['retail_refunds'],
            'closingRetailFundsToman' => (string) $summary['closing_retail'],
            'openingWholesaleToman' => (string) $summary['opening_wholesale'],
            'wholesaleSettlementsToman' => (string) $summary['wholesale_settlements'],
            'closingWholesaleToman' => (string) $summary['closing_wholesale'],
            'balanceDifferencesToman' => $checks,
            'movementDifferences' => $movementDifferences,
            'reconciled' => $movementDifferences === [] && array_diff($checks, ['0']) === [],
            'documents' => $documents,
        ] + ((string) $summary['wholesale_deposits'] !== '0'
            ? ['wholesaleDepositsToman' => (string) $summary['wholesale_deposits']] : []);
    }

    private static function statementMovements(int $seller, array $statement): array
    {
        if ($seller <= 0 || ($statement['sellerId'] ?? null) !== $seller || ($statement['unit'] ?? null) !== 'whole_toman'
            || !is_int($statement['from'] ?? null) || !is_int($statement['until'] ?? null)
            || $statement['from'] <= 0 || $statement['until'] <= $statement['from']
            || !is_array($statement['movements'] ?? null) || !array_is_list($statement['movements'])) {
            throw new InvalidArgumentException('invalid_journal_statement');
        }
        foreach (['openingRetailFundsToman', 'closingRetailFundsToman', 'openingWholesaleToman', 'closingWholesaleToman'] as $field) {
            if (!is_string($statement[$field] ?? null) || !preg_match('/\A(?:0|-?[1-9][0-9]{0,31})\z/', $statement[$field])) {
                throw new InvalidArgumentException('invalid_journal_balance');
            }
        }
        $movements = [];
        foreach ($statement['movements'] as $movement) {
            if (!is_array($movement) || !in_array($movement['kind'] ?? null, self::FUND_MOVEMENTS, true)
                || !is_string($movement['referenceHex'] ?? null) || !preg_match('/\A(?:[0-9a-f]{2}){1,128}\z/', $movement['referenceHex'])
                || !is_string($movement['amountToman'] ?? null) || !preg_match('/\A[1-9][0-9]{0,19}\z/', $movement['amountToman'])) {
                throw new InvalidArgumentException('invalid_journal_movement');
            }
            $key = $movement['kind'] . ':' . $movement['referenceHex'];
            if (isset($movements[$key])) {
                throw new InvalidArgumentException('duplicate_journal_movement');
            }
            $movements[$key] = $movement['amountToman'];
        }
        return $movements;
    }

    private static function movementDifferences(array $expected, array $observed): array
    {
        $differences = [];
        foreach (array_keys($expected + $observed) as $key) {
            $statementAmount = $expected[$key] ?? null;
            $recordedAmount = $observed[$key] ?? null;
            if ($statementAmount !== $recordedAmount) {
                [$kind, $reference] = explode(':', $key, 2);
                $differences[] = [
                    'kind' => $kind, 'referenceHex' => $reference,
                    'statementAmountToman' => $statementAmount, 'recordedAmountToman' => $recordedAmount,
                ];
            }
        }
        return $differences;
    }

    private static function readPeriod(PDO $pdo, int $seller, array $statement): PDOStatement
    {
        // One consistent read supplies both balances and the period's source documents.
        $read = $pdo->prepare("WITH scope AS (
                SELECT CAST(? AS UNSIGNED) AS seller, CAST(? AS UNSIGNED) AS from_at, CAST(? AS UNSIGNED) AS until_at,
                    CAST(? AS DECIMAL(32,0)) AS opening_retail, CAST(? AS DECIMAL(32,0)) AS closing_retail_control,
                    CAST(? AS DECIMAL(32,0)) AS opening_wholesale_control, CAST(? AS DECIMAL(32,0)) AS closing_wholesale_control
            ), movements AS (
                SELECT 'retail_receipt' AS kind, LOWER(HEX(p.payment_id)) AS reference_hex,
                    LOWER(HEX(p.invoice_id)) AS invoice, p.received_at AS occurred_at, p.amount_toman AS amount
                FROM checkout_seller_payment p JOIN scope s ON p.tenant_id = s.seller
                WHERE p.received_at >= s.from_at AND p.received_at < s.until_at
                UNION ALL
                SELECT 'retail_refund', LOWER(HEX(r.receipt_reference)), LOWER(HEX(r.invoice_id)), r.recorded_at, r.amount_toman
                FROM checkout_seller_refund r JOIN scope s ON r.tenant_id = s.seller
                WHERE r.recorded_at >= s.from_at AND r.recorded_at < s.until_at
                UNION ALL
                SELECT 'refund', LOWER(HEX(r.receipt_reference)), LOWER(HEX(r.invoice_id)), r.recorded_at, r.wholesale_toman
                FROM checkout_seller_refund r JOIN scope s ON r.tenant_id = s.seller
                WHERE r.wholesale_toman > 0 AND r.recorded_at < s.until_at
                UNION ALL
                SELECT 'capture', LOWER(HEX(h.invoice_id)), LOWER(HEX(h.invoice_id)), h.updated_at, h.amount_toman
                FROM checkout_seller_credit_hold h JOIN scope s ON h.tenant_id = s.seller
                WHERE h.state = 'captured' AND h.updated_at < s.until_at
                UNION ALL
                SELECT 'settlement', LOWER(HEX(t.receipt_reference)), NULL, t.recorded_at, t.amount_toman
                FROM checkout_seller_credit_settlement t JOIN scope s ON t.tenant_id = s.seller
                WHERE t.recorded_at < s.until_at
                UNION ALL
                SELECT 'deposit', LOWER(HEX(d.receipt_reference)), NULL, d.recorded_at, d.amount_toman
                FROM checkout_seller_credit_deposit d JOIN scope s ON d.tenant_id = s.seller
                WHERE d.recorded_at < s.until_at
            ), totals AS (
                SELECT COALESCE(SUM(CASE WHEN kind = 'retail_receipt' THEN amount ELSE 0 END), 0) AS retail_receipts,
                    COALESCE(SUM(CASE WHEN kind = 'retail_refund' THEN amount ELSE 0 END), 0) AS retail_refunds,
                    COALESCE(SUM(CASE WHEN kind = 'settlement' AND occurred_at >= from_at THEN amount ELSE 0 END), 0) AS wholesale_settlements,
                    COALESCE(SUM(CASE WHEN kind = 'deposit' AND occurred_at >= from_at THEN amount ELSE 0 END), 0) AS wholesale_deposits,
                    COALESCE(SUM(CASE WHEN kind = 'capture' AND occurred_at < from_at THEN CAST(amount AS DECIMAL(32,0))
                        WHEN kind IN ('settlement','refund','deposit') AND occurred_at < from_at THEN -CAST(amount AS DECIMAL(32,0)) ELSE 0 END), 0) AS opening_wholesale,
                    COALESCE(SUM(CASE WHEN kind = 'capture' THEN CAST(amount AS DECIMAL(32,0))
                        WHEN kind IN ('settlement','refund','deposit') THEN -CAST(amount AS DECIMAL(32,0)) ELSE 0 END), 0) AS closing_wholesale
                FROM movements CROSS JOIN scope
            )
            SELECT totals.*, s.opening_retail + totals.retail_receipts - totals.retail_refunds AS closing_retail,
                s.opening_retail + totals.retail_receipts - totals.retail_refunds - s.closing_retail_control AS retail_difference,
                totals.opening_wholesale - s.opening_wholesale_control AS opening_wholesale_difference,
                totals.closing_wholesale - s.closing_wholesale_control AS closing_wholesale_difference,
                m.kind, m.reference_hex, m.invoice, m.occurred_at, m.amount
            FROM totals CROSS JOIN scope s LEFT JOIN movements m ON m.occurred_at >= s.from_at
            ORDER BY m.occurred_at, m.kind, m.reference_hex");
        $read->execute([
            $seller, $statement['from'], $statement['until'], $statement['openingRetailFundsToman'],
            $statement['closingRetailFundsToman'], $statement['openingWholesaleToman'], $statement['closingWholesaleToman'],
        ]);
        return $read;
    }
}
