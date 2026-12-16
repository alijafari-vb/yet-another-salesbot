<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualSales;
use Yasb\RecoverySpike\LegacyDossier;
use Yasb\RecoverySpike\ReceiptLedger;

require_once __DIR__ . '/LegacyDossier.php';
require_once __DIR__ . '/ReceiptLedger.php';

function checkMigratedManualDossier(PDO $pdo): void
{
    $sale = 'a100000000000001';
    $renewal = 'a100000000000002';
    $other = 'a100000000000003';
    $unassigned = 'a100000000000004';
    $badJournal = 'a100000000000005';
    $legacy = $pdo->prepare("INSERT INTO admin_manual_sale
        (id,admin_id,customer_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at)
        VALUES (?,'10','20','r1','Rebecca Fixture','projection',10,10,?,2,'delivered',?)");
    $legacy->execute([$sale, 780000, 1700000010]);
    $legacy->execute([$other, 120000, 1700000020]);
    $legacy->execute([$badJournal, 100000, 1700000030]);
    ManualSales::install($pdo);

    // One subscription contains a renewal and an unassigned order.
    $legacy->execute([$renewal, 450000, 1700000040]);
    $legacy->execute([$unassigned, 55000, 1700000050]);
    $pdo->prepare("UPDATE admin_manual_sale SET subscription_id=?, order_kind='renew' WHERE id IN (?, ?)")
        ->execute([$sale, $renewal, $unassigned]);
    ManualSales::changePayment($pdo, $sale, '10', 0, true, 'Historical bank reference');
    ManualSales::changePayment($pdo, $sale, '10', 1, false, 'Historical cancellation');
    ManualSales::changePayment($pdo, $renewal, '10', 0, true, 'Original renewal payment');
    ManualSales::changeAmount($pdo, $renewal, '10', 1, 420000, 'Reviewed renewal price');
    ManualSales::changePayment($pdo, $renewal, '10', 3, true, 'Corrected renewal payment');
    $pdo->prepare('UPDATE admin_manual_sale SET paid_at=1700000060 WHERE id=?')->execute([$badJournal]);

    foreach (['schema.sql', 'projection.sql'] as $schema) {
        foreach (explode(';', (string) file_get_contents(__DIR__ . '/' . $schema)) as $sql) {
            if (trim($sql) !== '') {
                $pdo->exec($sql);
            }
        }
    }
    $owner = $pdo->prepare('INSERT INTO recovery_subscription_owner VALUES (1, ?, 208)');
    foreach ([$sale, $other, $badJournal] as $subscription) {
        $owner->execute([$subscription]);
    }

    $dossier = new LegacyDossier($pdo);
    $ledger = new ReceiptLedger($pdo);
    $assertRefusal = static function (string $expected, callable $operation): void {
        try {
            $operation();
        } catch (DomainException $error) {
            checkSale($error->getMessage() === $expected, 'Wrong recovery rejection: ' . $error->getMessage());
            return;
        }
        throw new RuntimeException('Missing recovery rejection: ' . $expected);
    };

    // The source is intentionally ambiguous: all customer IDs are the same.
    // These are reviewed bindings, separate from the current subscription owner.
    $bindings = [
        $sale => ['subscription' => $sale, 'debtor' => 208],
        $renewal => ['subscription' => $sale, 'debtor' => 208],
        $other => ['subscription' => $other, 'debtor' => 761],
    ];
    $snapshot = static fn (): array => array_map(
        static fn (string $id): array => [ManualSales::find($pdo, $id), ManualSales::history($pdo, $id)],
        [$sale, $renewal, $other, $unassigned, $badJournal],
    );
    $sourceBefore = $snapshot();
    $assertRefusal('legacy_settlement_without_receipt', fn () => $dossier->import(1, [
        $sale => $bindings[$sale], $badJournal => ['subscription' => $badJournal, 'debtor' => 208],
    ]));
    foreach (['manual_orders', 'receipt_events', 'recovery_legacy_order'] as $table) {
        checkSale((int) $pdo->query("SELECT COUNT(*) FROM $table")->fetchColumn() === 0, 'Rejected batch rolls back ' . $table);
    }
    $setLegacyAmount = $pdo->prepare('UPDATE admin_manual_sale SET amount=? WHERE id=?');
    $setLegacyAmount->execute(['18446744073709551615', $badJournal]);
    $assertRefusal('legacy_amount_requires_review', fn () => $dossier->import(1, [
        $badJournal => ['subscription' => $badJournal, 'debtor' => 208],
    ]));
    $setLegacyAmount->execute([100000, $badJournal]);

    checkSale($dossier->import(1, $bindings) === 3 && $dossier->import(1, $bindings) === 0, 'Reviewed import is repeatable');
    $assertRefusal('legacy_order_requires_review', fn () => $dossier->import(1, [$renewal => ['subscription' => $other, 'debtor' => 208]]));
    $assertRefusal('legacy_source_changed', fn () => $dossier->import(1, [$renewal => ['subscription' => $sale, 'debtor' => 761]]));
    $assertRefusal('legacy_source_changed', fn () => $dossier->import(2, $bindings));

    $oldSubscription = ManualSales::subscription($pdo, $sale);
    $firstOrders = $dossier->orders(1, 208);
    $legacyOrders = ManualSales::listing($pdo, 'all', 0, subscription: $sale);
    checkSale(array_column($firstOrders, 'id') === [$sale, $renewal]
        && array_column($dossier->orders(1, 761), 'id') === [$other]
        && $dossier->orders(2, 208) === [], 'Debtor attribution excludes unreviewed orders and isolates tenant');
    checkSale(count($legacyOrders) === 3 && (int) $oldSubscription['booked'] === 1255000
        && (int) $oldSubscription['collected'] === 420000 && (int) $oldSubscription['debt'] === 835000,
        'Legacy panel subscription includes the unassigned delivered order');
    $independent = $pdo->prepare('SELECT CAST(SUM(amount) AS CHAR) AS received FROM admin_manual_sale_payment WHERE sale_id IN (?, ?)');
    $independent->execute([$sale, $renewal]);
    checkSale((int) $independent->fetchColumn() === array_sum(array_column($firstOrders, 'received'))
        && array_sum(array_column($firstOrders, 'billed')) + 55000 === (int) $oldSubscription['booked']
        && array_sum(array_column($firstOrders, 'balance')) + 55000 === (int) $oldSubscription['debt'],
        'Historical journal and panel totals reconcile, with 55000 still unassigned');
    $historical = ManualSales::history($pdo, $renewal)[0];
    $imported = $pdo->prepare('SELECT amount, actor_id, occurred_at, reason FROM receipt_events WHERE tenant_id=1 AND command_key=?');
    $imported->execute(["legacy:$renewal:{$historical['revision']}"]);
    checkSale(array_map('strval', $imported->fetch(PDO::FETCH_ASSOC)) === [
        'amount' => (string) $historical['amount'], 'actor_id' => (string) $historical['actor_id'],
        'occurred_at' => (string) $historical['occurred_at'], 'reason' => $historical['reason'],
    ], 'Legacy receipt amount, actor, date and reason are preserved');

    $transfer = $pdo->prepare('UPDATE recovery_subscription_owner SET owner_id=761 WHERE tenant_id=1 AND subscription_id=?');
    $pdo->beginTransaction();
    $transfer->execute([$sale]);
    checkSale((int) $dossier->orders(1, 208)[0]['owner_id'] === 761, 'Uncommitted ownership update is visible to the writer');
    $pdo->rollBack();
    checkSale($dossier->orders(1, 208) === $firstOrders, 'Rolled-back transfer restores the previous projection');
    $transfer->execute([$sale]);
    $transferred = $dossier->orders(1, 208);
    checkSale(array_column($transferred, 'id') === [$sale, $renewal]
        && (int) $transferred[0]['owner_id'] === 761 && (int) $transferred[0]['debtor_id'] === 208
        && array_column($transferred, 'balance') === array_column($firstOrders, 'balance')
        && array_column($dossier->orders(1, 761), 'id') === [$other], 'Transfer retains historical debtor and both balances');

    $operator = ['id_admin' => '10', 'rule' => 'administrator'];
    $support = ['id_admin' => '11', 'rule' => 'support'];
    $assertRefusal('receipt_operator_required', fn () => $ledger->receive(1, $sale, 'denied', 80000, $support, 'bank_transfer', 'Support'));
    $assertRefusal('invalid_method', fn () => $ledger->receive(1, $sale, 'denied', 80000, $operator, 'legacy_unknown', 'Unknown'));
    $assertRefusal('invalid_reason', fn () => $ledger->reverse(1, $sale, 'denied', 'new-receipt', $operator, ''));
    checkSale($ledger->receive(1, $sale, 'new-receipt', 80000, $operator, 'bank_transfer', 'Reviewed bank receipt') === [
        'recorded' => true, 'balance' => 700000,
    ], 'Authorized partial receipt changes only the migrated balance');
    checkSale($ledger->receive(1, $sale, 'new-receipt', 80000, $operator, 'bank_transfer', 'Reviewed bank receipt')['recorded'] === false,
        'Exact audited receipt replay is inert');
    $assertRefusal('idempotency_conflict', fn () => $ledger->receive(1, $sale, 'new-receipt', 80000, $operator, 'cash', 'Reviewed bank receipt'));
    checkSale($ledger->reverse(1, $sale, 'undo-receipt', 'new-receipt', $operator, 'Duplicate bank confirmation') === [
        'recorded' => true, 'balance' => 780000,
    ], 'Reversal restores the migrated balance with its own reason');
    $audit = $pdo->query("SELECT actor_id, method, reason FROM receipt_events WHERE tenant_id=1 AND command_key='undo-receipt'")->fetch(PDO::FETCH_ASSOC);
    checkSale($audit === ['actor_id' => '10', 'method' => 'bank_transfer', 'reason' => 'Duplicate bank confirmation']
        && (int) $pdo->query("SELECT COUNT(*) FROM receipt_events WHERE method='legacy_unknown'")->fetchColumn() === 5,
        'Reversal retains original method, records actor and reason, and no method is invented for history');
    checkSale($dossier->import(1, $bindings) === 0 && $dossier->orders(1, 208) === $transferred
        && (int) $pdo->query('SELECT COUNT(*) FROM receipt_events')->fetchColumn() === 7
        && $snapshot() === $sourceBefore, 'Re-import retains both new events without changing the source or totals');

    echo "M01.2 manual dossier: legacy panel reconciliation, rollback, debt attribution and audited receipts passed.\n";
}
