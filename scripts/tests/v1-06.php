<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;
use Faoxima\Orders\Checkout\CheckoutChannels;
use Faoxima\Orders\Checkout\SellerTransfer;

require dirname(__DIR__, 2) . '/src/bootstrap.php';

function checkV106(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function startV106(string $router, array $env): array
{
    $log = tempnam(sys_get_temp_dir(), 'v106-http-');
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', '-S', '127.0.0.1:0', '-t', dirname(__DIR__, 2), $router],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__, 2), $env);
    $deadline = microtime(true) + 10;
    $output = '';
    while (microtime(true) < $deadline) {
        $output = (string) @file_get_contents($log);
        if (preg_match('~http://127\.0\.0\.1:[0-9]+~', $output, $match)) {
            @unlink($log);
            return [$process, $match[0]];
        }
        usleep(50000);
    }
    proc_terminate($process);
    @unlink($log);
    throw new RuntimeException('Fixture server did not start.');
}

function callV106(string $url, string $method = 'GET', ?array $body = null, array $headers = []): array
{
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_NOPROXY => '127.0.0.1,localhost',
        CURLOPT_CUSTOMREQUEST => $method, CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers)]);
    if ($body !== null) curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($body, JSON_THROW_ON_ERROR));
    $raw = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    return [$status, json_decode((string) $raw, true), (string) $raw];
}

function initV106(int $id, string $token): string
{
    $fields = ['auth_date' => (string) time(), 'user' => json_encode(['id' => $id], JSON_THROW_ON_ERROR)];
    $secret = hash_hmac('sha256', $token, 'WebAppData', true);
    $fields['hash'] = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nuser={$fields['user']}", $secret);
    return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
}

$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an isolated fixture database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
    [PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
foreach ([CheckoutDrafts::tableDdl(), ...CheckoutInvoices::schema()] as $ddl) $db->exec($ddl);
$shopToken = '201:' . str_repeat('a', 32);
$primaryToken = '101:' . str_repeat('b', 32);
$channels = [
    'primary' => ['sellerId' => 21, 'botToken' => $primaryToken, 'webhookSecret' => bin2hex(random_bytes(32)),
        'customerWallet' => true, 'brand' => ['name' => 'فروشگاه اصلی', 'mark' => 'ا', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 89000, 'loyaltyPoints' => 10]]],
    'shop' => ['sellerId' => 22, 'botToken' => $shopToken, 'webhookSecret' => bin2hex(random_bytes(32)),
        'brand' => ['name' => 'فروشگاه آزمایشی', 'mark' => 'آ', 'accent' => '#155e75'],
        'offers' => ['standard' => ['target' => 'standard', 'finalPrice' => 45000]]],
];
$base = json_encode($channels, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
$parsed = CheckoutChannels::parse($base);
checkV106(!empty($parsed['shop']['manualCardOnly']), 'Shop channel was not manual-card only.');
SellerTransfer::register($db, 22, 'tg/420001', '4111111111111111', 'نام آزمایشی');
$env = array_replace(getenv(), [
    'FAOXIMA_TEST_DSN' => getenv('FAOXIMA_TEST_DSN'),
    'FAOXIMA_TEST_DB_USER' => getenv('FAOXIMA_TEST_DB_USER'),
    'FAOXIMA_TEST_DB_PASSWORD' => getenv('FAOXIMA_TEST_DB_PASSWORD'),
    'FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => $base,
    'FAOXIMA_CHECKOUT_DELIVERY_ROUTES' => json_encode([22 => ['standard' => ['driver' => 'rebecca',
        'panelCode' => 'alpha', 'rebeccaAdminId' => 51, 'serviceId' => 71, 'durationDays' => 30,
        'dataLimitBytes' => 10737418240]]], JSON_THROW_ON_ERROR),
    'NO_PROXY' => '127.0.0.1,localhost', 'no_proxy' => '127.0.0.1,localhost',
]);
foreach (['NO_PROXY' => '127.0.0.1,localhost', 'no_proxy' => '127.0.0.1,localhost'] as $k => $v) $env[$k] = $v;
[$process, $origin] = startV106(dirname(__DIR__, 2) . '/scripts/tests/fixtures/v1-03-router.php', $env);
$proof = initV106(420001, $shopToken);
try {
    // Locked flag matrix: allowed primary channel exposes server policy flags; manual seller hides wallet/online/crypto.
    [$status, $brand] = callV106($origin . '/api/checkout-draft.php?channel=shop&view=brand', 'GET', null,
        ['X-Telegram-Init-Data: ' . $proof, 'X-YASB-Design: 3']);
    checkV106($status === 200 && ($brand['obj']['flags']['wallet'] ?? null) === false
        && ($brand['obj']['flags']['deposit'] ?? null) === false && ($brand['obj']['flags']['spend'] ?? null) === false
        && ($brand['obj']['flags']['online'] ?? null) === false && ($brand['obj']['flags']['crypto'] ?? null) === false
        && ($brand['obj']['flags']['trial'] ?? null) === true && ($brand['obj']['flags']['extra'] ?? null) === true
        && ($brand['obj']['flags']['reserve'] ?? null) === true
        && ($brand['obj']['subscriptionNames'] ?? null) === true,
        'Manual shop flags were not fail-closed: ' . $raw = json_encode($brand, JSON_UNESCAPED_UNICODE));
    [$status, $primaryBrand] = callV106($origin . '/api/checkout-draft.php?channel=primary&view=brand', 'GET', null,
        ['X-Telegram-Init-Data: ' . initV106(420001, $primaryToken), 'X-YASB-Design: 3']);
    checkV106($status === 200 && ($primaryBrand['obj']['flags']['wallet'] ?? null) === true
        && ($primaryBrand['obj']['flags']['deposit'] ?? null) === true
        && ($primaryBrand['obj']['flags']['spend'] ?? null) === true
        && ($primaryBrand['obj']['flags']['crypto'] ?? null) === true
        && ($primaryBrand['obj']['flags']['trial'] ?? null) === true
        && ($primaryBrand['obj']['flags']['extra'] ?? null) === true
        && ($primaryBrand['obj']['flags']['reserve'] ?? null) === true,
        'Allowed primary flags were not exposed.');

    // Quote with a real subscription name persists it and remains server-priced.
    [$status, $quote] = callV106($origin . '/api/checkout-draft.php?channel=shop', 'POST',
        ['requestReference' => 'v106-buy-1', 'offer' => 'standard', 'subscriptionName' => 'اشتراک لپ‌تاپ'],
        ['X-Telegram-Init-Data: ' . $proof]);
    checkV106($status === 200 && isset($quote['obj']['draftId']) && $quote['obj']['finalPrice'] === 45000,
        'Quote with subscription name failed.');
    [$status, $invoice] = callV106($origin . '/api/checkout-draft.php?channel=shop', 'POST',
        ['draftId' => $quote['obj']['draftId']], ['X-Telegram-Init-Data: ' . $proof]);
    checkV106($status === 200 && ($invoice['obj']['paymentMethod'] ?? null) === 'manual_card'
        && ($invoice['obj']['receiptState'] ?? null) === null && ($invoice['obj']['paymentBlocked'] ?? null) === false,
        'Fresh manual invoice summary fields are incomplete.');
    $invoiceId = $invoice['obj']['invoiceId'];
    $tinyPng = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Z4x8AAAAASUVORK5CYII=';
    [$status, $upload] = callV106($origin . '/api/checkout-draft.php?channel=shop&card=upload', 'POST',
        ['invoice' => $invoiceId, 'photo' => $tinyPng], ['X-Telegram-Init-Data: ' . $proof]);
    checkV106($status === 200 && ($upload['obj']['status'] ?? null) === 'pending', 'Receipt upload failed.');
    [$status, $invoice] = callV106($origin . '/api/checkout-draft.php?channel=shop&invoiceId=' . $invoiceId, 'GET', null,
        ['X-Telegram-Init-Data: ' . $proof]);
    checkV106($status === 200 && ($invoice['obj']['receiptState'] ?? null) === 'pending'
        && ($invoice['obj']['paymentBlocked'] ?? null) === true
        && ($invoice['obj']['receiptReviewStarted'] ?? null) === false
        && ($invoice['obj']['paymentMethod'] ?? null) === 'manual_card',
        'Pending receipt invoice summary fields are incomplete.');
    $db->prepare('UPDATE checkout_card_receipt SET state=?, review_started_at=? WHERE invoice_id=UNHEX(?)')
        ->execute(['rejected', time(), $invoiceId]);
    $db->prepare("INSERT INTO checkout_receipt_review
        (receipt_id,tenant_id,invoice_id,photo_hash,submitted_at,decision,reviewed_by,reviewed_at,reason)
        SELECT receipt_id,tenant_id,invoice_id,photo_hash,submitted_at,'rejected','fixture',?,?
        FROM checkout_card_receipt WHERE invoice_id=UNHEX(?)")
        ->execute([time(), 'unreadable', $invoiceId]);
    [$status, $invoice] = callV106($origin . '/api/checkout-draft.php?channel=shop&invoiceId=' . $invoiceId, 'GET', null,
        ['X-Telegram-Init-Data: ' . $proof]);
    checkV106($status === 200 && ($invoice['obj']['receiptState'] ?? null) === 'rejected'
        && ($invoice['obj']['receiptReviewStarted'] ?? null) === true
        && ($invoice['obj']['receiptReason'] ?? null) === 'تصویر ناخواناست'
        && ($invoice['obj']['paymentBlocked'] ?? null) === true,
        'Rejected receipt summary fields are incomplete.');
    [$status, $export] = callV106($origin . '/api/checkout-draft.php?channel=shop&export=invoices', 'GET', null,
        ['X-Telegram-Init-Data: ' . $proof]);
    $row = array_column($export['obj']['invoices'] ?? [], null, 'invoiceId')[$invoiceId] ?? null;
    checkV106($status === 200 && is_array($row) && ($row['paymentMethod'] ?? null) === 'manual_card'
        && ($row['receiptState'] ?? null) === 'rejected' && ($row['receiptReviewStarted'] ?? null) === true
        && ($row['paymentBlocked'] ?? null) === true && ($row['receiptReason'] ?? null) === 'تصویر ناخواناست',
        'Export invoice summary omitted receipt/payment fields.');

    // Delivered invoice exposes the saved subscription name; imported projection keeps optional metadata honest.
    $db->prepare("UPDATE checkout_seller_delivery SET state='delivered' WHERE invoice_id=UNHEX(?)")->execute([$invoiceId]);
    [$status, $page] = callV106($origin . '/api/checkout-draft.php?channel=shop&view=subscriptions', 'GET', null,
        ['X-Telegram-Init-Data: ' . $proof]);
    $purchased = array_column($page['obj']['items'] ?? [], null, 'invoice_id')[$invoiceId] ?? null;
    checkV106($status === 200 && is_array($purchased) && ($purchased['subscriptionName'] ?? null) === 'اشتراک لپ‌تاپ'
        && array_key_exists('tag', $purchased) && array_key_exists('memo', $purchased)
        && ($purchased['wholesale'] ?? null) === false,
        'Subscription name or optional fields were lost.');
    CheckoutSubscriptions::import($db, 22, '420001', str_repeat('d', 32),
        ['status' => 'active', 'subscriptionName' => 'اشتراک واردشده', 'tag' => 'تیم', 'memo' => 'یادداشت', 'wholesale' => true], time());
    $page = CheckoutSubscriptions::page($db, 22, '420001', null, null);
    $imported = array_column($page['items'], null, 'service_id')[str_repeat('d', 32)] ?? null;
    checkV106(is_array($imported) && ($imported['subscriptionName'] ?? null) === 'اشتراک واردشده'
        && ($imported['tag'] ?? null) === 'تیم' && ($imported['memo'] ?? null) === 'یادداشت'
        && ($imported['wholesale'] ?? null) === true,
        'Imported subscription metadata was not returned.');

    echo "V1.06 API fields passed: manual/primary capability flags, invoice receipt/payment summary fields, and subscription metadata.\n";
} finally {
    proc_terminate($process);
    proc_close($process);
}
