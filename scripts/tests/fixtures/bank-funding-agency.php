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
check($bankEvent($receipt,200)['status'] === 'recorded' && $bankEvent($receipt,200)['status'] === 'replayed',
    'Central agency receipt did not record exactly once');
[$code,$result] = cli('scripts/checkout-seller-credit.php','verify-funding','primary',$fund['id'],
    $receipt['paymentId'],$receipt['destinationId'],(string)$receipt['amountToman']);
check($code === 0 && (json_decode($result,true)['status'] ?? '') === 'replayed','The existing finance CLI must use the same bank claim as HTTP');
$after = SellerCredit::statement($pdo,22);
check($after['depositedToman'] === $advance['depositedToman']+25000
    && $after['outstandingToman'] === $advance['outstandingToman'] && $after['reconciled'],
    'Agency cash must increase only prepaid credit and reconcile');
check($request($sellerApi,200,$agency+['phase'=>'read'],$ownerProof)['obj']['funding']['status'] === 'paid',
    'Agency funding did not read back from the origin surface');
echo "Agency funding HTTP passed: owner isolation, central destination, cross-wallet receipt denial and one confirmed advance.\n";
