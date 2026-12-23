<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\{CheckoutDrafts, CheckoutInvoices, CustomerWallet, ResellerCardPolicy, SellerCredit,
    SellerLocalPolicy, StorePolicy, SubscriptionTransfer};
use Faoxima\Payments\Fulfillment\Store;

$admin = static fn (array $body, string $actor = '1000', string $channel = 'primary') =>
    ResellerCardPolicy::handle($db, $actor, $channel, $body, $channels);
$owner = static fn (int $seller, array $body, ?int $actor = null) =>
    SellerLocalPolicy::handle($db, $names[$seller], $channels, null, $actor ?? $owners[$seller], $body);
$read = ['phase' => 'read', 'context' => []];
$scopeRead = static fn (string $scope, string $actor = '1000') => $admin(['context' => ['scope' => $scope]] + $read, $actor);
$effective = static fn (int $seller) => StorePolicy::effective($db, $seller, $seller !== 21);
$prepare = static function (string|int $scope, array $values, string $actor = '1000') use ($admin, $owner, $scopeRead, $read): array {
    $local = is_int($scope);
    $model = $local ? $owner($scope, $read) : $scopeRead($scope, $actor);
    $slot = $local ? 'n59' : 'n116';
    $context = $local ? [] : ['scope' => $scope];
    $reference = vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
    $body = compact('values', 'slot', 'context', 'reference') +
        ['phase' => 'review', 'intent' => 'preview3', 'id' => $model['actions'][$slot]['id']];
    $review = $local ? $owner($scope, $body) : $admin($body, $actor);
    return compact('context', 'reference') + ['phase' => 'commit', 'token' => $review['token']];
};
$save = static fn (string|int $scope, array $values) => is_int($scope)
    ? $owner($scope, $prepare($scope, $values)) : $admin($prepare($scope, $values));

checkPolicy(!$owner(22, $read, 1003) && !$owner(23, $read, 1002), 'Foreign owner read');
checkPolicy(!$admin($read, '1002') && !$admin($read, '1003') && !$admin($read, '1000', 'blue'), 'Admin role or channel');
checkPolicy(!$scopeRead('shop:21') && !$scopeRead('shop:24'), 'Unexpected reseller scope');

// Use the design labels independently of server iteration order and verify every field and text slot.
$design = file_get_contents(dirname(__DIR__, 3) . '/docs/recovery/UI-UX/YASB-Design-v3.html');
$definition = static function (string $key) use ($design): array {
    checkPolicy(preg_match('/^const ' . $key . '=(\[.*\])$/m', $design, $match) === 1, "Missing design $key");
    return json_decode(str_replace("'", '"', $match[1]), true, 8, JSON_THROW_ON_ERROR);
};
$rows = array_column($definition('pDefs'), null, 0);
$delegated = $definition('delegated');
checkPolicy(count($rows) === 17 && count($delegated) === 9, 'Design policy counts');
foreach (['default', 'main', 'shop:22', 'shop:23', 22, 23] as $scope) {
    $local = is_int($scope);
    $model = $local ? $owner($scope, $read) : $scopeRead($scope);
    $keys = $local ? $delegated : array_keys($rows);
    $index = $local ? 3 : 6;
    checkPolicy(count($model['inputs']) === count($keys), "Input count $scope");
    foreach ($keys as $key) {
        checkPolicy(isset($model['inputs']['set3_' . $key]) && $model['values']['t' . $index] === $rows[$key][1]
            && $model['values']['t' . ($index + 1)] === $rows[$key][2], "Incorrect binding $scope $key");
        $index += 2;
    }
    checkPolicy(str_starts_with($model['values']['t' . $index], 'وضعیت مؤثر '), "Missing status title $scope");
}
$initial = [21 => $effective(21), 22 => $effective(22), 23 => $effective(23)];
checkPolicy(!$initial[21]['phone'] && !$initial[21]['channel'] && $initial[21]['online']
    && !$initial[22]['online'] && !$initial[23]['crypto'], 'Initial defaults');
foreach (array_diff(array_keys($rows), $delegated) as $key) {
    checkPolicy(policyDenied(fn () => $prepare(22, ['set3_' . $key => 'off'])), "Unauthorized delegation $key");
}
foreach (['main', 'default', 'shop:22', 22] as $scope) {
    $local = is_int($scope);
    $changed = $restore = [];
    $keys = $local ? $delegated : array_keys($rows);
    $target = $scope === 'main' ? 21 : 22;
    foreach ($keys as $key) {
        $on = $initial[$target][$key];
        $changed['set3_' . $key] = $on ? 'off' : 'on';
        $restore['set3_' . $key] = $local || $scope === 'shop:22' ? 'inherit' : ($on ? 'on' : 'off');
    }
    $save($scope, $changed);
    foreach ($initial as $seller => $before) {
        $after = $effective($seller);
        $affected = $seller === $target || ($scope === 'default' && $seller === 23);
        foreach ($before as $key => $on) {
            $flip = $affected && in_array($key, $keys, true);
            checkPolicy($after[$key] === ($flip ? !$on : $on), "Unexpected $scope effect on $seller $key");
        }
    }
    $save($scope, $restore);
    foreach ($initial as $seller => $before) checkPolicy($effective($seller) == $before, "Restore $scope $seller");
}
echo "Design labels and flip/restore passed for 17 central and 9 delegated settings across two shops.\n";

checkPolicy(policyDenied(fn () => $prepare(22, ['set3_transfer' => 'on'])), 'Local escalation');
$pending = $prepare(22, ['set3_transfer' => 'off']);
checkPolicy(policyDenied(fn () => $owner(23, $pending)), 'Foreign tenant commit');
$first = $prepare('default', ['set3_card' => 'off', 'set3_bulk' => 'off']);
$second = $prepare('shop:22', ['set3_card' => 'on'], '1001');
checkPolicy(policyDenied(fn () => $admin($first, '1001')), 'Other administrator commit');
checkPolicy(policyDenied(fn () => $admin(['context' => ['scope' => 'shop:22']] + $first)), 'Wrong scope commit');
$admin($first);
$admin($first);
checkPolicy(policyDenied(fn () => $admin($second, '1001')) && policyDenied(fn () => $owner(22, $pending)), 'Stale previews');
checkPolicy(!$effective(22)['card'] && !$effective(23)['card'] && $effective(21)['card'], 'Default scope');
checkPolicy(policyDenied(fn () => $prepare(22, ['set3_bulk' => 'off'])), 'Disabled local field');
$save('shop:22', ['set3_card' => 'on', 'set3_bulk' => 'on']);
checkPolicy($effective(22)['card'] && $effective(22)['bulk'] && !$effective(23)['card'], 'Specific exception');
$save(22, ['set3_transfer' => 'off']);
checkPolicy(!$effective(22)['transfer'] && $effective(23)['transfer'], 'Transfer limit leaked');
checkPolicy(policyDenied(fn () => SubscriptionTransfer::handle($db, 'blue', 1122, ['handoff' => 'request'])), 'New transfer permitted');
$save(22, ['set3_transfer' => 'inherit']);
checkPolicy($effective(22)['transfer'], 'Local inheritance');
$request = SubscriptionTransfer::handle($db, 'blue', 1122, ['handoff' => 'request']);
checkPolicy($request['items'][0]['state'] === 'requested', 'Transfer unavailable after reopening');
$save(22, ['set3_transfer' => 'off']);
$decline = ['handoff' => 'decline', 'code' => $request['items'][0]['code']];
checkPolicy(policyDenied(fn () => SubscriptionTransfer::handle($db, 'blue', 1123, $decline)), 'Foreign recipient');
checkPolicy(SubscriptionTransfer::handle($db, 'blue', 1122, $decline)['items'] === [], 'Existing decline blocked');
echo "Wrong owner, administrator, scope, stale reviews and disabled transfer rejected.\n";

$customer = 'fixture-customer';
$quote = static fn (int $seller) => (int) CheckoutDrafts::open($db, $seller, $customer, bin2hex(random_bytes(6)),
    'getconfigafterpay|trial', 95000, time(), null, null, 60000)['id'];
$invoice = static fn (int $seller, int $draft, bool $web = false) => CheckoutInvoices::issue(
    $db, $seller, $customer, $draft, time(), bindCard: $seller !== 21, manualCard: $seller !== 21, web: $web);
$credit = static function (int $seller, int $held) use ($db): void {
    $row = SellerCredit::statement($db, $seller);
    checkPolicy($row['reconciled'] && $row['reservedToman'] === $held && $row['availableToman'] === 300000 - $held
        && $row['outstandingToman'] === 0 && $row['settledToman'] === 0, "Incorrect credit $seller");
};
$oldDraft = $quote(22);
$prior = $invoice(22, $oldDraft);
$secondShopDraft = $quote(23);
checkPolicy(!empty($prior['invoice_id']) && policyDenied(fn () => $invoice(23, $secondShopDraft)), 'Override issuance');
$credit(22, 60000);
$credit(23, 0);
$save(22, ['set3_card' => 'off']);
$new = $quote(22);
checkPolicy(policyDenied(fn () => $invoice(22, $new)), 'Local restriction');
checkPolicy($invoice(22, $oldDraft)['invoice_id'] === $prior['invoice_id'], 'Previous invoice lost');
foreach (['checkout_seller_invoice', 'checkout_seller_delivery', 'checkout_seller_credit_hold', 'checkout_card_binding'] as $table) {
    checkPolicy((int) $db->query("SELECT COUNT(*) FROM $table")->fetchColumn() === 1, "Failed rollback $table");
}
$save(22, ['set3_card' => 'inherit']);
$save('shop:22', ['set3_web' => 'off']);
checkPolicy(policyDenied(fn () => $invoice(22, $new, true)), 'Web stop bypassed');
checkPolicy($invoice(22, $oldDraft, true)['invoice_id'] === $prior['invoice_id'], 'Web history lost');
checkPolicy((bool) $invoice(22, $new), 'Web stop blocked native');
$save('shop:22', ['set3_card' => 'inherit']);
checkPolicy(!$effective(22)['card'], 'Tenant inheritance');
$save('default', ['set3_card' => 'on']);
checkPolicy($effective(22)['card'] && (bool) $invoice(23, $secondShopDraft), 'Retry after reopening');
$credit(22, 120000);
$credit(23, 60000);

$topup = static fn () => Store::tx($db, fn () => CustomerWallet::verifiedTopUp($db, 21, $customer, 'bank:qa', 200000));
checkPolicy($topup() === 'recorded' && $topup() === 'replayed', 'Duplicate top-up');
$id = $invoice(21, $quote(21))['invoice_id'];
$pay = static fn () => CustomerWallet::pay($db, 21, $customer, $id);
$balance = static fn () => CustomerWallet::balance($db, 21, $customer);
$save('main', ['set3_spend' => 'off']);
checkPolicy($pay() === 'conflict' && $balance() === 200000, 'Spend while disabled');
$save('main', ['set3_spend' => 'on']);
checkPolicy($pay() === 'paid' && $balance() === 105000, 'Payment after reopening');
$save('main', ['set3_wallet' => 'off']);
checkPolicy($pay() === 'replayed' && $balance() === 105000, 'Existing wallet debit replay');
$other = $invoice(21, $quote(21))['invoice_id'];
checkPolicy(CustomerWallet::pay($db, 21, $customer, $other) === 'conflict' && $balance() === 105000, 'Wallet disabled');
echo "Policy finance passed: prior invoice, refused draft rollback, tenant credit, web stop and wallet replay.\n";

// Use only a local Telegram response, and never trust a membership claim from the caller.
function telegram(string $method, array $data, string $token): array
{
    global $membershipStatus, $channels;
    checkPolicy($method === 'getChatMember' && $data['chat_id'] === '@store_policy'
        && $data['user_id'] === 2011 && $token === $channels['primary']['botToken'], 'Membership scope');
    if ($membershipStatus === 'changed') {
        $GLOBALS['db']->exec("UPDATE channels SET link='@changed_channel'");
        return ['ok'=>true,'result'=>['status'=>'member']];
    }
    return ['ok' => $membershipStatus !== 'error', 'result' => ['status' => $membershipStatus]];
}
$db->exec('CREATE TABLE channels (link VARCHAR(80))');
$db->exec("INSERT INTO channels VALUES ('@store_policy')");
$save('shop:23', ['set3_channel'=>'on','set3_phone'=>'on']);
$probe = (int)CheckoutDrafts::open($db,23,'2011','contact-check','getconfigafterpay|trial',95000,time(),null,null,60000)['id'];
$attempt = static fn () => CheckoutInvoices::issue($db,23,'2011',$probe,time(),bindCard:true);
$membershipStatus = 'member';
\Faoxima\Orders\Checkout\PolicyEntry::contact($db,'2012');
checkPolicy(policyDenied($attempt), 'Foreign phone accepted');
\Faoxima\Orders\Checkout\PolicyEntry::contact($db,'2011');
foreach (['left','error','restricted'] as $membershipStatus) {
    checkPolicy(policyDenied($attempt), 'Unverified membership');
    $credit(23,60000);
}
$membershipStatus = 'changed';
checkPolicy(policyDenied($attempt), 'Stale channel proof accepted');
$db->exec("UPDATE channels SET link='@store_policy'");
$membershipStatus = 'member';
$approved = $attempt()['invoice_id'];
$membershipStatus = 'left';
checkPolicy($attempt()['invoice_id'] === $approved, 'Membership change hid prior invoice');
$credit(23,120000);
echo "Telegram owner contact, membership failure, recovery and existing invoice passed.\n";

$save('main', ['set3_wallet'=>'on','set3_online'=>'off','set3_crypto'=>'off','set3_trial'=>'off',
    'set3_pause'=>'off','set3_rotate'=>'off','set3_changes'=>'off','set3_extra'=>'off','set3_reserve'=>'off']);
$instantDraft = (int)CheckoutDrafts::open($db,21,$customer,'instant','getconfigafterpay|trial',95000,time(),null,'fixture',60000)['id'];
checkPolicy(policyDenied(fn ()=>$invoice(21,$instantDraft)), 'Instant collection still available');
$onlyWallet = CheckoutInvoices::issue($db,21,$customer,$instantDraft,time(),wallet:true)['invoice_id'];
checkPolicy(StorePolicy::walletOnly($db,$onlyWallet), 'Missing payment restriction');
checkPolicy(CheckoutInvoices::acceptVerifiedPayment($db,21,$onlyWallet,'wallet/'.$onlyWallet,95000)==='conflict',
    'External settlement accepted');
checkPolicy(CustomerWallet::pay($db,21,$customer,$onlyWallet)==='paid' && $balance()===10000,'Wallet fallback');
$collect = static fn ($method,$deposit=false) => \Faoxima\Orders\Checkout\PrimaryPolicy::collection($db,$method,$deposit);
checkPolicy(!$collect('digitaltron') && !$collect('online') && $collect('card',true),'Collector separation');
$save('main',['set3_deposit'=>'off']);
checkPolicy(!$collect('card',true) && $collect('card'), 'Top-up and direct payment conflated');
$pdo = $db;
checkPolicy(!\Faoxima\Services\TestAccounts\TestAccountPolicy::rx_test_feature_enabled(), 'Free trial enabled');
checkPolicy(\Faoxima\Services\Subscriptions\SubscriptionStatus::change($db,new stdClass(),['id_invoice'=>'demo'],'disabled')['code']===409,
    'Pause reached provider');
checkPolicy(\Faoxima\Services\Subscriptions\SubscriptionAccess::rotate($db,new stdClass(),[],[])['status']==='Unsuccessful',
    'Rotation reached provider');
$db->exec('ALTER TABLE user ADD Balance BIGINT DEFAULT 50000');
$db->exec('CREATE TABLE wallet_ledger (id_user VARCHAR(32), id_order VARCHAR(32), ref_table VARCHAR(32),
    direction VARCHAR(16), amount BIGINT, description TEXT, ref_id VARCHAR(32))');
try {
    \Faoxima\Wallet\Ledger\Ledger::adjustByAdmin($db,'1002','1000','credit',1500,'test',bin2hex(random_bytes(16)));
    throw new RuntimeException('Adjustment allowed');
} catch (RuntimeException $error) {
    checkPolicy($error->getMessage()==='adjustment_disabled','Unexpected adjustment error');
}
checkPolicy((int)$db->query('SELECT Balance FROM user WHERE id=1002')->fetchColumn()===50000,'Adjustment changed balance');
echo "Instant vs wallet-only settlement, crypto, deposit, trial, pause, rotation and adjustment gates passed.\n";
