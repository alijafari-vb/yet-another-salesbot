<?php

declare(strict_types=1);

use Faoxima\Admin\Agents\AgentRequests;
use Faoxima\Api\Runtime\StorefrontAccounts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CustomerWallet;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Gateway\AgentNotices;

// Included only by the disposable primary checkout fixture. The Telegram relay is local.
$pdo->exec("UPDATE setting SET statusagentrequest='onrequestagent',agentreqprice='50000'");
$pdo->exec("UPDATE user SET Balance=50000,agent='f',step='home' WHERE id=420001");
$pdo->exec("INSERT INTO shopSetting (Namevalue,value) VALUES ('web_password_21_primary','on')
    ON DUPLICATE KEY UPDATE value='on'");
$owner = bin2hex(random_bytes(16));
$pass = bin2hex(random_bytes(16));
$pdo->prepare("INSERT INTO storefront_account (id,login_key,password_hash) VALUES (UNHEX(?),'four_entry',?)")
    ->execute([$owner, StorefrontAccounts::replacement($pass)]);
$customer = StorefrontAccounts::customer($pdo, 21, $owner);
$pdo->prepare("INSERT INTO checkout_identity_link VALUES (21,'primary','123',?,'420001',?)")->execute([$customer, time()]);
$pdo->prepare("INSERT INTO storefront_auth_grant VALUES (UNHEX(?),21,'primary','123',?,'420001',UNHEX(?),NOW())")
    ->execute([bin2hex(random_bytes(16)), $customer, $owner]);

$scalar = static fn (string $sql) => $pdo->query($sql)->fetchColumn();
$bot = static fn (string $text) => $edgeUpdate($makeUpdate($id, $text));
$miniStatus = static fn () => $gatewayRequest('GET', $agentStatus, $buyerSession, 200)['obj'];
$balance = static fn () => (int) $scalar('SELECT Balance FROM user WHERE id=420001');
$openBot = static function () use ($bot, $scalar): void {
    $bot('requestagent');
    check($scalar('SELECT step FROM user WHERE id=420001') === 'getagentrequest', 'Bot did not open agent form');
};
$openBot();
$before = count($messages());
$bot('آزمایش درخواست از بات');
check($balance() === 0 && $miniStatus()['state'] === 'agent-pending', 'Native debit or Mini App pending missing');
$alerts = array_filter(array_slice($messages(), $before), static fn ($m) => str_contains($m['reply_markup'] ?? '', 'addagentrequest_'));
check(array_map('intval', array_column($alerts, 'chat_id')) === [9100] && AgentNotices::pending($pdo) === [], 'Native admin audience');
$token = static fn () => $scalar("SELECT token FROM agent_request_finance WHERE user_id='420001' AND outcome='waiting'");
AgentRequests::decide($pdo, (string) $id, $token(), 'reject', 'web:fixture');
check($balance() === 50000 && $miniStatus()['rejected'], 'Rejection did not restore the wallet');
echo "Native webhook, independent admin relay and refund passed.\n";

$openBot();
$quote = $miniStatus();
check($quote['fee'] === 50000, 'Different Mini App fee');
$apply = ['actions' => 'agent_apply', 'terms' => $quote['terms'], 'fee' => '50000', 'description' => 'fixture'];
// Hold the four actual HTTP submissions until all four listeners have arrived.
file_put_contents("$lab/race.php", <<<'PHP'
<?php
require __DIR__ . '/prepend.php';
if (($_GET['session'] ?? '') === 'seller-apply' || $_SERVER['SCRIPT_NAME'] === '/api/checkout-gateway.php') {
    touch(__DIR__ . '/ready-' . getmypid());
    $end = microtime(true) + 10;
    while (count(glob(__DIR__ . '/ready-*')) < 4) {
        if (microtime(true) > $end) throw new RuntimeException('Missing concurrent request');
        usleep(1000);
    }
}
PHP);
$listeners = [];
foreach (['web', 'pwa', 'mini', 'native'] as $name) {
    $listeners[] = server($app, $name, ['-d', "auto_prepend_file=$lab/race.php", '-d', 'display_errors=0']);
}
$ports = array_map(static fn ($url) => parse_url($url, PHP_URL_PORT), array_slice($listeners, 0, 2));
$process = proc_open(['node', __DIR__ . '/four-entry.cjs'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes, $lab);
stream_set_timeout($pipes[1], 60);
$exchange = static function (array $data, string $expected) use ($pipes): void {
    fwrite($pipes[0], json_encode($data, JSON_THROW_ON_ERROR) . PHP_EOL);
    check(trim((string) fgets($pipes[1])) === $expected, "Web/PWA failed at $expected");
};
try {
    touch("$lab/telegram/offline");
    $relayCheck = curl_init($relay . '/?method=getMe');
    curl_setopt($relayCheck, CURLOPT_RETURNTRANSFER, true);
    check(curl_exec($relayCheck) !== false && curl_getinfo($relayCheck, CURLINFO_RESPONSE_CODE) === 503,
        'Fixture Telegram relay must be unavailable during wallet checkout');
    $bankEvent = static function (array $body, int $status) use ($request,$mini,$bankSigningKey): array {
        $json = json_encode($body,JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256',"yasb.checkout.payment.v1\nprimary\n".$json,hex2bin($bankSigningKey));
        return $request("$mini&event=payment",$status,$body,['X-Checkout-Payment-Signature: '.$signature])['obj'] ?? [];
    };
    $checkoutWallet = static fn () => CustomerWallet::balance($pdo, 21, $customer);
    fwrite($pipes[0], json_encode(['ports' => $ports, 'password' => $pass], JSON_THROW_ON_ERROR) . PHP_EOL);
    $firstFunding = trim((string) fgets($pipes[1]));
    check(preg_match('/\Afunding:([a-f0-9]{32})\z/',$firstFunding,$fund) === 1,'Expected bank funding from browser');
    $receipt = ['fundingId'=>$fund[1],'amountToman'=>140000,'destinationId'=>'centre-test','paymentId'=>'bank:primary-fixture'];
    $request("$mini&event=payment",401,$receipt);
    $bankEvent(['amountToman'=>140001]+$receipt,409);
    $bankEvent(['destinationId'=>'foreign']+$receipt,409);
    check($checkoutWallet() === 0,'Unverified receipt changed wallet');
    check($bankEvent($receipt,200)['status'] === 'recorded' && $bankEvent($receipt,200)['status'] === 'replayed'
        && $checkoutWallet() === 140000,'Central bank funding must credit the original customer once');
    fwrite($pipes[0], "{}\n");
    $purchase = null;
    foreach ([89000, 45000] as $amount) {
        $reference = trim((string) fgets($pipes[1]));
        check(preg_match('/\A[a-f0-9]{32}\z/', $reference) === 1, 'Expected wallet invoice from browser');
        $invoiceRow = CheckoutInvoices::find($pdo, 21, $customer, $reference);
        $previousBalance = $purchase === null ? 140000 : 51000;
        check($invoiceRow['state'] === 'awaiting_payment' && (int) $invoiceRow['final_price'] === $amount
            && $checkoutWallet() === $previousBalance, 'Opening confirmation must leave the wallet and invoice intact');
        $request($mini, 404, ['payFromWallet' => $reference], [$proof($id)]);
        $bankEvent(['invoiceId'=>$reference,'paymentId'=>'bank:primary-fixture','amountToman'=>$amount],409);
        $exchange([], 'paid');
        check($checkoutWallet() === $previousBalance - $amount, 'Wrong wallet balance after confirmation');
        check((int) $scalar("SELECT COUNT(*) FROM checkout_seller_payment WHERE payment_id='wallet/$reference' AND amount_toman=$amount") === 1,
            'Wallet must record one payment using the stored invoice price');
        cli('scripts/checkout-delivery.php', '21', $reference);
        [$deliveryCode, $delivery] = cli('scripts/checkout-delivery.php', '21', $reference);
        check($deliveryCode === 0 && (json_decode($delivery, true)['status'] ?? null) === 'delivered', 'Rebecca wallet delivery failed');
        if ($purchase === null) {
            $purchase = $reference;
            $beforeRenewal = json_decode(file_get_contents($statePath), true)['alpha']['accounts'][$purchase];
        }
        fwrite($pipes[0], "{}\n");
    }
    $panelState = json_decode(file_get_contents($statePath), true)['alpha'];
    $afterRenewal = $panelState['accounts'][$purchase];
    check($panelState['creates'] === 1 && $panelState['renewals'] === 1
        && $afterRenewal['id'] === $beforeRenewal['id'] && $afterRenewal['used_traffic'] === $beforeRenewal['used_traffic']
        && $afterRenewal['expire'] - $beforeRenewal['expire'] === 30 * 86400,
        'Wallet renewal must extend the same Rebecca service exactly once');
    check((int) $scalar("SELECT COUNT(*) FROM checkout_customer_wallet_entry WHERE tenant_id=21 AND kind='topup'") === 1
        && (int) $scalar("SELECT COUNT(*) FROM checkout_customer_wallet_entry WHERE tenant_id=21 AND kind='purchase'") === 2
        && (int) $scalar('SELECT SUM(delta_toman) FROM checkout_customer_wallet_entry WHERE tenant_id=21') === $checkoutWallet(),
        'Wallet receipts, debits and stored balance must reconcile');
    check(trim((string) fgets($pipes[1])) === 'ready', 'Web/PWA failed at agent form');
    unlink("$lab/telegram/offline");
    echo "Web and installed PWA wallet purchase, Rebecca renewal and ledger reconciliation passed with Telegram unavailable.\n";
    $clients = [];
    $multi = curl_multi_init();
    $parallelGateway = static function (CurlHandle $client, string $path) use (&$clients, $multi, $listeners): void {
        curl_setopt($client, CURLOPT_URL, $listeners[2 + count($clients)] . $path);
        curl_multi_add_handle($multi, $client);
        $clients[] = $client;
    };
    $gatewayRequest('POST', $apply, $buyerSession, 200);
    $bot('آزمایش هم‌زمان');
    $parallelGateway = null;
    $before = count($messages());
    fwrite($pipes[0], "1\n");
    do {
        check(curl_multi_exec($multi, $running) === CURLM_OK, 'Gateway transport failed');
        if ($running) curl_multi_select($multi, 0.1);
    } while ($running);
    foreach ($clients as $client) {
        check(curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 200, 'Concurrent gateway request failed');
        curl_multi_remove_handle($multi, $client);
    }
    check(count(glob("$lab/ready-*")) === 4, 'Expected four independent PHP processes');
    check((json_decode(curl_multi_getcontent($clients[0]), true)['obj']['state'] ?? '') === 'agent-pending',
        'Mini App submission did not return pending');
    check(trim((string) fgets($pipes[1])) === 'pending', 'Pending not visible on both devices');
    $gatewayRequest('POST', $apply, $buyerSession, 200);
    check($balance() === 0 && $miniStatus()['state'] === 'agent-pending', 'Mini App retry');
    $countBefore = count($messages());
    $bot('requestagent');
    check(count($messages()) > $countBefore && str_contains($last()['text'], 'درخواست ثبت شده'), 'Bot did not reflect pending status');
    $decision = $token();
    check(is_string($decision) && preg_match('/^[0-9a-f]{20}$/D', $decision) === 1, 'Expected one active request');
    $queue = AgentNotices::pending($pdo);
    $direct = array_filter(array_slice($messages(), $before), static fn ($m) => str_contains($m['reply_markup'] ?? '', 'addagentrequest_'));
    $stored = $pdo->query("SELECT chat_id FROM agent_request_notice WHERE request_token='$decision'")->fetchAll(PDO::FETCH_COLUMN);
    check(array_map('intval', [...array_column($direct, 'chat_id'), ...$stored]) === [9100]
        && count($queue) === count($stored), 'Expected only one admin notice across both transports');
    if ($queue) {
        $claim = AgentNotices::claim($pdo, $queue[0]);
        check($claim['chatId'] === 9100 && AgentNotices::claim($pdo, $queue[0]) === null, 'Unexpected or duplicate recipient');
        check(AgentNotices::ack($pdo, $queue[0], $claim['claim'], 'sent'), 'Fixture acknowledgment failed');
    }
    echo $queue ? "Shared alert claimed once.\n" : "Native alert only.\n";
    AgentRequests::decide($pdo, (string) $id, $decision, 'accept', 'web:fixture');
    try {
        AgentRequests::decide($pdo, (string) $id, $decision, 'accept', 'web:fixture');
        throw new RuntimeException('Repeated decision accepted');
    } catch (DomainException) {}
    $exchange([], 'approved');
    $finished = true;
    $countBefore = count($messages());
    $bot('requestagent');
    check(count($messages()) > $countBefore && str_contains($last()['text'], 'نماینده هستید'), 'Bot did not reflect accepted role');
    check($miniStatus() === ['state' => 'agent-member', 'level' => 'n', 'expired' => false], 'Mini App role');
    check((int) $scalar("SELECT COUNT(*) FROM agent_request_finance WHERE user_id='420001'") === 2,
        'Expected only the refunded trial and the accepted request');
    check($balance() === 0 && (int) $scalar("SELECT COUNT(*) FROM Requestagent WHERE id=420001") === 1
        && (int) $scalar("SELECT COUNT(*) FROM agent_request_finance WHERE user_id='420001' AND outcome='accept' AND paid_amount=50000") === 1
        && (int) $scalar("SELECT COUNT(*) FROM wallet_ledger WHERE ref_table='Requestagent' AND ref_id='$decision' AND direction='debit' AND amount=50000") === 1,
        'Expected one request, accepted role and single debit');
    echo "Same account across native bot, Mini App gateway, web and installed PWA passed.\n";

    $bot('/shop');
    $bot($button($last(), 'q'));
    $bot($button($last(), 'p'));
    $botInvoice = $invoice($last());
    $miniProof = [$proof($id)];
    $miniPay = ['payFromWallet' => $botInvoice];
    $request($mini, 400, $miniPay + ['amountToman' => 1], $miniProof);
    $request($mini, 404, $miniPay, [$proof($id + 1)]);
    check($request($mini, 409, $miniPay, $miniProof)['obj']['reason'] === 'insufficient', 'Unfunded wallet payment accepted');
    Store::tx($pdo, fn () => CustomerWallet::verifiedTopUp($pdo, 21, (string) $id, 'mini-wallet-fixture', 89000));
    check($request("$mini&invoiceId=$botInvoice", 200, null, $miniProof)['obj']['walletToman'] === 89000,
        'Mini App must show its own balance alongside the native invoice');
    $peer = 'stage-peer';
    $packet = json_encode(['version'=>1, 'time'=>time(), 'nonce'=>'12345678-0000-4000-8000-0123456789ab',
        'kind'=>'checkout', 'channel'=>'primary', 'data'=>['method'=>'POST', 'selector'=>[],
            'proof'=>substr($miniProof[0], strlen('X-Telegram-Init-Data: ')), 'body'=>$miniPay]], JSON_THROW_ON_ERROR);
    $mac = hash_hmac('sha256', "yasb-gateway-v1\ncore\n$peer\n$packet", $gatewayKey);
    check($request('/api/checkout-gateway.php', 200, compact('peer', 'packet', 'mac'))['obj']['status'] === 'paid'
        && $request($mini, 200, $miniPay, $miniProof)['obj']['status'] === 'replayed'
        && CustomerWallet::balance($pdo, 21, (string) $id) === 0 && $checkoutWallet() === 6000,
        'Mini App confirmation must debit the native invoice once from the same customer wallet');
    cli('scripts/checkout-delivery.php', '21', $botInvoice);
    [$deliveryCode] = cli('scripts/checkout-delivery.php', '21', $botInvoice);
    check($deliveryCode === 0, 'Mini App wallet delivery failed');
    $delivered = $request("$mini&invoiceId=$botInvoice", 200, null, $miniProof)['obj'];
    $bot('ys:o:' . $botInvoice);
    check($delivered['status'] === 'delivered' && !empty($delivered['subscriptionUrl'])
        && str_contains($last()['text'], $delivered['subscriptionUrl']), 'Native and Mini App delivery links diverged');
    echo "Mini App paid the native invoice once and recovered the same Rebecca link.\n";
} finally {
    if (is_file("$lab/telegram/offline")) unlink("$lab/telegram/offline");
    fclose($pipes[0]);
    fclose($pipes[1]);
    if (empty($finished)) proc_terminate($process, 9);
    $exitCode = proc_close($process);
    if (!empty($finished)) check($exitCode === 0, 'Chromium process failed');
}
