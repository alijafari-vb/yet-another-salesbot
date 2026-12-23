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
$ownerRenew = ['ownerAction' => 'renew', 'reference' => $reference];
$request($ownerApi, 403, $ownerRenew, $visitorAuth);
$request($ownerApi, 400, $ownerRenew + ['index' => '0'], $ownerAuth);
$request($ownerApi, 409, $ownerRenew + ['index' => 2], $ownerAuth);
$nativeSeller($ownerButton('ai'));
$oneRenewal = $request($ownerApi, 200, $ownerRenew + ['index' => 0], $ownerAuth)['obj'];
check($oneRenewal['quantity'] === 1 && $oneRenewal['cost'] === 28000
    && $ownerButton('ac') === 'ys:ac:' . $oneRenewal['reference'], 'Different single renewal in bot and app');
$nativeSeller("ys:as:$reference:0");
$nativeSeller($ownerButton('ar'));
$groupRenewal = $request($ownerApi, 200, $ownerRenew, $ownerAuth)['obj'];
check($groupRenewal['renewal'] && !$groupRenewal['confirmed'] && $groupRenewal['profit'] === 34000
    && $ownerButton('ac') === 'ys:ac:' . $groupRenewal['reference'], 'Different group renewal in bot and app');
echo "Owner single and batch renewal previews agreed across bot and Mini App.\n";
$nativeSeller($ownerButton('ac'));
$renewId = $groupRenewal['reference'];
$renewReport = static fn () => $request($ownerApi . '&export=seller-invoices&invoiceId=' . $renewId, 200, null,
    ['Authorization: Bearer ' . $channels['seller']['reportKey']])['obj'];
check($renewReport()['reconciliation']['status'] === 'owner_pending', 'Renewal reservation report');
foreach ($groupRenewal['items'] as $entry) {
    [$exit] = cli('scripts/checkout-delivery.php', '22', $entry['id']);
    if ($exit === 3) [$exit] = cli('scripts/checkout-delivery.php', '22', $entry['id']);
    check($exit === 0, 'Owner renewal delivery');
}
$renewed = $request($ownerApi, 200, ['ownerAction' => 'confirm', 'reference' => $renewId], $ownerAuth)['obj'];
$report = $renewReport();
check($renewed['delivered'] === 2 && $report['orderType'] === 'تمدید ادمین' && $report['renewalOf'] === $reference
    && $report['payment'] === null && $report['saleToman'] === 45000 && $report['costToman'] === 28000
    && $report['profitToman'] === 17000 && $report['reconciliation']['status'] === 'owner_delivered', 'Owner renewal report');
$changeCost = $pdo->prepare('UPDATE checkout_seller_credit_hold SET amount_toman=? WHERE tenant_id=22 AND invoice_id=UNHEX(?)');
try {
    $changeCost->execute([28001, $renewId]);
    check($renewReport()['reconciliation']['status'] === 'review', 'Unmatched owner cost accepted');
} finally {
    $changeCost->execute([28000, $renewId]);
}
echo "Owner renewal report passed reservation, capture and one-toman discrepancy.\n";
$inbox = static fn ($data, $status = 200) => $request($ownerApi, $status, $data, $visitorAuth)['obj'] ?? [];
$invite = $inbox(['handoff' => 'request'])['items'][0];
$offerTransfer = ['handoff' => 'offer', 'source' => $reference, 'code' => $invite['code']];
$inbox($offerTransfer, 409);
$request($ownerApi, 401, $offerTransfer, [$proof($id, $channels['seller']['botToken'], time() - 3601)]);
check($inbox(['handoff' => 'inbox'])['items'][0]['state'] === 'requested',
    'An expired owner session offered a subscription');
$request($ownerApi, 200, $offerTransfer, $ownerAuth);
$offered = $inbox(['handoff' => 'inbox'])['items'][0];
check($offered['state'] === 'offered' && !$offered['link'] && !isset($offered['cost']), 'Premature transfer link');
$receive = ['handoff' => 'accept', 'code' => $invite['code']];
$request($ownerApi, 409, $receive, $ownerAuth);
$request($ownerApi, 409, $receive, [$proof($id + 2, $channels['seller']['botToken'])]);
$received = $inbox($receive)['items'][0];
check($received['state'] === 'received' && $received['link'] && $received['link'] !== $done['items'][0]['link']
    && $inbox($receive)['items'][0] === $received, 'Receiver did not get a unique link');
$request($ownerApi, 409, $qr, $ownerAuth);
$request($ownerApi, 409, $ownerRenew, $ownerAuth);
$old = $request($ownerApi, 200, $status, $ownerAuth)['obj'];
check(!$old['items'][0]['link'] && $old['items'][1]['link'] === $done['items'][1]['link']
    && $renewReport() === $report, 'Old access retained or report changed');
$nativeSeller("ys:al:$reference:0");
check(!str_contains($lastSeller()['text'], $done['items'][0]['link']), 'Old bot callback exposed transferred link');
echo "Signed transfer passed recipient consent, changed link, QR and bot cutoff, report preservation.\n";
$receiverServices = $request($ownerApi . '&view=subscriptions', 200, null, $visitorAuth)['obj']['items'];
$transferred = array_values(array_filter($receiverServices, static fn ($item) => !empty($item['transferred'])));
check(count($transferred) === 1 && $transferred[0]['invoice_id'] === null && $transferred[0]['service_id'] === $invite['code']
    && $transferred[0]['source'] === 'rebecca', 'Transferred service missing or invoice access granted');
$request($ownerApi . '&invoiceId=' . $reference, 404, null, $visitorAuth);
