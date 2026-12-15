<?php

declare(strict_types=1);

use Faoxima\Services\Fulfillment\ProviderState;
use Faoxima\Services\Fulfillment\SubscriptionRefunds;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\Plans;
use Faoxima\Services\Renewal\ProviderRenewal;
use Faoxima\Services\Renewal\ReservationExecution;
use Faoxima\Services\Renewal\WalletRenewal;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims as Claims;
use Faoxima\Services\Subscriptions\SubscriptionCleanup;
use Faoxima\Services\Subscriptions\SubscriptionTransfer;

require_once __DIR__ . '/core-045-rebecca-writer-boundaries.php';

function core045User(string $name, int $id, array $fields = []): array
{
    return array_replace(['id' => $id, 'username' => $name, 'status' => 'active', 'expire' => 2100000000,
        'data_limit' => 10485760, 'used_traffic' => 0, 'lifetime_used_traffic' => 500, 'subscription_url' => '/fake/' . $name], $fields);
}

$pdo = core045Db('lifecycle');
$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    Claims::install($pdo);
    $when = time() + 300;
    $selection = ['policy' => 'reset_all', 'conditions' => ['date'], 'date_at' => $when];
    $pdo->prepare('UPDATE marzban_panel SET reservation_settings=? WHERE id=1')->execute([json_encode($selection)]);
    $pdo->denyDdl = true;
    $provider = new ManagePanel();

    // A real wallet reservation supplies the immutable invoice reference to the common renewal entry.
    $name = 'wallet-fixture';
    $id = 9007199254740993;
    $invoice = core045Seed($pdo, $panel, $fixture, 'wallet-1', $name, $id);
    $before = core045User($name, $id);
    $snapshot = ProviderState::snapshotFromDatauser($before, 'rebecca');
    $plan = Plans::renewalCompute(time(), 'reset_all', true, $snapshot, 1, 15, ['panel_type' => 'rebecca', 'pending_supported' => true]);
    core043Check($plan['ok'], 'Fixture renewal plan should be valid.');
    $after = array_replace($before, ['data_limit' => $plan['data_limit'], 'expire' => $plan['expire']]);
    $path = '/api/users/by-id/' . $id;
    $readBefore = core044Json(200, $before);
    $readAfter = core044Json(200, $after);
    $fixture->set([$path => [$readBefore, $readBefore, $readBefore, $readBefore, $readAfter, $readAfter, $readAfter],
        'PUT ' . $path => $readAfter]);
    $ref = str_repeat('a', 32);
    $funding = WalletRenewal::reserve($pdo, ['id' => '101', 'agent' => 'f', 'maxbuyagent' => '0'], $invoice, $ref, 900, '', 'fixture');
    core043Check($funding['ok'] && WalletRenewal::claim($pdo, $funding), 'Actual wallet reserve and claim established.');
    core043Check(($funding['order']['_rebecca']['id'] ?? null) === (string) $id
        && ($funding['order']['_rebecca']['actor'] ?? null) === '101', 'Wallet reserve keeps exact durable provider and actor proof.');
    $options = ['source' => 'wallet', 'ref' => $ref, 'op_id' => $ref, 'id_user' => '101'];
    $product = ['code_product' => 'custom_volume', 'Volume_constraint' => 1, 'Service_time' => 15];
    $changedPanel = array_replace($panel, ['type' => 'marzban']);
    $callsBeforeChange = $fixture->calls();
    $change = ProviderRenewal::apply($provider, $changedPanel, $product, $name, $plan, $options);
    core043Check(!empty($change['no_mutation']) && $fixture->calls() === $callsBeforeChange,
        'A staged wallet reservation cannot dispatch through a substituted provider type.');
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim TO withdrawn_rebecca_fixture');
    $pdo->denyDdl = true;
    try {
        $withdrawn = ProviderRenewal::apply($provider, $panel, $product, $name, $plan, $options);
        core043Check(!empty($withdrawn['no_mutation']) && $fixture->calls() === $callsBeforeChange,
            'An admitted wallet intent stays fenced if the optional claim table is withdrawn.');
    } finally {
        $pdo->denyDdl = false;
        $pdo->exec('RENAME TABLE withdrawn_rebecca_fixture TO rebecca_account_claim');
        $pdo->denyDdl = true;
    }
    $result = ProviderRenewal::apply($provider, $panel, $product, $name, $plan, $options);
    core043Check(!empty($result['rx_renewal']['verified']), 'A real wallet renewal verified on the original ID. ' . json_encode($result));
    core043Check(WalletRenewal::result($pdo, $funding, ProviderRenewal::walletRenewalOutcome($result), true, $result), 'Wallet outcome settled.');
    $mutations = core043Writes($fixture);
    core043Check(count($mutations) === 1 && $mutations[0][0] === 'PUT' && $mutations[0][1] === $path
        && (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === 99100
        && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE direction='debit'")->fetchColumn() === 1
        && json_decode(core045Invoice($pdo, 'wallet-1')['user_info'], true)['panel_user_id'] === (string) $id, 'One debit, one exact mutation, provider identity retained. ' . json_encode([
            $mutations, core045Invoice($pdo, 'wallet-1')['user_info'],
            $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn(),
            $pdo->query("SELECT direction,amount FROM wallet_ledger")->fetchAll(PDO::FETCH_ASSOC),
        ]));

    $name = 'queue-fixture';
    $id = 9007199254741003;
    core045Seed($pdo, $panel, $fixture, 'queue-1', $name, $id);
    $before = core045User($name, $id);
    $path = '/api/users/by-id/' . $id;
    $fixture->set([$path => core044Json(200, $before)]);
    $pdo->exec("INSERT INTO cancel_service (id_invoice,id_user,username,status) VALUES ('queue-1','101','queue-fixture','waiting')");
    $blocked = $provider->extend('رزرو اشتراک', 1, 15, $name, 'custom_volume', $panel['code_panel'], null,
        ['selected_invoice' => 'queue-1', 'id_user' => '101', 'source' => 'admin', 'ref' => 'queue-fixture']);
    core043Check(($blocked['code'] ?? null) === 'renewal_in_progress'
        && (int) $pdo->query("SELECT COUNT(*) FROM queued_renewal WHERE id_invoice='queue-1'")->fetchColumn() === 0,
        'An open refund blocks reservation registration before a queue row can be created.');
    $pdo->exec("UPDATE cancel_service SET status='reject' WHERE id_invoice='queue-1'");
    $queued = $provider->extend('رزرو اشتراک', 1, 15, $name, 'custom_volume', $panel['code_panel'], null,
        ['selected_invoice' => 'queue-1', 'id_user' => '101', 'source' => 'admin', 'ref' => 'queue-fixture']);
    $stored = $pdo->query("SELECT * FROM queued_renewal WHERE id_invoice='queue-1'")->fetch(PDO::FETCH_ASSOC);
    core043Check(!empty($queued['queued']) && $stored !== false
        && (json_decode($stored['fulfillment'], true)['_rebecca_provider_id'] ?? null) === (string) $id
        && core043Writes($fixture) === [], 'Queued renewal registers a durable ID before provider writes. ' . json_encode($queued));
    $fixture->clearCalls();
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE rebecca_account_claim TO withdrawn_queue_fixture');
    $pdo->denyDdl = true;
    $withdrawnQueue = ReservationExecution::reservationProcessRow($pdo, $provider, $stored, $when);
    core043Check($withdrawnQueue['outcome'] !== 'applied' && $fixture->calls() === [],
        'The recorded queue cannot fall back to an alias after claim storage is withdrawn.');
    $pdo->denyDdl = false;
    $pdo->exec('RENAME TABLE withdrawn_queue_fixture TO rebecca_account_claim');
    $pdo->denyDdl = true;
    $stored = $pdo->query("SELECT * FROM queued_renewal WHERE id_invoice='queue-1'")->fetch(PDO::FETCH_ASSOC);
    $when = max($when, (int) $stored['next_attempt_at']);
    $afterPlan = Plans::renewalCompute($when, 'reset_all', false, ProviderState::snapshotFromDatauser($before, 'rebecca'), 1, 15,
        ['panel_type' => 'rebecca', 'pending_supported' => true]);
    $readBefore = core044Json(200, $before);
    $readAfter = core044Json(200, array_replace($before, ['data_limit' => $afterPlan['data_limit'], 'expire' => $afterPlan['expire']]));
    $fixture->set([$path => $readBefore, 'PUT ' . $path => [200, '{}']]);
    $result = ReservationExecution::reservationProcessRow($pdo, $provider, $stored, $when);
    core043Check($result['outcome'] === 'reconciling' && count(core043Writes($fixture)) === 1,
        'The queued worker holds an uncertain result after one attempted provider write.');
    $stored = $pdo->query("SELECT * FROM queued_renewal WHERE id_invoice='queue-1'")->fetch(PDO::FETCH_ASSOC);
    $fixture->set([$path => $readAfter]);
    $result = ReservationExecution::reservationProcessRow($pdo, $provider, $stored, (int) $stored['next_attempt_at']);
    $writes = core043Writes($fixture);
    core043Check($result['outcome'] === 'applied' && count($writes) === 1 && $writes[0][1] === $path
        && ($result['after']['data_limit'] ?? null) === $afterPlan['data_limit'],
        'A new queue claim verifies the original ID and operation without repeating the write. ' . json_encode($result));

    // A POST reset reply may be lost. Retry can verify the exact reset and send only the next phase.
    $name = 'reset-fixture';
    $id = 9007199254740995;
    $invoice = core045Seed($pdo, $panel, $fixture, 'reset-1', $name, $id);
    $path = '/api/users/by-id/' . $id;
    $before = core045User($name, $id, ['used_traffic' => 500]);
    $reset = array_replace($before, ['used_traffic' => 0]);
    $plan = Plans::renewalCompute(time(), 'reset_all', true, ProviderState::snapshotFromDatauser($before, 'rebecca'), 1, 15,
        ['panel_type' => 'rebecca', 'pending_supported' => true]);
    $after = array_replace($reset, ['data_limit' => $plan['data_limit'], 'expire' => $plan['expire']]);
    $fixture->set([$path => core044Json(200, $before), 'POST ' . $path . '/reset' => [200, '{}']]);
    $opts = ['username' => $name, 'source' => 'admin', 'op_id' => str_repeat('b', 32), 'ref' => 'reset-fixture'];
    $pending = $provider->applyRenewalPlan($panel, $before, $invoice, [], $plan, $opts);
    core043Check(!empty($pending['pending_verification']) && count(core043Writes($fixture)) === 1, 'A partial reset remains pending after a malformed acknowledgement.');
    core043Check(!Claims::forPanel($pdo, $panel)->archiveInvoice($invoice, 'removebyadmin')
        && count(core043Writes($fixture)) === 1, 'An unresolved renewal keeps a competing archive from sending DELETE.');
    $verifiedReset = core044Json(200, $reset);
    $verifiedAfter = core044Json(200, $after);
    $fixture->set([$path => [$verifiedReset, $verifiedReset, $verifiedReset, $verifiedAfter, $verifiedAfter],
        'PUT ' . $path => $verifiedAfter]);
    $result = $provider->applyRenewalPlan($panel, $reset, $invoice, [], $plan, $opts + ['resume' => true]);
    $writes = core043Writes($fixture);
    core043Check(!empty($result['rx_renewal']['verified']) && count($writes) === 2 && $writes[1][0] === 'PUT', 'Recovery advances to modify without resending the reset. ' . json_encode($result));

    // Transfer is journaled before rotating and preserves the invoice ID and claim.
    $name = 'transfer-fixture';
    $id = 9007199254740997;
    $invoice = core045Seed($pdo, $panel, $fixture, 'transfer-1', $name, $id);
    $path = '/api/users/by-id/' . $id;
    $before = core044Json(200, core045User($name, $id));
    $after = core044Json(200, core045User($name, $id, ['subscription_url' => '/fake/rotated']));
    $fixture->set([$path => [$before, $before, $before, $after], 'POST ' . $path . '/revoke_sub' => $after]);
    $result = SubscriptionTransfer::toUser($pdo, $provider, $invoice, '101', '102');
    core043Check($result === '' && core045Invoice($pdo, 'transfer-1')['id_user'] === '102'
        && count(core043Writes($fixture)) === 1 && core043Writes($fixture)[0][1] === $path . '/revoke_sub',
        'Transfer rotates the exact account once and writes the new owner. ' . $result);

    // Cleanup can resume using only typed absence of the original ID.
    $name = 'cleanup-fixture';
    $id = 9007199254740999;
    $invoice = core045Seed($pdo, $panel, $fixture, 'cleanup-1', $name, $id);
    $path = '/api/users/by-id/' . $id;
    $expired = core044Json(200, core045User($name, $id, ['status' => 'expired', 'expire' => time() - 172800]));
    $GLOBALS['setting']['panel_curl_timeout'] = 5;
    $fixture->set([$path => $expired, 'DELETE ' . $path => [200, '{}', 5300000]]);
    $flags = ['remove' => true, 'remove_volume' => false];
    $settings = ['removedayc' => 1];
    $result = SubscriptionCleanup::process($pdo, $provider, $invoice, 'rebecca', $flags, $settings);
    core043Check($result === 'retry' && count(core043Writes($fixture)) === 1 && core045Invoice($pdo, 'cleanup-1')['Status'] === 'active',
        'Cleanup holds local status during an uncertain delete. ' . $result);
    $fixture->set([$path => [404, '{"detail":"User not found"}']]);
    // A changed journal identity must not permit provider access or local archival.
    $savedJournal = core045Invoice($pdo, 'cleanup-1')['notifctions'];
    $staleJournal = json_decode($savedJournal, true, flags: JSON_THROW_ON_ERROR);
    $staleJournal['automatic_cleanup']['_rebecca']['actor'] = 'mismatched-fixture-actor';
    $journalUpdate = $pdo->prepare("UPDATE invoice SET notifctions=? WHERE id_invoice='cleanup-1'");
    $journalUpdate->execute([json_encode($staleJournal, JSON_THROW_ON_ERROR)]);
    $callsBeforeRecovery = $fixture->calls();
    $result = SubscriptionCleanup::process($pdo, $provider, core045Invoice($pdo, 'cleanup-1'), 'rebecca', $flags, $settings);
    core043Check($result === 'skipped' && $fixture->calls() === $callsBeforeRecovery
        && core045Invoice($pdo, 'cleanup-1')['Status'] === 'active',
        'Cleanup refuses a mismatched recovery journal without any provider access.');
    $journalUpdate->execute([$savedJournal]);
    $result = SubscriptionCleanup::process($pdo, $provider, core045Invoice($pdo, 'cleanup-1'), 'rebecca', $flags, $settings);
    core043Check($result === 'removeTime' && count(core043Writes($fixture)) === 1, 'Cleanup reconciles by ID and does not send a second DELETE. ' . $result);

    // A stale local binding cannot be used to approve or credit a refund.
    $name = 'refund-fixture';
    $id = 9007199254741001;
    $invoice = core045Seed($pdo, $panel, $fixture, 'refund-1', $name, $id);
    $path = '/api/users/by-id/' . $id;
    $pdo->prepare("INSERT INTO cancel_service (id_invoice,id_user,username,status,panel_user_id) VALUES ('refund-1','101',?,'waiting',?)")
        ->execute([$name, (string) $id]);
    $request = (int) $pdo->lastInsertId();
    $pdo->exec("UPDATE invoice SET user_info=JSON_SET(user_info,'$.panel_user_id','333') WHERE id_invoice='refund-1'");
    $result = SubscriptionRefunds::approve($pdo, $provider, $request, 400, false, 'admin');
    core043Check($result['status'] !== 'refunded' && $fixture->calls() === []
        && (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === 99100, 'Stale ID cannot read, delete or refund.');
    $pdo->prepare("UPDATE invoice SET user_info=? WHERE id_invoice='refund-1'")->execute([$invoice['user_info']]);
    $live = core044Json(200, core045User($name, $id));
    $fixture->set([$path => [$live, $live, $live, [404, '{"detail":"User not found"}']], 'DELETE ' . $path => [200, '{}']]);
    $result = SubscriptionRefunds::approve($pdo, $provider, $request, 400, false, 'admin');
    core043Check($result['status'] === 'refunded' && count(core043Writes($fixture)) === 1
        && (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === 99500, 'One exact delete before the authorized credit. ' . json_encode($result));
    core043Check(SubscriptionRefunds::approve($pdo, $provider, $request, 400, false, 'admin')['status'] === 'closed'
        && count(core043Writes($fixture)) === 1
        && (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === 99500, 'Refund replay neither writes remotely nor credits the wallet.');

    echo "CORE-045 lifecycle passed\n";
} finally {
    $fixture->stop();
}
