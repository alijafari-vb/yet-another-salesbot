<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\SellerCredit;

$sellerApi = '/api/checkout-draft.php?channel=seller';
$ownerProof = [$proof(420001,$sellerBotKey)];
$agency = ['funding'=>true,'route'=>'owner/agencyFund','context'=>(object)[]];
$request($sellerApi,403,$agency+['phase'=>'read'],[$proof(420002,$sellerBotKey)]);
$request($mini,403,$agency+['phase'=>'read'],[$proof(420001)]);
$read = $request($sellerApi,200,$agency+['phase'=>'read'],$ownerProof)['obj'];
check($read['route'] === 'owner/agencyFund' && !isset($read['actions']['n57']),
    'An active browser request must prohibit opening a second charge');
$fund = $read['funding'] ?? null;
check($fund && $fund['status'] === 'pending' && $fund['destination'] === 'centre-test' && $fund['amountToman'] === 25000,
    'Agency did not recover its browser funding request for the central destination');
$advance = SellerCredit::statement($pdo,22);
$receipt = ['fundingId'=>$fund['id'],'amountToman'=>25000,'destinationId'=>'centre-test','paymentId'=>'bank:agency-fixture'];
$bankEvent(['paymentId'=>'bank:primary-fixture']+$receipt,409);
$pdo->prepare('UPDATE checkout_bank_funding SET expires_at=? WHERE id=UNHEX(?)')->execute([time()-5,$fund['id']]);
check($bankEvent($receipt,200)['status'] === 'held' && $bankEvent($receipt,200)['status'] === 'held',
    'Replayed late bank callbacks must store only one hold');
check(SellerCredit::statement($pdo,22)['depositedToman'] === $advance['depositedToman'],
    'An unresolved late receipt increased prepaid credit');
$held = $request($sellerApi,200,$agency+['phase'=>'read'],$ownerProof)['obj'];
check($held['funding']['status'] === 'late_review' && !isset($held['funding']['card']) && $held['actions'] === [],
    'The late readback exposed payment information or a new funding action');
$browserAction('seller-rotate.cjs',[$base,substr($ownerProof[0],strlen('X-Telegram-Init-Data: ')),$fund['id']]);
[$code,$queue] = cli('scripts/checkout-seller-credit.php','late-funding','primary');
check($code === 0 && array_column(json_decode($queue,true)['items'],'fundingId') === [$fund['id']],
    'The finance CLI did not expose the held receipt');
$resolve = static fn () => cli('scripts/checkout-seller-credit.php','resolve-late-funding','primary',$fund['id'],
    $receipt['paymentId'],$receipt['destinationId'],(string)$receipt['amountToman']);
[$code,$result] = $resolve();
check($code === 0 && (json_decode($result,true)['status'] ?? '') === 'recorded','Finance could not settle the held receipt');
[$code,$result] = $resolve();
check($code === 0 && (json_decode($result,true)['status'] ?? '') === 'replayed'
    && $bankEvent($receipt,200)['status'] === 'replayed','The manual decision did not share the HTTP claim');
$after = SellerCredit::statement($pdo,22);
check($after['depositedToman'] === $advance['depositedToman']+25000
    && $after['outstandingToman'] === $advance['outstandingToman'] && $after['reconciled'],
    'Agency cash must increase only prepaid credit and reconcile');
check($request($sellerApi,200,$agency+['phase'=>'read'],$ownerProof)['obj']['funding']['status'] === 'paid',
    'Agency funding did not read back from the origin surface');
echo "Agency funding HTTP passed: owner isolation, central destination, cross-wallet receipt denial and one confirmed advance.\n";
