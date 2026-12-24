<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryRouter;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\OwnerOrder;
use Faoxima\Orders\Checkout\OwnerQuote;
use Faoxima\Orders\Checkout\SubscriptionTransfer;
use Faoxima\Orders\Checkout\SellerCredit;

function exerciseOwnerOrder(PDO $db, array $batch, array $ten, array $expired, callable $denied): void
{
    $ref = $batch['reference'];
    $confirm = static fn ($key) => OwnerOrder::confirm($db, 'erfshop', 77101, $key);
    $status = static fn ($key) => OwnerOrder::status($db, 'erfshop', 77101, $key);
    $denied(fn () => OwnerOrder::confirm($db, 'erfshop', 77102, $ref));
    $denied(fn () => OwnerOrder::confirm($db, 'erf-shop', 77102, $ref));
    $denied(fn () => $confirm($expired['reference']));
    $denied(fn () => $confirm($batch['items'][1]['id']));
    $preview = $status($ref);
    checkCredit(!$preview['confirmed'] && $preview['reference'] === $batch['items'][0]['id']
        && $preview['sale'] === $batch['sale'] && OwnerOrder::recent($db, 'erfshop', 77101) === [],
        'Unconfirmed preview changed or appeared as an order');
    assertStatement($db, 871, 0, 0, 0, 1200000);

    // Independent callbacks race to confirm the same five-item preview after a price change.
    $race = compete($db, [[871, 'owner-confirm', $ref], [871, 'owner-confirm', $ref]]);
    checkCredit($race[0] === $race[1] && $race[0]['value']['confirmed'] && $race[0]['value']['delivered'] === 0,
        'Concurrent confirmation changed the order');
    assertStatement($db, 871, 600000, 0, 0, 600000);
    checkCredit(CheckoutInvoices::acceptVerifiedPayment($db, 871, $ref, 'not-a-retail-sale', 180000) === 'conflict',
        'Accepted a retail payment for an owner item');
    checkCredit(creditAttempt(fn () => $confirm($ten['reference'])) === ['conflict' => 'credit_limit'],
        'A stale preview bypassed current wholesale capacity');
    checkCredit((int) $db->query('SELECT COUNT(*) FROM checkout_seller_credit_hold WHERE tenant_id=871')->fetchColumn() === 5,
        'Insufficient funds left a partially confirmed order');

    $dir = sys_get_temp_dir() . '/yasb-owner-' . bin2hex(random_bytes(12));
    checkCredit(mkdir($dir, 0700), 'Could not isolate owner panel');
    $state = "$dir/panel.json";
    $missing = $batch['items'][2];
    file_put_contents($state, json_encode(['alpha' => ['accounts' => [], 'creates' => 0,
        'readUnavailable' => false, 'loseCreateFor' => $missing['name'],
        'contract' => getenv('YASB_TEST_REBECCA_BY_ID') ? 'by-id' : 'legacy']], JSON_THROW_ON_ERROR));
    touch("$state.release");
    $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:0', __DIR__ . '/checkout-rebecca.php'],
        [2 => ['file', "$dir/http.log", 'a']], $pipes, null, array_replace(getenv(), ['FAOXIMA_MARZBAN_FIXTURE_STATE' => $state]));
    checkCredit(is_resource($server), 'Could not start owner panel');
    try {
        for ($i = 0; $i < 100; ++$i) {
            if (preg_match('~http://127\.0\.0\.1:[0-9]+~', file_get_contents("$dir/http.log") ?: '', $address)) break;
            usleep(25000);
        }
        checkCredit(isset($address[0]), 'Owner panel did not start');
        $db->exec('CREATE TEMPORARY TABLE marzban_panel (code_panel VARCHAR(64),type VARCHAR(20),status VARCHAR(16),
            url_panel VARCHAR(2000),api_key VARCHAR(200))');
        $db->prepare("INSERT INTO marzban_panel VALUES ('office','rebecca','active',?,'fixture-alpha')")->execute([$address[0]]);
        $panel = static fn () => json_decode(file_get_contents($state), true, 16, JSON_THROW_ON_ERROR)['alpha'];
        $driver = new CheckoutDeliveryRouter($db, getenv('FAOXIMA_CHECKOUT_DELIVERY_ROUTES'));
        $run = static fn ($id) => CheckoutDelivery::run($db, 871, $id, $driver);
        $drain = static fn () => CheckoutDelivery::runBatch($db, 871, $driver);
        $expireLease = $db->prepare('UPDATE checkout_seller_delivery_lease SET expires_at=0 WHERE invoice_id=UNHEX(?)');
        $channels = getenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS');
        $stale = json_decode($channels, true, 16, JSON_THROW_ON_ERROR);
        $stale['erfshop']['webhookSecret'] = bin2hex(random_bytes(32));
        putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . json_encode($stale, JSON_THROW_ON_ERROR));
        try {
            $denied(fn () => $status($ref));
            checkCredit($run($ref) === 'retry' && $panel()['creates'] === 0, 'Disconnected worker contacted panel');
            assertStatement($db, 871, 600000, 0, 0, 600000);
        } finally {
            putenv('FAOXIMA_CHECKOUT_DRAFT_CHANNELS=' . $channels);
        }
        $first = $drain();
        checkCredit($first['selected'] === 5 && $first['delivered'] === 4 && $first['retry'] === 1,
            'Lost third reply prevented independent deliveries');
        $partial = $status($ref);
        checkCredit([$partial['delivered'], $partial['sale'], $partial['cost'], $partial['profit']] === [4, 720000, 480000, 240000]
            && $partial['items'][2]['state'] === 'pending' && $partial['items'][2]['link'] === null,
            'Unknown delivery was exposed as a delivered sale');
        $remote = $panel();
        checkCredit($remote['creates'] === 5 && isset($remote['accounts'][$missing['name']]), 'Missing ambiguous provider write');
        assertStatement($db, 871, 120000, 480000, 0, 600000);
        checkCredit($confirm($ref) === $partial && $drain()['selected'] === 0, 'Reconfirm ignored retry lease');
        $expireLease->execute([$missing['id']]);
        checkCredit($drain()['delivered'] === 1 && $run($missing['id']) === 'delivered'
            && $panel()['accounts'] === $remote['accounts'] && $panel()['creates'] === 5,
            'Lost reply created a second provider account');
        assertStatement($db, 871, 0, 600000, 0, 600000);
        $denied(fn () => OwnerOrder::status($db, 'erfshop', 77102, $ref));
        $denied(fn () => OwnerOrder::status($db, 'erf-shop', 77102, $ref));

        SellerCredit::configure($db, 871, 1800000, false);
        $confirm($ten['reference']);
        assertStatement($db, 871, 1200000, 600000, 0, 0);
        // Fail local completion after a successful panel mutation. Both the debit and sale must roll back.
        $failedId = min(array_column($ten['items'], 'id'));
        $db->exec("CREATE TRIGGER reject_owner_sale BEFORE INSERT ON checkout_owner_sale
            FOR EACH ROW BEGIN IF NEW.invoice_id=UNHEX('$failedId') THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'; END IF; END");
        try {
            $drain();
            throw new RuntimeException('Unexpected sale completion');
        } catch (PDOException $error) {
            checkCredit($error->getCode() === '45000', 'Wrong injected owner sale failure');
        } finally {
            $db->exec('DROP TRIGGER reject_owner_sale');
        }
        $completed = $status($ten['reference'])['delivered'];
        checkCredit($completed === 4 && $panel()['creates'] === 6 + $completed
            && array_column($status($ten['reference'])['items'], 'link', 'id')[$failedId] === null, 'Sale rollback stopped sibling items');
        assertStatement($db, 871, (10 - $completed) * 120000, 600000 + $completed * 120000, 0, 0);
        $expireLease->execute([$failedId]);
        checkCredit($drain()['delivered'] + $drain()['delivered'] === 10 - $completed && $drain()['selected'] === 0,
            'Group larger than one worker batch did not drain');
        $recent = OwnerOrder::recent($db, 'erfshop', 77101);
        checkCredit(count($recent) === 2 && !array_diff([$ref, $ten['reference']], $recent)
            && OwnerOrder::recent($db, 'erf-shop', 77102) === [], 'Group history omitted or leaked an order');
        foreach ([$batch, $ten] as $preview) {
            $result = $status($preview['reference']);
            checkCredit($confirm($preview['reference']) === $result && $result['delivered'] === count($preview['items'])
                && [$result['sale'], $result['cost'], $result['profit']] === [$preview['sale'], $preview['cost'], $preview['profit']],
                'Completed owner order totals changed on replay');
            foreach ($preview['items'] as $i => $item) {
                $actual = $result['items'][$i];
                checkCredit($actual['id'] === $item['id'] && $actual['name'] === $item['name'] && $actual['state'] === 'delivered'
                    && [$actual['sale'], $actual['cost'], $actual['profit']] === [180000, 120000, 60000]
                    && $actual['link'] === $address[0] . '/alpha/sub/' . $item['name'], 'Owner item identity or link changed');
            }
        }
        assertStatement($db, 871, 0, 1800000, 0, 0);
        $rows = $db->query("SELECT COUNT(*) AS items, COUNT(DISTINCT s.invoice_id) AS invoices
            FROM checkout_owner_sale s JOIN checkout_seller_credit_hold h ON h.invoice_id=s.invoice_id AND h.tenant_id=s.tenant_id
            JOIN checkout_owner_item i ON i.item_id=s.invoice_id AND i.tenant_id=s.tenant_id
            JOIN checkout_seller_delivery_result r ON r.invoice_id=s.invoice_id
            WHERE s.tenant_id=871 AND s.sale_toman=180000 AND s.cost_toman=120000 AND s.profit_toman=60000
            AND h.state='captured' AND h.amount_toman=120000")->fetch(PDO::FETCH_ASSOC);
        checkCredit((int) $rows['items'] === 15 && (int) $rows['invoices'] === 15 && $panel()['creates'] === 15,
            'Expected one provider write, sale and wholesale capture for each item');
        foreach (['checkout_seller_payment', 'checkout_card_receipt'] as $table) {
            checkCredit(!(int) $db->query("SELECT COUNT(*) FROM $table WHERE tenant_id=871")->fetchColumn(), 'Invented receipt');
        }
        $sale = CheckoutInvoices::findSellerSale($db, 871, $ref);
        $export = CheckoutInvoices::exportSellerPage($db, 871, null)['invoices'];
        checkCredit($sale['owner_item'] === $ref && $sale['payment_id'] === null && (int) $sale['net_toman'] === 180000
            && (int) $sale['owner_cost'] === 120000 && (int) $sale['owner_profit'] === 60000
            && CheckoutInvoices::findSellerSale($db, 872, $ref) === null
            && array_sum(array_column($export, 'owner_profit')) === 900000, 'Owner report or tenant isolation');
        echo "Owner delivery passed: concurrent confirmation, partial response loss, sale rollback, 15 accounts and captures, no retail receipts.\n";
        SellerCredit::configure($db, 871, 3000000, false);
        $renew = static fn ($index = null) => OwnerQuote::renew($db, 'erfshop', 77101, $ref, $index);
        $denied(fn () => OwnerQuote::renew($db, 'erf-shop', 77102, $ref));
        $denied(fn () => $renew(5));
        $single = $renew(0);
        $group = $renew();
        $key = $group['reference'];
        checkCredit($group === $renew() && $group['renewal'] && !$group['confirmed']
            && [$group['sale'], $group['cost'], $group['profit']] === [450000, 300000, 150000], 'Unstable renewal quote');
        assertStatement($db, 871, 0, 1800000, 0, 1200000);
        $before = $panel();
        file_put_contents($state, json_encode(['alpha' => ['loseRenewalFor' => $missing['name']] + $before], JSON_THROW_ON_ERROR));
        $race = compete($db, [[871, 'owner-confirm', $key], [871, 'owner-confirm', $key]]);
        checkCredit($race[0] === $race[1] && $race[0]['value']['confirmed'], 'Duplicate renewal confirmation');
        $denied(fn () => $confirm($single['reference']));
        $pass = $drain();
        checkCredit($pass['delivered'] === 4 && $pass['retry'] === 1 && $status($key)['profit'] === 120000,
            'Ambiguous renewal affected sibling sales');
        assertStatement($db, 871, 60000, 2040000, 0, 900000);
        $expireLease->execute([$group['items'][2]['id']]);
        checkCredit($drain()['delivered'] === 1 && $confirm($key)['delivered'] === 5, 'Failed renewal recovery');
        $denied(fn () => $confirm($single['reference']));
        $after = $panel();
        foreach ($status($key)['items'] as $i => $item) {
            $name = $batch['items'][$i]['name'];
            $expected = $before['accounts'][$name];
            $expected['expire'] += 30 * 86400;
            $sale = CheckoutInvoices::findSellerSale($db, 871, $item['id']);
            checkCredit($after['accounts'][$name] === $expected && $item['name'] === $name
                && $item['source'] === $batch['items'][$i]['id'] && $sale['payment_id'] === null
                && [(int) $sale['owner_sale'], (int) $sale['owner_cost'], (int) $sale['owner_profit']] === [90000, 60000, 30000],
                'Renewal changed the account or failed per-item reconciliation');
        }
        checkCredit($after['creates'] === 15 && $after['renewals'] === 5, 'Extra panel write');
        assertStatement($db, 871, 0, 2100000, 0, 900000);
        $next = OwnerQuote::renew($db, 'erfshop', 77101, $key, 0);
        $confirm($next['reference']);
        checkCredit($drain()['delivered'] === 1 && $panel()['renewals'] === 6 && $panel()['creates'] === 15
            && $status($next['reference'])['items'][0]['source'] === $ref, 'Single renewal lost original purchase');
        assertStatement($db, 871, 0, 2160000, 0, 840000);
        echo "Owner renewal passed: 5+1, concurrent confirmation, overlapping stale quote and lost reply.\n";
        $handoff = static fn ($actor, $op, $code = '', $source = '', $shop = 'erfshop') =>
            SubscriptionTransfer::handle($db, $shop, $actor, ['handoff' => $op, 'code' => $code, 'source' => $source]);
        $ask = static fn () => $handoff(99301, 'request')['items'][0]['code'];
        $balances = static function () use ($db): array {
            $result = [SellerCredit::statement($db, 871)];
            foreach (['checkout_owner_sale','checkout_owner_item','checkout_seller_credit_hold','checkout_seller_invoice',
                'checkout_seller_payment','checkout_card_receipt','checkout_seller_renewal','checkout_draft'] as $table) {
                $result[$table] = $db->query("SELECT * FROM $table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC);
            }
            return $result;
        };
        $staleQuote = $renew(0);
        $ledger = $balances();
        $code = $ask();
        $denied(fn () => $handoff(99301, 'accept', $code));
        $denied(fn () => $handoff(77102, 'offer', $code, $ref, 'erf-shop'));
        $denied(fn () => $handoff(99302, 'offer', $code, $ref));
        $db->prepare('UPDATE checkout_subscription_transfer SET expires_at=0 WHERE id=UNHEX(?)')->execute([$code]);
        $denied(fn () => $handoff(77101, 'offer', $code, $ref));
        foreach (['decline','cancel'] as $action) {
            $code = $ask();
            $handoff(77101, 'offer', $code, $ref);
            $handoff($action === 'cancel' ? 77101 : 99301, $action, $code);
            $denied(fn () => $handoff(99301, 'accept', $code));
            checkCredit($status($ref)['items'][0]['renewable'], 'Rejected offer retained control');
        }
        $code = $ask();
        $handoff(77101, 'offer', $code, $ref);
        $denied(fn () => $handoff(99302, 'accept', $code));
        $denied(fn () => $handoff(99301, 'accept', $code, '', 'erf-shop'));
        $denied(fn () => $confirm($staleQuote['reference']));
        checkCredit(!$handoff(99301, 'inbox')['items'][0]['link'] && !isset($panel()['rotations']), 'Premature transfer');
        $original = $status($ref)['items'][0]['link'];
        file_put_contents($state, json_encode(['alpha' => ['loseRotation' => true] + $panel()], JSON_THROW_ON_ERROR));
        try {
            $handoff(99301, 'accept', $code);
            throw new RuntimeException('Unexpected transfer success');
        } catch (RuntimeException $error) {
            checkCredit(str_contains($error->getMessage(), 'read-back'), 'Expected lost rotation response ' . $error->getMessage());
        }
        foreach ([$ref, $key, $next['reference']] as $order) {
            $item = $status($order)['items'][0];
            checkCredit(!$item['link'] && !$item['renewable'] && $item['transfer'] === 'rotating', 'Previous access leaked');
        }
        $denied(fn () => $handoff(77101, 'cancel', $code));
        file_put_contents($state, json_encode(['alpha' => ['oldStillActive' => true] + $panel()], JSON_THROW_ON_ERROR));
        try {
            $handoff(99301, 'accept', $code);
            throw new RuntimeException('Unexpected acceptance while previous URL still worked');
        } catch (RuntimeException $error) {
            checkCredit($error->getMessage() === 'Subscription rotation not verified'
                && !$handoff(99301, 'inbox')['items'][0]['link'], 'Second live URL exposed');
        }
        file_put_contents($state, json_encode(['alpha' => ['oldStillActive' => false] + $panel()], JSON_THROW_ON_ERROR));
        $received = $handoff(99301, 'accept', $code)['items'][0];
        checkCredit($received['state'] === 'received' && $received['link'] && $received['link'] !== $original
            && $handoff(99301, 'accept', $code)['items'][0] === $received && $panel()['rotations'] === 1,
            'Transfer replay duplicated link rotation');
        $denied(fn () => $renew(0));
        $denied(fn () => $confirm($staleQuote['reference']));
        $denied(fn () => $handoff(77101, 'offer', $ask(), $ref));
        checkCredit($handoff(99302, 'inbox')['items'] === [] && $status($ref)['items'][1]['link']
            && !$status($ref)['items'][0]['link'] && $balances() === $ledger, 'Custody changed finances or exposed links');
        echo "Transfer passed: expired, cancelled, declined, wrong shop and recipient, lost response, replay, unchanged ledger.\n";
    } finally {
        proc_terminate($server);
        proc_close($server);
        foreach (glob("$dir/*") as $path) unlink($path);
        rmdir($dir);
    }
}
