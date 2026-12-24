<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Support\StorefrontTickets;
use Faoxima\Orders\Checkout\CheckoutSubscriptions;

$root = dirname(__DIR__, 2);
$rebecca = defined('YASB_TEST_REBECCA_CHECKOUT');
require_once $root . '/src/bootstrap.php';
restore_exception_handler();

function verifyDraftApi(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function signDraftCustomer(int $id, string $botToken, ?int $authDate = null): string
{
    $fields = ['auth_date' => $authDate ?? time(), 'user' => json_encode(['id' => $id], JSON_THROW_ON_ERROR)];
    $secret = hash_hmac('sha256', $botToken, 'WebAppData', true);
    $fields['hash'] = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nuser={$fields['user']}", $secret);
    return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '');
$pdo->exec(CheckoutDrafts::tableDdl());
foreach (CheckoutInvoices::schema() as $statement) {
    $pdo->exec($statement);
}
(function (PDO $pdo): void {
    $now = time();
    $pdo->beginTransaction();
    try {
        $info = ['status' => 'active', 'used_traffic' => 3, 'data_limit' => 10, 'expire' => $now + 3600];
        for ($i = 1; $i <= 27; ++$i) {
            $id = sprintf('%032x', $i);
            CheckoutSubscriptions::import($pdo, 901, 'buyer', $id, $info, $now);
            CheckoutSubscriptions::import($pdo, 901, 'buyer', $id, ['status' => 'disabled'], $now - 1);
            CheckoutSubscriptions::import($pdo, 902, 'buyer', $id, [], null);
        }
        $first = CheckoutSubscriptions::page($pdo, 901, 'buyer', null, null);
        $next = CheckoutSubscriptions::page($pdo, 901, 'linked', 'buyer', $first['next']);
        $items = array_merge($first['items'], $next['items']);
        verifyDraftApi(count($first['items']) === 25 && $next['next'] === null
            && count(array_unique(array_column($items, 'service_id'))) === 27, 'Stable service cursor');
        foreach ($items as $item) {
            verifyDraftApi($item['invoice_id'] === null && $item['status'] === 'active'
                && $item['used_bytes'] === 3 && $item['remaining_bytes'] === 7 && $item['observed_at'] === $now,
                'Older observation replaced current data or wrong seller');
        }
        $conversation = \Faoxima\Telegram\Runtime\CheckoutConversation::class;
        $cursor = '0';
        $seen = [];
        for ($page = 0; $page < 5; ++$page) {
            [$text, $buttons] = $conversation::respond($pdo, ['sellerId' => 901], 'buyer', ['v', $cursor], 100);
            preg_match_all('/^([a-f0-9]{8}) · /m', $text, $matches);
            array_push($seen, ...$matches[1]);
            $cursor = null;
            foreach ($buttons as $row) {
                $data = $row[0]['callback_data'];
                verifyDraftApi(strlen($data) <= 64 && !str_starts_with($data, 'ys:o:'), 'Invalid imported service action');
                if (str_starts_with($data, 'ys:v:') && $data !== 'ys:v:0') {
                    $cursor = $conversation::action($data)[1];
                }
            }
            verifyDraftApi(($cursor !== null) === ($page < 4), 'Unexpected native page boundary');
        }
        verifyDraftApi($seen === array_map(static fn ($row) => substr($row['service_id'], -8), $items),
            'Chat and Mini App subscription lists differ');
        $unknown = CheckoutSubscriptions::page($pdo, 902, 'buyer', null, null)['items'][0];
        verifyDraftApi($unknown['observed_at'] === null && $unknown['used_bytes'] === null
            && $unknown['status'] === '' && $unknown['remaining_bytes'] === null, 'Unknown service reported as active or zero');
        verifyDraftApi(CheckoutSubscriptions::page($pdo, 901, 'other', null, $first['next'])['items'] === [],
            'Foreign service cursor granted access');
        verifyDraftApi((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn() === 0,
            'Import created a financial invoice');
    } finally {
        $pdo->rollBack();
    }
})($pdo);
foreach (StorefrontTickets::schema() as $statement) {
    $pdo->exec($statement);
}
$redisPort = getenv('FAOXIMA_TEST_CHECKOUT_REDIS_PORT');
$redis = null;
if ($redisPort !== false) {
    verifyDraftApi(class_exists(Redis::class), 'The Redis-backed regression requires the Redis extension');
    $redis = new Redis();
    verifyDraftApi($redis->connect('127.0.0.1', (int) $redisPort, 1.5), 'Could not connect to the fixture Redis');
    $pdo->exec("CREATE TABLE setting (redis_enabled VARCHAR(1) NOT NULL)");
    $pdo->exec("INSERT INTO setting (redis_enabled) VALUES ('1')");
}
$cacheNamespace = 'checkout_fixture_' . bin2hex(random_bytes(6));

$alphaToken = '101:' . bin2hex(random_bytes(24));
$betaToken = '202:' . bin2hex(random_bytes(24));
$alphaPaymentKey = bin2hex(random_bytes(32));
$betaPaymentKey = bin2hex(random_bytes(32));
$alphaReportKey = bin2hex(random_bytes(32));
$betaReportKey = bin2hex(random_bytes(32));
$alphaSupportKey = bin2hex(random_bytes(32));
$betaSupportKey = bin2hex(random_bytes(32));
$alphaBrand = ['name' => 'آلفا نت', 'mark' => 'آ', 'accent' => '#4263eb'];
$betaBrand = ['name' => 'بتا ارتباط', 'mark' => 'ب', 'accent' => '#19805e'];
$channels = [
    'alpha' => ['independentStore' => true, 'sellerId' => 21, 'botToken' => $alphaToken, 'paymentSigningKey' => $alphaPaymentKey, 'reportKey' => $alphaReportKey,
        'supportKey' => $alphaSupportKey, 'brand' => $alphaBrand, 'offers' => [
        'standard' => ['target' => 'alpha-standard', 'finalPrice' => 1000],
        'premium' => ['target' => 'alpha-premium', 'finalPrice' => 2000],
    ]],
    'beta' => ['independentStore' => true, 'sellerId' => 22, 'botToken' => $betaToken, 'paymentSigningKey' => $betaPaymentKey, 'reportKey' => $betaReportKey,
        'supportKey' => $betaSupportKey, 'brand' => $betaBrand, 'offers' => [
        'standard' => ['target' => 'beta-standard', 'finalPrice' => 3000],
        'beta-only' => ['target' => 'beta-special', 'finalPrice' => 4000],
    ]],
];
$routes = [21 => ['alpha-standard' => ['panelCode' => 'alpha', 'dataLimitBytes' => 1073741824, 'durationDays' => 30]],
    22 => ['beta-standard' => ['panelCode' => 'beta', 'dataLimitBytes' => 2147483648, 'durationDays' => 10]]];
if ($rebecca) {
    $routes[21]['alpha-standard'] += ['driver' => 'rebecca', 'rebeccaAdminId' => 51, 'serviceId' => 71];
    $routes[22]['beta-standard'] += ['driver' => 'rebecca', 'rebeccaAdminId' => 52, 'serviceId' => 72];
}
$routes[21]['alpha-premium'] = $routes[21]['alpha-standard'];
$routes[22]['beta-special'] = $routes[22]['beta-standard'];
$fixture = sys_get_temp_dir() . '/yasb-draft-api-' . bin2hex(random_bytes(12));
verifyDraftApi(mkdir($fixture, 0700), 'Could not create HTTP fixture directory');
$server = $provider = null;
try {
    mkdir($fixture . '/api', 0700);
    symlink($root . '/src', $fixture . '/src');
    verifyDraftApi(copy($root . '/api/checkout-draft.php', $fixture . '/api/checkout-draft.php'), 'Could not copy the checkout draft entry point');
    file_put_contents($fixture . '/config.php', <<<'PHP'
    <?php
    $pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
        getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
    $redisPort = getenv('FAOXIMA_TEST_CHECKOUT_REDIS_PORT');
    if ($redisPort !== false) {
        $GLOBALS['dbname'] = getenv('FAOXIMA_TEST_CHECKOUT_CACHE_NAMESPACE');
        $GLOBALS['dbhost'] = '127.0.0.1';
        $GLOBALS['redis_host'] = '127.0.0.1';
        $GLOBALS['redis_port'] = ($_SERVER['HTTP_X_FIXTURE_MODE'] ?? '') === 'redis-offline' ? 1 : (int) $redisPort;
    }
    PHP);
    // The test HTTP server supplies the trusted HTTPS flag and configuration a gateway would set.
    file_put_contents($fixture . '/gateway.php', <<<'PHP'
    <?php
    $fixtureMode = $_SERVER['HTTP_X_FIXTURE_MODE'] ?? '';
    if ($fixtureMode !== 'plaintext') {
        $_SERVER['HTTPS'] = 'on';
    }
    if ($fixtureMode === 'disabled') {
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS');
    }
    if ($fixtureMode === 'credit-enabled') {
        $channels = json_decode(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'), true, 8, JSON_THROW_ON_ERROR);
        $channels['alpha']['offers']['standard']['wholesalePrice'] = 600;
        $channels['beta']['offers']['standard']['wholesalePrice'] = 1800;
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
    }
    if (in_array($fixtureMode, ['duplicate-seller', 'duplicate-bot', 'shared-payment-key', 'unsigned-channel', 'shared-report-key',
        'report-as-payment', 'no-report-key', 'unbranded-channel', 'invalid-brand'], true)) {
        $channels = json_decode(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'), true, 8, JSON_THROW_ON_ERROR);
        if ($fixtureMode === 'duplicate-seller') {
            $channels['beta']['sellerId'] = $channels['alpha']['sellerId'];
        } elseif ($fixtureMode === 'duplicate-bot') {
            $channels['beta']['botToken'] = $channels['alpha']['botToken'];
        } elseif ($fixtureMode === 'shared-payment-key') {
            $channels['beta']['paymentSigningKey'] = $channels['alpha']['paymentSigningKey'];
        } elseif ($fixtureMode === 'unsigned-channel') {
            unset($channels['alpha']['paymentSigningKey']);
        } elseif ($fixtureMode === 'shared-report-key') {
            $channels['beta']['reportKey'] = $channels['alpha']['reportKey'];
        } elseif ($fixtureMode === 'report-as-payment') {
            $channels['alpha']['reportKey'] = $channels['beta']['paymentSigningKey'];
        } elseif ($fixtureMode === 'unbranded-channel') {
            unset($channels['alpha']['brand']);
        } elseif ($fixtureMode === 'invalid-brand') {
            $channels['alpha']['brand']['accent'] = 'red';
        } else {
            unset($channels['alpha']['reportKey']);
        }
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
    }
    PHP);

    $server = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$fixture/gateway.php", '-d', 'display_errors=0', '-d', "sys_temp_dir=$fixture",
        '-S', '127.0.0.1:0', '-t', $fixture], [2 => ['file', $fixture . '/http.log', 'a']], $pipes, null,
        array_replace(getenv(), ['FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => json_encode($channels, JSON_THROW_ON_ERROR),
            'FAOXIMA_TEST_CHECKOUT_CACHE_NAMESPACE' => $cacheNamespace,
            'FAOXIMA_CHECKOUT_DELIVERY_ROUTES' => json_encode($routes, JSON_THROW_ON_ERROR)]));
    verifyDraftApi(is_resource($server), 'Could not start HTTP fixture');
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (preg_match('~(http://127\.0\.0\.1:[0-9]+)~', file_get_contents($fixture . '/http.log') ?: '', $address)) {
            break;
        }
        usleep(100000);
    }
    verifyDraftApi(isset($address[1]), 'HTTP fixture did not start');

    $request = static function (string $query, string $proof, int $status, ?array $body = null, string $mode = '',
        string $signature = '', string $reportKey = '') use ($address): array {
        $headers = ['X-Telegram-Init-Data: ' . $proof, 'Content-Type: application/json', 'X-Fixture-Mode: ' . $mode];
        if ($signature !== '') {
            $headers[] = 'X-Checkout-Payment-Signature: ' . $signature;
        }
        if ($reportKey !== '') {
            $headers[] = 'Authorization: Bearer ' . $reportKey;
        }
        $context = stream_context_create(['http' => [
            'method' => $body === null ? 'GET' : 'POST', 'header' => $headers,
            'content' => $body === null ? '' : json_encode($body, JSON_THROW_ON_ERROR),
            'ignore_errors' => true, 'timeout' => 5,
        ]]);
        $result = file_get_contents($address[1] . '/api/checkout-draft.php?channel=' . $query, false, $context);
        verifyDraftApi(str_contains($http_response_header[0] ?? '', " $status "),
            "Expected HTTP $status for $query, received " . ($http_response_header[0] ?? 'no status'));
        verifyDraftApi(in_array('Cache-Control: no-store, max-age=0', $http_response_header, true), 'Draft responses must not be cached');
        $response = json_decode($result, true, 16, JSON_THROW_ON_ERROR);
        verifyDraftApi(($response['status'] ?? null) === ($status === 200), 'Response status must match HTTP status');
        return $response['obj'];
    };
    $pay = static function (string $channel, string $key, array $body, int $status, string $mode = '', ?array $signedBody = null) use ($request): array {
        $raw = json_encode($signedBody ?? $body, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', "yasb.checkout.payment.v1\n$channel\n" . $raw, hex2bin($key));
        return $request("$channel&event=payment", '', $status, $body, $mode, $signature);
    };

    $alphaProof = signDraftCustomer(420001, $alphaToken);
    $betaProof = signDraftCustomer(420001, $betaToken);
    $otherCustomer = signDraftCustomer(420002, $alphaToken);
    require __DIR__ . '/fixtures/storefront-ticket-isolation.php';
    exerciseStorefrontTicketIsolation($request, $address[1], $alphaProof, $betaProof, $otherCustomer,
        $alphaSupportKey, $betaSupportKey, $alphaReportKey);
    $quote = ['requestReference' => 'shared-request', 'offer' => 'standard'];

    $request('alpha', $alphaProof, 404, $quote, 'disabled');
    $request('alpha', $alphaProof, 403, $quote, 'plaintext');
    $request('alpha', $alphaProof, 503, $quote, 'duplicate-bot');
    $request('alpha', $alphaProof, 503, $quote, 'duplicate-seller');
    verifyDraftApi($request('alpha&view=brand', $alphaProof, 200) === $alphaBrand
        && $request('beta&view=brand', $betaProof, 200) === $betaBrand,
        'Each bot should receive exactly its configured seller brand');
    $request('alpha&view=brand', $betaProof, 401);
    $request('beta&view=brand', $alphaProof, 401);
    $request('alpha&view=brand', $alphaProof, 404, mode: 'unbranded-channel');
    $request('alpha&view=brand', $alphaProof, 503, mode: 'invalid-brand');
    $request('alpha&view=brand', $alphaProof, 503, mode: 'duplicate-bot');
    $request('alpha&view=brand&draftId=1', $alphaProof, 400);
    $first = $request('alpha', $alphaProof, 200, $quote);
    $second = $request('beta', $betaProof, 200, $quote);
    $firstId = $first['draftId'];
    $secondId = $second['draftId'];
    verifyDraftApi($firstId !== $secondId && $first['finalPrice'] === 1000 && $second['finalPrice'] === 3000,
        'Both sellers must store the same reference for the same Telegram customer at their own prices');
    verifyDraftApi($request("alpha&draftId=$firstId", $alphaProof, 200) === $first
        && $request("beta&draftId=$secondId", $betaProof, 200) === $second, 'Each seller can read its own quote');
    verifyDraftApi($request("alpha&draftId=$firstId", $alphaProof, 200, mode: 'unbranded-channel') === $first
        && $request("alpha&draftId=$firstId", $alphaProof, 200, mode: 'invalid-brand') === $first,
        'Existing checkout reads should remain independent of storefront branding');
    verifyDraftApi($request('alpha', $alphaProof, 200, $quote) === $first, 'A retry preserves the quote and its deadline');
    $request("beta&draftId=$firstId", $betaProof, 404);
    $request("alpha&draftId=$secondId", $alphaProof, 404);
    $request("alpha&draftId=$firstId", $otherCustomer, 404);
    if ($redis !== null) {
        $prefix = 'faoxima:' . substr(sha1('127.0.0.1|' . $cacheNamespace), 0, 12) . ':checkout:draft:v1:';
        $customerKey = hash('sha256', '420001');
        $alphaCache = $prefix . "21:$customerKey:$firstId";
        $betaCache = $prefix . "22:$customerKey:$secondId";
        $alphaSnapshot = $redis->get($alphaCache);
        $betaSnapshot = $redis->get($betaCache);
        verifyDraftApi(is_string($alphaSnapshot) && is_string($betaSnapshot) && $alphaSnapshot !== $betaSnapshot,
            'Both authorized quotes must occupy different keys in the shared Redis');
        $ttl = $redis->ttl($alphaCache);
        verifyDraftApi($ttl > 0 && $ttl <= 30, 'Cache entries have a bounded lifetime');
        $before = $redis->info('stats')['keyspace_hits'];
        verifyDraftApi($request("alpha&draftId=$firstId", $alphaProof, 200) === $first
            && $request("beta&draftId=$secondId", $betaProof, 200) === $second
            && $redis->info('stats')['keyspace_hits'] >= $before + 2, 'Authorized reads hit both warm cache entries');

        $wrongSellerCache = $prefix . "22:$customerKey:$firstId";
        $wrongCustomerCache = $prefix . '21:' . hash('sha256', '420002') . ":$firstId";
        $redis->setex($wrongSellerCache, 15, $alphaSnapshot);
        $redis->setex($wrongCustomerCache, 15, $alphaSnapshot);
        $request("beta&draftId=$firstId", $betaProof, 404);
        $request("alpha&draftId=$firstId", $otherCustomer, 404);
        $redis->del($wrongSellerCache, $wrongCustomerCache);

        $redis->setex($betaCache, 15, $alphaSnapshot);
        verifyDraftApi($request("beta&draftId=$secondId", $betaProof, 200) === $second
            && $redis->get($betaCache) === $betaSnapshot, 'A misfiled cache value is replaced from the correct seller data');
        verifyDraftApi($request("alpha&draftId=$firstId", $alphaProof, 200, null, 'redis-offline') === $first,
            'Redis unavailability falls back to the scoped database lookup');
        $request("beta&draftId=$firstId", $betaProof, 404, null, 'redis-offline');
        $redis->del($alphaCache, $betaCache);
    }
    $request('beta', $alphaProof, 401, $quote);
    $request('beta', '', 401, $quote);
    $request('alpha', signDraftCustomer(420001, $alphaToken, time() - 3700), 401, $quote);
    $request('unknown', $alphaProof, 404, $quote);
    $request('alpha', $alphaProof, 400, $quote + ['sellerId' => 22]);
    $request('alpha&sellerId=22', $alphaProof, 400, $quote);
    $request('alpha', $otherCustomer, 400, $quote + ['customerId' => 420001]);
    $request('alpha', $alphaProof, 400, $quote + ['finalPrice' => 1]);
    $request('alpha', $alphaProof, 400, $quote + ['operationKey' => 'getconfigafterpay|beta-special']);
    $request('alpha', $alphaProof, 404, array_replace($quote, ['offer' => 'beta-only']));
    $request('alpha', $alphaProof, 409, array_replace($quote, ['offer' => 'premium']));

    $rows = $pdo->query('SELECT tenant_id, customer_id, request_reference, operation_key, final_price
        FROM checkout_draft ORDER BY tenant_id')->fetchAll(PDO::FETCH_NUM);
    verifyDraftApi(array_map(static fn (array $row): array => array_map('strval', $row), $rows) === [
        ['21', '420001', 'shared-request', 'getconfigafterpay|alpha-standard', '1000'],
        ['22', '420001', 'shared-request', 'getconfigafterpay|beta-standard', '3000'],
    ], 'Only authenticated and authorized writes are persisted in the correct seller scopes');

    $alphaInvoice = $request('alpha', $alphaProof, 200, ['draftId' => $firstId]);
    $betaInvoice = $request('beta', $betaProof, 200, ['draftId' => $secondId]);
    $alphaInvoiceId = $alphaInvoice['invoiceId'];
    $betaInvoiceId = $betaInvoice['invoiceId'];
    verifyDraftApi($alphaInvoiceId !== $betaInvoiceId && $alphaInvoice['finalPrice'] === 1000 && $betaInvoice['finalPrice'] === 3000
        && $alphaInvoice['status'] === 'awaiting_payment' && $betaInvoice['status'] === 'awaiting_payment',
        'Each seller receives a separate invoice against the original quoted amount');
    verifyDraftApi($request('alpha', $alphaProof, 200, ['draftId' => $firstId]) === $alphaInvoice
        && $request("alpha&invoiceId=$alphaInvoiceId", $alphaProof, 200) === $alphaInvoice
        && $request("beta&invoiceId=$betaInvoiceId", $betaProof, 200) === $betaInvoice,
        'Invoice retries and scoped lookups return the original invoice');
    $request('beta', $betaProof, 404, ['draftId' => $firstId]);
    $request('alpha', $otherCustomer, 404, ['draftId' => $firstId]);
    $request("beta&invoiceId=$alphaInvoiceId", $betaProof, 404);
    $request("alpha&invoiceId=$alphaInvoiceId", $otherCustomer, 404);
    $request('alpha', $alphaProof, 400, ['draftId' => $firstId, 'finalPrice' => 1]);
    $request('alpha', $alphaProof, 400, ['draftId' => $firstId, 'sellerId' => 22]);
    $request('alpha', $alphaProof, 400, ['draftId' => $firstId, 'status' => 'paid']);

    $delivery = $pdo->query('SELECT d.tenant_id, d.customer_id, d.operation_key, d.final_price, delivery.state
        FROM checkout_seller_delivery AS delivery JOIN checkout_seller_invoice AS i ON i.id = delivery.invoice_id
        JOIN checkout_draft AS d ON d.id = i.draft_id ORDER BY d.tenant_id')->fetchAll(PDO::FETCH_NUM);
    verifyDraftApi(array_map(static fn (array $row): array => array_map('strval', $row), $delivery) === [
        ['21', '420001', 'getconfigafterpay|alpha-standard', '1000', 'awaiting_payment'],
        ['22', '420001', 'getconfigafterpay|beta-standard', '3000', 'awaiting_payment'],
    ], 'Each delivery job resolves its seller, customer, target and amount from its own immutable draft');

    $payment = ['invoiceId' => $alphaInvoiceId, 'paymentId' => 'verified-transaction-1', 'amountToman' => 1000];
    $request('alpha&event=payment', $alphaProof, 401, $payment);
    $pay('alpha', $betaPaymentKey, $payment, 401);
    $pay('alpha', $alphaPaymentKey, $payment, 404, 'unsigned-channel');
    $pay('alpha', $alphaPaymentKey, $payment, 503, 'shared-payment-key');
    $pay('alpha', $alphaPaymentKey, $payment, 403, 'plaintext');
    $pay('beta', $betaPaymentKey, $payment, 404);
    $wrongAmount = array_replace($payment, ['amountToman' => 10]);
    $pay('alpha', $alphaPaymentKey, $wrongAmount, 401, '', $payment);
    $pay('alpha', $alphaPaymentKey, $wrongAmount, 409);
    $pay('alpha', $alphaPaymentKey, $payment + ['sellerId' => 22], 400);
    verifyDraftApi($request("alpha&invoiceId=$alphaInvoiceId", $alphaProof, 200) === $alphaInvoice, 'A rejected payment leaves delivery on hold');

    $expired = $request('alpha', $alphaProof, 200, ['requestReference' => 'expired-uninvoiced', 'offer' => 'standard']);
    $pdo->prepare('UPDATE checkout_draft SET expires_at = 1 WHERE id IN (?, ?)')->execute([$expired['draftId'], $firstId]);
    $request('alpha', $alphaProof, 404, ['draftId' => $expired['draftId']]);
    $pastInvoice = $request('alpha', $alphaProof, 200, ['draftId' => $firstId]);
    verifyDraftApi($pastInvoice['invoiceId'] === $alphaInvoiceId && $pastInvoice['status'] === 'expired',
        'Expiry prevents new invoices and leaves the existing invoice readable');
    $pay('alpha', $alphaPaymentKey, $payment, 409);

    $retry = $request('alpha', $alphaProof, 200, ['requestReference' => 'retry-after-db-error', 'offer' => 'standard']);
    $pdo->exec("CREATE TRIGGER reject_delivery_insert BEFORE INSERT ON checkout_seller_delivery
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture delivery error'");
    $request('alpha', $alphaProof, 503, ['draftId' => $retry['draftId']]);
    verifyDraftApi((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn() === 2,
        'An error writing a delivery job rolls back invoice issuance');
    $pdo->exec('DROP TRIGGER reject_delivery_insert');
    $valid = $request('alpha', $alphaProof, 200, ['draftId' => $retry['draftId']]);
    verifyDraftApi((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_delivery')->fetchColumn() === 3,
        'A retry creates exactly one delivery job after the error clears');

    $activePayment = array_replace($payment, ['invoiceId' => $valid['invoiceId']]);
    $pdo->exec("CREATE TRIGGER reject_delivery_payment BEFORE UPDATE ON checkout_seller_delivery
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture payment error'");
    $pay('alpha', $alphaPaymentKey, $activePayment, 503);
    verifyDraftApi((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn() === 0,
        'An error promoting delivery rolls back the payment record');
    $pdo->exec('DROP TRIGGER reject_delivery_payment');
    $paid = $pay('alpha', $alphaPaymentKey, $activePayment, 200);
    verifyDraftApi($paid['status'] === 'ready_for_delivery' && $paid['invoiceId'] === $valid['invoiceId'],
        'Verified payment makes exactly the associated delivery ready');
    verifyDraftApi($pay('alpha', $alphaPaymentKey, $activePayment, 200) === $paid, 'Identical retries return the same result');
    $pay('alpha', $alphaPaymentKey, array_replace($activePayment, ['paymentId' => 'different-transaction']), 409);
    $otherDraft = $request('alpha', $alphaProof, 200, ['requestReference' => 'cannot-reuse-payment', 'offer' => 'standard']);
    $otherInvoice = $request('alpha', $alphaProof, 200, ['draftId' => $otherDraft['draftId']]);
    $pay('alpha', $alphaPaymentKey, array_replace($activePayment, ['invoiceId' => $otherInvoice['invoiceId']]), 409);
    $secondPayment = array_replace($payment, ['invoiceId' => $betaInvoiceId, 'amountToman' => 3000]);
    $pay('beta', $betaPaymentKey, $secondPayment, 200);
    $pdo->prepare('UPDATE checkout_draft SET expires_at = 1, expired_at = 1 WHERE id = ?')->execute([$retry['draftId']]);
    verifyDraftApi($pay('alpha', $alphaPaymentKey, $activePayment, 200) === $paid, 'A recorded payment is idempotent after expiry');
    $paidInvoice = $request("alpha&invoiceId={$valid['invoiceId']}", $alphaProof, 200);
    verifyDraftApi($paidInvoice['status'] === 'ready_for_delivery', 'A paid invoice stays ready after quote expiry');
    $request("beta&invoiceId={$valid['invoiceId']}", $betaProof, 404);
    $setDeliveryState = $pdo->prepare('UPDATE checkout_seller_delivery SET state = ? WHERE invoice_id = UNHEX(?)');
    foreach (['delivering', 'delivered'] as $state) {
        $setDeliveryState->execute([$state, $valid['invoiceId']]);
        verifyDraftApi($pay('alpha', $alphaPaymentKey, $activePayment, 200)['status'] === $state
            && $request("alpha&invoiceId={$valid['invoiceId']}", $alphaProof, 200)['status'] === $state,
            'A payment retry returns the invoice’s current delivery state');
    }
    verifyDraftApi((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn() === 2,
        'The same transaction reference is independent across sellers, and each seller records it once');

    $setDeliveryState->execute(['ready_for_delivery', $valid['invoiceId']]);
    $exportBeforeDelivery = $request('alpha&export=invoices', $alphaProof, 200);
    $beforeById = array_column($exportBeforeDelivery['invoices'], null, 'invoiceId');
    verifyDraftApi($beforeById[$valid['invoiceId']]['status'] === 'ready_for_delivery',
        'The export shows the current delivery state');
    $statePath = $fixture . '/marzban.json';
    $emptyPanel = ['accounts' => [], 'creates' => 0, 'readUnavailable' => false,
        'contract' => getenv('YASB_TEST_REBECCA_BY_ID') ? 'by-id' : 'legacy'];
    file_put_contents($statePath, json_encode(['alpha' => $emptyPanel, 'beta' => $emptyPanel], JSON_THROW_ON_ERROR));
    $provider = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/fixtures/' . ($rebecca ? 'checkout-rebecca.php' : 'checkout-marzban.php')],
        [2 => ['file', $fixture . '/marzban.log', 'a']], $pipes, null,
        array_replace(getenv(), ['FAOXIMA_MARZBAN_FIXTURE_STATE' => $statePath]));
    verifyDraftApi(is_resource($provider), 'Could not start the delivery fixture');
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (preg_match('~(http://127\.0\.0\.1:[0-9]+)~', file_get_contents($fixture . '/marzban.log') ?: '', $providerAddress)) {
            break;
        }
        usleep(100000);
    }
    verifyDraftApi(isset($providerAddress[1]), 'Delivery fixture did not start');
    $pdo->exec('CREATE TABLE marzban_panel (id INT AUTO_INCREMENT PRIMARY KEY, code_panel VARCHAR(64),
        type VARCHAR(20), status VARCHAR(16), url_panel VARCHAR(2000), username_panel VARCHAR(200), password_panel VARCHAR(200),
        version_panel VARCHAR(60), conecton VARCHAR(100), proxies TEXT, inbounds TEXT, api_key VARCHAR(200))');
    $panel = $pdo->prepare("INSERT INTO marzban_panel (code_panel,type,status,url_panel,username_panel,password_panel,
        version_panel,conecton,proxies,inbounds,api_key) VALUES (?,?,'active',?,?,?,'0','offconecton',?,NULL,?)");
    foreach (['alpha', 'beta'] as $name) {
        $panel->execute([$name, $rebecca ? 'rebecca' : 'marzban', $providerAddress[1] . ($rebecca ? '' : '/' . $name),
            $name, 'fixture-' . $name, '{"vless":{"id":"discard"}}', 'fixture-' . $name]);
    }
    mkdir($fixture . '/scripts', 0700);
    verifyDraftApi(copy($root . '/scripts/checkout-delivery.php', $fixture . '/scripts/checkout-delivery.php'), 'Could not copy delivery worker');
    $startDelivery = static function (int $seller, string $invoice, array $config) use ($fixture): array {
        $process = proc_open([PHP_BINARY, $fixture . '/scripts/checkout-delivery.php', (string) $seller, $invoice],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            array_replace(getenv(), ['FAOXIMA_CHECKOUT_DELIVERY_ROUTES' => json_encode($config, JSON_THROW_ON_ERROR)]));
        verifyDraftApi(is_resource($process), 'The delivery worker must start');
        return [$process, $pipes];
    };
    $readWorker = static function (array $worker, int $exit): array {
        [$process, $pipes] = $worker;
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        verifyDraftApi(proc_close($process) === $exit, "Expected worker exit $exit, received $output $error");
        return json_decode($output, true, 16, JSON_THROW_ON_ERROR);
    };
    $finishDelivery = static function (array $worker, string $status) use ($readWorker): void {
        verifyDraftApi($readWorker($worker, $status === 'delivered' ? 0 : 3) === ['status' => $status],
            "Expected worker status $status");
    };

    $finishDelivery($startDelivery(22, $valid['invoiceId'], $routes), 'not_found');
    $finishDelivery($startDelivery(21, $otherInvoice['invoiceId'], $routes), 'not_ready');
    if ($rebecca) {
        $setKey = $pdo->prepare("UPDATE marzban_panel SET api_key = ? WHERE code_panel = 'alpha'");
        $setKey->execute(['fixture-global']);
        $finishDelivery($startDelivery(21, $valid['invoiceId'], $routes), 'retry');
        verifyDraftApi(json_decode(file_get_contents($statePath), true)['alpha']['creates'] === 0,
            'A Rebecca key with global privileges cannot provision for a seller');
        $setKey->execute(['fixture-beta']);
        $finishDelivery($startDelivery(21, $valid['invoiceId'], $routes), 'retry');
        verifyDraftApi(json_decode(file_get_contents($statePath), true)['beta']['creates'] === 0,
            'One Rebecca credential cannot be shared by two seller routes');
        $setKey->execute(['fixture-alpha']);
    }
    $firstWorker = $startDelivery(21, $valid['invoiceId'], $routes);
    try {
        for ($count = 0; $count < 80; $count++) {
            if ((json_decode(file_get_contents($statePath), true)['alpha']['creates'] ?? 0) === 1) {
                break;
            }
            usleep(25000);
        }
        verifyDraftApi($count < 80, 'The first worker must reach the provider');
        $finishDelivery($startDelivery(21, $valid['invoiceId'], $routes), 'busy');
        verifyDraftApi($readWorker($startDelivery(21, '--batch', $routes), 0)['selected'] === 0,
            'A batch skips the live lease and unpaid invoices');
    } finally {
        touch($statePath . '.release');
    }
    $finishDelivery($firstWorker, 'retry');
    $moved = $routes;
    $moved[21]['alpha-standard']['panelCode'] = 'another-alpha-panel';
    $id = $valid['invoiceId'];
    $failedBatch = $readWorker($startDelivery(21, '--batch', $moved), 3);
    verifyDraftApi($failedBatch['selected'] === 1 && $failedBatch['retry'] === 1
        && !array_key_exists('subscriptionUrl', $request("alpha&invoiceId=$id", $alphaProof, 200)),
        'An unverified subscription stays hidden and the batch reports one deferred job');
    verifyDraftApi($readWorker($startDelivery(21, '--batch', $routes), 0)['selected'] === 0,
        'A retry is deferred until the cooldown expires');
    $betaBatch = $readWorker($startDelivery(22, '--batch', $routes), 0);
    verifyDraftApi($betaBatch['selected'] === 1 && $betaBatch['delivered'] === 1, 'Beta only processes its own paid invoice');
    verifyDraftApi($request("alpha&invoiceId=$id", $alphaProof, 200)['status'] === 'ready_for_delivery'
        && (int) $pdo->query("SELECT COUNT(*) FROM checkout_seller_delivery_lease")->fetchColumn() === 1,
        'The other seller batch preserves the Alpha invoice and its retry lease');
    $pdo->prepare('UPDATE checkout_seller_delivery_lease SET expires_at = 0 WHERE invoice_id = UNHEX(?)')->execute([$id]);
    if ($rebecca) {
        $state = json_decode(file_get_contents($statePath), true);
        $state['alpha']['wrongReadOwner'] = true;
        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
        $finishDelivery($startDelivery(21, $id, $routes), 'retry');
        verifyDraftApi(!array_key_exists('subscriptionUrl', $request("alpha&invoiceId=$id", $alphaProof, 200)),
            'A Rebecca subscription returned under another owner never yields a customer link');
        $state['alpha']['wrongReadOwner'] = false;
        file_put_contents($statePath, json_encode($state, JSON_THROW_ON_ERROR));
    }
    $alphaBatch = $readWorker($startDelivery(21, '--batch', $routes), 0);
    verifyDraftApi($alphaBatch['selected'] === 1 && $alphaBatch['delivered'] === 1, 'An expired retry resumes at its original provider');
    $finishDelivery($startDelivery(21, $valid['invoiceId'], $routes), 'delivered');
    verifyDraftApi($readWorker($startDelivery(22, '--batch', $routes), 0)['selected'] === 0,
        'The next scheduled batch skips delivered jobs');

    $delivered = json_decode(file_get_contents($statePath), true, 16, JSON_THROW_ON_ERROR);
    foreach (['alpha' => [$valid['invoiceId'], $alphaProof, 1073741824], 'beta' => [$betaInvoiceId, $betaProof, 2147483648]] as $name => [$id, $proof, $limit]) {
        $invoice = $request("$name&invoiceId=$id", $proof, 200);
        verifyDraftApi($delivered[$name]['creates'] === 1 && count($delivered[$name]['accounts']) === 1
            && $delivered[$name]['accounts'][$id]['data_limit'] === $limit
            && ($rebecca ? $delivered[$name]['accounts'][$id]['admin_id'] === ($name === 'alpha' ? 51 : 52)
                : $delivered[$name]['accounts'][$id]['proxies']['vless'] === [])
            && $invoice['status'] === 'delivered'
            && $invoice['subscriptionUrl'] === $providerAddress[1] . "/$name/sub/$id",
            'Each seller provisions one account and returns its verified link to the customer');
    }
    $id = $valid['invoiceId'];
    $request("beta&invoiceId=$id", $betaProof, 404);
    $request("alpha&invoiceId=$id", $otherCustomer, 404);
    $request("alpha&invoiceId=$betaInvoiceId", $alphaProof, 404);
    verifyDraftApi($request("alpha&invoiceId=$alphaInvoiceId", $alphaProof, 200) === $pastInvoice,
        'An expired unpaid invoice still has no subscription');
    verifyDraftApi($pay('alpha', $alphaPaymentKey, $activePayment, 200) === ['invoiceId' => $id, 'status' => 'delivered'],
        'The payment verifier receives the state and no subscription link');
    verifyDraftApi((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_delivery_intent')->fetchColumn() === 2,
        'Each delivered invoice keeps one durable binding');

    $request('alpha&export=invoices', $betaProof, 401);
    $request('alpha&export=invoices&sellerId=22', $alphaProof, 400);
    $request('alpha&export=invoices&after[]=invalid', $alphaProof, 400);
    verifyDraftApi($request('alpha&export=invoices', $otherCustomer, 200) === ['invoices' => [], 'next' => null],
        'A different authenticated customer starts with an empty export');
    $alphaExport = $request('alpha&export=invoices', $alphaProof, 200);
    $byId = array_column($alphaExport['invoices'], null, 'invoiceId');
    verifyDraftApi(count($byId) === 3 && $byId[$id]['status'] === 'delivered'
        && array_keys($byId[$id]) === ['invoiceId', 'status', 'finalPrice', 'expiresAt', 'issuedAt'],
        'Repeating an export returns the new state and a summary with no subscription or internal fields');
    $betaExport = $request('beta&export=invoices', $betaProof, 200);
    verifyDraftApi(array_column($betaExport['invoices'], 'invoiceId') === [$betaInvoiceId],
        'A second seller with the same Telegram customer only exports its invoice');
    $request("alpha&export=invoices&after=$betaInvoiceId", $alphaProof, 404);
    $request("alpha&export=invoices&after=$id", $otherCustomer, 404);

    $ids = array_keys($byId);
    $at = time();
    for ($index = 0; $index < 103; $index++) {
        $draft = CheckoutDrafts::open($pdo, 21, '420001', "export-page-$index", 'getconfigafterpay|alpha-standard', 1000, $at);
        $ids[] = CheckoutInvoices::issue($pdo, 21, '420001', (int) $draft['id'], $at)['invoice_id'];
    }
    $page1 = $request('alpha&export=invoices', $alphaProof, 200);
    $cursor = $page1['next'];
    verifyDraftApi(count($page1['invoices']) === 100 && $cursor === $page1['invoices'][99]['invoiceId'],
        'The first page is bounded and returns its last visible invoice as the cursor');
    $page2 = $request("alpha&export=invoices&after=$cursor", $alphaProof, 200);
    $exportIds = array_column(array_merge($page1['invoices'], $page2['invoices']), 'invoiceId');
    sort($exportIds);
    sort($ids);
    verifyDraftApi($page2['next'] === null && $exportIds === $ids,
        'Paging exports all and only the owner invoices, including invoices issued in the same second');
    $request("beta&export=invoices&after=$cursor", $betaProof, 404);

    $sellerReport = static fn (string $query, string $key, int $status = 200, string $mode = ''): array =>
        $request($query, '', $status, null, $mode, '', $key);
    $anotherDraft = $request('alpha', $otherCustomer, 200, $quote);
    $anotherInvoice = $request('alpha', $otherCustomer, 200, ['draftId' => $anotherDraft['draftId']]);
    $sellerQuery = 'alpha&export=seller-invoices';
    $request($sellerQuery, $alphaProof, 401);
    $sellerReport($sellerQuery, '', 401);
    $sellerReport($sellerQuery, $alphaPaymentKey, 401);
    $sellerReport($sellerQuery, $betaReportKey, 401);
    $sellerReport('beta&export=seller-invoices', $alphaReportKey, 401);
    $sellerReport("$sellerQuery&sellerId=22", $alphaReportKey, 400);
    $sellerReport("$sellerQuery&after=$betaInvoiceId", $alphaReportKey, 404);
    $sellerReport($sellerQuery, $alphaReportKey, 404, 'no-report-key');
    $sellerReport($sellerQuery, $alphaReportKey, 503, 'shared-report-key');
    $sellerReport($sellerQuery, $alphaReportKey, 503, 'report-as-payment');
    $request($sellerQuery, '', 405, $quote, '', '', $alphaReportKey);
    $request("alpha&invoiceId=$id", '', 401, null, '', '', $alphaReportKey);
    $pay('alpha', $alphaReportKey, $activePayment, 401);

    $sellerPage = $sellerReport($sellerQuery, $alphaReportKey);
    $sellerCursor = $sellerPage['next'];
    verifyDraftApi(count($sellerPage['invoices']) === 100 && is_string($sellerCursor), 'The seller report is paginated');
    $sellerLastPage = $sellerReport("$sellerQuery&after=$sellerCursor", $alphaReportKey);
    $sellerRows = array_column(array_merge($sellerPage['invoices'], $sellerLastPage['invoices']), null, 'invoiceId');
    $sellerIds = array_keys($sellerRows);
    $expectedIds = [...$ids, $anotherInvoice['invoiceId']];
    sort($sellerIds);
    sort($expectedIds);
    verifyDraftApi($sellerLastPage['next'] === null && $sellerIds === $expectedIds
        && $sellerRows[$anotherInvoice['invoiceId']]['customerId'] === '420002'
        && array_keys($sellerRows[$id]) === ['invoiceId', 'status', 'finalPrice', 'expiresAt', 'issuedAt', 'customerId'],
        'Seller reports span own customers and contain only invoice summaries for that seller');
    $otherSeller = $sellerReport('beta&export=seller-invoices', $betaReportKey);
    verifyDraftApi($otherSeller['next'] === null && array_column($otherSeller['invoices'], 'invoiceId') === [$betaInvoiceId]
        && $otherSeller['invoices'][0]['finalPrice'] === 3000, 'Beta reports exclude Alpha invoices and prices');
    $sellerReport("beta&export=seller-invoices&after=$sellerCursor", $betaReportKey, 404);

    // An inconsistent restored record must not act as proof for a different seller or amount.
    $wrongInvoice = $otherInvoice['invoiceId'];
    $wrongPayment = ['invoiceId' => $wrongInvoice, 'paymentId' => 'fixture-inconsistent', 'amountToman' => 1000];
    $seedPayment = $pdo->prepare('INSERT INTO checkout_seller_payment
        (tenant_id, payment_id, invoice_id, amount_toman, received_at) VALUES (?, ?, UNHEX(?), ?, ?)');
    $seedPayment->execute([22, $wrongPayment['paymentId'], $wrongInvoice, 1000, time()]);
    $pay('alpha', $alphaPaymentKey, $wrongPayment, 409);
    $pay('beta', $betaPaymentKey, $wrongPayment, 404);
    verifyDraftApi($sellerReport("$sellerQuery&invoiceId=$wrongInvoice", $alphaReportKey)['payment'] === null,
        'The report cannot read a payment row scoped to another seller');
    $finishDelivery($startDelivery(21, $wrongInvoice, $routes), 'not_ready');
    $pdo->prepare('UPDATE checkout_seller_payment SET tenant_id = 21, amount_toman = 1 WHERE invoice_id = UNHEX(?)')
        ->execute([$wrongInvoice]);
    $pay('alpha', $alphaPaymentKey, $wrongPayment, 409);
    $setDeliveryState->execute(['delivered', $wrongInvoice]);
    $pdo->prepare('INSERT INTO checkout_seller_delivery_result (invoice_id, subscription_url) VALUES (UNHEX(?), ?)')
        ->execute([$wrongInvoice, 'https://fixture.invalid/sub/unverified']);
    $invoice = $request("alpha&invoiceId=$wrongInvoice", $alphaProof, 200);
    verifyDraftApi(!array_key_exists('subscriptionUrl', $invoice), 'An inconsistent restored payment cannot disclose a subscription');
    verifyDraftApi(!isset($invoice['reconciliation']), 'The financial comparison is restricted to the seller report');
    $restored = $sellerReport("$sellerQuery&invoiceId=$wrongInvoice", $alphaReportKey);
    verifyDraftApi($restored['finalPrice'] === 1000 && $restored['payment']['amountToman'] === 1
        && $restored['reconciliation'] === ['unit' => 'whole_toman', 'status' => 'review', 'wholesalePriceToman' => null,
            'priceDifferenceToman' => '-999', 'netToman' => '1'], 'Restored payment discrepancy must be visible to the authorized seller');

    $creditScript = "$fixture/scripts/checkout-seller-credit.php";
    verifyDraftApi(copy("$root/scripts/checkout-seller-credit.php", $creditScript), 'Could not copy the seller credit operator entry point');
    $creditCommand = static function (array $args, int $expectExit = 0) use ($creditScript, $channels): array {
        $process = proc_open([PHP_BINARY, $creditScript, ...$args], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null,
            array_replace(getenv(), ['FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => json_encode($channels, JSON_THROW_ON_ERROR)]));
        verifyDraftApi(is_resource($process), 'Could not start seller credit CLI');
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        verifyDraftApi(proc_close($process) === $expectExit, 'Unexpected seller credit CLI result: ' . $error);
        return $expectExit === 0 ? json_decode($output, true, 12, JSON_THROW_ON_ERROR) : [];
    };
    $creditCommand(['configure', 'unknown', '1000', 'active'], 2);
    foreach (['alpha' => [21, $alphaProof, $alphaPaymentKey, $alphaReportKey, 1000, 600],
        'beta' => [22, $betaProof, $betaPaymentKey, $betaReportKey, 3000, 1800]] as $name => [$seller, $proof, $paymentKey, $reportKey, $retail, $cost]) {
        $reportQuery = "$name&export=seller-credit";
        $sellerReport($reportQuery, $reportKey, 404);
        verifyDraftApi($creditCommand(['configure', $name, (string) $cost, 'active'])['statement']['availableToman'] === $cost,
            'Operator configures independent seller credit');
        $sellerReport("$reportQuery&sellerId=23", $reportKey, 400);
        $sellerReport($reportQuery, $name === 'alpha' ? $betaReportKey : $alphaReportKey, 401);
        $request($reportQuery, $proof, 401);
        $request($name, $proof, 400, ['requestReference' => 'fake-cost', 'offer' => 'standard', 'wholesalePrice' => 1], 'credit-enabled');
        $quote = $request($name, $proof, 200, ['requestReference' => 'with-credit', 'offer' => 'standard'], 'credit-enabled');
        verifyDraftApi($quote['finalPrice'] === $retail && !array_key_exists('wholesalePrice', $quote), 'Quote leaks seller terms');
        $sale = $request($name, $proof, 200, ['draftId' => $quote['draftId']]);
        $secondQuote = $request($name, $proof, 200, ['requestReference' => 'over-credit', 'offer' => 'standard'], 'credit-enabled');
        verifyDraftApi($request($name, $proof, 503, ['draftId' => $secondQuote['draftId']]) === ['reason' => 'credit_limit'],
            'Checkout should report a credit conflict at the customer entry point');
        verifyDraftApi($sellerReport($reportQuery, $reportKey)['reservedToman'] === $cost, 'Seller report misses the hold');
        $creditCommand(['configure', $name, (string) $cost, 'suspended']);
        verifyDraftApi($request($name, $proof, 503, ['draftId' => $secondQuote['draftId']]) === ['reason' => 'seller_suspended'],
            'Operator suspension did not block a new invoice');
        $saleId = $sale['invoiceId'];
        $pay($name, $paymentKey, ['invoiceId' => $saleId, 'paymentId' => 'credit-payment', 'amountToman' => $retail], 200);
        if ($name === 'alpha') {
            $finishDelivery($startDelivery($seller, $saleId, $routes), 'retry');
            verifyDraftApi($sellerReport($reportQuery, $reportKey)['reservedToman'] === $cost,
                'A lost provider response must retain the hold until delivery is verified');
        }
        $finishDelivery($startDelivery($seller, $saleId, $routes), 'delivered');
        $statement = $sellerReport($reportQuery, $reportKey);
        verifyDraftApi($statement['outstandingToman'] === $cost && $statement['reservedToman'] === 0 && $statement['suspended'],
            'Verified delivery did not capture credit in the suspended seller account');
        $amount = (string) intdiv($cost, 2);
        verifyDraftApi($creditCommand(['settle', $name, 'fixture-transfer', $amount])['status'] === 'recorded'
            && $creditCommand(['settle', $name, 'fixture-transfer', $amount])['status'] === 'replayed',
            'Operator could not apply the repayment exactly once');
        $statement = $sellerReport($reportQuery, $reportKey);
        verifyDraftApi($statement['availableToman'] === (int) $amount && $statement['outstandingToman'] === (int) $amount
            && $statement['capturedToman'] === $cost && $statement['settledToman'] === (int) $amount && $statement['reconciled'],
            'Seller report does not reconcile with the verified delivery and repayment');

        $periodFile = "$fixture/period-statement.json";
        $control = ['sellerId' => $seller, 'unit' => 'whole_toman', 'from' => 100, 'until' => 200,
            'openingRetailFundsToman' => (string) $retail, 'closingRetailFundsToman' => (string) $retail,
            'openingWholesaleToman' => '0', 'closingWholesaleToman' => '0', 'movements' => []];
        file_put_contents($periodFile, json_encode(array_replace($control, ['closingRetailFundsToman' => '1']), JSON_THROW_ON_ERROR));
        $creditCommand(['close-period', $name, $periodFile], 3);
        $creditCommand(['closed-period', $name, '200'], 3);
        file_put_contents($periodFile, json_encode($control, JSON_THROW_ON_ERROR));
        $closed = $creditCommand(['close-period', $name, $periodFile]);
        verifyDraftApi($closed['status'] === 'closed' && $closed['report']['closingRetailFundsToman'] === (string) $retail
            && $creditCommand(['closed-period', $name, '200']) === $closed
            && $creditCommand(['close-period', $name, $periodFile]) === array_replace($closed, ['status' => 'replayed']),
            'Operator did not save, read and replay the same seller period close');
    }
    $creditCommand(['close-period', 'alpha', $periodFile], 2);
    $creditCommand(['configure', 'alpha', '100000', 'active']);
    $creditCommand(['configure', 'beta', '100000', 'active']);
    require __DIR__ . '/fixtures/checkout-funnel.php';
    require __DIR__ . '/fixtures/checkout-cohorts.php';
    $deliverFunnel = static function (int $seller, string $invoice) use ($startDelivery, $finishDelivery, $routes): void {
        static $recoveredAlpha = [];
        if ($seller === 21 && !isset($recoveredAlpha[$invoice])) {
            $finishDelivery($startDelivery($seller, $invoice, $routes), 'retry');
            $recoveredAlpha[$invoice] = true;
        }
        $finishDelivery($startDelivery($seller, $invoice, $routes), 'delivered');
    };
    $shops = [
        'alpha' => [21, $alphaToken, $alphaPaymentKey, $alphaReportKey, 1000],
        'beta' => [22, $betaToken, $betaPaymentKey, $betaReportKey, 3000],
    ];
    $orders = exerciseCheckoutFunnel($pdo, $request, $pay, $deliverFunnel, $shops);
    exerciseCheckoutCohorts($pdo, $request, $pay, $deliverFunnel, $creditCommand, $shops, $orders);
    require __DIR__ . '/fixtures/checkout-campaign.php';
    exerciseCheckoutCampaign($pdo, $request, $pay, $deliverFunnel, $shops, $fixture, $root, $channels);
    echo "Seller credit HTTP and CLI: scoped reports, trusted wholesale terms, suspension, delivery, idempotent repayment and period close passed.\n";
} finally {
    foreach ([$provider, $server] as $process) {
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    foreach (['/api/checkout-draft.php', '/config.php', '/gateway.php', '/http.log', '/src', '/rx_redis_unavailable.flag',
        '/scripts/checkout-delivery.php', '/scripts/checkout-seller-credit.php', '/period-statement.json', '/marzban.log',
        '/marzban.json', '/marzban.json.release'] as $file) {
        if (file_exists($fixture . $file)) {
            unlink($fixture . $file);
        }
    }
    if (is_dir($fixture . '/scripts')) {
        rmdir($fixture . '/scripts');
    }
    rmdir($fixture . '/api');
    rmdir($fixture);
}

echo "Checkout HTTP: two-seller brands, authorization, data, queue and reports passed.\n";
if ($redis !== null) {
    echo "2.1 checkout Redis: warm scoped reads, misfiled entries and database fallback passed.\n";
}
