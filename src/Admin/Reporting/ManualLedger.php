<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * Append-only person ledger. Debt is never stored: balance = SUM(amount) under the person row lock.
 * Signed amounts: positive increases debt, negative decreases debt.
 */
final class ManualLedger
{
    public const KINDS = [
        'charge' => 'فروش تحویل‌شده',
        'charge_reversal' => 'برگشت فروش',
        'payment' => 'پرداخت',
        'payment_reversal' => 'برگشت پرداخت',
        'manual_increase' => 'افزایش دستی',
        'manual_decrease' => 'کاهش دستی',
    ];
    private const ORDER_KINDS = "('charge','charge_reversal','manual_increase','manual_decrease')";
    private const REASON_REQUIRED = ['charge_reversal', 'payment_reversal', 'manual_increase', 'manual_decrease'];

    public static function ready(PDO $pdo): bool
    {
        return ManualLedgerSchema::ready($pdo);
    }

    public static function active(PDO $pdo): bool
    {
        if (!self::ready($pdo)) {
            return false;
        }
        try {
            $statement = $pdo->prepare("SELECT meta_value FROM admin_manual_ledger_meta WHERE meta_key='migrated'");
            $statement->execute();
            return $statement->fetchColumn() === '1';
        } catch (\Throwable $error) {
            return false;
        }
    }

    public static function markMigrated(PDO $pdo, bool $migrated = true): void
    {
        $pdo->prepare("INSERT INTO admin_manual_ledger_meta (meta_key, meta_value) VALUES ('migrated', ?)
            ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value)")->execute([$migrated ? '1' : '0']);
    }

    public static function assertWritingAllowed(PDO $pdo): void
    {
        try {
            $exists = $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
                AND TABLE_NAME='admin_manual_receipt_control'")->fetchColumn();
        } catch (\Throwable $error) {
            $exists = 0;
        }
        if ((int) $exists > 0 && ManualReceiptControl::generation($pdo, $pdo->inTransaction()) === null) {
            throw new InvalidArgumentException('ثبت مالی موقتاً متوقف است. مانده و سوابق همچنان قابل مشاهده‌اند.');
        }
    }

    public static function validId(string $id): bool
    {
        return ManualSales::validId($id);
    }

    public static function normalizeIdem(string $key): string
    {
        $key = trim($key);
        if ($key === '' || strlen($key) > 190 || preg_match('/\A[A-Za-z0-9_.:\-]+\z/', $key) !== 1) {
            throw new InvalidArgumentException('شناسهٔ یکتای ثبت معتبر نیست.');
        }
        return $key;
    }

    public static function validateReason(string $reason, bool $required = true): string
    {
        $reason = trim($reason);
        if (($required && $reason === '') || !mb_check_encoding($reason, 'UTF-8') || mb_strlen($reason) > 250
            || str_contains($reason, '://') || preg_match('/[\x00-\x1F\x7F]/', $reason)) {
            throw new InvalidArgumentException('دلیل را تا ۲۵۰ نویسه و بدون لینک وارد کنید.');
        }
        return $reason;
    }

    public static function lockPerson(PDO $pdo, string $personId): array
    {
        if (!self::validId($personId)) {
            throw new InvalidArgumentException('پروندهٔ معتبر را انتخاب کنید.');
        }
        $statement = $pdo->prepare('SELECT id, display_name, normalized_name, note, needs_naming FROM admin_manual_person WHERE id=? FOR UPDATE');
        $statement->execute([$personId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if ($row === false) {
            throw new InvalidArgumentException('پرونده پیدا نشد.');
        }
        return $row;
    }

    /** Lock all involved people in ascending ID order to avoid deadlocks. */
    public static function lockPeople(PDO $pdo, array $personIds): void
    {
        $ids = array_values(array_unique(array_filter($personIds, static fn ($id): bool => is_string($id) && $id !== '')));
        sort($ids, SORT_STRING);
        foreach ($ids as $id) {
            self::lockPerson($pdo, $id);
        }
    }

    public static function txLockPersons(PDO $pdo, array $personIds, callable $callback, bool $checkControl = true)
    {
        $run = static function () use ($pdo, $personIds, $callback, $checkControl) {
            // Lock the person rows first so the first consistent read starts after any wait.
            self::lockPeople($pdo, $personIds);
            if ($checkControl) {
                self::assertWritingAllowed($pdo);
            }
            return $callback($pdo);
        };
        return $pdo->inTransaction() ? $run() : Store::tx($pdo, $run);
    }

    public static function balance(PDO $pdo, string $personId, bool $lock = false): int
    {
        if ($lock) {
            self::lockPerson($pdo, $personId);
        }
        $statement = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM admin_manual_ledger WHERE person_id=?');
        $statement->execute([$personId]);
        return (int) $statement->fetchColumn();
    }

    public static function personCredit(int $balance): int
    {
        return max(0, -$balance);
    }

    public static function components(PDO $pdo, string $personId): array
    {
        $components = array_fill_keys(array_keys(self::KINDS), 0);
        $statement = $pdo->prepare('SELECT kind, COALESCE(SUM(amount),0) AS total FROM admin_manual_ledger
            WHERE person_id=? GROUP BY kind');
        $statement->execute([$personId]);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($components[$row['kind']])) {
                $components[$row['kind']] = (int) $row['total'];
            }
        }
        return $components;
    }

    public static function existingByIdem(PDO $pdo, string $idemKey): ?array
    {
        $statement = $pdo->prepare('SELECT * FROM admin_manual_ledger WHERE idem_key=?');
        $statement->execute([$idemKey]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * Appends one ledger row inside an existing transaction. Caller must hold the person lock.
     * @return array{row: array, created: bool}
     */
    public static function append(PDO $pdo, array $entry, bool $checkControl = true): array
    {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('ledger_transaction_required');
        }
        if ($checkControl) {
            self::assertWritingAllowed($pdo);
        }
        $idem = self::normalizeIdem((string) ($entry['idem_key'] ?? ''));
        $kind = (string) ($entry['kind'] ?? '');
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('نوع ثبت دفتر کل معتبر نیست.');
        }
        $person = (string) ($entry['person_id'] ?? '');
        if (!self::validId($person)) {
            throw new InvalidArgumentException('پروندهٔ معتبر را انتخاب کنید.');
        }
        $amount = (int) ($entry['amount'] ?? 0);
        $validSign = match ($kind) {
            'charge', 'payment_reversal', 'manual_increase' => $amount > 0,
            'charge_reversal', 'payment', 'manual_decrease' => $amount < 0,
            default => false,
        };
        if (!$validSign) {
            throw new InvalidArgumentException('مبلغ ثبت با نوع آن سازگار نیست.');
        }
        $orderId = isset($entry['order_id']) && $entry['order_id'] !== '' ? (string) $entry['order_id'] : null;
        $subscriptionId = isset($entry['subscription_id']) && $entry['subscription_id'] !== '' ? (string) $entry['subscription_id'] : null;
        $reversesId = isset($entry['reverses_id']) && $entry['reverses_id'] !== '' ? (string) $entry['reverses_id'] : null;
        if ($orderId !== null && !self::validId($orderId)) {
            throw new InvalidArgumentException('شناسهٔ سفارش معتبر نیست.');
        }
        $reason = self::validateReason((string) ($entry['reason'] ?? ''), in_array($kind, self::REASON_REQUIRED, true));
        $actor = trim((string) ($entry['actor_id'] ?? ''));
        if ($actor === '' || mb_strlen($actor) > 32 || preg_match('/[\x00-\x1F\x7F]/', $actor)) {
            throw new InvalidArgumentException('ثبت‌کنندهٔ معتبر لازم است.');
        }

        $existing = self::existingByIdem($pdo, $idem);
        if ($existing !== null) {
            self::assertSameEntry($existing, $kind, $person, $amount, $orderId, $reversesId);
            return ['row' => $existing, 'created' => false];
        }
        $now = time();
        $occurredAt = (int) ($entry['occurred_at'] ?? $now);
        if ($occurredAt <= 0) {
            $occurredAt = $now;
        }
        $id = bin2hex(random_bytes(16));
        $chargeOrder = $kind === 'charge' ? $orderId : null;
        try {
            $pdo->prepare('INSERT INTO admin_manual_ledger (id,person_id,kind,amount,order_id,subscription_id,reverses_id,
                reason,actor_id,occurred_at,idem_key,created_at,charge_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$id, $person, $kind, $amount, $orderId, $subscriptionId, $reversesId, $reason, $actor,
                    $occurredAt, $idem, $now, $chargeOrder]);
        } catch (PDOException $error) {
            if ((string) $error->getCode() !== '23000') {
                throw $error;
            }
            $existing = self::existingByIdem($pdo, $idem);
            if ($existing === null) {
                if ($kind === 'charge') {
                    throw new InvalidArgumentException('این سفارش قبلاً در دفتر کل ثبت شده است.');
                }
                throw $error;
            }
            self::assertSameEntry($existing, $kind, $person, $amount, $orderId, $reversesId);
            return ['row' => $existing, 'created' => false];
        }
        $statement = $pdo->prepare('SELECT * FROM admin_manual_ledger WHERE id=?');
        $statement->execute([$id]);
        return ['row' => $statement->fetch(PDO::FETCH_ASSOC), 'created' => true];
    }

    private static function assertSameEntry(array $existing, string $kind, string $person, int $amount, ?string $orderId, ?string $reversesId): void
    {
        if ($existing['kind'] !== $kind || $existing['person_id'] !== $person || (int) $existing['amount'] !== $amount
            || ($existing['order_id'] === null ? null : (string) $existing['order_id']) !== $orderId
            || ($existing['reverses_id'] === null ? null : (string) $existing['reverses_id']) !== $reversesId) {
            throw new InvalidArgumentException('این شناسهٔ ثبت قبلاً برای درخواست دیگری استفاده شده است.');
        }
    }

    public static function charge(PDO $pdo, string $orderId, string $personId, int $amount, string $actor,
        string $idemKey, string $reason = '', ?string $subscriptionId = null): array
    {
        if (!self::validId($orderId) || $amount < 1 || $amount > ManualSales::MAX_PRICE) {
            throw new InvalidArgumentException('مبلغ یا سفارش ثبت فروش معتبر نیست.');
        }
        $idem = self::normalizeIdem($idemKey);
        return self::txLockPersons($pdo, [$personId], static function (PDO $pdo) use ($orderId, $personId, $amount, $actor, $idem, $reason, $subscriptionId): array {
            $statement = $pdo->prepare('SELECT * FROM admin_manual_sale WHERE id=? FOR UPDATE');
            $statement->execute([$orderId]);
            $order = $statement->fetch(PDO::FETCH_ASSOC);
            if ($order === false) {
                throw new InvalidArgumentException('سفارش پیدا نشد.');
            }
            if ($order['state'] !== 'delivered') {
                throw new InvalidArgumentException('ثبت فروش فقط برای سفارش تحویل‌شده امکان‌پذیر است.');
            }
            if ($order['person_id'] !== null && $order['person_id'] !== '' && $order['person_id'] !== $personId) {
                throw new InvalidArgumentException('این سفارش به پروندهٔ دیگری تعلق دارد.');
            }
            $subscription = $subscriptionId ?? ($order['subscription_id'] !== null ? (string) $order['subscription_id'] : null);
            return self::append($pdo, [
                'person_id' => $personId, 'kind' => 'charge', 'amount' => $amount,
                'order_id' => $orderId, 'subscription_id' => $subscription, 'reason' => $reason,
                'actor_id' => $actor, 'idem_key' => $idem, 'occurred_at' => $order['delivery_at'] ?: time(),
            ]);
        });
    }

    public static function payment(PDO $pdo, string $personId, int $amount, string $actor, string $idemKey,
        ?string $explicitOrderId = null, string $reason = '', ?string $method = null): array
    {
        if ($amount < 1 || $amount > ManualSales::MAX_PRICE) {
            throw new InvalidArgumentException('مبلغ پرداخت را به تومان و بیشتر از صفر وارد کنید.');
        }
        if ($method !== null && !isset(ManualSaleReceipts::METHODS[$method])) {
            throw new InvalidArgumentException('روش دریافت معتبر نیست.');
        }
        $idem = self::normalizeIdem($idemKey);
        if ($explicitOrderId !== null && $explicitOrderId !== '' && !self::validId($explicitOrderId)) {
            throw new InvalidArgumentException('سفارش ارجاع‌شده معتبر نیست.');
        }
        $explicitOrderId = $explicitOrderId === '' ? null : $explicitOrderId;
        return self::txLockPersons($pdo, [$personId], static function (PDO $pdo) use ($personId, $amount, $actor, $idem, $explicitOrderId, $reason, $method): array {
            $existing = self::existingByIdem($pdo, $idem);
            if ($existing !== null) {
                self::assertSameEntry($existing, 'payment', $personId, -$amount, $explicitOrderId, null);
                return ['ledger' => $existing, 'allocations' => self::allocationsForLedger($pdo, $existing['id']),
                    'credit' => self::creditOfPayment($pdo, $existing['id']), 'created' => false];
            }
            if ($explicitOrderId !== null) {
                $order = self::deliveredOrderForPerson($pdo, $explicitOrderId, $personId);
            }
            $reason = self::validateReason($reason, false);
            $appended = self::append($pdo, [
                'person_id' => $personId, 'kind' => 'payment', 'amount' => -$amount,
                'order_id' => $explicitOrderId, 'reason' => $reason, 'actor_id' => $actor, 'idem_key' => $idem,
            ]);
            if (!$appended['created']) {
                return ['ledger' => $appended['row'], 'allocations' => self::allocationsForLedger($pdo, $appended['row']['id']),
                    'credit' => self::creditOfPayment($pdo, $appended['row']['id']), 'created' => false];
            }
            $remaining = $amount;
            $allocations = [];
            if ($explicitOrderId !== null) {
                $due = self::orderRemaining($pdo, $explicitOrderId);
                if ($due > 0) {
                    $alloc = min($remaining, $due);
                    $row = self::allocateInTx($pdo, $appended['row']['id'], $explicitOrderId, $alloc,
                        $idem . ':a:' . substr(hash('sha256', $explicitOrderId), 0, 16), $personId);
                    $allocations[] = $row;
                    $remaining -= $alloc;
                }
            } else {
                $orders = $pdo->prepare("SELECT id FROM admin_manual_sale WHERE person_id=? AND state='delivered'
                    ORDER BY COALESCE(delivery_at, created_at) ASC, id ASC");
                $orders->execute([$personId]);
                foreach ($orders->fetchAll(PDO::FETCH_COLUMN) as $orderId) {
                    if ($remaining <= 0) {
                        break;
                    }
                    $due = self::orderRemaining($pdo, (string) $orderId);
                    if ($due <= 0) {
                        continue;
                    }
                    $alloc = min($remaining, $due);
                    $allocations[] = self::allocateInTx($pdo, $appended['row']['id'], (string) $orderId, $alloc,
                        $idem . ':a:' . substr(hash('sha256', (string) $orderId), 0, 16), $personId);
                    $remaining -= $alloc;
                }
            }
            return ['ledger' => $appended['row'], 'allocations' => $allocations, 'credit' => $remaining, 'created' => true];
        });
    }

    private static function deliveredOrderForPerson(PDO $pdo, string $orderId, string $personId): array
    {
        $statement = $pdo->prepare('SELECT * FROM admin_manual_sale WHERE id=? FOR UPDATE');
        $statement->execute([$orderId]);
        $order = $statement->fetch(PDO::FETCH_ASSOC);
        if ($order === false || $order['state'] !== 'delivered') {
            throw new InvalidArgumentException('سفارش تحویل‌شده پیدا نشد.');
        }
        if ($order['person_id'] !== $personId) {
            throw new InvalidArgumentException('این سفارش به پروندهٔ انتخاب‌شده تعلق ندارد.');
        }
        return $order;
    }

    public static function allocateInTx(PDO $pdo, string $ledgerId, string $orderId, int $amount,
        string $idemKey, string $personId): array
    {
        if ($amount === 0) {
            throw new InvalidArgumentException('مبلغ تخصیص نمی‌تواند صفر باشد.');
        }
        $idem = self::normalizeIdem($idemKey);
        $existing = $pdo->prepare('SELECT * FROM admin_manual_ledger_allocation WHERE idem_key=?');
        $existing->execute([$idem]);
        $row = $existing->fetch(PDO::FETCH_ASSOC);
        if ($row !== false) {
            return $row;
        }
        $id = bin2hex(random_bytes(16));
        $pdo->prepare('INSERT INTO admin_manual_ledger_allocation (id,ledger_id,person_id,order_id,amount,
            reverses_allocation_id,idem_key,created_at) VALUES (?,?,?,?,?,NULL,?,?)')
            ->execute([$id, $ledgerId, $personId, $orderId, $amount, $idem, time()]);
        $statement = $pdo->prepare('SELECT * FROM admin_manual_ledger_allocation WHERE id=?');
        $statement->execute([$id]);
        return $statement->fetch(PDO::FETCH_ASSOC);
    }

    private static function allocationsForLedger(PDO $pdo, string $ledgerId): array
    {
        $statement = $pdo->prepare('SELECT * FROM admin_manual_ledger_allocation WHERE ledger_id=? ORDER BY id');
        $statement->execute([$ledgerId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    private static function creditOfPayment(PDO $pdo, string $ledgerId): int
    {
        $statement = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM admin_manual_ledger_allocation WHERE ledger_id=?');
        $statement->execute([$ledgerId]);
        $ledger = $pdo->prepare('SELECT amount FROM admin_manual_ledger WHERE id=?');
        $ledger->execute([$ledgerId]);
        $paid = -(int) $ledger->fetchColumn();
        return max(0, $paid - (int) $statement->fetchColumn());
    }

    public static function paymentReversal(PDO $pdo, string $paymentId, string $actor, string $idemKey, string $reason): array
    {
        if (preg_match('/\A[a-f0-9]{32}\z/', $paymentId) !== 1) {
            throw new InvalidArgumentException('پرداخت برای برگشت معتبر نیست.');
        }
        $idem = self::normalizeIdem($idemKey);
        $reason = self::validateReason($reason, true);
        $payment = $pdo->prepare('SELECT * FROM admin_manual_ledger WHERE id=?');
        $payment->execute([$paymentId]);
        $paymentRow = $payment->fetch(PDO::FETCH_ASSOC);
        if ($paymentRow === false || $paymentRow['kind'] !== 'payment') {
            throw new InvalidArgumentException('پرداخت قابل برگشت پیدا نشد.');
        }
        return self::txLockPersons($pdo, [$paymentRow['person_id']], static function (PDO $pdo) use ($paymentRow, $actor, $idem, $reason): array {
            $existing = self::existingByIdem($pdo, $idem);
            if ($existing !== null) {
                self::assertSameEntry($existing, 'payment_reversal', $paymentRow['person_id'], -(int) $paymentRow['amount'], null, $paymentRow['id']);
                return ['ledger' => $existing, 'created' => false];
            }
            $prior = $pdo->prepare("SELECT * FROM admin_manual_ledger WHERE reverses_id=? AND kind='payment_reversal'");
            $prior->execute([$paymentRow['id']]);
            $existingReversal = $prior->fetch(PDO::FETCH_ASSOC);
            if ($existingReversal !== false) {
                throw new InvalidArgumentException('این پرداخت قبلاً برگشت خورده است.');
            }
            $appended = self::append($pdo, [
                'person_id' => $paymentRow['person_id'], 'kind' => 'payment_reversal',
                'amount' => -(int) $paymentRow['amount'], 'order_id' => $paymentRow['order_id'],
                'subscription_id' => $paymentRow['subscription_id'], 'reverses_id' => $paymentRow['id'],
                'reason' => $reason, 'actor_id' => $actor, 'idem_key' => $idem,
            ]);
            if ($appended['created']) {
                self::reverseAllocationsInTx($pdo, (string) $paymentRow['id'], (string) $appended['row']['id'],
                    (string) $paymentRow['person_id']);
            }
            return ['ledger' => $appended['row'], 'created' => $appended['created']];
        });
    }

    public static function reverseAllocationsInTx(PDO $pdo, string $paymentLedgerId, string $reversalLedgerId,
        string $personId): array
    {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('ledger_transaction_required');
        }
        $allocations = $pdo->prepare('SELECT * FROM admin_manual_ledger_allocation WHERE ledger_id=? AND amount>0 ORDER BY id');
        $allocations->execute([$paymentLedgerId]);
        $created = [];
        foreach ($allocations->fetchAll(PDO::FETCH_ASSOC) as $allocation) {
            $exists = $pdo->prepare('SELECT 1 FROM admin_manual_ledger_allocation WHERE reverses_allocation_id=?');
            $exists->execute([$allocation['id']]);
            if ($exists->fetchColumn() !== false) {
                continue;
            }
            $id = bin2hex(random_bytes(16));
            $pdo->prepare('INSERT INTO admin_manual_ledger_allocation (id,ledger_id,person_id,order_id,amount,
                reverses_allocation_id,idem_key,created_at) VALUES (?,?,?,?,?,?,?,?)')
                ->execute([$id, $reversalLedgerId, $personId, $allocation['order_id'], -(int) $allocation['amount'],
                    $allocation['id'], 'revalloc:' . $allocation['id'], time()]);
            $created[] = $id;
        }
        return $created;
    }

    public static function reverseOrderForDeleteInTx(PDO $pdo, string $orderId, string $actor, string $reason = '',
        bool $allowCreditor = false): array
    {
        if (!$pdo->inTransaction()) {
            throw new RuntimeException('ledger_transaction_required');
        }
        if (!self::validId($orderId)) {
            throw new InvalidArgumentException('شناسهٔ سفارش معتبر نیست.');
        }
        $reason = self::validateReason($reason !== '' ? $reason : 'حذف سفارش', true);
        $rows = $pdo->prepare('SELECT * FROM admin_manual_ledger WHERE order_id=? AND kind IN ' . self::ORDER_KINDS . '
            ORDER BY occurred_at ASC, id ASC');
        $rows->execute([$orderId]);
        $pending = [];
        $pendingNet = 0;
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $check = $pdo->prepare('SELECT 1 FROM admin_manual_ledger WHERE reverses_id=? LIMIT 1');
            $check->execute([$row['id']]);
            if ($check->fetchColumn() !== false) {
                continue;
            }
            $pending[] = $row;
            $pendingNet += (int) $row['amount'];
        }
        if ($pending === []) {
            return [];
        }
        $personId = (string) ($pending[0]['person_id'] ?? '');
        $balance = self::balance($pdo, $personId);
        $allocated = self::orderAllocated($pdo, $orderId);
        if (($allocated > 0 || $balance - $pendingNet < 0) && !$allowCreditor) {
            throw new InvalidArgumentException('حذف این سفارش حساب را بستانکار می‌کند یا پرداخت تخصیص‌یافته دارد. برای تأیید صریح بستانکار دوباره تأیید کنید.');
        }
        $reversed = [];
        foreach ($pending as $row) {
            [$kind, $amount] = match ($row['kind']) {
                'charge' => ['charge_reversal', -(int) $row['amount']],
                'manual_increase' => ['manual_decrease', -(int) $row['amount']],
                'manual_decrease' => ['manual_increase', -(int) $row['amount']],
                default => [null, 0],
            };
            if ($kind === null) {
                continue;
            }
            $appended = self::append($pdo, [
                'person_id' => $row['person_id'], 'kind' => $kind, 'amount' => $amount,
                'order_id' => $orderId, 'subscription_id' => $row['subscription_id'], 'reverses_id' => $row['id'],
                'reason' => $reason, 'actor_id' => $actor, 'idem_key' => 'delrev:' . $row['id'],
            ]);
            $reversed[] = $appended['row'];
        }
        return $reversed;
    }

    public static function adjust(PDO $pdo, string $personId, string $kind, int $amount, string $reason, string $actor,
        string $idemKey, ?string $orderId = null, ?string $subscriptionId = null, bool $allowCreditor = false): array
    {
        if (!in_array($kind, ['manual_increase', 'manual_decrease'], true)) {
            throw new InvalidArgumentException('نوع تعدیل دستی معتبر نیست.');
        }
        if ($amount < 1 || $amount > ManualSales::MAX_PRICE) {
            throw new InvalidArgumentException('مبلغ تعدیل را به تومان و بیشتر از صفر وارد کنید.');
        }
        $reason = self::validateReason($reason, true);
        $idem = self::normalizeIdem($idemKey);
        $signed = $kind === 'manual_increase' ? $amount : -$amount;
        return self::txLockPersons($pdo, [$personId], static function (PDO $pdo) use ($personId, $kind, $signed, $amount, $reason, $actor, $idem, $orderId, $subscriptionId, $allowCreditor): array {
            $existing = self::existingByIdem($pdo, $idem);
            if ($existing !== null) {
                self::assertSameEntry($existing, $kind, $personId, $signed, $orderId, null);
                $balance = self::balance($pdo, $personId);
                return ['ledger' => $existing, 'balance' => $balance, 'creditor' => $balance < 0, 'created' => false];
            }
            $current = self::balance($pdo, $personId);
            $newBalance = $current + $signed;
            if ($kind === 'manual_decrease' && $newBalance < 0 && !$allowCreditor) {
                throw new InvalidArgumentException('کاهش بیشتر از بدهی، حساب را بستانکار می‌کند. برای تأیید صریح بستانکار دوباره تأیید کنید.');
            }
            $appended = self::append($pdo, [
                'person_id' => $personId, 'kind' => $kind, 'amount' => $signed,
                'order_id' => $orderId, 'subscription_id' => $subscriptionId, 'reason' => $reason,
                'actor_id' => $actor, 'idem_key' => $idem,
            ]);
            if (!$appended['created']) {
                $balance = self::balance($pdo, $personId);
                return ['ledger' => $appended['row'], 'balance' => $balance, 'creditor' => $balance < 0, 'created' => false];
            }
            return ['ledger' => $appended['row'], 'balance' => $newBalance, 'creditor' => $newBalance < 0, 'created' => true];
        });
    }

    public static function adjustOrderPrice(PDO $pdo, string $orderId, int $newAmount, string $reason, string $actor,
        string $idemKey, bool $allowCreditor = false): array
    {
        if (!self::validId($orderId) || $newAmount < 0 || $newAmount > ManualSales::MAX_PRICE) {
            throw new InvalidArgumentException('مبلغ جدید سفارش معتبر نیست.');
        }
        $reason = self::validateReason($reason, true);
        $idem = self::normalizeIdem($idemKey);
        $lookup = $pdo->prepare('SELECT person_id FROM admin_manual_sale WHERE id=?');
        $lookup->execute([$orderId]);
        $personId = $lookup->fetchColumn();
        if (!is_string($personId) || $personId === '') {
            throw new InvalidArgumentException('پروندهٔ سفارش مشخص نیست.');
        }
        return self::txLockPersons($pdo, [$personId], static function (PDO $pdo) use ($orderId, $newAmount, $reason, $actor, $idem, $personId, $allowCreditor): array {
            $statement = $pdo->prepare('SELECT * FROM admin_manual_sale WHERE id=? FOR UPDATE');
            $statement->execute([$orderId]);
            $order = $statement->fetch(PDO::FETCH_ASSOC);
            if ($order === false || $order['state'] !== 'delivered') {
                throw new InvalidArgumentException('اصلاح قیمت فقط برای سفارش تحویل‌شده امکان‌پذیر است.');
            }
            if ($order['person_id'] !== $personId) {
                throw new InvalidArgumentException('پروندهٔ سفارش تغییر کرده است.');
            }
            $existing = self::existingByIdem($pdo, $idem);
            if ($existing !== null) {
                return ['order' => $order, 'ledger' => $existing, 'created' => false];
            }
            $old = (int) $order['amount'];
            if ($newAmount === $old) {
                return ['order' => $order, 'ledger' => null, 'created' => false];
            }
            $diff = $newAmount - $old;
            $allocated = self::orderAllocated($pdo, $orderId);
            $newBalance = self::balance($pdo, $personId) + $diff;
            if ($diff < 0 && ($newAmount < $allocated || $newBalance < 0) && !$allowCreditor) {
                throw new InvalidArgumentException('کاهش قیمت به زیر پرداخت‌های سفارش یا بستانکار شدن حساب نیاز به تأیید صریح بستانکار دارد.');
            }
            $kind = $diff > 0 ? 'manual_increase' : 'manual_decrease';
            $appended = self::append($pdo, [
                'person_id' => $personId, 'kind' => $kind, 'amount' => $diff,
                'order_id' => $orderId, 'subscription_id' => $order['subscription_id'], 'reason' => $reason,
                'actor_id' => $actor, 'idem_key' => $idem,
            ]);
            if ($appended['created']) {
                $pdo->prepare('UPDATE admin_manual_sale SET amount=? WHERE id=?')->execute([$newAmount, $orderId]);
            }
            $statement->execute([$orderId]);
            return ['order' => $statement->fetch(PDO::FETCH_ASSOC), 'ledger' => $appended['row'], 'created' => $appended['created']];
        });
    }

    public static function orderNet(PDO $pdo, string $orderId): int
    {
        $statement = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM admin_manual_ledger WHERE order_id=? AND kind IN ' . self::ORDER_KINDS);
        $statement->execute([$orderId]);
        return (int) $statement->fetchColumn();
    }

    public static function orderAllocated(PDO $pdo, string $orderId): int
    {
        $statement = $pdo->prepare('SELECT COALESCE(SUM(amount),0) FROM admin_manual_ledger_allocation WHERE order_id=?');
        $statement->execute([$orderId]);
        return (int) $statement->fetchColumn();
    }

    public static function orderRemaining(PDO $pdo, string $orderId): int
    {
        return max(0, self::orderNet($pdo, $orderId) - max(0, self::orderAllocated($pdo, $orderId)));
    }

    public static function orderStatus(PDO $pdo, array $order): string
    {
        if ($order['state'] !== 'delivered') {
            return (string) $order['state'] === 'review' || $order['state'] === 'provisioning' ? 'review' : (string) $order['state'];
        }
        $net = self::orderNet($pdo, (string) $order['id']);
        $allocated = self::orderAllocated($pdo, (string) $order['id']);
        if ($net <= 0) {
            return 'free';
        }
        if ($allocated >= $net) {
            return 'paid';
        }
        return $allocated > 0 ? 'partial' : 'unpaid';
    }

    public static function orderStatusLabel(string $status): string
    {
        return match ($status) {
            'paid' => 'پرداخت‌شده',
            'partial' => 'دریافت جزئی',
            'unpaid' => 'پرداخت‌نشده',
            'free' => 'رایگان',
            'review', 'provisioning' => 'نیازمند بررسی',
            'failed' => 'انجام نشد',
            default => 'نامشخص',
        };
    }

    public static function report(PDO $pdo): array
    {
        $components = array_fill_keys(array_keys(self::KINDS), 0);
        foreach ($pdo->query('SELECT kind, COALESCE(SUM(amount),0) AS total FROM admin_manual_ledger GROUP BY kind')
            ->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($components[$row['kind']])) {
                $components[$row['kind']] = (int) $row['total'];
            }
        }
        $debt = array_sum($components);
        return [
            'sales_delivered' => $components['charge'] + $components['charge_reversal'],
            'collections' => -($components['payment'] + $components['payment_reversal']),
            'debt' => $debt,
            'creditor' => $debt < 0,
            'components' => $components,
            'identity' => 'بدهی = بدهی اولیه + charge − charge_reversal − payment + payment_reversal + افزایش دستی − کاهش دستی',
        ];
    }

    public static function transactions(PDO $pdo, string $personId, string $kind = '', int $page = 1, int $size = 8): array
    {
        if ($kind !== '' && !isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('فیلتر نوع رخداد معتبر نیست.');
        }
        $page = max(1, min(9999, $page));
        $size = max(1, min(50, $size));
        $offset = ($page - 1) * $size;
        $where = $kind !== '' ? 'WHERE kind=?' : '';
        $params = [$personId];
        if ($kind !== '') {
            $params[] = $kind;
        }
        $count = $pdo->prepare("SELECT COUNT(*) FROM admin_manual_ledger WHERE person_id=? $where");
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        $params[] = $size;
        $params[] = $offset;
        $statement = $pdo->prepare("SELECT * FROM (
            SELECT id,kind,amount,order_id,subscription_id,reverses_id,reason,actor_id,occurred_at,idem_key,
                SUM(amount) OVER (ORDER BY occurred_at ASC, id ASC ROWS UNBOUNDED PRECEDING) AS balance_after
            FROM admin_manual_ledger WHERE person_id=?
        ) ledger $where ORDER BY occurred_at DESC, id DESC LIMIT ? OFFSET ?");
        $statement->execute($params);
        return ['items' => $statement->fetchAll(PDO::FETCH_ASSOC), 'page' => $page,
            'more' => $offset + $size < $total, 'total' => $total];
    }
}

