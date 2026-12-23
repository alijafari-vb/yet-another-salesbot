<?php

declare(strict_types=1);

$planApi = static fn ($body, $status = 200) => $request($sellerApi, $status, $body, $ownerProof)['obj'] ?? [];
$publicPlans = static fn () => $request($sellerApi . '&view=offers', 200, null, $buyerProof)['obj'];
$readPlans = ['planAction' => 'list'];
$request($sellerApi, 403, $readPlans, $buyerProof);
$initial = $planApi($readPlans);
foreach (['stage-peer' => 200, 'cards-peer' => 403, 'limited-peer' => 403] as $peer => $status) {
    $packet = json_encode(['version' => 1, 'time' => time(), 'nonce' => '12345678-0000-4000-8000-0123456789ab',
        'kind' => 'checkout', 'channel' => 'seller', 'data' => ['method' => 'POST', 'selector' => [],
            'proof' => substr($ownerProof[0], strlen('X-Telegram-Init-Data: ')), 'body' => $readPlans]], JSON_THROW_ON_ERROR);
    $mac = hash_hmac('sha256', "yasb-gateway-v1\ncore\n$peer\n$packet", hex2bin($gatewayPeers[$peer]['key']));
    $resultPlan = $request('/api/checkout-gateway.php', $status, compact('peer', 'packet', 'mac'));
    if ($status === 200) check($resultPlan['obj'] === $initial, 'Gateway differs from direct Mini App');
}
check($initial['items'][0]['cost'] === 54000 && $initial['items'][0]['renewPrice'] === 45000, 'Initial terms');
$save = ['planAction' => 'save', 'version' => $initial['version'], 'id' => '', 'gb' => 10, 'days' => 30, 'price' => 75000];
foreach (['gb' => 11, 'days' => 0, 'price' => 53999, 'target' => 'standard', 'cost' => 1, 'priceOverride' => true] as $k => $v) {
    $planApi([$k => $v] + $save, 409);
}
$nativePlans = $sellerApi . '&workspace=1';
$planRead = ['route'=>'owner/editor','phase'=>'read','context'=>['id'=>'']];
$request($nativePlans, 403, $planRead, $buyerProof);
$planForm = $request($nativePlans, 200, $planRead, $ownerProof)['obj'];
check($planForm['actions']['n23']['id'] === $initial['version'], 'Native plan version');
$planReview = ['phase'=>'review','slot'=>'n23','intent'=>'savePlan','id'=>$initial['version'],
    'reference'=>'12345678-0000-4000-8000-0123456789ab','values'=>['vol'=>10,'days'=>30,'sale'=>75000]] + $planRead;
$request($nativePlans, 409, ['values'=>['sale'=>53999]+$planReview['values']] + $planReview, $ownerProof);
$checkedPlan = $request($nativePlans, 200, $planReview, $ownerProof)['obj'];
$planCommit = ['phase'=>'commit','reference'=>$planReview['reference'],'token'=>$checkedPlan['token']] + $planRead;
$request($nativePlans, 409, ['context'=>['id'=>'standard']] + $planCommit, $ownerProof);
$request($nativePlans, 409, ['token'=>$planCommit['token'].'0'] + $planCommit, $ownerProof);
$request($nativePlans, 403, $planCommit, $buyerProof);
check($planApi($readPlans) === $initial, 'Review and invalid commits must leave the catalog unchanged');
$added = $planApi($save);
$request($nativePlans, 409, $planCommit, $ownerProof);
$id = $added['items'][1]['id'];
$planApi($save, 409);
$public = $publicPlans();
check(count($public) === 2 && $public[1] === ['offer' => $id, 'label' => '۱۰ گیگابایت · ۳۰ روزه', 'finalPrice' => 75000],
    'Plan visibility or private terms');
$quotePlan = static fn ($ref, $status = 200) => $request($sellerApi, $status, ['requestReference' => $ref, 'offer' => $id], $buyerProof)['obj'] ?? [];
$locked = $quotePlan('approved-plan');
$editPlan = ['version' => $added['version'], 'id' => $id, 'price' => 81000] + $save;
$edited = $planApi($editPlan);
$operate = static fn ($state, $op, $key) => $planApi(['planAction' => $op, 'id' => $key, 'version' => $state['version']]);
$copied = $operate($edited, 'clone', $id);
$clone = $copied['items'][2];
check(!$clone['active'] && count($publicPlans()) === 2 && $quotePlan('new-price')['finalPrice'] === 81000, 'Clone or price');
$enabled = $operate($copied, 'toggle', $clone['id']);
$moved = $operate($operate($enabled, 'up', $id), 'down', 'standard');
check(array_column($publicPlans(), 'offer') === [$id, $clone['id'], 'standard'], 'Reordering');
$liveChannel = \Faoxima\Orders\Checkout\SellerPlans::channel($pdo, $bothShops['seller']);
$oldChoice = \Faoxima\Orders\Checkout\CheckoutOffers::renewal($pdo, 22, '420002', $workerInvoice, $liveChannel);
check($oldChoice['summary']['offer'] === 'standard' && $oldChoice['summary']['finalPrice'] === 45000, 'Reordered clone changed renewal');
$pdo->exec("UPDATE user SET agent='n2' WHERE id=420001");
$tier = $planApi($readPlans);
check($tier['items'][0]['cost'] === 49000 && $tier['version'] !== $moved['version'], 'Tier price');
$reduced = $planApi(['price' => 50000, 'version' => $tier['version']] + $editPlan);
$pdo->exec("UPDATE user SET agent='n' WHERE id=420001");
$planApi(['version' => $reduced['version']] + $editPlan, 409);
check(!$planApi($readPlans)['items'][0]['active'] && count($publicPlans()) === 2, 'Loss protection');
$quotePlan('paused', 404);
$archived = $operate($planApi($readPlans), 'archive', $id);
$quotePlan('archived', 404);
check($request($sellerApi . '&draftId=' . $locked['draftId'], 200, null, $buyerProof)['obj'] === $locked
    && $request($sellerApi, 200, $renewDraft, $buyerProof)['obj']['invoiceId'] === $renewInvoice
    && (int) $scalar('SELECT reserved_toman FROM checkout_seller_credit WHERE tenant_id=22') === 28000
    && (int) $scalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22') === 1,
    'Plan mutation changed outstanding terms or settlement');

$planBot = static function (array $update, string $peer = 'stage-peer') use ($lab, $edgeUpdate): array {
    $log = "$lab/telegram/calls.jsonl";
    $before = count(file($log, FILE_IGNORE_NEW_LINES));
    $edgeUpdate($update, 200, 'seller', $peer);
    foreach (array_slice(file($log, FILE_IGNORE_NEW_LINES), $before) as $line) {
        [$method, $payload] = json_decode($line, true, 16, JSON_THROW_ON_ERROR);
        if ($method === 'seller:sendmessage') return $payload;
    }
    return [];
};
check(!$planBot($makeUpdate(420002, '/plans')) && !$planBot($makeUpdate(420001, '/plans'), 'cards-peer'), 'Plan permissions');
$menuPlan = $planBot($makeUpdate(420001, '/plans'));
$callbackPlan = $makeUpdate(420001, 'ys:c:0');
$callbackPlan['callback_query']['data'] = $menuPlan['reply_markup']['inline_keyboard'][0][0]['callback_data'];
$promptPlan = $planBot($callbackPlan);
$answerPlan = $makeUpdate(420001, '۱۰ ۳۰ ۸۵۰۰۰');
$answerPlan['message']['reply_to_message'] = ['from' => ['id' => 124, 'is_bot' => true], 'text' => $promptPlan['text'], 'message_id' => 91];
$previewPlan = $planBot($answerPlan);
check(str_contains($previewPlan['text'], '31000') && $publicPlans()[0]['finalPrice'] === 81000, 'Preview before applying edit');
$tapPlan = static function (array $reply, string $prefix) use ($makeUpdate, $planBot): array {
    foreach (array_merge(...$reply['reply_markup']['inline_keyboard']) as $buttonPlan) {
        if (str_starts_with($buttonPlan['callback_data'], 'plans:' . $prefix . ':')) {
            $update = $makeUpdate(420001, 'ys:c:0');
            $update['callback_query']['data'] = $buttonPlan['callback_data'];
            return $planBot($update);
        }
    }
    throw new RuntimeException('Missing plan action ' . $prefix);
};
$botEdited = $tapPlan($previewPlan, 'editOK');
check(str_contains($botEdited['text'], '85000') && $publicPlans()[0]['finalPrice'] === 85000, 'Bot edit');
$botPrompt = $tapPlan($botEdited, 'add');
$botCreate = $makeUpdate(420001, '10 30 92000');
$botCreate['message']['reply_to_message'] = ['text' => $botPrompt['text']] + $answerPlan['message']['reply_to_message'];
$botAdded = $tapPlan($planBot($botCreate), 'addOK');
check($publicPlans()[2]['finalPrice'] === 92000, 'Bot create');
$botRaised = $tapPlan($botAdded, 'up');
check($publicPlans()[1]['finalPrice'] === 92000, 'Bot move');
$botStopped = $tapPlan($botRaised, 'toggle');
check(count($publicPlans()) === 2, 'Bot pause');
$botClone = $tapPlan($botStopped, 'clone');
check(count($planApi($readPlans)['items']) === 4 && count($publicPlans()) === 2, 'Bot clone');
$tapPlan($tapPlan($botClone, 'archive'), 'confirm');
$indexUpdate = $makeUpdate(420001, 'ys:c:0');
$indexUpdate['callback_query']['data'] = 'plans:list:1';
$tapPlan($tapPlan($planBot($indexUpdate), 'archive'), 'confirm');
check(count($planApi($readPlans)['items']) === 2 && count($publicPlans()) === 2, 'Archive stopped copy');
check(!$planBot($answerPlan), 'Duplicate update');
echo "Seller plans passed: role, tier, stale writes, loss protection, bot edit, clone, order, archive, draft and payment history.\n";

$mobile = proc_open(['node', __DIR__ . '/seller-plans.cjs'], [0 => ['pipe', 'r']], $mobilePipes);
check(is_resource($mobile), 'Cannot start plan browser');
fwrite($mobilePipes[0], json_encode([$base, substr($ownerProof[0], strlen('X-Telegram-Init-Data: '))]));
fclose($mobilePipes[0]);
check(proc_close($mobile) === 0, 'Owner mobile plan management');
echo "Mobile plan editor passed against PHP with Persian digits and live margins.\n";
