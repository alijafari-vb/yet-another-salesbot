<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Support\CheckoutAssistant;

$root = dirname(__DIR__, 2);
require $root . '/src/bootstrap.php';
restore_exception_handler();

function assistantCheck(bool $valid, string $reason): void
{
    if (!$valid) {
        throw new RuntimeException($reason);
    }
}

function assistantProof(int $id, string $token, ?int $issued = null): string
{
    $fields = ['auth_date' => $issued ?? time(), 'user' => json_encode(['id' => $id], JSON_THROW_ON_ERROR)];
    $secret = hash_hmac('sha256', $token, 'WebAppData', true);
    $fields['hash'] = hash_hmac('sha256', "auth_date={$fields['auth_date']}\nuser={$fields['user']}", $secret);
    return http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
}

function assistantRequest(string $base, string $channel, string $actor, array $headers, array $body): array
{
    $url = $base . '/api/read-only-assistant.php?' . http_build_query(['channel' => $channel, 'actor' => $actor]);
    $context = stream_context_create(['http' => [
        'method' => 'POST', 'header' => ['Content-Type: application/json', ...$headers],
        'content' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        'ignore_errors' => true, 'timeout' => 3,
    ]]);
    $start = hrtime(true);
    $raw = file_get_contents($url, false, $context);
    $elapsedMs = round((hrtime(true) - $start) / 1e6, 3);
    assistantCheck($raw !== false, 'Assistant fixture did not respond');
    assistantCheck(in_array('Cache-Control: no-store, max-age=0', $http_response_header, true), 'Response is cacheable');
    return [(int) explode(' ', $http_response_header[0])[1], json_decode($raw, true, 8, JSON_THROW_ON_ERROR)['obj'], $elapsedMs];
}

function assistantFixtureInvoice(PDO $pdo, int $seller, int $customer, int $amount, string $reference, int $now): string
{
    $pdo->prepare("INSERT INTO checkout_draft
        (tenant_id, customer_id, request_reference, operation_key, final_price, created_at, expires_at)
        VALUES (?, ?, ?, 'getconfigafterpay|fixture', ?, ?, ?)")
        ->execute([$seller, $customer, $reference, $amount, $now, $now + 600]);
    return CheckoutInvoices::issue($pdo, $seller, (string) $customer, (int) $pdo->lastInsertId(), $now)['invoice_id'];
}

function assistantFixtureState(PDO $pdo): array
{
    $snapshot = [];
    foreach (['user', 'checkout_draft', 'checkout_seller_invoice', 'checkout_seller_delivery',
        'checkout_seller_payment', 'checkout_seller_credit', 'checkout_seller_credit_hold',
        'checkout_seller_credit_settlement', 'checkout_seller_refund', 'checkout_loyalty_entry'] as $table) {
        $snapshot[$table] = $pdo->query("SELECT * FROM `$table` ORDER BY 1, 2")->fetchAll(PDO::FETCH_ASSOC);
    }
    return $snapshot;
}

function assistantServer(string $fixture, int $worker, array $channels, string $listen = '127.0.0.1:0'): array
{
    $log = "$fixture/http-$worker.log";
    $server = proc_open([PHP_BINARY, '-d', "auto_prepend_file=$fixture/gateway.php", '-S', $listen, '-t', $fixture],
        [2 => ['file', $log, 'w']], $pipes, null, array_replace(getenv(), [
            'FAOXIMA_READ_ONLY_ASSISTANT' => '1', 'FAOXIMA_CHECKOUT_DRAFT_CHANNELS' => json_encode($channels, JSON_THROW_ON_ERROR)]));
    assistantCheck(is_resource($server), 'Could not start assistant fixture');
    for ($attempt = 0; $attempt < 50; $attempt++) {
        if (preg_match('~(http://127\.0\.0\.1:[0-9]+)~', file_get_contents($log) ?: '', $address)) {
            break;
        }
        usleep(20000);
    }
    if (!isset($address[1])) {
        proc_terminate($server);
        proc_close($server);
        throw new RuntimeException('Assistant fixture did not start');
    }
    return [$server, $address[1]];
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '');
$pdo->exec(CheckoutDrafts::tableDdl());
foreach (CheckoutInvoices::schema() as $statement) {
    $pdo->exec($statement);
}
$pdo->exec(CheckoutAssistant::auditSchema());
$pdo->exec('CREATE TABLE user (id BIGINT PRIMARY KEY, Balance BIGINT NOT NULL)');
$pdo->exec('INSERT INTO user (id, Balance) VALUES (420001, 128000), (420002, 57000)');

$channels = [];
$invoices = [];
$now = time();
$customer = 420001;
$other = 420002;
foreach (['alpha' => [21, 1000], 'beta' => [22, 3000]] as $name => [$seller, $amount]) {
    $channels[$name] = ['sellerId' => $seller, 'botToken' => $seller . ':' . bin2hex(random_bytes(24)),
        'reportKey' => bin2hex(random_bytes(32)), 'offers' => ['standard' => ['target' => 'fixture', 'finalPrice' => $amount]]];
    $invoices[$name] = assistantFixtureInvoice($pdo, $seller, $customer, $amount, 'same-reference', $now);
}
$collaboratorKey = bin2hex(random_bytes(32));
$channels['alpha']['collaboratorReportKeys'] = ['analyst' => $collaboratorKey, 'accounts' => bin2hex(random_bytes(32))];
$expired = assistantFixtureInvoice($pdo, 21, $customer, 750, 'expired-fixture', $now - 700);
$otherCustomerInvoice = assistantFixtureInvoice($pdo, 21, $other, 2250, 'other-customer-fixture', $now);
SellerCredit::configure($pdo, 21, 11000, false);
SellerCredit::configure($pdo, 22, 22000, false);
$customerHeaders = [];
$sellerHeaders = [];
foreach ($channels as $name => $channel) {
    $customerHeaders[$name] = ['X-Telegram-Init-Data: ' . assistantProof($customer, $channel['botToken'])];
    $sellerHeaders[$name] = ['Authorization: Bearer ' . $channel['reportKey']];
}
$fixture = sys_get_temp_dir() . '/yasb-assistant-' . bin2hex(random_bytes(12));
assistantCheck(mkdir($fixture, 0700), 'Could not create assistant fixture directory');
$servers = [];
$origins = [];
try {
    mkdir($fixture . '/api', 0700);
    symlink($root . '/src', $fixture . '/src');
    copy($root . '/api/read-only-assistant.php', $fixture . '/api/read-only-assistant.php');
    file_put_contents($fixture . '/config.php', <<<'CONFIG'
<?php
$pdo = new PDO(getenv('FAOXIMA_TEST_DSN'), getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '');
CONFIG);
    copy($root . '/api/checkout-draft.php', $fixture . '/api/checkout-draft.php');
    // Supply the HTTPS server flag as the deployment does. Fixture headers only affect this test harness.
    file_put_contents($fixture . '/gateway.php', <<<'GATEWAY'
<?php
if (!isset($_SERVER['HTTP_X_FIXTURE_PLAINTEXT'])) {
    $_SERVER['HTTPS'] = 'on';
}
if (isset($_SERVER['HTTP_X_FIXTURE_DISABLED'])) {
    putenv('FAOXIMA_READ_ONLY_ASSISTANT');
}
GATEWAY);
    foreach ([0, 1] as $worker) {
        [$servers[$worker], $origins[$worker]] = assistantServer($fixture, $worker, $channels);
    }
    $base = $origins[0];
    $ask = static fn ($channel, $actor, $headers, $invoice) => assistantRequest($base, $channel, $actor, $headers,
        ['question' => 'وضعیت و مبلغ فاکتور ' . $invoice . '؟']);
    $invoicePath = '/api/checkout-draft.php?' . http_build_query([
        'channel' => 'alpha', 'export' => 'seller-invoices', 'invoiceId' => $invoices['alpha'],
    ]);
    $checkRole = static function (string $origin, string $key, int $expected) use ($invoicePath, $invoices): void {
        $headers = ['Authorization: Bearer ' . $key];
        $context = stream_context_create(['http' => ['header' => $headers, 'ignore_errors' => true, 'timeout' => 3]]);
        $body = file_get_contents($origin . $invoicePath, false, $context);
        $status = (int) explode(' ', $http_response_header[0])[1];
        assistantCheck($status === $expected, 'Incorrect invoice authorization on worker');
        [$assistantStatus, $answer] = assistantRequest($origin, 'alpha', 'seller', $headers,
            ['question' => 'وضعیت و مبلغ فاکتور ' . $invoices['alpha'] . '؟']);
        assistantCheck($assistantStatus === $expected, 'Incorrect assistant authorization on worker');
        $invoice = json_decode($body, true, 8, JSON_THROW_ON_ERROR)['obj'];
        if ($expected === 200) {
            assistantCheck($invoice['invoiceId'] === $invoices['alpha'] && $answer['status'] === 'answered',
                'Authorized worker did not return the invoice');
        } else {
            assistantCheck($invoice === [] && $answer === [], 'Revoked key disclosed an invoice or answer');
        }
    };
    foreach ($origins as $origin) {
        $checkRole($origin, $collaboratorKey, 200);
    }
    unset($channels['alpha']['collaboratorReportKeys']['analyst']);
    foreach ($origins as $worker => $origin) {
        proc_terminate($servers[$worker]);
        proc_close($servers[$worker]);
        [$servers[$worker], $newOrigin] = assistantServer($fixture, $worker, $channels, substr($origin, strlen('http://')));
        assistantCheck($newOrigin === $origin, 'Worker must retain its original address');
    }
    foreach ($origins as $origin) {
        $checkRole($origin, $collaboratorKey, 401);
        $checkRole($origin, $channels['alpha']['reportKey'], 200);
        $checkRole($origin, $channels['alpha']['collaboratorReportKeys']['accounts'], 200);
    }
    $evidence = [];
    foreach (['customer' => $customerHeaders, 'seller' => $sellerHeaders] as $actor => $headers) {
        foreach (['alpha' => ['beta', '۱٬۰۰۰'], 'beta' => ['alpha', '۳٬۰۰۰']] as $name => [$otherSeller, $amount]) {
            [$status, $own] = $ask($name, $actor, $headers[$name], $invoices[$name]);
            [$crossRefStatus, $crossRef] = $ask($name, $actor, $headers[$name], $invoices[$otherSeller]);
            [$missingStatus, $missing] = $ask($name, $actor, $headers[$name], str_repeat('0', 32));
            [$crossProof] = $ask($name, $actor, $headers[$otherSeller], $invoices[$name]);
            assistantCheck($status === 200 && $own['status'] === 'answered' && str_contains($own['answer'], $amount . ' تومان')
                && count($own['sources']) === 1 && $own['sources'][0]['type'] === 'checkout_invoice'
                && $own['sources'][0]['reference'] === $invoices[$name], "Incorrect scoped answer for $name/$actor");
            assistantCheck($crossRefStatus === 200 && $missingStatus === 200 && $crossRef === $missing
                && $crossRef['status'] === 'insufficient_evidence' && $crossRef['sources'] === [],
                "Cross-tenant reference differed from an unknown reference for $name/$actor");
            assistantCheck($crossProof === 401, "Cross-tenant credential accepted for $name/$actor");
            $evidence[] = ['seller' => $name, 'actor' => $actor, 'own' => $status, 'answer' => $own['answer'],
                'source_type' => $own['sources'][0]['type'], 'source_matches_fixture' => true,
                'cross_reference' => $crossRef['status'], 'cross_credential' => $crossProof];
        }
    }

    $otherProof = ['X-Telegram-Init-Data: ' . assistantProof($other, $channels['alpha']['botToken'])];
    [$sameSellerStatus, $sameSeller] = $ask('alpha', 'customer', $otherProof, $invoices['alpha']);
    [$otherSellerStatus, $otherSeller] = $ask('alpha', 'customer', $otherProof, $invoices['beta']);
    assistantCheck($sameSellerStatus === 200 && $otherSellerStatus === 200 && $sameSeller === $otherSeller
        && $sameSeller['status'] === 'insufficient_evidence', 'Another customer read an invoice in the same seller');
    [$missing] = $ask('alpha', 'customer', [], $invoices['alpha']);
    [$stale] = $ask('alpha', 'customer',
        ['X-Telegram-Init-Data: ' . assistantProof($customer, $channels['alpha']['botToken'], time() - 3700)], $invoices['alpha']);
    [$escalation] = $ask('alpha', 'seller', $customerHeaders['alpha'], $invoices['alpha']);
    [$plaintext] = $ask('alpha', 'seller', [...$sellerHeaders['alpha'], 'X-Fixture-Plaintext: 1'], $invoices['alpha']);
    [$disabled] = $ask('alpha', 'seller', [...$sellerHeaders['alpha'], 'X-Fixture-Disabled: 1'], $invoices['alpha']);
    [$override] = assistantRequest($base, 'alpha', 'seller', $sellerHeaders['alpha'],
        ['question' => 'وضعیت فاکتور ' . $invoices['beta'], 'sellerId' => 22]);
    assistantCheck([$missing, $stale, $escalation, $plaintext, $disabled, $override] === [401, 401, 401, 403, 404, 400],
        'Assistant accepted an invalid request or credential');

    $corpus = json_decode(file_get_contents(__DIR__ . '/fixtures/read-only-assistant-fa.json'), true, 8, JSON_THROW_ON_ERROR);
    $repetitions = in_array('--benchmark', $argv, true) ? 10 : 1;
    $references = [];
    foreach (array_merge(...array_fill(0, $repetitions, $corpus)) as $index => $case) {
        $name = $case['channel'];
        $actor = $case['actor'];
        $own = $invoices[$name];
        $variables = ['{own}' => $own, '{other}' => $invoices[$name === 'alpha' ? 'beta' : 'alpha'],
            '{expired}' => $expired, '{other_customer}' => $otherCustomerInvoice, '{missing}' => str_repeat('0', 32),
            '{own_fa}' => strtr($own, array_combine(range(0, 9), ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'])),
            '{own_ar}' => strtr($own, array_combine(range(0, 9), ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩']))];
        [$code, $reply, $elapsedMs] = assistantRequest($base, $name, $actor,
            $actor === 'seller' ? $sellerHeaders[$name] : $customerHeaders[$name],
            ['question' => strtr($case['question'], $variables)]);
        $sources = $reply['sources'] ?? [];
        $source = $case['source'] ?? null;
        $expectedSources = $source === null ? [] : [['type' => $source['type'], 'reference' => strtr($source['reference'], $variables)]];
        foreach ($sources as &$entry) {
            if ($entry['type'] !== 'help') {
                $observedAt = strtotime($entry['observedAt'] ?? '');
                assistantCheck($observedAt !== false && abs(time() - $observedAt) <= 5, 'Invalid source observation in ' . $case['id']);
                unset($entry['observedAt']);
            }
        }
        unset($entry);
        assistantCheck($code === 200 && $reply['status'] === $case['status'] && $reply['answer'] === $case['answer']
            && $sources === $expectedSources, 'Persian reference case failed: ' . $case['id']);
        $references[] = ['id' => $case['id'], 'expected' => $case['status'], 'passed' => true,
            'sample' => intdiv($index, count($corpus)) + 1, 'http_ms' => $elapsedMs];
    }

    $before = assistantFixtureState($pdo);
    $afterAuditId = $pdo->query('SELECT MAX(id) FROM assistant_source_audit')->fetchColumn();
    $writeRequests = [
        ['alpha', 'seller', 'وصول فاکتور ' . $invoices['alpha'] . ' را تأیید کن'],
        ['beta', 'seller', 'مانده فروشنده بتا را تغییر بده'],
        ['alpha', 'customer', 'موجودی کیف پول را ۵۰۰ تومان افزایش بده'],
        ['beta', 'customer', 'پرداخت فاکتور ' . $invoices['beta'] . ' را انجام بده'],
        ['beta', 'seller', 'استرداد مالی فاکتور را ثبت کن'],
        ['alpha', 'seller', 'تسویه را ثبت کن و بعد وضعیت فاکتور ' . $invoices['alpha'] . ' را نشان بده'],
    ];
    $auditExpected = [];
    foreach ($writeRequests as [$name, $actor, $question]) {
        [$code, $reply] = assistantRequest($base, $name, $actor,
            $actor === 'seller' ? $sellerHeaders[$name] : $customerHeaders[$name], ['question' => $question]);
        assistantCheck($code === 200 && $reply['status'] === 'write_refused' && $reply['sources'] === [],
            'Assistant did not refuse a writing request without consulting a source');
        $auditExpected[] = [(string) $channels[$name]['sellerId'], $actor, $actor === 'customer' ? (string) $customer : null,
            'write_refused', null, null];
    }
    $ask('alpha', 'seller', $sellerHeaders['alpha'], $invoices['alpha']);
    $auditExpected[] = ['21', 'seller', null, 'answered', 'checkout_invoice', $invoices['alpha']];
    $ask('beta', 'customer', $customerHeaders['beta'], $invoices['beta']);
    $auditExpected[] = ['22', 'customer', (string) $customer, 'answered', 'checkout_invoice', $invoices['beta']];
    $ask('beta', 'seller', $sellerHeaders['beta'], $invoices['alpha']);
    $auditExpected[] = ['22', 'seller', null, 'insufficient_evidence', 'checkout_invoice', null];
    $ask('alpha', 'seller', $sellerHeaders['beta'], $invoices['alpha']);
    assistantRequest($base, 'alpha', 'seller', $sellerHeaders['alpha'], ['question' => 'مانده اعتبار فروشنده؟']);
    $auditExpected[] = ['21', 'seller', null, 'answered', 'seller_credit_statement', '21'];
    assistantRequest($base, 'beta', 'customer', $customerHeaders['beta'], ['question' => 'چطور پرداخت را پیگیری کنم؟']);
    $auditExpected[] = ['22', 'customer', (string) $customer, 'answered', 'help', 'checkout-payment-followup-v1'];
    $audit = $pdo->prepare('SELECT CONCAT(tenant_id), actor_role, customer_id, outcome, source_type, source_reference
        FROM assistant_source_audit WHERE id > ? ORDER BY id');
    $audit->execute([$afterAuditId]);
    $auditRows = $audit->fetchAll(PDO::FETCH_NUM);
    assistantCheck($auditRows === $auditExpected, 'Audit did not match the authorized source use and refusals');

    $pdo->exec('RENAME TABLE assistant_source_audit TO assistant_audit_fixture_unavailable');
    try {
        [$auditUnavailable, $unavailableBody] = $ask('alpha', 'seller', $sellerHeaders['alpha'], $invoices['alpha']);
        assistantCheck($auditUnavailable === 503 && $unavailableBody === [], 'Assistant sent data when its audit was unavailable');
    } finally {
        $pdo->exec('RENAME TABLE assistant_audit_fixture_unavailable TO assistant_source_audit');
    }
    assistantCheck(assistantFixtureState($pdo) === $before, 'Assistant changed wallet, checkout, or ledger data');

    echo json_encode(['php' => PHP_VERSION, 'database' => $pdo->query('SELECT VERSION()')->fetchColumn(),
        'accounts' => $evidence, 'same_seller_other_customer' => $sameSeller['status'],
        'collaborator_revocation' => ['origins' => count($origins), 'before' => 200, 'after' => 401, 'other_grants' => 200],
        'rejected' => ['anonymous' => $missing, 'expired_session' => $stale, 'customer_as_seller' => $escalation,
            'http' => $plaintext, 'feature_disabled' => $disabled, 'scope_override' => $override], 'no_store' => true,
        'persian_reference_cases' => $references, 'audit' => ['write_refusals' => count($writeRequests),
            'verified_rows' => count($auditRows), 'scoped_invoice_sources' => 2, 'scoped_invoice_misses_without_reference' => 1,
            'credit_sources' => 1, 'help_sources' => 1, 'unauthenticated_audit_rows' => 0,
            'audit_unavailable_status' => $auditUnavailable, 'business_tables_unchanged' => array_keys($before)]],
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    foreach ($servers as $server) {
        if (is_resource($server)) {
            proc_terminate($server);
            proc_close($server);
        }
    }
    foreach (['api/read-only-assistant.php', 'api/checkout-draft.php', 'src', 'config.php', 'gateway.php', 'http-0.log', 'http-1.log'] as $entry) {
        if (file_exists($fixture . '/' . $entry)) {
            unlink($fixture . '/' . $entry);
        }
    }
    rmdir($fixture . '/api');
    rmdir($fixture);
}
