<?php

declare(strict_types=1);

namespace Yasb\RecoverySpike;

use DomainException;
use Faoxima\Admin\Security\WebAccess;
use PDO;
use PDOException;
use Throwable;

final class ReceiptLedger
{
    public function __construct(private readonly PDO $database)
    {
    }

    /** @return array{recorded: bool, balance: int} */
    public function receive(int $tenant, string $order, string $key, int $amount, array $operator, string $method, string $reason): array
    {
        if ($amount <= 0) {
            throw new DomainException('invalid_amount');
        }

        if (!in_array($method, ['bank_transfer', 'cash', 'card'], true)) {
            throw new DomainException('invalid_method');
        }

        return $this->post($tenant, $order, $key, $amount, null, $operator, $method, $reason);
    }

    /** @return array{recorded: bool, balance: int} */
    public function reverse(int $tenant, string $order, string $key, string $receiptKey, array $operator, string $reason): array
    {
        return $this->post($tenant, $order, $key, null, $receiptKey, $operator, null, $reason);
    }

    private function post(
        int $tenant, string $order, string $key, ?int $amount, ?string $reverses, array $operator, ?string $method, string $reason,
    ): array
    {
        $actorId = (string) ($operator['id_admin'] ?? '');
        if (!WebAccess::allowsRole($operator, ['administrator']) || !preg_match('/\A[0-9]{1,32}\z/', $actorId)) {
            throw new DomainException('receipt_operator_required');
        }
        $reason = trim($reason);
        if ($reason === '' || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason, 'UTF-8') > 250 || str_contains($reason, '://')) {
            throw new DomainException('invalid_reason');
        }
        if (!preg_match('/\A[a-zA-Z0-9_-]{1,96}\z/', $key)) {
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
                if ($existing['order_id'] !== $order || $existing['reverses'] !== $reverses
                    || $existing['actor_id'] !== $actorId || $existing['reason'] !== $reason
                    || ($reverses === null && ((int) $existing['amount'] !== $amount || $existing['method'] !== $method))) {
                    throw new DomainException('idempotency_conflict');
                }
                $this->database->commit();
                return ['recorded' => false, 'balance' => $balance];
            }

            if ($reverses !== null) {
                $receipt = $this->event($tenant, $reverses);
                if ($receipt === false || $receipt['reverses'] !== null || $receipt['order_id'] !== $order) {
                    throw new DomainException('receipt_unavailable');
                }
                $amount = (int) $receipt['amount'];
                $method = $receipt['method'];
                $balance += $amount;
            } else {
                if ($amount > $balance) {
                    throw new DomainException('amount_exceeds_balance');
                }
                $balance -= $amount;
            }

            $this->query(
                'INSERT INTO receipt_events (tenant_id, order_id, command_key, amount, reverses, actor_id, method, reason, occurred_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
                [$tenant, $order, $key, $amount, $reverses, $actorId, $method, $reason, time()],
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
            'SELECT order_id, amount, reverses, actor_id, method, reason FROM receipt_events WHERE tenant_id = ? AND command_key = ?',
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
