<?php

declare(strict_types=1);

namespace Faoxima\Admin\Reporting;

use Faoxima\Core\Database\Db;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Idempotent legacy -> ledger migration with dry-run, backup and per-person reconciliation.
 */
final class ManualSalesMigration
{
    private const ACTOR = 'migration';

    /**
     * @return array{dry_run:bool, ok:bool, committed:bool, backup:?string, people:array, total:array,
     *     discrepancies:array, created:int, skipped:int}
     */
    public static function run(PDO $pdo, bool $dryRun = false, ?string $backupPath = null): array
    {
        if (!ManualLedgerSchema::ready($pdo)) {
            throw new RuntimeException('ابتدا جدول‌های دفتر کل فروش دستی را نصب کنید.');
        }
        if ($pdo->inTransaction()) {
            throw new RuntimeException('مهاجرت را خارج از تراکنش باز اجرا کنید تا توقف نوشتن قابل تضمین باشد.');
        }
        $hasControl = (int) $pdo->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='admin_manual_receipt_control'")->fetchColumn() > 0;
        $wasOpen = !$hasControl || ManualReceiptControl::generation($pdo) !== null;
        if (!$hasControl) {
            ManualReceiptControl::install($pdo);
        }
        ManualReceiptControl::setAccepting($pdo, false);
        $backup = null;
        try {
            if (!$dryRun) {
                $backup = self::backup($pdo, $backupPath);
            }
            $pdo->beginTransaction();
            try {
                $report = self::migrateInTransaction($pdo, $dryRun);
                $report['backup'] = $backup;
                if (!$report['ok'] || $dryRun) {
                    $pdo->rollBack();
                    $report['committed'] = false;
                    return $report;
                }
                ManualLedger::markMigrated($pdo, true);
                $pdo->commit();
                $report['committed'] = true;
                return $report;
            } catch (\Throwable $error) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $error;
            }
        } finally {
            if ($wasOpen) {
                ManualReceiptControl::setAccepting($pdo, true);
            }
        }
    }

    private static function migrateInTransaction(PDO $pdo, bool $dryRun): array
    {
        ManualPeople::ensureNormalized($pdo);
        $hasSubscriptionPerson = self::tableExists($pdo, 'admin_manual_subscription_person');
        $hasOrderDebtor = self::tableExists($pdo, 'admin_manual_order_debtor');
        $hasPayments = self::tableExists($pdo, 'admin_manual_sale_payment');
        $hasUser = self::tableExists($pdo, 'user');
        $hasReceivedAmount = Db::rxTableColumnPresent($pdo, 'admin_manual_sale', 'received_amount');

        $subscriptions = $pdo->query('SELECT * FROM admin_manual_subscription ORDER BY created_at ASC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
        $owners = [];
        foreach ($subscriptions as $subscription) {
            $subId = (string) $subscription['id'];
            $personId = null;
            if (is_string($subscription['person_id'] ?? null) && $subscription['person_id'] !== '') {
                $personId = $subscription['person_id'];
            }
            if ($personId === null && $hasSubscriptionPerson) {
                $link = $pdo->prepare('SELECT person_id FROM admin_manual_subscription_person WHERE subscription_id=?');
                $link->execute([$subId]);
                $candidate = $link->fetchColumn();
                if (is_string($candidate) && $candidate !== '' && ManualPeople::find($pdo, $candidate) !== null) {
                    $personId = $candidate;
                }
            }
            if ($personId === null && $hasOrderDebtor) {
                $debtor = $pdo->prepare("SELECT d.person_id FROM admin_manual_order_debtor d
                    JOIN admin_manual_sale m ON m.id=d.order_id
                    JOIN admin_manual_person p ON p.id=d.person_id
                    WHERE d.subscription_id=? AND m.state='delivered'
                    ORDER BY m.created_at DESC, m.id DESC LIMIT 1");
                $debtor->execute([$subId]);
                $candidate = $debtor->fetchColumn();
                if (is_string($candidate) && $candidate !== '') {
                    $personId = $candidate;
                }
            }
            if ($personId === null) {
                $customer = $pdo->prepare("SELECT customer_id FROM admin_manual_sale
                    WHERE subscription_id=? AND customer_id IS NOT NULL AND customer_id<>'' ORDER BY created_at DESC, id DESC LIMIT 1");
                $customer->execute([$subId]);
                $customerId = $customer->fetchColumn();
                if (is_string($customerId) && $customerId !== '') {
                    $key = 'mig:customer:' . $customerId;
                    $person = ManualPeople::byCreateKey($pdo, $key);
                    if ($person === null) {
                        $name = '';
                        if ($hasUser) {
                            try {
                                $userQuery = $pdo->prepare('SELECT username FROM user WHERE id=?');
                                $userQuery->execute([$customerId]);
                                $name = trim((string) $userQuery->fetchColumn());
                            } catch (\Throwable $error) {
                                $name = '';
                            }
                        }
                        if ($name === '' || !mb_check_encoding($name, 'UTF-8') || mb_strlen($name) > 120
                            || preg_match('/[\x00-\x1F\x7F]/', $name)) {
                            $name = 'مشتری بدون نام #' . substr($customerId, 0, 6);
                            $person = ManualPeople::create($pdo, $name, self::ACTOR, $key, true, 'پرچم نیازمند نام‌گذاری');
                        } else {
                            $person = ManualPeople::create($pdo, $name, self::ACTOR, $key, false, '');
                        }
                    }
                    $personId = $person['id'];
                }
            }
            if ($personId === null) {
                $key = 'mig:subscription:' . $subId;
                $person = ManualPeople::byCreateKey($pdo, $key);
                if ($person === null) {
                    $name = 'مشتری بدون نام #' . substr($subId, 0, 6);
                    $person = ManualPeople::create($pdo, $name, self::ACTOR, $key, true, 'پرچم نیازمند نام‌گذاری');
                }
                $personId = $person['id'];
            }
            $owners[$subId] = $personId;
            $pdo->prepare('UPDATE admin_manual_subscription SET person_id=? WHERE id=?')
                ->execute([$personId, $subId]);
        }

        $orders = $pdo->query("SELECT * FROM admin_manual_sale WHERE state='delivered' ORDER BY created_at ASC, id ASC")
            ->fetchAll(PDO::FETCH_ASSOC);
        $resolved = [];
        $personIds = array_values(array_unique(array_values($owners)));
        foreach ($orders as $order) {
            $orderId = (string) $order['id'];
            $personId = null;
            if (is_string($order['person_id'] ?? null) && $order['person_id'] !== '') {
                $personId = $order['person_id'];
            }
            if ($personId === null && $hasOrderDebtor) {
                $binding = $pdo->prepare('SELECT d.person_id FROM admin_manual_order_debtor d
                    JOIN admin_manual_person p ON p.id=d.person_id WHERE d.order_id=?');
                $binding->execute([$orderId]);
                $candidate = $binding->fetchColumn();
                if (is_string($candidate) && $candidate !== '') {
                    $personId = $candidate;
                }
            }
            if ($personId === null) {
                $personId = $owners[(string) $order['subscription_id']] ?? null;
            }
            if ($personId === null || ManualPeople::find($pdo, $personId) === null) {
                throw new RuntimeException('سفارش ' . $orderId . ' به پرونده‌ای قابل انتساب نیست.');
            }
            $resolved[$orderId] = $personId;
            $personIds[] = $personId;
            $pdo->prepare('UPDATE admin_manual_sale SET person_id=? WHERE id=?')->execute([$personId, $orderId]);
        }
        $personIds = array_values(array_unique($personIds));
        sort($personIds, SORT_STRING);
        ManualLedger::lockPeople($pdo, $personIds);

        $created = 0;
        $skipped = 0;
        $discrepancies = [];
        $append = static function (array $entry) use ($pdo, &$created, &$skipped): array {
            $result = ManualLedger::append($pdo, $entry, false);
            if ($result['created']) {
                $created++;
            } else {
                $skipped++;
            }
            return $result['row'];
        };

        foreach ($orders as $order) {
            $orderId = (string) $order['id'];
            $personId = $resolved[$orderId];
            $amount = (int) $order['amount'];
            $subscriptionId = $order['subscription_id'] !== null ? (string) $order['subscription_id'] : null;
            $occurred = (int) ($order['delivery_at'] ?: $order['created_at']);
            $baseKind = $order['order_kind'] === 'debt' ? 'manual_increase' : 'charge';
            $alreadyCharged = $pdo->prepare('SELECT 1 FROM admin_manual_ledger WHERE order_id=? AND kind=? LIMIT 1');
            $alreadyCharged->execute([$orderId, $baseKind]);
            $hasBase = $alreadyCharged->fetchColumn() !== false;
            if ($order['order_kind'] === 'debt') {
                if ($amount > 0 && !$hasBase) {
                    $append(['person_id' => $personId, 'kind' => 'manual_increase', 'amount' => $amount,
                        'order_id' => $orderId, 'subscription_id' => $subscriptionId,
                        'reason' => 'بدهی قبلی (مهاجرت)', 'actor_id' => self::ACTOR,
                        'idem_key' => 'migration:v1:debt:' . $orderId, 'occurred_at' => $occurred]);
                }
            } elseif ($amount > 0 && !$hasBase) {
                $append(['person_id' => $personId, 'kind' => 'charge', 'amount' => $amount,
                    'order_id' => $orderId, 'subscription_id' => $subscriptionId,
                    'reason' => 'فروش تاریخی (مهاجرت)', 'actor_id' => self::ACTOR,
                    'idem_key' => 'migration:v1:charge:' . $orderId, 'occurred_at' => $occurred]);
            }

            $oldNet = 0;
            $receivedPayments = [];
            $rows = [];
            if ($hasPayments) {
                $statement = $pdo->prepare('SELECT * FROM admin_manual_sale_payment WHERE sale_id=? ORDER BY revision ASC');
                $statement->execute([$orderId]);
                $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            }
            foreach ($rows as $row) {
                $rowAmount = (int) $row['amount'];
                $oldNet += $rowAmount;
                $reason = trim((string) $row['reason']);
                if ($reason === '' || mb_strlen($reason) > 250 || str_contains($reason, '://')
                    || preg_match('/[\x00-\x1F\x7F]/', $reason)) {
                    $reason = 'پرداخت تاریخی (مهاجرت)';
                }
                if ((string) $row['action'] === 'received' && $rowAmount > 0) {
                    $ledger = $append(['person_id' => $personId, 'kind' => 'payment', 'amount' => -$rowAmount,
                        'order_id' => $orderId, 'subscription_id' => $subscriptionId, 'reason' => $reason,
                        'actor_id' => (string) ($row['actor_id'] ?: self::ACTOR),
                        'idem_key' => 'migration:v1:pay:' . $row['id'],
                        'occurred_at' => (int) ($row['occurred_at'] ?: $occurred)]);
                    if ($amount > 0) {
                        $due = ManualLedger::orderRemaining($pdo, $orderId);
                        $alloc = min($rowAmount, max(0, $due));
                        if ($alloc > 0) {
                            ManualLedger::allocateInTx($pdo, $ledger['id'], $orderId, $alloc,
                                'migration:v1:alloc:' . $row['id'], $personId);
                        }
                    }
                    $receivedPayments[] = ['ledger_id' => $ledger['id'], 'amount' => $rowAmount, 'reversed' => false];
                } elseif ((string) $row['action'] === 'reversed' && $rowAmount < 0) {
                    $abs = -$rowAmount;
                    $matchIndex = null;
                    foreach ($receivedPayments as $index => $candidate) {
                        if (!$candidate['reversed'] && $candidate['amount'] === $abs) {
                            $matchIndex = $index;
                            break;
                        }
                    }
                    $reversal = $append(['person_id' => $personId, 'kind' => 'payment_reversal', 'amount' => $abs,
                        'order_id' => $orderId, 'subscription_id' => $subscriptionId,
                        'reverses_id' => $matchIndex === null ? null : $receivedPayments[$matchIndex]['ledger_id'],
                        'reason' => $reason, 'actor_id' => (string) ($row['actor_id'] ?: self::ACTOR),
                        'idem_key' => 'migration:v1:rev:' . $row['id'],
                        'occurred_at' => (int) ($row['occurred_at'] ?: $occurred)]);
                    if ($matchIndex !== null) {
                        $receivedPayments[$matchIndex]['reversed'] = true;
                        ManualLedger::reverseAllocationsInTx($pdo, $receivedPayments[$matchIndex]['ledger_id'],
                            $reversal['id'], $personId);
                    }
                }
            }

            $received = $hasReceivedAmount && $order['received_amount'] !== null
                ? (int) $order['received_amount']
                : ($order['paid_at'] !== null ? $amount : 0);
            if ($oldNet > $received) {
                $discrepancies[] = ['order' => $orderId, 'person_id' => $personId,
                    'reason' => 'legacy_payments_exceed_received', 'payments' => $oldNet, 'received' => $received];
                continue;
            }
            $delta = $received - $oldNet;
            if ($delta > 0) {
                $paidAt = (int) ($order['paid_at'] ?: $occurred);
                $ledger = $append(['person_id' => $personId, 'kind' => 'payment', 'amount' => -$delta,
                    'order_id' => $orderId, 'subscription_id' => $subscriptionId,
                    'reason' => 'پرداخت تاریخی (مهاجرت)', 'actor_id' => self::ACTOR,
                    'idem_key' => 'migration:v1:legacy-pay:' . $orderId, 'occurred_at' => $paidAt]);
                if ($amount > 0) {
                    $due = ManualLedger::orderRemaining($pdo, $orderId);
                    $alloc = min($delta, max(0, $due));
                    if ($alloc > 0) {
                        ManualLedger::allocateInTx($pdo, $ledger['id'], $orderId, $alloc,
                            'migration:v1:alloc-legacy:' . $orderId, $personId);
                    }
                }
            }
        }

        $oldDebt = [];
        foreach ($orders as $order) {
            $orderId = (string) $order['id'];
            $personId = $resolved[$orderId];
            $amount = (int) $order['amount'];
            $received = $hasReceivedAmount && $order['received_amount'] !== null
                ? (int) $order['received_amount']
                : ($order['paid_at'] !== null ? $amount : 0);
            $oldDebt[$personId] = ($oldDebt[$personId] ?? 0) + ($amount - $received);
        }
        $newDebt = [];
        foreach ($pdo->query('SELECT person_id, COALESCE(SUM(amount),0) AS total FROM admin_manual_ledger GROUP BY person_id')
            ->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $newDebt[$row['person_id']] = (int) $row['total'];
        }
        $allPeople = array_values(array_unique(array_merge(array_keys($oldDebt), array_keys($newDebt), $personIds)));
        sort($allPeople, SORT_STRING);
        $people = [];
        $totalOld = 0;
        $totalNew = 0;
        foreach ($allPeople as $personId) {
            $old = (int) ($oldDebt[$personId] ?? 0);
            $new = (int) ($newDebt[$personId] ?? 0);
            $diff = $new - $old;
            $totalOld += $old;
            $totalNew += $new;
            $person = ManualPeople::find($pdo, $personId);
            $people[] = ['person_id' => $personId, 'name' => $person['display_name'] ?? '',
                'old_debt' => $old, 'ledger_debt' => $new, 'diff' => $diff];
            if ($diff !== 0) {
                $discrepancies[] = ['person_id' => $personId, 'reason' => 'reconciliation_mismatch',
                    'old_debt' => $old, 'ledger_debt' => $new, 'diff' => $diff];
            }
        }
        return [
            'dry_run' => $dryRun,
            'ok' => $discrepancies === [] && $totalNew - $totalOld === 0,
            'people' => $people,
            'total' => ['old_debt' => $totalOld, 'ledger_debt' => $totalNew, 'diff' => $totalNew - $totalOld],
            'discrepancies' => $discrepancies,
            'created' => $created,
            'skipped' => $skipped,
        ];
    }

    public static function backup(PDO $pdo, ?string $path = null): string
    {
        $directory = dirname(__DIR__, 3) . '/storage/backups';
        if ($path === null || trim($path) === '') {
            $path = $directory . '/manual-sales-before-ledger-' . date('Ymd-His') . '.json';
        }
        $parent = dirname($path);
        if (!is_dir($parent) && !mkdir($parent, 0777, true) && !is_dir($parent)) {
            throw new RuntimeException('پوشهٔ پشتیبان قابل ساخت نیست.');
        }
        $tables = ['admin_manual_sale', 'admin_manual_subscription', 'admin_manual_sale_payment',
            'admin_manual_sale_price', 'admin_manual_person', 'admin_manual_subscription_person',
            'admin_manual_order_debtor', 'admin_manual_person_event'];
        $snapshot = ['created_at' => date('c'), 'redacted_columns' => ['admin_manual_subscription.link'], 'tables' => []];
        foreach ($tables as $table) {
            if (!self::tableExists($pdo, $table)) {
                continue;
            }
            $rows = $pdo->query("SELECT * FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
            if ($table === 'admin_manual_subscription') {
                foreach ($rows as &$row) {
                    if (array_key_exists('link', $row)) {
                        $row['link'] = null;
                    }
                }
                unset($row);
            }
            $snapshot['tables'][$table] = $rows;
        }
        $oldUmask = umask(0077);
        try {
            $written = file_put_contents($path, json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), LOCK_EX);
        } finally {
            umask($oldUmask);
        }
        if ($written === false) {
            throw new RuntimeException('نوشتن پشتیبان ممکن نشد.');
        }
        if (DIRECTORY_SEPARATOR !== '\\') {
            if (!@chmod($path, 0600) || ((fileperms($path) & 0777) !== 0600)) {
                throw new RuntimeException('محدودسازی دسترسی فایل پشتیبان ممکن نشد.');
            }
        }
        return $path;
    }

    private static function tableExists(PDO $pdo, string $table): bool
    {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?");
        $statement->execute([$table]);
        return (int) $statement->fetchColumn() > 0;
    }
}
