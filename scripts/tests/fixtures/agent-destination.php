<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CustomerWallet;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerTransfer;

$browserAction = static function (string $file, array $params): string {
    $browser = proc_open(['node', __DIR__ . '/' . $file], [0 => ['pipe','r'],1 => ['pipe','w']], $pipes);
    check(is_resource($browser), 'Browser setup failed');
    fwrite($pipes[0], json_encode($params, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $value = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    check(proc_close($browser) === 0, 'Browser failed ' . $file);
    return $value;
};
$rotate = ['card' => '5555555555554444','holder' => 'نام دوم'];
$bankUrl = $sellerApi . '&workspace=1';
$bankRead = ['phase'=>'read', 'route'=>'owner/bank', 'context'=>(object) []];
$request($bankUrl,403,$bankRead,$buyerProof);
$request($bankUrl,403,['route'=>'admin/dash'] + $bankRead,$ownerProof);
$request($bankUrl . '&card=inbox',400,$bankRead,$ownerProof);
$request($bankUrl,400,['id'=>22] + $bankRead,$ownerProof);
$bankReadback = static fn () => $request($bankUrl,200,$bankRead,$ownerProof)['obj'];
check(str_contains($bankReadback()['values']['t1'],'1111'), 'Expected original card');
$request($sellerApi . '&card=rotate', 403, $rotate, $buyerProof);
$request($sellerApi . '&card=rotate', 409, ['card' => '5555555555554445'] + $rotate, $ownerProof);
$old = $request($sellerApi . '&card=rotate', 200, $rotate, $ownerProof)['obj']['command'];
$primaryAction = static function (string $action) use ($makeUpdate, $edgeUpdate, $last): array {
    $edgeUpdate($makeUpdate(420001, $action));
    return $last();
};
$cancel = $button($primaryAction($old), 'cardno');
$primaryAction($cancel);
check(!(int) $scalar('SELECT COUNT(*) FROM checkout_card_change'), 'Cancelled request retained');
$ask = static fn () => $request($sellerApi . '&card=rotate', 200, $rotate, $ownerProof)['obj']['command'];
$expiredChange = $button($primaryAction($ask()), 'cardyes');
$pdo->exec('UPDATE checkout_card_change SET expires_at=1');
$primaryAction($expiredChange);
\Faoxima\Orders\Checkout\TransferDestination::purge($pdo);
check(!(int) $scalar('SELECT COUNT(*) FROM checkout_card_change'), 'Expired request retained');
$stale = $button($primaryAction($ask()), 'cardyes');
$command = $browserAction('seller-rotate.cjs', [$base,substr($ownerProof[0],strlen('X-Telegram-Init-Data: '))]);
$primaryAction($stale);
check(SellerTransfer::card($pdo,22) === '4111111111111111', 'A stale confirmation rotated the destination');
$preview = $primaryAction($command);
check(str_contains($preview['text'], $rotate['card']) && str_contains($preview['text'], $rotate['holder']), 'Owner confirmation');
$confirm = $button($preview, 'cardyes');
$pdo->exec("UPDATE user SET expire='1' WHERE id=420001");
$primaryAction($confirm);
$pdo->exec("UPDATE user SET expire=NULL WHERE id=420001");
check(SellerTransfer::card($pdo,22) === '4111111111111111', 'Expired owner changed card');
// Two distinct authenticated updates race on separate PHP workers with the same approval.
$approvalQueue = curl_multi_init();
$approvalClients = [];
$parallelGateway = static function (CurlHandle $client, string $path) use (&$approvalClients, $approvalQueue, $listeners): void {
    curl_setopt($client, CURLOPT_URL, $listeners[2 + count($approvalClients)] . $path);
    curl_multi_add_handle($approvalQueue, $client);
    $approvalClients[] = $client;
};
$edgeUpdate($makeUpdate(420001,$confirm));
$edgeUpdate($makeUpdate(420001,$confirm));
$parallelGateway = null;
do {
    check(curl_multi_exec($approvalQueue, $running) === CURLM_OK, 'Confirmation transport');
    if ($running) curl_multi_select($approvalQueue, 0.1);
} while ($running);
foreach ($approvalClients as $client) {
    check(curl_getinfo($client, CURLINFO_RESPONSE_CODE) === 200, 'Concurrent approval failed');
    curl_multi_remove_handle($approvalQueue, $client);
}
check(count($approvalClients) === 2 && SellerTransfer::card($pdo,22) === $rotate['card']
    && SellerTransfer::holder($pdo,22) === $rotate['holder']
    && (int) $scalar('SELECT COUNT(*) FROM checkout_card_policy WHERE tenant_id=22') === 2,
    'Concurrent workers did not commit exactly one destination');
$primaryAction($confirm);
check(SellerTransfer::card($pdo,22) === $rotate['card'] && SellerTransfer::holder($pdo,22) === $rotate['holder']
    && (int) $scalar('SELECT COUNT(*) FROM checkout_card_policy WHERE tenant_id=22') === 2, 'Rotation or replay');
$priorInvoice = $request($sellerApi . '&invoiceId=' . $renewInvoice, 200, null, $buyerProof)['obj'];
check($priorInvoice['transferCard'] === '4111111111111111' && $priorInvoice['transferHolder'] === 'نام آزمایشی'
    && str_contains($shopReply('ys:o:' . $renewInvoice)['text'], '4111111111111111'), 'Changed open payment');
$disabled = ['agentSetup' => false] + $bothShops['seller'];
$drift = SellerTransfer::instructions($pdo,$disabled,$fallbackCard,$fallbackHolder,$renewInvoice);
check(!$fallbackCard && !str_contains($drift,$rotate['card']), 'Configuration drift redirected a payment');
SellerCredit::configure($pdo,22,200000,false);
$afterChange = $request($sellerApi,200,['offer'=>'standard','requestReference'=>'after-rotation'],$buyerProof)['obj'];
try {
    \Faoxima\Orders\Checkout\SellerCheckoutReadiness::issue($pdo,$disabled,'420002',(int) $afterChange['draftId'],time(),null);
    throw new RuntimeException('An unbound invoice was issued during policy drift');
} catch (\Faoxima\Orders\Checkout\SellerPaymentUnavailable) {
}
require __DIR__ . '/central-policy.php';
$restored = $request($sellerApi . '&invoiceId=' . $renewInvoice, 200, null, $buyerProof)['obj'];
$restoredBot = $shopReply('ys:o:' . $renewInvoice)['text'];
check($restored['transferCard'] === $priorInvoice['transferCard']
    && $restored['transferHolder'] === $priorInvoice['transferHolder']
    && str_contains($restoredBot, $priorInvoice['transferCard'])
    && str_contains($restoredBot, $priorInvoice['transferHolder']), 'Policy restore changed the original invoice destination');
$newOrder = $request($sellerApi,200,['draftId'=>$afterChange['draftId']],$buyerProof)['obj'];
check($newOrder['transferCard'] === $rotate['card'] && $newOrder['transferHolder'] === $rotate['holder'], 'New payment destination');
check(str_contains($bankReadback()['values']['t1'],'4444') && $bankReadback()['inputs']['holder']['value']===$rotate['holder'],
    'Workspace failed to read back confirmed destination');
$request($bankUrl,409,['phase'=>'review','intent'=>'verify','slot'=>'n16',
    'reference'=>'00112233-4455-4677-8899-aabbccddeeff','values'=>['cardNo'=>$rotate['card'],'holder'=>$rotate['holder']]] + $bankRead,$ownerProof);
$pdo->prepare('DELETE FROM checkout_card_binding WHERE invoice_id=UNHEX(?)')->execute([$renewInvoice]);
$legacy = $request($sellerApi . '&invoiceId=' . $renewInvoice,200,null,$buyerProof)['obj'];
check($legacy['transferCard'] === '4111111111111111', 'Legacy unbound invoice was redirected');
echo "Card policy passed: owner preview, supersession, replay and distinct invoice destinations.\n";

$pdo->prepare('UPDATE checkout_draft SET expires_at=1 WHERE id=?')->execute([$renewDraft['draftId']]);
check(CheckoutDrafts::expire($pdo,22,(int) $renewDraft['draftId'],time()), 'Expire previous invoice');
$late = $request($sellerApi . '&invoiceId=' . $renewInvoice,200,null,$buyerProof)['obj'];
check($late['allowLateReceipt'] && $late['paymentBlocked'] && !isset($late['transferCard']), 'Expired instructions');
$browserAction('seller-late-receipt.cjs', [$base,substr($buyerProof[0],strlen('X-Telegram-Init-Data: ')), $renewInvoice]);
$lateReceipt = $request($sellerApi . '&card=inbox',200,[],$ownerProof)['obj']['items'][0];
check($lateReceipt['invoice'] === $renewInvoice && $lateReceipt['is_expired'], 'Missing late proof');
$oldPhoto = $request($sellerApi . '&card=photo',200,['receipt'=>$lateReceipt['receipt']],$ownerProof)['obj'];
check($oldPhoto['destinationLast4'] === '1111' && $oldPhoto['expired'], 'Review pointed to the new destination');
$request($sellerApi . '&card=approve',409,['receipt'=>$lateReceipt['receipt'],'amount'=>'45000','tracking'=>'123456789'],$ownerProof);
check(str_contains($shopReply('ys:o:' . $renewInvoice)['text'], 'بررسی واریز')
    && CustomerWallet::pay($pdo,22,'420002',$renewInvoice) === 'conflict'
    && (int) $scalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22') === 1
    && (int) $scalar('SELECT reserved_toman FROM checkout_seller_credit WHERE tenant_id=22') === 54000, 'Late receipt captured funds');
echo "Late review passed: lost response, same invoice, no second debit or delivery.\n";

$request($sellerApi . '&card=upload',200,['invoice'=>$newOrder['invoiceId'],'photo'=>$photo],$buyerProof);
$queue = $request($sellerApi . '&card=inbox',200,[],$ownerProof)['obj']['items'];
$byOrder = array_column($queue,'receipt','invoice');
$approval = ['receipt'=>$byOrder[$newOrder['invoiceId']], 'amount'=>'89000','tracking'=>'123456789'];
$request($sellerApi . '&card=approve',409,['amount'=>'88999'] + $approval,$ownerProof);
check(CustomerWallet::pay($pdo,22,'420002',$newOrder['invoiceId']) === 'conflict'
    && (int) $scalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22') === 1,
    'Underpayment or competing wallet debit');
$priorRef = $scalar("SELECT SUBSTRING(payment_id,6) FROM checkout_seller_payment WHERE tenant_id=22");
$request($sellerApi . '&card=approve',409,['tracking'=>'0'.$priorRef] + $approval,$ownerProof);
check((int) $scalar("SELECT COUNT(*) FROM checkout_receipt_review WHERE tenant_id=22") === 4,
    'Review audit lost a previous decision or included a failed approval');
echo "Insufficient amount, competing wallet and duplicate masked reference blocked.\n";

// A second independent owner and card policy share the fixture infrastructure.
$pdo->exec("UPDATE user SET agent='n' WHERE id=420002");
$secondUpdate(420002, '/start bind_' . substr($otherLink['url'], -32));
check(\Faoxima\Telegram\Runtime\SellerBotRegistry::active($pdo, 'second', $bothShops['second']), 'Second seller binding');
$secondToken = $bothShops['second']['botToken'];
$secondOwner = [$proof(420002, $secondToken)];
$secondBuyer = [$proof(420001, $secondToken)];
$secondApi = '/api/checkout-draft.php?channel=second';
$browserAction('seller-setup.cjs', [$base, substr($secondOwner[0], strlen('X-Telegram-Init-Data: '))]);
check(SellerTransfer::card($pdo, 24) === '4000000000000002' && SellerTransfer::holder($pdo, 24) === 'فروشگاه دوم',
    'Mini App registration did not persist the card and holder');
check($request($secondApi . '&view=brand', 200, null, $secondBuyer)['obj']['directSupport'] === 'SecondDesk',
    'Mini App support did not reach a different customer session');
$supportFromBot = $shopReply('/support', 'second', 420001);
check(in_array('https://t.me/SecondDesk', array_column(array_merge(...$supportFromBot['reply_markup']['inline_keyboard']), 'url'), true),
    'Mini App support did not reach the native bot');
echo "Second seller setup passed: initial card and support persisted from the mobile Mini App.\n";

require __DIR__ . '/agent-first-sale.php';
$otherCommand = \Faoxima\Orders\Checkout\TransferDestination::request($pdo,'second',$bothShops['second'],420002,
    '4012888888881881','مقصد دوم')['command'];
$otherKey = substr($otherCommand,-32);
try {
    \Faoxima\Orders\Checkout\TransferDestination::respond($pdo,$bothShops,420001,'preview',$otherKey);
    throw new RuntimeException('Cross-owner destination review');
} catch (DomainException) {
}
[, $otherMarkup] = \Faoxima\Orders\Checkout\TransferDestination::respond($pdo,$bothShops,420002,'preview',$otherKey);
$otherConfirmation = substr($otherMarkup['inline_keyboard'][0][0]['callback_data'],-32);
\Faoxima\Orders\Checkout\TransferDestination::respond($pdo,$bothShops,420002,'cardyes',$otherConfirmation);
check(SellerTransfer::holder($pdo,24) === 'مقصد دوم' && SellerTransfer::holder($pdo,22) === 'نام دوم'
    && !SellerTransfer::status($pdo,24,$renewInvoice)
    && !\Faoxima\Orders\Checkout\TransferDestination::forInvoice($pdo,24,$renewInvoice),
    'Second store could see another store payment');
$pdo->exec("UPDATE user SET agent='f' WHERE id=420002");
echo "Two active owners: isolated policy, challenge and receipt scope passed.\n";
