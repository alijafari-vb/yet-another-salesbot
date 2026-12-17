<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;

$root = dirname(__DIR__, 2);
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

$alphaToken = '101:' . bin2hex(random_bytes(24));
$betaToken = '202:' . bin2hex(random_bytes(24));
$channels = [
    'alpha' => ['sellerId' => 21, 'botToken' => $alphaToken, 'offers' => [
        'standard' => ['target' => 'alpha-standard', 'finalPrice' => 1000],
        'premium' => ['target' => 'alpha-premium', 'finalPrice' => 2000],
    ]],
    'beta' => ['sellerId' => 22, 'botToken' => $betaToken, 'offers' => [
        'standard' => ['target' => 'beta-standard', 'finalPrice' => 3000],
        'beta-only' => ['target' => 'beta-special', 'finalPrice' => 4000],
    ]],
];
$fixture = sys_get_temp_dir() . '/yasb-draft-api-' . bin2hex(random_bytes(12));
verifyDraftApi(mkdir($fixture, 0700), 'Could not create HTTP fixture directory');
$server = null;
try {
    mkdir($fixture . '/api', 0700);
    symlink($root . '/src', $fixture . '/src');
    verifyDraftApi(copy($root . '/api/checkout-draft.php', $fixture . '/api/checkout-draft.php'), 'Could not copy the checkout draft entry point');
    file_put_contents($fixture . '/config.php', <<<'PHP'
    <?php
    $pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root',
        getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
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
    if ($fixtureMode === 'duplicate-bot') {
        $channels = json_decode(getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS'), true, 8, JSON_THROW_ON_ERROR);
        $channels['beta']['botToken'] = $channels['alpha']['botToken'];
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($channels, JSON_THROW_ON_ERROR));
    }
    PHP);

    $server = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$fixture/gateway.php", '-d', 'display_errors=0',
        '-S', '127.0.0.1:0', '-t', $fixture], [2 => ['file', $fixture . '/http.log', 'a']], $pipes, null,
        array_replace(getenv(), ['FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => json_encode($channels, JSON_THROW_ON_ERROR)]));
    verifyDraftApi(is_resource($server), 'Could not start HTTP fixture');
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (preg_match('~(http://127\.0\.0\.1:[0-9]+)~', file_get_contents($fixture . '/http.log') ?: '', $address)) {
            break;
        }
        usleep(100000);
    }
    verifyDraftApi(isset($address[1]), 'HTTP fixture did not start');

    $request = static function (string $query, string $proof, int $status, ?array $body = null, string $mode = '') use ($address): array {
        $headers = ['X-Telegram-Init-Data: ' . $proof, 'Content-Type: application/json', 'X-Fixture-Mode: ' . $mode];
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

    $alphaProof = signDraftCustomer(420001, $alphaToken);
    $betaProof = signDraftCustomer(420001, $betaToken);
    $otherCustomer = signDraftCustomer(420002, $alphaToken);
    $quote = ['requestReference' => 'shared-request', 'offer' => 'standard'];

    $request('alpha', $alphaProof, 404, $quote, 'disabled');
    $request('alpha', $alphaProof, 403, $quote, 'plaintext');
    $request('alpha', $alphaProof, 503, $quote, 'duplicate-bot');
    $first = $request('alpha', $alphaProof, 200, $quote);
    $second = $request('beta', $betaProof, 200, $quote);
    $firstId = $first['draftId'];
    $secondId = $second['draftId'];
    verifyDraftApi($firstId !== $secondId && $first['finalPrice'] === 1000 && $second['finalPrice'] === 3000,
        'Both sellers must store the same reference for the same Telegram customer at their own prices');
    verifyDraftApi($request("alpha&draftId=$firstId", $alphaProof, 200) === $first
        && $request("beta&draftId=$secondId", $betaProof, 200) === $second, 'Each seller can read its own quote');
    verifyDraftApi($request('alpha', $alphaProof, 200, $quote) === $first, 'A retry preserves the quote and its deadline');
    $request("beta&draftId=$firstId", $betaProof, 404);
    $request("alpha&draftId=$secondId", $alphaProof, 404);
    $request("alpha&draftId=$firstId", $otherCustomer, 404);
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

    $expired = $request('alpha', $alphaProof, 200, ['requestReference' => 'expired-uninvoiced', 'offer' => 'standard']);
    $pdo->prepare('UPDATE checkout_draft SET expires_at = 1 WHERE id IN (?, ?)')->execute([$expired['draftId'], $firstId]);
    $request('alpha', $alphaProof, 404, ['draftId' => $expired['draftId']]);
    $pastInvoice = $request('alpha', $alphaProof, 200, ['draftId' => $firstId]);
    verifyDraftApi($pastInvoice['invoiceId'] === $alphaInvoiceId && $pastInvoice['status'] === 'expired',
        'Expiry prevents new invoices and leaves the existing invoice readable');

    $retry = $request('alpha', $alphaProof, 200, ['requestReference' => 'retry-after-db-error', 'offer' => 'standard']);
    $pdo->exec("CREATE TRIGGER reject_delivery_insert BEFORE INSERT ON checkout_seller_delivery
        FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture delivery error'");
    $request('alpha', $alphaProof, 503, ['draftId' => $retry['draftId']]);
    verifyDraftApi((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_invoice')->fetchColumn() === 2,
        'An error writing a delivery job rolls back invoice issuance');
    $pdo->exec('DROP TRIGGER reject_delivery_insert');
    $request('alpha', $alphaProof, 200, ['draftId' => $retry['draftId']]);
    verifyDraftApi((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_delivery')->fetchColumn() === 3,
        'A retry creates exactly one delivery job after the error clears');
} finally {
    if (is_resource($server)) {
        proc_terminate($server);
        proc_close($server);
    }
    foreach (['/api/checkout-draft.php', '/config.php', '/gateway.php', '/http.log', '/src'] as $file) {
        if (file_exists($fixture . $file)) {
            unlink($fixture . $file);
        }
    }
    rmdir($fixture . '/api');
    rmdir($fixture);
}

echo "2.1 checkout HTTP: seller and customer authentication, scoped offers, invoices and delivery jobs passed.\n";
