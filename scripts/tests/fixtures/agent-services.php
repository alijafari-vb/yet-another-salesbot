<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\SellerEnrollment;
use Faoxima\Wallet\Ledger\Ledger;
use Faoxima\Payments\Fulfillment\Store;

// Continue the approved main account. No publication or seller membership is created.
$GLOBALS['usernamebot'] = 'PrimaryFixtureBot';
check((int) $scalar('SELECT COUNT(*) FROM seller_bot_registry WHERE owner_id=420001') === 0
    && (int) $scalar('SELECT COUNT(*) FROM seller_shop_draft') === 0, 'Fixture must have no registered shop');
$agentApi = static fn ($params, $expected = 200) =>
    $gatewayRequest('POST', ['actions' => 'agent_services'] + $params, $buyerSession, $expected)['obj'] ?? [];
$agentWeb = static fn ($params) => SellerEnrollment::transact($pdo, ['id' => $owner, 'revision' => 1],
    ['agentScope' => [21, 'primary', '123'], 'source' => 21], 'seller-agent', $params);
$list = ['operation' => 'list'];
$pdo->exec("UPDATE user SET maxbuyagent='off' WHERE id=420001");
$start = $agentApi($list);
check(($start['recharge'] ?? '') === 'https://t.me/PrimaryFixtureBot?startapp=agent_recharge', 'Main recharge destination');
check($start['available'] === 0 && $start['offers'][0]['price'] === 54000 && $agentWeb($list) === $start, 'Main agent catalog');
$agentApi($list + ['user_id' => '420002'], 409);
$preview = $agentWeb(['operation' => 'preview', 'quantity' => '2', 'offer' => 'standard'])['preview'];
check($preview['total'] === 108000 && $balance() === 0, 'Main group preview');
$confirmAgent = ['operation' => 'confirm', 'reference' => $preview['reference']];
$chargeAgent = static fn ($amount, $key) => Store::tx($pdo, static fn () =>
    Ledger::creditWithLedger($pdo, '420001', $amount, 'charge', 'fixture', $key, 'Payment_report', $key));
$chargeAgent(60000, 'agent-test-one');
$agentApi($confirmAgent, 409);
check($balance() === 60000 && !$agentWeb($list)['items'], 'Insufficient balance left a partial group');
$chargeAgent(90000, 'agent-test-two');
$pdo->exec("UPDATE user SET agent='n2' WHERE id=420001");
check($agentApi($list)['offers'][0]['price'] === 49000, 'Tier tariff');
$agentApi($confirmAgent, 409);
$pdo->exec("UPDATE user SET agent='n' WHERE id=420001");
// Two independent ingress workers try the same confirmation before a third replay from web.
$clients = [];
$multi = curl_multi_init();
$parallelGateway = static function ($client, $path) use (&$clients, $multi, $listeners): void {
    curl_setopt($client, CURLOPT_URL, $listeners[count($clients)] . $path);
    curl_multi_add_handle($multi, $client);
    $clients[] = $client;
};
$agentApi($confirmAgent);
$agentApi($confirmAgent);
$parallelGateway = null;
do {
    check(curl_multi_exec($multi, $running) === CURLM_OK, 'Agent confirmation transport');
    if ($running) curl_multi_select($multi, 0.1);
} while ($running);
$results = [];
foreach ($clients as $client) {
    check(curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 200, 'Agent concurrent confirmation failed');
    $results[] = json_decode(curl_multi_getcontent($client), true, 16, JSON_THROW_ON_ERROR)['obj'];
    curl_multi_remove_handle($multi, $client);
}
check(count($results) === 2 && $results[0] === $results[1], 'Agent confirmation diverged');
$pending = $results[0];
$bot('requestagent');
check(str_contains($last()['text'], '108,000') && str_contains($last()['text'], '42,000'), 'Bot did not show wallet reservations');
check(count($pending['items']) === 2 && $pending['reserved'] === 108000 && $pending['available'] === 42000
    && $agentWeb($confirmAgent) === $pending && $balance() === 42000, 'Cross-channel replay');
$deliverAgent = static function ($item) use ($pdo): void {
    [$exit] = cli('scripts/checkout-delivery.php', '21', $item);
    if ($exit === 3) {
        $pdo->prepare('UPDATE checkout_seller_delivery_lease SET expires_at=0 WHERE invoice_id=UNHEX(?)')->execute([$item]);
        [$exit] = cli('scripts/checkout-delivery.php', '21', $item);
    }
    check($exit === 0, 'Main agent delivery');
};
$deliverAgent($pending['items'][0]['id']);
$partial = $agentWeb($list);
check($partial['reserved'] === 54000 && $partial['available'] === 42000 && $partial['items'][0]['link']
    && !$partial['items'][1]['link'], 'Group held wrong amount during partial delivery');
$deliverAgent($pending['items'][1]['id']);
$done = $agentApi($list);
check($done['reserved'] === 0 && $done['available'] === 42000 && count(array_filter(array_column($done['items'], 'link'))) === 2,
    'Delivered wholesale links or reserved balance');
$sourceAgent = $done['items'][0]['id'];
$panelState = json_decode(file_get_contents($statePath), true, 16, JSON_THROW_ON_ERROR);
$panelState['alpha']['accounts'][$sourceAgent]['used_traffic'] = 3221225472;
file_put_contents($statePath, json_encode($panelState, JSON_THROW_ON_ERROR));
$agentApi(['operation' => 'refresh', 'source' => str_repeat('0', 32)], 409);
$usage = $agentApi(['operation' => 'refresh', 'source' => $sourceAgent]);
check($usage['items'][0]['used'] === 3221225472 && $usage['items'][0]['limit'] === 10737418240
    && $balance() === 42000, 'Live usage lookup or wallet changed');
$renewAgent = ['operation' => 'preview', 'quantity' => '1', 'offer' => 'standard', 'source' => $sourceAgent];
$agentApi(['source' => str_repeat('0', 32)] + $renewAgent, 409);
$renewal = $agentApi($renewAgent)['preview'];
$staleAgent = $agentWeb($renewAgent)['preview'];
check($renewal['total'] === 28000, 'Renewal tariff');
$extend = $agentWeb(['operation' => 'confirm', 'reference' => $renewal['reference']]);
$deliverAgent($extend['items'][0]['id']);
$agentApi(['operation' => 'confirm', 'reference' => $staleAgent['reference']], 409);
$finalAgent = $agentWeb($list);
check($finalAgent['items'][1]['expiry'] === $done['items'][0]['expiry'] + 30 * 86400
    && $finalAgent['reserved'] === 0 && $balance() === 14000
    && (int) $scalar("SELECT SUM(amount) FROM wallet_ledger WHERE id_user='420001' AND ref_table='checkout_seller_invoice'") === 136000,
    'Agent wallet reconciliation or extension');
$pdo->exec("UPDATE user SET maxbuyagent='40000' WHERE id=420001");
$one = $agentApi(['operation' => 'preview', 'quantity' => '1', 'offer' => 'standard']);
check($one['available'] === 54000, 'Personal debt limit');
$single = $agentWeb(['operation' => 'confirm', 'reference' => $one['preview']['reference']]);
$deliverAgent($single['items'][0]['id']);
$finalAgent = $agentApi($list);
check($balance() === -40000 && $finalAgent['available'] === 0 && $finalAgent['reserved'] === 0
    && count($finalAgent['items']) === 4 && $finalAgent['items'][0]['link'], 'Single purchase at credit boundary');
require __DIR__ . '/agent-shop.php';
$finalAgent = $agentApi($list);
$pdo->exec("UPDATE user SET expire='1' WHERE id=420001");
$agentApi($list, 409);
$pdo->exec("UPDATE user SET expire=NULL,agent='f' WHERE id=420001");
$agentApi($list, 409);
$pdo->exec("UPDATE user SET agent='n' WHERE id=420001");
$pdo->exec("DELETE FROM storefront_auth_grant WHERE tenant_id=21 AND telegram_customer='420001'");
try {
    $agentWeb($list);
    throw new RuntimeException('Revoked grant still exposed services');
} catch (DomainException) {
}
check($agentApi($list) === $finalAgent, 'Web revocation changed the Telegram account');
echo "Agent without shop passed: tier, credit, charge, batch, rollback, replay, links, renewal and revocation.\n";
