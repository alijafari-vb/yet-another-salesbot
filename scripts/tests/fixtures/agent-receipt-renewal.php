<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerTransfer;
use Faoxima\Telegram\Runtime\SellerBotRegistry;

// Included by the disposable four-entry fixture after the seller bot token rotation.
// The Telegram relay, Worker boundary and Rebecca panel are local fixtures only.
$receiptToken = $channels['seller']['botToken'];
$receiptOwner = 420001;
$receiptBuyer = 420002;
$receiptApi = '/api/checkout-draft.php?channel=seller';
check(SellerBotRegistry::active($pdo, 'seller', $channels['seller']), 'Receipt flow needs an active seller bot');
SellerCredit::configure($pdo, 22, 1000000, false);
$receiptOwnerProof = [$proof($receiptOwner, $receiptToken)];
$receiptBuyerProof = [$proof($receiptBuyer, $receiptToken)];
$receiptGo = static fn (array $reply, string $key): string =>
    $button(['reply_markup' => json_encode($reply['reply_markup'], JSON_THROW_ON_ERROR)], $key);
$receiptScalar = static function (string $sql, array $params = []) use ($pdo) {
    $statement = $pdo->prepare($sql);
    $statement->execute($params);
    return $statement->fetchColumn();
};
$receiptPhoto = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Wl2nWQAAAAASUVORK5CYII=';
$receiptBytes = base64_decode($receiptPhoto, true);
check(is_string($receiptBytes) && $receiptBytes !== '', 'Receipt fixture photo must decode');
$receiptBotId = strstr($receiptToken, ':', true);
check($receiptBotId === '124', 'Receipt flow expects the managed seller bot ID');

$receiptWorker = static function (array $update) use ($base, $gatewayPeers, $channels, $receiptOwner, $receiptBuyer,
    $receiptPhoto): array {
    $payload = [
        'port' => parse_url($base, PHP_URL_PORT),
        'peer' => 'cards-peer',
        'key' => $gatewayPeers['cards-peer']['key'],
        'channels' => [
            'primary' => ['botToken' => '123:' . str_repeat('a', 24), 'webhookSecret' => str_repeat('0', 64)],
            'seller' => ['botToken' => $channels['seller']['botToken'],
                'webhookSecret' => $channels['seller']['webhookSecret']],
        ],
        'testers' => [$receiptOwner, $receiptBuyer],
        'update' => $update,
        'photoBase64' => $receiptPhoto,
        'filePath' => 'photos/receipt-fixture.png',
    ];
    $process = proc_open(['node', __DIR__ . '/agent-chat-receipt-worker.mjs'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    check(is_resource($process), 'Cannot start the chat receipt Worker fixture');
    fwrite($pipes[0], json_encode($payload, JSON_THROW_ON_ERROR));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    check($exit === 0, 'Chat receipt Worker fixture failed: ' . substr(trim((string) $stderr), 0, 400));
    $decoded = json_decode(trim((string) $stdout), true, 32, JSON_THROW_ON_ERROR);
    check(is_array($decoded), 'Chat receipt Worker output is not JSON');
    return $decoded;
};
$receiptUpdate = static function (int $updateId, int $messageId, string $invoiceText) use ($receiptBuyer, $receiptBotId,
    $receiptBytes): array {
    return [
        'update_id' => $updateId,
        'message' => [
            'message_id' => $messageId,
            'date' => time(),
            'from' => ['id' => $receiptBuyer, 'is_bot' => false, 'first_name' => 'Fixture', 'language_code' => 'fa'],
            'chat' => ['id' => $receiptBuyer, 'type' => 'private'],
            'photo' => [
                ['file_id' => 'AgACAgQAAxkBAAIBY2Zk_receipt_small', 'width' => 320, 'height' => 240, 'file_size' => 600],
                ['file_id' => 'AgACAgQAAxkBAAIBY2Zk_receipt_large', 'width' => 640, 'height' => 480,
                    'file_size' => strlen($receiptBytes)],
            ],
            'reply_to_message' => [
                'message_id' => 61003,
                'date' => time(),
                'from' => ['id' => (int) $receiptBotId, 'is_bot' => true, 'username' => 'FixtureAgentBot'],
                'chat' => ['id' => $receiptBuyer, 'type' => 'private'],
                'text' => $invoiceText,
            ],
            'caption' => 'رسید آزمایشی',
        ],
    ];
};
$receiptDeliver = static function (string $invoice) use ($pdo): void {
    [$code, $detail] = cli('scripts/checkout-delivery.php', '22', $invoice);
    if ($code === 3) {
        $pdo->prepare('UPDATE checkout_seller_delivery_lease SET expires_at=0 WHERE invoice_id=UNHEX(?)')
            ->execute([$invoice]);
        [$code, $detail] = cli('scripts/checkout-delivery.php', '22', $invoice);
    }
    check($code === 0 && (json_decode((string) $detail, true)['status'] ?? '') === 'delivered',
        'Receipt delivery failed for ' . $invoice . ': ' . substr((string) $detail, 0, 200));
};
$receiptPanel = static function () use ($statePath): array {
    $state = json_decode(file_get_contents($statePath), true, 16, JSON_THROW_ON_ERROR);
    return $state['beta'];
};
$receiptFindAccount = static function (array $panel, string $url): array {
    $path = parse_url($url, PHP_URL_PATH);
    foreach ($panel['accounts'] as $name => $account) {
        if (($account['subscription_url'] ?? null) === $path) return [$name, $account];
    }
    throw new RuntimeException('Delivered subscription was not found in the Rebecca fixture: ' . $path);
};

$paymentsBefore = (int) $receiptScalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22');
$panelBefore = $receiptPanel();
$catalogReply = $shopReply('/shop');
$quoteReply = $shopReply($receiptGo($catalogReply, 'q'));
check(preg_match('/([0-9][0-9,]*)\s*تومان/u', $quoteReply['text'], $quotePrice) === 1,
    'Seller purchase quote did not show a price');
$purchaseAmount = (int) str_replace(',', '', $quotePrice[1]);
$offerList = $request($receiptApi . '&view=offers', 200, null, $receiptBuyerProof)['obj'];
check($purchaseAmount > 0 && in_array($purchaseAmount, array_map('intval', array_column($offerList, 'finalPrice')), true),
    'Seller purchase quote differs from the configured catalog price');
$issueButton = $receiptGo($quoteReply, 'p');
$orderReply = $shopReply($issueButton);
$purchaseInvoice = $invoice($orderReply);
check(str_starts_with($orderReply['text'], 'فاکتور ' . $purchaseInvoice . "\n")
    && str_contains($orderReply['text'], 'کارت‌به‌کارت')
    && str_contains($orderReply['text'], 'عکس رسید را در پاسخ به همین پیام بفرستید'),
    'Seller chat invoice must start with the invoice reference and ask for a photo reply');
$issued = CheckoutInvoices::find($pdo, 22, (string) $receiptBuyer, $purchaseInvoice);
check(($issued['state'] ?? null) === 'awaiting_payment' && (int) $issued['final_price'] === $purchaseAmount,
    'Seller chat invoice was not awaiting the exact purchase amount');

$updateId = 61001;
$photoUpdate = $receiptUpdate($updateId, 61002, $orderReply['text']);
$worker = $receiptWorker($photoUpdate);
check($worker['status'] === 200, 'Chat receipt Worker returned HTTP ' . $worker['status']);
check($worker['calls'] === ['core:receipt-check:200', 'getFile', 'file', 'core:chat-receipt:200', 'sendMessage'],
    'Chat receipt Worker path mismatch: ' . json_encode($worker['calls'], JSON_UNESCAPED_UNICODE));
check(count($worker['sends']) === 1 && (int) $worker['sends'][0]['chat_id'] === $receiptBuyer
    && $worker['sends'][0]['text'] === 'رسید ثبت شد و در انتظار بررسی نماینده است. دوباره واریز نکنید.',
    'Chat receipt acknowledgement was not sent once to the buyer');
$receipt = $pdo->prepare('SELECT LOWER(HEX(receipt_id)) AS id,state,photo,photo_hash,submitted_at
    FROM checkout_card_receipt WHERE tenant_id=22 AND invoice_id=UNHEX(?)');
$receipt->execute([$purchaseInvoice]);
$receiptRow = $receipt->fetch(PDO::FETCH_ASSOC);
check($receiptRow && $receiptRow['state'] === 'pending' && $receiptRow['photo'] === $receiptBytes
    && $receiptRow['photo_hash'] === hash('sha256', $receiptBytes, true),
    'Chat photo was not stored byte-for-byte on the purchase invoice');
$receiptId = $receiptRow['id'];
check((int) $receiptScalar('SELECT COUNT(*) FROM seller_bot_updates WHERE bot_id=124 AND update_id=?', [$updateId]) === 1,
    'Chat receipt update was not recorded once');
check((int) $receiptScalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22') === $paymentsBefore
    && (CheckoutInvoices::find($pdo, 22, (string) $receiptBuyer, $purchaseInvoice)['state'] ?? null) === 'awaiting_payment',
    'A chat photo alone recorded a payment');

$replay = $receiptWorker($photoUpdate);
check($replay['status'] === 200 && $replay['calls'] === ['core:receipt-check:200'] && $replay['sends'] === [],
    'Replaying the same photo update downloaded or acknowledged it twice');

$inbox = $request($receiptApi . '&card=inbox', 200, [], $receiptOwnerProof)['obj']['items'];
$inboxByInvoice = array_column($inbox, null, 'invoice');
check(isset($inboxByInvoice[$purchaseInvoice]) && $inboxByInvoice[$purchaseInvoice]['receipt'] === $receiptId
    && (int) $inboxByInvoice[$purchaseInvoice]['amount'] === $purchaseAmount
    && (int) $inboxByInvoice[$purchaseInvoice]['is_expired'] === 0,
    'Seller inbox did not show the chat receipt on its own invoice');
$request($receiptApi . '&card=inbox', 403, [], $receiptBuyerProof);
$storedPhoto = $request($receiptApi . '&card=photo', 200, ['receipt' => $receiptId], $receiptOwnerProof)['obj'];
check(($storedPhoto['photo'] ?? null) === $receiptPhoto && ($storedPhoto['type'] ?? null) === 'image/png'
    && ($storedPhoto['destinationLast4'] ?? null) === substr((string) SellerTransfer::card($pdo, 22), -4),
    'Seller photo readback or destination binding differs from the uploaded chat receipt');

$reviewBefore = (int) $receiptScalar('SELECT COUNT(*) FROM checkout_receipt_review WHERE tenant_id=22');
$request($receiptApi . '&card=approve', 409,
    ['receipt' => $receiptId, 'amount' => (string) ($purchaseAmount - 1), 'tracking' => '555666777'], $receiptOwnerProof);
check((int) $receiptScalar('SELECT COUNT(*) FROM checkout_receipt_review WHERE tenant_id=22') === $reviewBefore
    && (int) $receiptScalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22') === $paymentsBefore,
    'Wrong chat receipt amount created a payment or review row');
$approval = ['receipt' => $receiptId, 'amount' => (string) $purchaseAmount, 'tracking' => '000555666777'];
$request($receiptApi . '&card=approve', 200, $approval, $receiptOwnerProof);
$request($receiptApi . '&card=approve', 200, $approval, $receiptOwnerProof);
$approved = $pdo->prepare('SELECT state,photo IS NULL AS cleared FROM checkout_card_receipt
    WHERE tenant_id=22 AND invoice_id=UNHEX(?)');
$approved->execute([$purchaseInvoice]);
$approvedRow = $approved->fetch(PDO::FETCH_ASSOC);
check($approvedRow && $approvedRow['state'] === 'approved' && (int) $approvedRow['cleared'] === 1,
    'Approval did not clear the stored chat photo');
check((int) $receiptScalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22 AND invoice_id=UNHEX(?)',
        [$purchaseInvoice]) === 1
    && $receiptScalar("SELECT payment_id FROM checkout_seller_payment WHERE tenant_id=22 AND invoice_id=UNHEX(?)",
        [$purchaseInvoice]) === 'card/555666777',
    'Chat receipt approval must record one payment with leading zeros stripped from the tracking code');
check((CheckoutInvoices::find($pdo, 22, (string) $receiptBuyer, $purchaseInvoice)['state'] ?? null) === 'ready_for_delivery',
    'Approved chat receipt did not queue delivery');

$receiptDeliver($purchaseInvoice);
$buyerView = $request($receiptApi . '&invoiceId=' . $purchaseInvoice, 200, null, $receiptBuyerProof)['obj'];
$purchaseLink = $buyerView['subscriptionUrl'] ?? '';
$renewalOffer = $buyerView['renewalOffer'] ?? [];
$renewalAmount = (int) ($renewalOffer['finalPrice'] ?? 0);
check(($buyerView['status'] ?? null) === 'delivered' && (int) $buyerView['finalPrice'] === $purchaseAmount
    && str_starts_with($purchaseLink, $provider . '/beta/sub/')
    && $renewalAmount > 0 && is_string($renewalOffer['offer'] ?? null),
    'Mini App did not continue the same delivered purchase or offer its renewal');
$orderText = $shopReply('ys:o:' . $purchaseInvoice)['text'];
check(str_contains($orderText, 'سرویس تحویل شد') && str_contains($orderText, $purchaseLink),
    'Seller bot did not show the delivered subscription for the chat order');
$panelAfterPurchase = $receiptPanel();
[$accountName, $accountBefore] = $receiptFindAccount($panelAfterPurchase, $purchaseLink);
check($panelAfterPurchase['creates'] === $panelBefore['creates'] + 1,
    'Purchase delivery created an unexpected number of provider accounts');

$renewDraft = $request($receiptApi, 200, [
    'offer' => $renewalOffer['offer'], 'requestReference' => 'chat-receipt-renewal', 'renewalOf' => $purchaseInvoice,
], $receiptBuyerProof)['obj'];
check((int) $renewDraft['finalPrice'] === $renewalAmount,
    'Mini App renewal quote differs from the configured renewal price');
$renewOrder = $request($receiptApi, 200, ['draftId' => $renewDraft['draftId']], $receiptBuyerProof)['obj'];
$renewInvoice = $renewOrder['invoiceId'] ?? '';
check(preg_match('/\A[a-f0-9]{32}\z/', $renewInvoice) === 1 && $renewInvoice !== $purchaseInvoice
    && ($renewOrder['renewalOf'] ?? null) === $purchaseInvoice
    && ($renewOrder['status'] ?? null) === 'awaiting_payment' && (int) $renewOrder['finalPrice'] === $renewalAmount,
    'Mini App renewal did not create a distinct invoice for the same subscription');
$renewReply = $shopReply('ys:o:' . $renewInvoice);
check(str_starts_with($renewReply['text'], 'فاکتور ' . $renewInvoice . "\n")
    && !str_contains($renewReply['text'], 'فاکتور ' . $purchaseInvoice),
    'Renewal invoice message must carry the new invoice reference');
$renewUpdateId = 61101;
$renewWorker = $receiptWorker($receiptUpdate($renewUpdateId, 61102, $renewReply['text']));
check($renewWorker['status'] === 200
    && $renewWorker['calls'] === ['core:receipt-check:200', 'getFile', 'file', 'core:chat-receipt:200', 'sendMessage']
    && count($renewWorker['sends']) === 1,
    'Renewal chat photo did not follow the same Worker acknowledgement path');
$renewReceipt = $receiptScalar('SELECT LOWER(HEX(receipt_id)) FROM checkout_card_receipt
    WHERE tenant_id=22 AND invoice_id=UNHEX(?) AND state=?', [$renewInvoice, 'pending']);
check(is_string($renewReceipt) && preg_match('/\A[a-f0-9]{32}\z/', $renewReceipt) === 1
    && (int) $receiptScalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22 AND invoice_id=UNHEX(?)',
        [$renewInvoice]) === 0,
    'Renewal chat receipt did not wait for seller review');
$request($receiptApi . '&card=approve', 200,
    ['receipt' => $renewReceipt, 'amount' => (string) $renewalAmount, 'tracking' => '000888999000'], $receiptOwnerProof);
check($receiptScalar('SELECT state FROM checkout_card_receipt WHERE receipt_id=UNHEX(?)', [$renewReceipt]) === 'approved'
    && $receiptScalar('SELECT photo FROM checkout_card_receipt WHERE receipt_id=UNHEX(?)', [$renewReceipt]) === null,
    'Renewal approval did not close the receipt or clear its photo');
$receiptDeliver($renewInvoice);

$buyerRenewed = $request($receiptApi . '&invoiceId=' . $renewInvoice, 200, null, $receiptBuyerProof)['obj'];
check(($buyerRenewed['status'] ?? null) === 'delivered' && ($buyerRenewed['renewalOf'] ?? null) === $purchaseInvoice
    && ($buyerRenewed['finalPrice'] ?? null) === $renewalAmount && ($buyerRenewed['subscriptionUrl'] ?? null) === $purchaseLink,
    'Renewal did not keep the same delivered subscription');
$panelAfterRenewal = $receiptPanel();
[$renewAccountName, $accountAfter] = $receiptFindAccount($panelAfterRenewal, $purchaseLink);
check($renewAccountName === $accountName && $accountAfter['id'] === $accountBefore['id']
    && $accountAfter['used_traffic'] === $accountBefore['used_traffic']
    && $accountAfter['data_limit'] === $accountBefore['data_limit']
    && $accountAfter['expire'] - $accountBefore['expire'] === 30 * 86400
    && $panelAfterRenewal['creates'] === $panelAfterPurchase['creates']
    && ($panelAfterRenewal['renewals'] ?? 0) === ($panelAfterPurchase['renewals'] ?? 0) + 1,
    'Renewal changed the subscription identity or applied the wrong number of times');
check((int) $receiptScalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22') === $paymentsBefore + 2
    && (int) $receiptScalar('SELECT COUNT(*) FROM checkout_seller_payment WHERE tenant_id=22 AND invoice_id IN
        (UNHEX(?), UNHEX(?)) AND payment_id IN (?, ?)', [$purchaseInvoice, $renewInvoice, 'card/555666777', 'card/888999000']) === 2,
    'Purchase and renewal payment records did not reconcile separately');
check(SellerCredit::statement($pdo, 22)['reconciled'] === true,
    'Seller wholesale ledger stopped reconciling after the renewal');
echo "Chat photo receipt, Mini App continuation, renewal and delivery passed on one subscription.\n";
