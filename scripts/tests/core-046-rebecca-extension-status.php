<?php

declare(strict_types=1);

use Faoxima\Cron\Runtime\CronBatches;
use Faoxima\Services\Fulfillment\WalletExtensions;
use Faoxima\Services\Panels\ManagePanel;
use Faoxima\Services\Renewal\ReservationStore;
use Faoxima\Services\Subscriptions\RebeccaAccountClaims;
use Faoxima\Services\Subscriptions\SubscriptionAccess;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionStatus;

require_once __DIR__ . '/core-045-rebecca-writer-boundaries.php';

function core046Actor(): array
{
    return ['id' => '101', 'agent' => 'f', 'maxbuyagent' => '0'];
}

function core046Order(array $invoice, string $ref): array
{
    return ['operation_id' => $ref, 'invoice_id' => $invoice['id_invoice'],
        'panel' => $invoice['Service_location'], 'kind' => 'volume', 'amount' => 1,
        'discount_code' => '', 'before' => null, 'target' => null, 'wallet_state' => 'charged'];
}

function core046Live(array $invoice, int $id, array $fields = []): array
{
    return array_replace(['id' => $id, 'username' => $invoice['username'], 'status' => 'active', 'expire' => 2100000000,
        'data_limit' => 10485760, 'used_traffic' => 512, 'lifetime_used_traffic' => 512, 'subscription_url' => '/fake/live'], $fields);
}

if (PHP_SAPI !== 'cli' || realpath($argv[0]) !== __FILE__) {
    return;
}

$pdo = core045Db('extension_status', '046');
$fixture = new Core041RebeccaFixture();
try {
    $panel = core045Setup($pdo, $fixture->origin);
    $pdo->exec("ALTER TABLE user ADD checkstatus VARCHAR(8) NOT NULL DEFAULT '0'");
    $pdo->exec("ALTER TABLE marzban_panel ADD shop_features TEXT");
    RebeccaAccountClaims::install($pdo);
    $pdo->denyDdl = true;
    $provider = new ManagePanel();

    $id = 9007199254740993;
    $invoice = core045Seed($pdo, $panel, $fixture, 'wallet-addon', 'addon-owner', $id);
    $order = core046Order($invoice, str_repeat('a', 32));
    $path = '/api/users/by-id/' . $id;
    $live = core046Live($invoice, $id);
    $before = core044Json(200, $live);
    $after = core044Json(200, array_replace($live, ['data_limit' => $live['data_limit'] + RX_PF_GIB]));
    $reserve = static fn (float $price, array $actor = []) => WalletExtensions::reserve($pdo, $actor + core046Actor(),
        $invoice['username'], $order, 'extra_user', $price, 'f', 'Fixture add-on');
    $balance = static fn () => (int) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn();
    $fixture->set([$path => $before, '/api/user/addon-owner' => $after]);
    $result = $reserve(900, ['id' => '102']);
    core043Check(!$result['ok'] && $balance() === 100000 && $fixture->calls() === [], 'Wrong actor cannot read or debit.');

    $lease = bin2hex(random_bytes(16));
    $key = ReservationStore::serviceKey('wallet-addon', '', '');
    core043Check(ReservationStore::lockAcquireExisting($pdo, $key, $lease), 'Competing writer acquired fixture lease.');
    $result = $reserve(900);
    ReservationStore::lockRelease($pdo, $key, $lease);
    core043Check(!$result['ok'] && $balance() === 100000 && $fixture->calls() === [], 'Competing lease stops wallet debit before network.');

    $wrongId = core044Json(200, core046Live($invoice, $id + 1));
    $fixture->set([$path => $wrongId, '/api/user/addon-owner' => $after]);
    $result = $reserve(900);
    core043Check(!$result['ok'] && $balance() === 100000 && $fixture->calls() === [['GET', $path]], 'An alias match cannot resolve replaced ID.');
    $fixture->clearCalls();
    $fixture->set([$path => $before]);
    $result = $reserve(100001);
    core043Check(!$result['ok'] && $result['reason'] === 'insufficient_balance' && $balance() === 100000
        && core043Writes($fixture) === [], 'Insufficient funds preserve the original wallet and provider.');
    $fixture->clearCalls();

    $funding = $reserve(900);
    core043Check($funding['ok'] && $balance() === 99100 && ($funding['order']['_rebecca']['id'] ?? '') === (string) $id,
        'Reservation records exact ID before one debit.');
    $fixture->set([$path => $before, 'PUT ' . $path => [200, '{}']]);
    // The production handlers pass their original order and receive its durable copy after dispatch.
    $execution = WalletExtensions::applyReserved($pdo, $funding['id'], '101', $order, $provider, $panel, $invoice['username'], 1);
    core043Check($execution['outcome'] === 'uncertain' && count(core043Writes($fixture)) === 1,
        'Missing typed acknowledgement retains the debit and attempted state. ' . json_encode($execution));
    $fixture->set([$path => $wrongId, '/api/user/addon-owner' => $after]);
    core043Check(!WalletExtensions::reconcileUncertain($pdo, '101', $order['operation_id'], $provider, $panel),
        'Recovery cannot settle from an alias or a different provider account.');
    $fixture->set([$path => $after]);
    $claim = RebeccaAccountClaims::forInvoice($pdo, $invoice);
    $blocked = $claim->withInvoiceWriter($invoice,
        static fn (array $current, string $lease): int => $claim->startControl($current, $lease, 'subscription_status', 'disabled'));
    core043Check(!WalletExtensions::reconcileUncertain($pdo, '101', $order['operation_id'], $provider, $panel)
        && SubscriptionInvoice::stagedPending($pdo, $invoice, ['service' => $funding['id']]) === 'service'
        && count(core043Writes($fixture)) === 1 && $balance() === 99100, 'An unrelated control journal blocks add-on readback completion.');
    $claim->finishControl($blocked, 'failed');
    core043Check(WalletExtensions::reconcileUncertain($pdo, '101', $order['operation_id'], $provider, $panel)
        && !WalletExtensions::reconcileUncertain($pdo, '101', $order['operation_id'], $provider, $panel)
        && count(core043Writes($fixture)) === 1 && $balance() === 99100
        && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE direction='debit'")->fetchColumn() === 1,
        'Same-ID recovery settles once without replay or second debit.');
    core043Check(json_decode(core045Invoice($pdo, 'wallet-addon')['user_info'], true)['panel_user_id'] === (string) $id,
        'Projection preserves the stable provider ID.');

    $id = 9007199254740994;
    $invoice = core045Seed($pdo, $panel, $fixture, 'denied-addon', 'denied-addon-owner', $id);
    $order = core046Order($invoice, str_repeat('b', 32));
    $path = '/api/users/by-id/' . $id;
    $before = core044Json(200, core046Live($invoice, $id));
    $fixture->set([$path => $before, 'PUT ' . $path => core044Json(403, ['detail' => "You're not allowed"])]);
    $funding = WalletExtensions::reserve($pdo, core046Actor(), $invoice['username'], $order, 'extra_user', 500, 'f', 'Fixture add-on');
    core043Check($funding['ok'] && $balance() === 98600, 'Typed rejection fixture reserves the normal debit.');
    $execution = WalletExtensions::applyReserved($pdo, $funding['id'], '101', $order, $provider, $panel, $invoice['username'], 1);
    core043Check($execution['outcome'] === 'refundable' && !empty($execution['result']['no_mutation']), 'Only a typed rejection is refundable.');
    for ($i = 0; $i < 2; ++$i) {
        WalletExtensions::refund($pdo, $funding['id'], core046Actor(), $execution['order'], 500, $execution['result'], 'Fixture refund');
    }
    core043Check($balance() === 99100 && count(core043Writes($fixture)) === 1
        && (int) $pdo->query("SELECT COUNT(*) FROM wallet_ledger WHERE direction='credit'")->fetchColumn() === 1,
        'Repeated refund produces exactly one matching credit.');

    $id = 9007199254740995;
    $invoice = core045Seed($pdo, $panel, $fixture, 'control-invoice', 'control-owner', $id);
    $path = '/api/users/by-id/' . $id;
    $before = core044Json(200, core046Live($invoice, $id));
    $disabled = core044Json(200, core046Live($invoice, $id, ['status' => 'disabled']));
    $aliasMatch = core044Json(200, core046Live($invoice, $id + 1, ['status' => 'disabled']));
    $fixture->set([$path => $aliasMatch, '/api/user/control-owner' => $aliasMatch]);
    core043Check(!CronBatches::rx_cron_service_target_reached($provider, $invoice, 'active', 'disabled')
        && $fixture->calls() === [['GET', $path]], 'Cron cannot project a desired state from a replaced alias.');
    $fixture->clearCalls();
    $fixture->set([$path => $before, 'PUT ' . $path => [200, '{}']]);
    $first = SubscriptionStatus::change($pdo, $provider, $invoice, 'disabled', true);
    core043Check($first['code'] !== 200 && count(core043Writes($fixture)) === 1
        && core045Invoice($pdo, 'control-invoice')['Status'] === 'active', 'Uncertain status is not projected.');
    $fixture->set([$path => $disabled]);
    $done = SubscriptionStatus::change($pdo, $provider, $invoice, 'disabled', true);
    core043Check($done['code'] === 200 && core045Invoice($pdo, 'control-invoice')['Status'] === 'disablebyadmin'
        && count(core043Writes($fixture)) === 1, 'Status recovers on the original ID without repeating PUT.');

    $id = 9007199254740997;
    $invoice = core045Seed($pdo, $panel, $fixture, 'rotation-invoice', 'rotation-owner', $id);
    $path = '/api/users/by-id/' . $id;
    $before = core044Json(200, core046Live($invoice, $id));
    $rotated = core044Json(200, core046Live($invoice, $id, ['subscription_url' => '/fake/rotated']));
    $fixture->set([$path => [$before, $before, $rotated, $rotated], 'POST ' . $path . '/revoke_sub' => $rotated]);
    $result = SubscriptionAccess::rotate($pdo, $provider, $invoice, $panel);
    core043Check($result['status'] === 'successful' && ($result['panel_user_id'] ?? null) === (string) $id
        && count(core043Writes($fixture)) === 1 && core045Invoice($pdo, 'rotation-invoice')['subscription_token'] !== null,
        'Verified rotation writes one by-ID revoke and one exact token projection.');
    $result = SubscriptionAccess::rotate($pdo, $provider, $invoice, $panel);
    core043Check($result['status'] !== 'successful' && count(core043Writes($fixture)) === 1, 'Stale token snapshot cannot repeat rotation.');

    echo "CORE-046 extension and status boundaries passed\n";
} finally {
    $fixture->stop();
}
