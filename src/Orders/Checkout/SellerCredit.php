<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use LogicException;
use PDO;

/** Wholesale receivables for a checkout seller, independent of the customer wallet. */
final class SellerCredit
{
    private const JOURNAL_ACCOUNTS = [
        'capture' => ['seller_receivable', 'wholesale_sales'],
        'settlement' => ['settlement_clearing', 'seller_receivable'],
        'refund' => ['wholesale_returns', 'seller_receivable'],
    ];

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_seller_credit (
                tenant_id BIGINT UNSIGNED PRIMARY KEY,
                limit_toman BIGINT UNSIGNED NOT NULL,
                reserved_toman BIGINT UNSIGNED NOT NULL DEFAULT 0,
                outstanding_toman BIGINT UNSIGNED NOT NULL DEFAULT 0,
                suspended TINYINT(1) UNSIGNED NOT NULL DEFAULT 0,
                prepaid_toman DECIMAL(32,0) UNSIGNED NOT NULL DEFAULT 0
            ) ENGINE=InnoDB',
            "CREATE TABLE IF NOT EXISTS checkout_seller_credit_hold (
                invoice_id BINARY(16) PRIMARY KEY,
                tenant_id BIGINT UNSIGNED NOT NULL,
                amount_toman BIGINT UNSIGNED NOT NULL,
                state ENUM('reserved','captured','released') NOT NULL,
                updated_at BIGINT UNSIGNED NOT NULL,
                KEY idx_seller_credit_hold_scope (tenant_id, state),
                CONSTRAINT fk_seller_credit_hold_account FOREIGN KEY (tenant_id) REFERENCES checkout_seller_credit(tenant_id),
                CONSTRAINT fk_seller_credit_hold_invoice FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
            ) ENGINE=InnoDB",
            'CREATE TABLE IF NOT EXISTS checkout_seller_credit_settlement (
                tenant_id BIGINT UNSIGNED NOT NULL,
                receipt_reference VARBINARY(128) NOT NULL,
                amount_toman BIGINT UNSIGNED NOT NULL,
                recorded_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id, receipt_reference),
                CONSTRAINT fk_seller_credit_settlement_account FOREIGN KEY (tenant_id) REFERENCES checkout_seller_credit(tenant_id)
            ) ENGINE=InnoDB',
        ];
    }

    public static function configure(PDO $pdo, int $seller, int $limit, bool $suspended): void
    {
        if ($seller <= 0 || $limit < 0) {
            throw new InvalidArgumentException('A registered seller and a nonnegative toman limit are required');
        }
        Store::tx($pdo, static function (PDO $pdo) use ($seller, $limit, $suspended): void {
            $pdo->prepare('INSERT INTO checkout_seller_credit (tenant_id, limit_toman, suspended)
                VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE tenant_id = tenant_id')->execute([$seller, $limit, (int) $suspended]);
            $account = self::lockAccount($pdo, $seller);
            if ($limit - (int) $account['reserved_toman'] < (int) $account['outstanding_toman']) {
                throw new SellerCreditConflict('credit_limit');
            }
            $pdo->prepare('UPDATE checkout_seller_credit SET limit_toman = ?, suspended = ? WHERE tenant_id = ?')
                ->execute([$limit, (int) $suspended, $seller]);
        });
    }

    public static function settle(PDO $pdo, int $seller, string $reference, int $amount, int $now): string
    {
        if ($seller <= 0 || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $reference) || $amount <= 0 || $now <= 0) {
            throw new InvalidArgumentException('A seller, opaque receipt reference and positive toman amount are required');
        }
        return Store::tx($pdo, static function (PDO $pdo) use ($seller, $reference, $amount, $now): string {
            $account = self::lockAccount($pdo, $seller);
            if ($account === null) {
                throw new SellerCreditConflict('credit_terms_unavailable');
            }
            $receipt = $pdo->prepare('SELECT amount_toman FROM checkout_seller_credit_settlement WHERE tenant_id = ? AND receipt_reference = ?');
            $receipt->execute([$seller, $reference]);
            $previous = $receipt->fetchColumn();
            if ($previous !== false) {
                if ((int) $previous !== $amount) {
                    throw new SellerCreditConflict('settlement_reference_conflict');
                }
                return 'replayed';
            }
            if ($amount > (int) $account['outstanding_toman']) {
                throw new SellerCreditConflict('settlement_exceeds_debt');
            }
            $pdo->prepare('INSERT INTO checkout_seller_credit_settlement (tenant_id, receipt_reference, amount_toman, recorded_at)
                VALUES (?, ?, ?, ?)')->execute([$seller, $reference, $amount, $now]);
            $pdo->prepare('UPDATE checkout_seller_credit SET outstanding_toman = outstanding_toman - ? WHERE tenant_id = ?')
                ->execute([$amount, $seller]);
            return 'recorded';
        });
    }

    public static function statement(PDO $pdo, int $seller): ?array
    {
        $row = self::statementRow($pdo, $seller);
        if ($row === null) {
            return null;
        }
        return [
            'limitToman' => (int) $row['limit_toman'],
            'reservedToman' => (int) $row['reserved_toman'],
            'outstandingToman' => (int) $row['outstanding_toman'],
            'availableToman' => self::available($row),
            'capturedToman' => self::statementAmount($row['captured']),
            'settledToman' => self::statementAmount($row['settled']),
            'refundedWholesaleToman' => self::statementAmount($row['reversed']),
            'prepaidToman' => self::statementAmount($row['prepaid_toman']),
            'suspended' => (bool) $row['suspended'],
            'reconciled' => self::reconciled($row),
        ];
    }

    public static function journal(PDO $pdo, int $seller): ?array
    {
        $row = self::statementRow($pdo, $seller);
        if ($row === null) {
            return null;
        }
        return [
            'unit' => 'whole_toman',
            'postingsByKind' => [
                'capture' => self::journalLines('capture', (string) $row['captured']),
                'settlement' => self::journalLines('settlement', (string) $row['settled']),
                'refund' => self::journalLines('refund', (string) $row['reversed']),
            ],
            'totalDebitToman' => (string) $row['turnover'],
            'totalCreditToman' => (string) $row['turnover'],
            'journalReceivableToman' => (string) $row['journal_receivable'],
            'recordedOutstandingToman' => (string) $row['outstanding_toman'],
            'recordedPrepaidToman' => (string) $row['prepaid_toman'],
            'receivableDifferenceToman' => (string) $row['receivable_difference'],
            'reservedToman' => (string) $row['reserved_toman'],
            'heldToman' => (string) $row['held'],
            'reserveDifferenceToman' => (string) $row['reserve_difference'],
            'reconciled' => self::reconciled($row),
        ];
    }

    public static function journalDocument(PDO $pdo, int $seller, string $kind, string $reference): ?array
    {
        $sql = match ($kind) {
            'capture' => "SELECT LOWER(HEX(invoice_id)) AS invoice, amount_toman, updated_at AS recorded_at
                FROM checkout_seller_credit_hold WHERE tenant_id = ? AND invoice_id = UNHEX(?) AND state = 'captured'",
            'settlement' => 'SELECT NULL AS invoice, amount_toman, recorded_at
                FROM checkout_seller_credit_settlement WHERE tenant_id = ? AND receipt_reference = ?',
            'refund' => 'SELECT LOWER(HEX(invoice_id)) AS invoice, wholesale_toman AS amount_toman, recorded_at
                FROM checkout_seller_refund WHERE tenant_id = ? AND receipt_reference = ? AND wholesale_toman > 0',
            default => throw new InvalidArgumentException('Unknown journal document type'),
        };
        $read = $pdo->prepare($sql);
        $read->execute([$seller, $reference]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            return null;
        }
        return [
            'unit' => 'whole_toman',
            'kind' => $kind,
            'reference' => $reference,
            'invoiceId' => $row['invoice'],
            'recordedAt' => (int) $row['recorded_at'],
            'lines' => self::journalLines($kind, (string) $row['amount_toman']),
        ];
    }

    private static function journalLines(string $kind, string $amount): array
    {
        [$debit, $credit] = self::JOURNAL_ACCOUNTS[$kind];
        return [
            ['account' => $debit, 'side' => 'debit', 'amountToman' => $amount],
            ['account' => $credit, 'side' => 'credit', 'amountToman' => $amount],
        ];
    }

    private static function statementRow(PDO $pdo, int $seller): ?array
    {
        $read = $pdo->prepare("SELECT balances.*,
            balances.journal_receivable - balances.recorded_receivable AS receivable_difference,
            balances.held - CAST(balances.reserved_toman AS DECIMAL(32,0)) AS reserve_difference
            FROM (
                SELECT credit.*,
                    credit.captured + credit.settled + credit.reversed AS turnover,
                    credit.captured - credit.settled - credit.reversed AS journal_receivable,
                    CAST(credit.outstanding_toman AS DECIMAL(32,0)) - CAST(credit.prepaid_toman AS DECIMAL(32,0)) AS recorded_receivable
                FROM (
                    SELECT a.*,
                        COALESCE((SELECT SUM(h.amount_toman) FROM checkout_seller_credit_hold AS h
                            WHERE h.tenant_id = a.tenant_id AND h.state = 'reserved'), 0) AS held,
                        COALESCE((SELECT SUM(h.amount_toman) FROM checkout_seller_credit_hold AS h
                            WHERE h.tenant_id = a.tenant_id AND h.state = 'captured'), 0) AS captured,
                        COALESCE((SELECT SUM(s.amount_toman) FROM checkout_seller_credit_settlement AS s
                            WHERE s.tenant_id = a.tenant_id), 0) AS settled,
                        COALESCE((SELECT SUM(r.wholesale_toman) FROM checkout_seller_refund AS r
                            WHERE r.tenant_id = a.tenant_id), 0) AS reversed
                    FROM checkout_seller_credit AS a WHERE a.tenant_id = ?
                ) AS credit
            ) AS balances");
        $read->execute([$seller]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function reconciled(array $row): bool
    {
        return (string) $row['receivable_difference'] === '0' && (string) $row['reserve_difference'] === '0';
    }

    private static function statementAmount(string|int $value): string|int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        return $integer === false ? $value : $integer;
    }

    /** Called after locking the original sale, in the transaction recording the refund. */
    public static function reverseCapture(PDO $pdo, int $seller, string $invoiceId, int $wholesale, int $reversal): void
    {
        $hold = $pdo->prepare("SELECT amount_toman FROM checkout_seller_credit_hold
            WHERE invoice_id = UNHEX(?) AND tenant_id = ? AND state = 'captured' FOR UPDATE");
        $hold->execute([$invoiceId, $seller]);
        $account = self::lockAccount($pdo, $seller);
        if ((int) $hold->fetchColumn() !== $wholesale || $account === null || $reversal < 0 || $reversal > $wholesale) {
            throw new LogicException('A seller refund must reconcile with the captured wholesale charge');
        }
        $debtReversal = min($reversal, (int) $account['outstanding_toman']);
        $pdo->prepare('UPDATE checkout_seller_credit SET outstanding_toman = outstanding_toman - ?,
            prepaid_toman = prepaid_toman + ? WHERE tenant_id = ?')
            ->execute([$debtReversal, $reversal - $debtReversal, $seller]);
    }

    /** Called with an exclusive lock on the quote while issuing its invoice. */
    public static function reserve(PDO $pdo, int $seller, string $invoiceId, ?int $cost, int $now): void
    {
        $account = self::lockAccount($pdo, $seller);
        if ($account === null && $cost === null) {
            return;
        }
        if ($account !== null && (bool) $account['suspended']) {
            throw new SellerCreditConflict('seller_suspended');
        }
        if ($account === null || $cost === null || $cost <= 0) {
            throw new SellerCreditConflict('credit_terms_unavailable');
        }
        if ($cost > self::available($account)) {
            throw new SellerCreditConflict('credit_limit');
        }
        $pdo->prepare("INSERT INTO checkout_seller_credit_hold (invoice_id, tenant_id, amount_toman, state, updated_at)
            VALUES (UNHEX(?), ?, ?, 'reserved', ?)")->execute([$invoiceId, $seller, $cost, $now]);
        $pdo->prepare('UPDATE checkout_seller_credit SET reserved_toman = reserved_toman + ? WHERE tenant_id = ?')
            ->execute([$cost, $seller]);
    }

    public static function capture(PDO $pdo, int $seller, string $invoiceId, int $now): void
    {
        self::moveHold($pdo, $seller, $invoiceId, true, $now);
    }

    /** The quote expiry owns the draft lock, which also serializes verified payment. */
    public static function releaseUnpaid(PDO $pdo, int $seller, int $draftId, int $now): void
    {
        $read = $pdo->prepare("SELECT LOWER(HEX(i.id)) FROM checkout_seller_invoice AS i
            JOIN checkout_seller_delivery AS j ON j.invoice_id = i.id
            WHERE i.draft_id = ? AND j.state = 'awaiting_payment'");
        $read->execute([$draftId]);
        $invoiceId = $read->fetchColumn();
        if ($invoiceId !== false) {
            self::moveHold($pdo, $seller, $invoiceId, false, $now);
        }
    }

    private static function moveHold(PDO $pdo, int $seller, string $invoiceId, bool $captured, int $now): void
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('A credit hold transition requires a transaction');
        }
        $hold = $pdo->prepare("SELECT amount_toman FROM checkout_seller_credit_hold
            WHERE invoice_id = UNHEX(?) AND tenant_id = ? AND state = 'reserved' FOR UPDATE");
        $hold->execute([$invoiceId, $seller]);
        $amount = $hold->fetchColumn();
        if ($amount === false) {
            throw new LogicException('A financed invoice has no active seller credit hold');
        }
        $account = self::lockAccount($pdo, $seller);
        if ($account === null || (int) $account['reserved_toman'] < (int) $amount) {
            throw new LogicException('Seller credit hold does not reconcile with the account');
        }
        $pdo->prepare('UPDATE checkout_seller_credit_hold SET state = ?, updated_at = ? WHERE invoice_id = UNHEX(?) AND tenant_id = ?')
            ->execute([$captured ? 'captured' : 'released', $now, $invoiceId, $seller]);
        $applied = $captured ? min((int) $account['prepaid_toman'], (int) $amount) : 0;
        $pdo->prepare('UPDATE checkout_seller_credit SET reserved_toman = reserved_toman - ?,
            outstanding_toman = outstanding_toman + ?, prepaid_toman = prepaid_toman - ? WHERE tenant_id = ?')
            ->execute([$amount, $captured ? (int) $amount - $applied : 0, $applied, $seller]);
    }

    private static function lockAccount(PDO $pdo, int $seller): ?array
    {
        if (!$pdo->inTransaction()) {
            throw new LogicException('A seller credit account lock requires a transaction');
        }
        $read = $pdo->prepare('SELECT limit_toman, reserved_toman, outstanding_toman, suspended, prepaid_toman
            FROM checkout_seller_credit WHERE tenant_id = ? FOR UPDATE');
        $read->execute([$seller]);
        return $read->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    private static function available(array $account): int
    {
        return (int) $account['limit_toman'] - (int) $account['reserved_toman'] - (int) $account['outstanding_toman'];
    }
}
