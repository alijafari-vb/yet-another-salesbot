<?php

declare(strict_types=1);

// The registered seller and the customer use the same menu and signed Mini App endpoint.
$ownerButton = static fn (string $key): string => $button([
    'reply_markup' => json_encode($lastSeller()['reply_markup'], JSON_THROW_ON_ERROR),
], $key);
$ownerApi = '/api/checkout-draft.php?channel=seller';
$ownerAuth = [$proof($id, $channels['seller']['botToken'])];
$visitorAuth = [$proof($id + 1, $channels['seller']['botToken'])];
check($request($ownerApi . '&view=brand', 200, null, $ownerAuth)['obj']['ownerPurchase'] === true
    && !isset($request($ownerApi . '&view=offers', 200, null, $visitorAuth)['obj'][0]['ownerPurchase']),
    'Owner checkout visibility');
$nativeSeller('/shop');
$nativeSeller($ownerButton('q'));
$nativeSeller($ownerButton('an'));
$prompt = $lastSeller();
check($prompt['reply_markup']['force_reply'] === true, 'Missing owner name prompt');
$reply = $makeUpdate($id, 'office ۲');
$reply['message']['reply_to_message'] = ['message_id' => 13567, 'from' => ['is_bot' => true, 'id' => 124], 'text' => $prompt['text']];
$edgeUpdate($reply, 200, 'seller');
$accept = $ownerButton('ac');
$reference = substr($accept, 6);
$confirm = ['ownerAction' => 'confirm', 'reference' => $reference];
$status = ['ownerAction' => 'status', 'reference' => $reference];
$request($ownerApi, 403, $confirm, $visitorAuth);
$request($ownerApi, 403, $status, $visitorAuth);
$request($ownerApi, 400, $confirm + ['actor' => $id], $ownerAuth);
$edgeUpdate($makeUpdate($id + 1, $accept), 200, 'seller');
$preview = $request($ownerApi, 200, $status, $ownerAuth)['obj'];
check(!$preview['confirmed'] && $preview['quantity'] === 2 && $preview['profit'] === 70000
    && str_contains($lastSeller()['text'], $preview['items'][1]['name']), 'Private group preview mismatch');
$nativeSeller($accept);
check(str_contains($lastSeller()['text'], 'در صف'), 'Seller confirmation did not queue the order');
$batch = $request($ownerApi, 200, $confirm, $ownerAuth)['obj'];
check($batch['confirmed'] && $batch['sale'] === 0 && $batch['delivered'] === 0
    && $request($ownerApi, 200, ['ownerAction' => 'recent'], $ownerAuth)['obj'] === [$reference], 'Repeated owner confirmation');
$quoteRequest = ['ownerAction' => 'quote', 'requestReference' => 'fixture', 'offer' => 'standard', 'base' => 'single', 'quantity' => 1];
$request($ownerApi, 403, $quoteRequest, $visitorAuth);
$single = $request($ownerApi, 200, $quoteRequest, $ownerAuth)['obj'];
check($single['quantity'] === 1 && $single['cost'] === 54000, 'Owner Mini App preview');
foreach ($batch['items'] as $entry) {
    [$exit] = cli('scripts/checkout-delivery.php', '22', $entry['id']);
    if ($exit === 3) [$exit] = cli('scripts/checkout-delivery.php', '22', $entry['id']);
    check($exit === 0, 'Owner panel delivery');
}
$done = $request($ownerApi, 200, $status, $ownerAuth)['obj'];
check($done['delivered'] === 2 && $done['sale'] === 178000 && $done['cost'] === 108000 && $done['profit'] === 70000,
    'Wrong delivered amount in Mini App');
$report = $request($ownerApi . '&export=seller-invoices&invoiceId=' . $reference, 200, null,
    ['Authorization: Bearer ' . $channels['seller']['reportKey']])['obj'];
check($report['orderType'] === 'دریافت ادمین' && $report['payment'] === null && $report['saleToman'] === 89000
    && $report['costToman'] === 54000 && $report['profitToman'] === 35000
    && $report['reconciliation']['status'] === 'owner_delivered', 'Incorrect owner order report');
$qr = ["ownerAction" => "qr", "reference" => $reference, "index" => 0];
$request($ownerApi, 403, $qr, $visitorAuth);
$matrix = $request($ownerApi, 200, $qr, $ownerAuth)["obj"]["matrix"];
check(str_starts_with($matrix, "1111111") && strlen($matrix) > 400, "Invalid owner QR");
$nativeSeller("ys:as:$reference:0");
$nativeSeller($ownerButton('al'));
check(str_contains($lastSeller()['text'], '35,000') && str_contains($lastSeller()['text'], $done['items'][0]['link']), 'Owner link not available in chat');
echo "Registered owner checkout, isolation, batch delivery and Mini App totals passed.\n";
