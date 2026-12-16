<?php

declare(strict_types=1);

namespace Yasb\RecoverySpike;

use DomainException;
use PDO;
use PDOException;
use Throwable;

final class ReceiptLedger
{
    public function __construct(private readonly PDO $database)
    {
    }

    /** @return array{recorded: bool, balance: int} */
    public function receive(int $tenant, int $order, string $key, int $amount): array
    {
        if ($amount <= 0) {
            throw new DomainException('invalid_amount');
        }

        return $this->post($tenant, $order, $key, $amount, null);
    }

    /** @return array{recorded: bool, balance: int} */
    public function reverse(int $tenant, int $order, string $key, string $receiptKey): array
    {
        return $this->post($tenant, $order, $key, null, $receiptKey);
    }

    private function post(int $tenant, int $order, string $key, ?int $amount, ?string $reverses): array
    {
        if ($key === '' || strlen($key) > 96) {
            throw new DomainException('invalid_key');
        }

        $this->database->beginTransaction();
        try {
            // All event writers serialize on the same tenant-scoped order row.
            $billed = $this->query(
                'SELECT billed FROM manual_orders WHERE tenant_id = ? AND id = ? FOR UPDATE',
                [$tenant, $order],
            )->fetchColumn();
            if ($billed === false) {
                throw new DomainException('order_unavailable');
            }

            $balance = (int) $billed - (int) $this->query(
                'SELECT COALESCE(SUM(IF(reverses IS NULL, amount, -amount)), 0)
                   FROM receipt_events WHERE tenant_id = ? AND order_id = ?',
                [$tenant, $order],
            )->fetchColumn();

            $existing = $this->event($tenant, $key);
            if ($existing !== false) {
                if ((int) $existing['order_id'] !== $order || $existing['reverses'] !== $reverses
                    || ($reverses === null && (int) $existing['amount'] !== $amount)) {
                    throw new DomainException('idempotency_conflict');
                }
                $this->database->commit();
                return ['recorded' => false, 'balance' => $balance];
            }

            if ($reverses !== null) {
                $receipt = $this->event($tenant, $reverses);
                if ($receipt === false || $receipt['reverses'] !== null || (int) $receipt['order_id'] !== $order) {
                    throw new DomainException('receipt_unavailable');
                }
                $amount = (int) $receipt['amount'];
                $balance += $amount;
            } else {
                if ($amount > $balance) {
                    throw new DomainException('amount_exceeds_balance');
                }
                $balance -= $amount;
            }

            $this->query(
                'INSERT INTO receipt_events (tenant_id, order_id, command_key, amount, reverses) VALUES (?, ?, ?, ?, ?)',
                [$tenant, $order, $key, $amount, $reverses],
            );
            $this->database->commit();
            return ['recorded' => true, 'balance' => $balance];
        } catch (Throwable $error) {
            if ($this->database->inTransaction()) {
                $this->database->rollBack();
            }
            if ($error instanceof PDOException && (int) ($error->errorInfo[1] ?? 0) === 1062) {
                throw new DomainException($reverses === null ? 'idempotency_conflict' : 'reversal_conflict', previous: $error);
            }
            throw $error;
        }
    }

    private function event(int $tenant, string $key): array|false
    {
        return $this->query(
            'SELECT order_id, amount, reverses FROM receipt_events WHERE tenant_id = ? AND command_key = ?',
            [$tenant, $key],
        )->fetch(PDO::FETCH_ASSOC);
    }

    private function query(string $sql, array $parameters): \PDOStatement
    {
        $statement = $this->database->prepare($sql);
        $statement->execute($parameters);
        return $statement;
    }
}
