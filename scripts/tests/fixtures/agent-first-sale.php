<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\SellerCredit;

$pdo->prepare("INSERT INTO marzban_panel (code_panel,type,status,url_panel,username_panel,
    version_panel,conecton,api_key,on_hold_test) VALUES ('gamma','rebecca','active',?,'gamma','0','offconecton','fixture-gamma','0')")
    ->execute([$provider]);
SellerCredit::configure($pdo, 24, 54000, false);
$managementSession = time() - 1;
$firstLedger = SellerCredit::statement($pdo, 22);
$readSecond = static fn (string $invoice) => $request($secondApi . '&invoiceId=' . $invoice, 200, null, $secondBuyer)['obj'];
$draft = $request($secondApi, 200, ['offer' => 'standard', 'requestReference' => 'second-first-sale'], $secondBuyer)['obj'];
$purchase = ['draftId' => $draft['draftId']];
$order = $request($secondApi, 200, $purchase, $secondBuyer)['obj'];
$secondInvoice = $order['invoiceId'];
check($secondInvoice !== $workerInvoice && $order['transferCard'] === '4000000000000002'
    && $order['transferHolder'] === 'فروشگاه دوم' && $order['transferAmountToman'] === '89000'
    && $request($secondApi, 200, $purchase, $secondBuyer)['obj']['invoiceId'] === $secondInvoice
    && SellerCredit::statement($pdo, 24)['reservedToman'] === 54000,
    'Second store did not reserve the exact available credit or returned the wrong payment destination');
// Keep the customer ID the same and switch only the authorized bot and tenant.
$request($secondApi . '&invoiceId=' . $workerInvoice, 404, null, $secondOwner);
$request($sellerApi . '&invoiceId=' . $secondInvoice, 404, null, $ownerProof);
$request($secondApi . '&card=upload', 200, ['invoice' => $secondInvoice, 'photo' => $photo], $secondBuyer);
$receipts = $request($secondApi . '&card=inbox', 200, [], $secondOwner)['obj']['items'];
check(count($receipts) === 1 && $receipts[0]['invoice'] === $secondInvoice, 'Second store inbox did not isolate the receipt');
$approval = ['receipt' => $receipts[0]['receipt'], 'amount' => '89000', 'tracking' => '987654321'];
$request($sellerApi . '&card=approve', 409, $approval, $ownerProof);
$request($secondApi . '&card=approve', 403, $approval, $secondBuyer);
$request($secondApi . '&card=approve', 200, $approval, $secondOwner);
$request($secondApi . '&card=approve', 200, $approval, $secondOwner);
[$deliveredSecond] = cli('scripts/checkout-delivery.php', '24', $secondInvoice);
$secondSale = $readSecond($secondInvoice);
$secondLink = $secondSale['subscriptionUrl'] ?? '';
$native = $shopReply('ys:o:' . $secondInvoice, 'second', 420001);
$secondLedger = SellerCredit::statement($pdo, 24);
$panels = json_decode(file_get_contents($statePath), true, 16, JSON_THROW_ON_ERROR);
foreach (['beta' => $firstLink, 'gamma' => $secondLink] as $panel => $link) {
    check($panels[$panel]['creates'] === 1
        && array_column(array_values($panels[$panel]['accounts']), 'subscription_url') === [parse_url($link, PHP_URL_PATH)],
        'The delivered link must match exactly one account in its assigned panel');
}
check($deliveredSecond === 0 && $secondSale['status'] === 'delivered'
    && str_starts_with($secondLink, $provider . '/gamma/sub/') && $secondLink !== $firstLink
    && str_contains($native['text'], $secondLink)
    && (int) $scalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=24') === 1
    && $secondLedger['outstandingToman'] === 54000 && $secondLedger['reservedToman'] === 0 && $secondLedger['reconciled']
    && SellerCredit::statement($pdo, 22) === $firstLedger && $refresh()['subscriptionUrl'] === $firstLink,
    'Second store delivery or wholesale capture did not reconcile independently');
$managementRead = ['route' => 'owner/manage', 'phase' => 'read', 'context' => []];
$secondDashboard = $request($secondApi . '&workspace=1', 200, $managementRead,
    [$proof(420002, $secondToken, $managementSession)])['obj'];
check($secondDashboard['values']['t20'] === '۸۹٬۰۰۰' && $secondDashboard['values']['t22'] === '۳۵٬۰۰۰'
    && $secondDashboard['values']['t2'] === 'توقف فروش' && !isset($secondDashboard['actions']['n23']),
    'Management totals must exclude other stores and insufficient credit must stop new sales');
$futureDashboard = $request($secondApi . '&workspace=1', 200, $managementRead,
    [$proof(420002, $secondToken, time() + 1)])['obj'];
check($futureDashboard['values']['t20'] === '۰' && $futureDashboard['values']['t22'] === '۰',
    'Pre-session payments must not appear in the session totals');
echo "First sale in two stores passed: separate recipients and ledgers, bot and Mini App readback, once-only delivery.\n";
