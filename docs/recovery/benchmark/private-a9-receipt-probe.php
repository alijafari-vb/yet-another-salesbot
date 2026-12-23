<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\ManualReceiptControl as Control;
use Faoxima\Admin\Reporting\ManualReceiptReadiness as Readiness;
use Faoxima\Admin\Reporting\ManualSaleReceipts as Receipts;
use Faoxima\Admin\Reporting\ManualSales;
use Faoxima\Admin\Reporting\ManualSalesDossier as Dossier;

$action = $argv[1] ?? '';
if (PHP_SAPI !== 'cli' || !in_array($action, ['freeze', 'measure', 'discard-form', 'reopen'], true)
    || !in_array(getenv('YASB_BENCH_USER'), ['yasb_a8_upgrade', 'yasb_a8_rollback'], true)) {
    exit(2);
}
define('RX_INSTALLER_RUNNING', true);
define('FAOXIMA_LAZY_MYSQLI', true);
require 'src/bootstrap.php';
require 'config.php';
restore_exception_handler();
if (!$pdo instanceof PDO || $pdo->query('SELECT CURRENT_USER()')->fetchColumn() !== getenv('YASB_BENCH_USER') . '@localhost') {
    throw new RuntimeException('Unexpected rehearsal account.');
}

function requireA9(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function ledgerProjection(PDO $pdo): array
{
    $orders = 0;
    $journal = hash_init('sha256');
    $after = '';
    do {
        $page = Readiness::inspect($pdo, $after);
        requireA9($page['blocked'] === [], 'Receipt audit has blocked orders.');
        $orders += $page['checked'];
        hash_update($journal, json_encode([$page['checked'], $page['eligible'], $page['managed'],
            $page['managed_verified'], $page['eligible_totals'], $page['managed_totals']], JSON_THROW_ON_ERROR));
        $after = $page['next'];
    } while ($after !== null);

    $wallets = hash_init('sha256');
    foreach ($pdo->query('SELECT id,Balance FROM user ORDER BY BINARY id') as $row) {
        hash_update($wallets, json_encode([$row['id'], $row['Balance']], JSON_THROW_ON_ERROR));
    }
    $ordersDigest = hash_init('sha256');
    foreach ($pdo->query('SELECT id,subscription_id,state,amount,paid_at,payment_revision,received_amount
        FROM admin_manual_sale ORDER BY BINARY id')->fetchAll(PDO::FETCH_NUM) as $row) {
        hash_update($ordersDigest, json_encode($row, JSON_THROW_ON_ERROR));
    }
    return ['orders' => $orders, 'ledger' => hash_final($journal), 'order_balances' => hash_final($ordersDigest),
        'wallets' => hash_final($wallets)];
}

function emitA9(array $result): void
{
    echo json_encode($result, JSON_THROW_ON_ERROR), PHP_EOL;
}

if ($action === 'measure') {
    requireA9(Control::generation($pdo) === null, 'The recovered writer is open.');
    emitA9(ledgerProjection($pdo));
    exit;
}
requireA9(getenv('YASB_BENCH_USER') === 'yasb_a8_upgrade', 'The rollback account is read-only.');

if ($action === 'freeze') {
    $real = ledgerProjection($pdo);
    $id = bin2hex(random_bytes(8));
    $subscription = bin2hex(random_bytes(8));
    $debtor = bin2hex(random_bytes(8));
    $pdo->prepare("INSERT INTO admin_manual_person (id,display_name,created_at) VALUES (?,'A9 rehearsal',UNIX_TIMESTAMP())")
        ->execute([$debtor]);
    $pdo->prepare("INSERT INTO admin_manual_subscription (id,panel_code,panel_name,username,created_at)
        VALUES (?,'yasb-a9','A9 rehearsal',?,UNIX_TIMESTAMP())")->execute([$subscription, $id]);
    $pdo->prepare("INSERT INTO admin_manual_sale
        (id,admin_id,panel_code,panel_name,username,gigabytes,days,amount,ip_limit,state,created_at,subscription_id)
        VALUES (?,'101','yasb-a9','A9 rehearsal',?,1,1,1000,1,'delivered',UNIX_TIMESTAMP(),?)")
        ->execute([$id, $id, $subscription]);
    $pdo->prepare("INSERT INTO admin_manual_order_debtor VALUES (?,?,?,'101',UNIX_TIMESTAMP())")
        ->execute([$id, $subscription, $debtor]);
    Control::setAccepting($pdo, false);
    Control::setAccepting($pdo, true);
    $old = Control::generation($pdo);
    requireA9(is_string($old), 'Could not open the rehearsal writer.');
    Receipts::enable($pdo, $id);
    requireA9(Receipts::receive($pdo, $id, '101', bin2hex(random_bytes(16)), 0, 300, 'cash', 'A9 seed receipt', $old),
        'The rehearsal seed receipt failed.');
    Control::setAccepting($pdo, false);
    emitA9(['real_orders' => $real['orders'], 'projection' => ledgerProjection($pdo), 'fixture' => [
        'id' => $id, 'subscription' => $subscription, 'debtor' => $debtor, 'old_generation' => $old,
    ]]);
    exit;
}

if ($action === 'discard-form') {
    Control::setAccepting($pdo, true);
    emitA9(['discarded_generation' => Control::generation($pdo)]);
    exit;
}

$fixture = json_decode((string) getenv('YASB_A9_FIXTURE'), true, flags: JSON_THROW_ON_ERROR);
$id = $fixture['id'];
$verifyAmounts = static function (int $revision, int $collected) use ($pdo, $id, $fixture): void {
    $order = ManualSales::find($pdo, $id);
    $subscription = ManualSales::subscription($pdo, $fixture['subscription']);
    $person = Dossier::person($pdo, $fixture['debtor']);
    requireA9($order !== null && (int) $order['payment_revision'] === $revision && ManualSales::collected($order) === $collected
        && (int) ($subscription['debt'] ?? -1) === 1000 - $collected
        && (int) ($person['totals']['outstanding'] ?? -1) === 1000 - $collected, 'Rehearsal balances disagree.');
};
$verifyAmounts(1, 300);
$key = bin2hex(random_bytes(16));
$submit = static fn (string $generation): bool => Receipts::receive($pdo, $id, '101', $key, 1, 40, 'cash', 'A9 restored receipt', $generation);
$mustReject = static function (string $generation) use ($submit, $verifyAmounts): void {
    try {
        $submit($generation);
        throw new RuntimeException('An obsolete form was accepted.');
    } catch (InvalidArgumentException $expected) {
        $verifyAmounts(1, 300);
    }
};
requireA9(Control::generation($pdo) === null, 'The restored writer must start paused.');
$mustReject($fixture['old_generation']);
Control::setAccepting($pdo, true);
$fresh = Control::generation($pdo);
requireA9(is_string($fresh) && !in_array($fresh, [$fixture['old_generation'], $fixture['discarded_generation']], true),
    'The restored generation must be new.');
$mustReject($fixture['old_generation']);
$mustReject($fixture['discarded_generation']);
requireA9($submit($fresh) && !$submit($fresh), 'A fresh receipt must take effect exactly once.');
$verifyAmounts(2, 340);
requireA9(Receipts::reverse($pdo, $id, '101', bin2hex(random_bytes(16)), 2, 2, 'A9 restored reversal', $fresh),
    'The fresh receipt could not be reversed.');
$verifyAmounts(3, 300);
Control::setAccepting($pdo, false);
emitA9(['paused_write_rejected' => true, 'old_form_rejected' => true, 'discarded_form_rejected' => true,
    'fresh_receipt_effects' => 1, 'reversal_balances_match' => true]);
