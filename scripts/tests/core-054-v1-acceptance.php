<?php

declare(strict_types=1);

namespace Faoxima\Services\Fulfillment {
    function sendmessage(...$args): array
    {
        $GLOBALS['core054PaidMessages'][] = $args;
        return ['ok' => true, 'result' => ['message_id' => 1], '_rx_confirmed_text_chunks' => 1];
    }
}

namespace Faoxima\Services\Delivery {
    function sendmessage(...$args): array
    {
        $GLOBALS['core054PaidMessages'][] = $args;
        return ['ok' => true, 'result' => ['message_id' => 1], '_rx_confirmed_text_chunks' => 1];
    }
}

namespace {
    use Faoxima\Admin\Reporting\ManualSales;
    use Faoxima\Payments\Fulfillment\Recovery;
    use Faoxima\Payments\Settlement\Confirmation;
    use Faoxima\Services\Fulfillment\PaymentDelivery;
    use Faoxima\Services\Renewal\ReservationStore;
    use Faoxima\Telegram\Handlers\ServiceDelivery as TelegramDelivery;
    use Faoxima\Telegram\Support\PaymentPresentation;

    require_once __DIR__ . '/core-050-paid-credential-boundaries.php';
    require_once __DIR__ . '/core-053-v1-journey.php';

    function core054Row(PDO $pdo, string $sql, string $key): array
    {
        $query = $pdo->prepare($sql);
        $query->execute([$key]);
        $rows = $query->fetchAll(PDO::FETCH_ASSOC);
        core043Check(count($rows) === 1, "One original row for $key.");
        return $rows[0];
    }

    function core054Checkout(PDO $pdo, string $order, string $tag, array $metadata, int $external, int $wallet): string
    {
        $checkout = substr(hash('sha256', $order), 0, 16);
        $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,id_invoice,payment_Status,price)
            VALUES (?,'101',?,'unpaid',?)")->execute([$order, $tag, $external]);
        $pdo->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,wallet_choice,
            wallet_amount,external_amount,status,payment_order_id,meta,created_at,updated_at)
            VALUES (?,'101',?,?,?,'use',?,?,'awaiting_payment',?,?,?,?)")
            ->execute([$checkout, explode('|', $tag, 2)[0], $tag, $external + $wallet, $wallet, $external,
                $order, json_encode($metadata, JSON_THROW_ON_ERROR), time(), time()]);
        return $checkout;
    }

    function core054Invoice(PDO $pdo, string $invoice, string $alias, string $panel, int $amount): void
    {
        $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Service_location,Status,name_product,price_product,
            time_sell,Volume,Service_time,discount_amount,notifctions) VALUES (?,'101',?,?,'unpaid','🛍 حجم دلخواه',?,?,2,0,0,'{}')")
            ->execute([$invoice, $alias, $panel, $amount, time()]);
    }

    function core054Dispatch(PDO $pdo, string $order, ?string $token = null): array
    {
        $provider = $GLOBALS['ManagePanel'];
        $language = ['users' => ['stateus' => ['backservice' => 'back', 'backlist' => 'orders', 'Unlimited' => 'unlimited']]];
        $renewalKeyboard = $keyboard = $confirmation = $messageId = null;
        $actor = '101';
        $templates = ['textafterpay' => 'Order {username}'];
        $telegram = new PaymentPresentation($language, $renewalKeyboard, $keyboard, $confirmation, $actor, $messageId, $templates, []);
        return PaymentDelivery::deliver($pdo, $provider, $telegram, $order, rxToken: $token);
    }

    $dsn = (string) getenv('FAOXIMA_TEST_DSN');
    core043Check(PHP_SAPI === 'cli'
        && preg_match('/\Amysql:host=127\.0\.0\.1;(?:port=[0-9]{1,5};)?dbname=faoxima_core_054_v1_acceptance;charset=utf8mb4\z/', $dsn) === 1,
        'Use the exact isolated CORE-054 loopback database.');
    $pdo = new Core044Db($dsn, (string) getenv('FAOXIMA_TEST_DB_USER'), (string) getenv('FAOXIMA_TEST_DB_PASSWORD'),
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    define('RX_APP_RUNTIME_LOADED', true);
    define('RX_RN_VERIFY_DELAYS', '0');
    $fixture = new Core041RebeccaFixture();
    try {
        $panel = core050InstallFixture($pdo, $fixture->origin);
        core053InstallTelegram($pdo);
        $pdo->exec('CREATE TABLE affiliates (porsant_one_buy VARCHAR(32))');
        $pdo->exec("ALTER TABLE setting ADD subscription_link_button VARCHAR(8) DEFAULT '1'");
        $pdo->exec("ALTER TABLE marzban_panel ADD auto_file VARCHAR(16) DEFAULT 'offautofile', ADD MethodUsername VARCHAR(80) DEFAULT ''");
        $pdo->exec("UPDATE marzban_panel SET sublink='onsublink' WHERE id=1");
        $pdo->exec("UPDATE shopSetting SET value='0' WHERE Namevalue='infocard_status'");
        $GLOBALS['setting']['keyboardmain'] = '{}';
        $pdo->denyDdl = true;
        $manual = core053ManualJourney($pdo, $fixture);
        $subscription = $manual['subscription'];
        $order = core054Row($pdo, 'SELECT * FROM admin_manual_sale WHERE id=?', $subscription);
        $renewal = core054Row($pdo, 'SELECT * FROM admin_manual_sale WHERE id=?', $manual['renewal']);
        $linked = core054Row($pdo, 'SELECT * FROM admin_manual_subscription_person WHERE subscription_id=?', $subscription);
        $debtor = core054Row($pdo, 'SELECT * FROM admin_manual_order_debtor WHERE order_id=?', $subscription);
        core043Check((string) $order['amount'] === '4312' && (string) $renewal['amount'] === '5017'
            && $order['subscription_id'] === $renewal['subscription_id'] && $order['subscription_id'] === $subscription
            && (string) $manual['receipt'][0]['amount'] === '4312'
            && (string) ManualSales::history($pdo, $renewal['id'])[0]['amount'] === '5017'
            && $linked['person_id'] === $manual['owner'] && $debtor['person_id'] === $manual['debtor']
            && $linked['person_id'] !== $debtor['person_id'], 'Manual input prices, receipts and distinct people reconcile against the original rows.');

        // The customer buys another subscription on the same bound panel. The wallet and external portions are fixed fixture inputs.
        $invoiceId = 'acceptance-service';
        $alias = 'acceptance-customer';
        $providerId = 9007199254740997;
        $path = '/api/users/by-id/' . $providerId;
        $buy = 'acceptance-buy';
        $metadata = ['invoice_id' => $invoiceId, 'invoice_panel' => $panel['name_panel']];
        core054Invoice($pdo, $invoiceId, $alias, $panel['name_panel'], 2317);
        $buyCheckout = core054Checkout($pdo, $buy, 'getconfigafterpay|' . $alias, $metadata, 2000, 317);
        $routes = core044FixtureRoutes($alias, $providerId, ['expire' => null, 'data_limit' => 2 * 1073741824]);
        $fixture->set(array_replace($routes, [$path => [503, '{}']]));
        $fixture->clearCalls();
        $confirmed = Confirmation::recordPaid($pdo, $pdo, $buy);
        core043Check($confirmed['ok'] && $confirmed['transitioned'], 'The external payment is recorded through the confirmation writer.');
        $result = core054Dispatch($pdo, $buy);
        $purchaseJournal = core046PaymentState($pdo, $buy);
        $writes = core043Writes($fixture);
        core043Check($purchaseJournal['state'] === 'reconciling' && count($writes) === 1 && $writes[0][0] === 'POST',
            'The acknowledged purchase ID with an unavailable read remains recoverable. ' . json_encode($result));
        $created = json_decode($writes[0][2], true, flags: JSON_THROW_ON_ERROR);
        core043Check($created['data_limit'] === 2 * 1073741824 && $created['expire'] > time() + 9 * 365 * 86400,
            'The provider request uses the purchased quota and the existing no-expiry purchase convention.');
        $routes = core044FixtureRoutes($alias, $providerId, ['expire' => $created['expire'], 'data_limit' => 2 * 1073741824]);
        $held = core054Row($pdo, 'SELECT * FROM Payment_report WHERE id_order=?', $buy);
        core043Check($held['payment_Status'] === 'paid' && (int) $held['direct_payment_done'] === 0,
            'External confirmation and customer delivery remain separate.');
        $replay = Confirmation::recordPaid($pdo, $pdo, $buy);
        $afterReplay = core054Row($pdo, 'SELECT * FROM Payment_report WHERE id_order=?', $buy);
        core043Check($replay['ok'] && !$replay['transitioned'] && $afterReplay === $held
            && core046PaymentState($pdo, $buy) === $purchaseJournal,
            'Ordinary external payment reconfirmation preserves the customer-visible reconciliation status and original journal.');

        $fixture->set($routes);
        $fixture->clearCalls();
        $pdo->prepare('UPDATE payment_fulfillment SET lease_expires_at=1 WHERE id_order=?')->execute([$buy]);
        $start = hrtime(true);
        $lease = Recovery::recover($pdo, $buy);
        core043Check($lease['status'] === 'reconcile' && $lease['token'] !== $purchaseJournal['processing_token'],
            'Recovery claims the original recorded purchase.');
        $result = core054Dispatch($pdo, $buy, $lease['token']);
        $elapsed = (hrtime(true) - $start) / 1e6;
        core043Check($result['status'] === 'completed' && $fixture->calls() === [['GET', $path]],
            'Purchase recovery reads the original ID once and performs no additional provider write. ' . json_encode([$result, $fixture->calls()]));
        $messages = $GLOBALS['core054PaidMessages'] ?? [];
        core043Check(count($messages) === 1 && (string) $messages[0][0] === '101'
            && str_contains((string) $messages[0][2], 'subscriptionurl_' . $invoiceId)
            && core054Dispatch($pdo, $buy)['status'] === 'already_completed' && $messages === $GLOBALS['core054PaidMessages'],
            'The private customer delivery is sent once. A repeated purchase returns its recorded outcome.');
        $paidInvoice = core045Invoice($pdo, $invoiceId);
        $purchaseHistory = core054Row($pdo, 'SELECT * FROM invoice_sales_history WHERE id_invoice=?', $invoiceId);
        $id = static fn (array $invoice): string => json_decode($invoice['user_info'], true, flags: JSON_THROW_ON_ERROR)['panel_user_id'];
        core043Check($paidInvoice['Status'] === 'active' && $id($paidInvoice) === (string) $providerId
            && $purchaseHistory['price_product'] === '2317' && $purchaseHistory['id_user'] === '101',
            'The original customer subscription retains the exact provider ID and the original booked price.');

        $renew = 'acceptance-renew';
        $quote = 'acceptance-quote';
        $terms = ['id_order' => $quote, 'code_product' => 'custom_volume', 'volumebuy' => 1, 'Service_time' => 0,
            'renewal_bonus_applied' => true] + $metadata;
        $pdo->prepare("INSERT INTO service_other (id_user,username,value,type,time,price,status)
            VALUES ('101',?,?,'extend_user','fixture','1641','pending')")->execute([$alias, json_encode($terms, JSON_THROW_ON_ERROR)]);
        $quoteRowId = $pdo->lastInsertId();
        $renewCheckout = core054Checkout($pdo, $renew, 'getextenduser|' . $alias . '%' . $quote, $metadata, 1200, 441);
        $before = $routes[$path];
        $after = core044Json(200, core046Live($paidInvoice, $providerId,
            ['expire' => null, 'data_limit' => 1073741824, 'used_traffic' => 0, 'subscription_url' => '/fake/acceptance-renewed']));
        $fixture->set([$path => [$before, $before, $before, $before, $after, $after, $after], 'PUT ' . $path => $after]);
        $fixture->clearCalls();
        core043Check(Confirmation::recordPaid($pdo, $pdo, $renew)['ok'], 'Confirm the existing customer renewal payment.');
        $result = core054Dispatch($pdo, $renew);
        $mutations = core043Writes($fixture);
        core043Check($result['status'] === 'completed' && count($mutations) === 1 && $mutations[0][0] === 'PUT' && $mutations[0][1] === $path,
            'Renewal performs one mutation on the original customer subscription. ' . json_encode($result));
        core043Check(Confirmation::recordPaid($pdo, $pdo, $renew)['was_delivered']
            && core054Dispatch($pdo, $renew)['status'] === 'already_completed' && core043Writes($fixture) === $mutations,
            'Repeated confirmation and delivery preserve the original renewal.');
        $paidRenewal = core045Invoice($pdo, $invoiceId);
        $renewalOperation = ReservationStore::opFindByRef($pdo, 'payment', $renew, 'inv:' . $invoiceId);
        $renewalHistory = core054Row($pdo, 'SELECT * FROM service_other WHERE id=?', $quoteRowId);
        $historicalTerms = json_decode($renewalHistory['value'], true, flags: JSON_THROW_ON_ERROR);
        core043Check($paidRenewal['id_invoice'] === $paidInvoice['id_invoice'] && $id($paidRenewal) === (string) $providerId
            && $renewalOperation !== null && $renewalHistory['status'] === 'paid' && $renewalHistory['price'] === '1641'
            && $historicalTerms['id_order'] === $quote && $historicalTerms['payment_order_id'] === $renew
            && $historicalTerms['invoice_id'] === $invoiceId
            && core054Row($pdo, 'SELECT * FROM invoice_sales_history WHERE id_invoice=?', $invoiceId) === $purchaseHistory,
            'Renewal preserves the original quote and purchase history and uses the same local subscription and provider account.');
        $fixture->set([$path => $after]);
        $fixture->clearCalls();
        $messages = core050Telegram(TelegramDelivery::class, 'subscription', $paidRenewal);
        core043Check($fixture->calls() === [['GET', $path]]
            && str_contains(json_encode($messages, JSON_UNESCAPED_SLASHES), '/fake/acceptance-renewed'),
            'The customer can request the current link for the exact renewed provider account.');

        foreach ([[$buy, $buyCheckout, 2317, 2000, 317, 99683], [$renew, $renewCheckout, 1641, 1200, 441, 99242]]
            as [$paymentOrder, $checkoutId, $amount, $external, $wallet, $balance]) {
            $checkout = core054Row($pdo, 'SELECT * FROM checkout_order WHERE checkout_id=?', $checkoutId);
            $report = core054Row($pdo, 'SELECT * FROM Payment_report WHERE id_order=?', $paymentOrder);
            $effect = core054Row($pdo, 'SELECT * FROM wallet_ledger WHERE id_order=?', $paymentOrder);
            $journal = core046PaymentState($pdo, $paymentOrder);
            core043Check($checkout['status'] === 'completed' && $checkout['settle_order_id'] === $paymentOrder
                && (string) $checkout['final_price'] === (string) $amount && (string) $report['price'] === (string) $external
                && (int) $report['direct_payment_done'] === 1 && $journal['state'] === 'completed'
                && (string) $journal['payment_report_id'] === (string) $report['id']
                && $effect['direction'] === 'debit' && (string) $effect['amount'] === (string) $wallet
                && (string) $effect['balance_after'] === (string) $balance,
                "Independent price, payment, journal and single wallet debit agree for $paymentOrder.");
        }

        $shortfall = 'acceptance-shortfall';
        $unfunded = 'acceptance-unfunded';
        core054Invoice($pdo, $unfunded, $unfunded, $panel['name_panel'], 100700);
        $unfundedBefore = core045Invoice($pdo, $unfunded);
        $shortfallCheckout = core054Checkout($pdo, $shortfall, 'getconfigafterpay|' . $unfunded,
            ['invoice_id' => $unfunded, 'invoice_panel' => $panel['name_panel']], 701, 99999);
        $fixture->set([]);
        $fixture->clearCalls();
        core043Check(Confirmation::recordPaid($pdo, $pdo, $shortfall)['ok'], 'The external portion is confirmed for the shortfall case.');
        $result = core054Dispatch($pdo, $shortfall);
        $checkout = core054Row($pdo, 'SELECT * FROM checkout_order WHERE checkout_id=?', $shortfallCheckout);
        $credit = core054Row($pdo, 'SELECT * FROM wallet_ledger WHERE id_order=?', $shortfall);
        core043Check(($result['resolved'] ?? '') === 'wallet_credit' && $checkout['status'] === 'resolved_credit'
            && $credit['direction'] === 'credit' && (string) $credit['amount'] === '701' && (string) $credit['balance_after'] === '99943'
            && core054Dispatch($pdo, $shortfall)['status'] === 'already_completed' && $fixture->calls() === []
            && core045Invoice($pdo, $unfunded) === $unfundedBefore,
            'A known wallet shortfall records one exact credit without reserving or issuing a service.');

        core043Check((int) $pdo->query('SELECT COUNT(*) FROM wallet_ledger')->fetchColumn() === 3
            && (string) $pdo->query("SELECT Balance FROM user WHERE id='101'")->fetchColumn() === '99943'
            && core054Row($pdo, 'SELECT * FROM admin_manual_sale WHERE id=?', $subscription) === $order
            && core054Row($pdo, 'SELECT * FROM admin_manual_sale WHERE id=?', $manual['renewal']) === $renewal
            && ManualSales::subscription($pdo, $subscription)['provider_id'] === $manual['provider']
            && ManualSales::find($pdo, $manual['rejected'])['state'] === 'failed',
            'Customer payment and manual receipt histories remain independently reconciled in the same schema.');
        printf("CORE-054 integrated acceptance PHP %s / %s passed. Purchase recovery %.2f ms with one exact-ID GET.\n",
            PHP_VERSION, $pdo->getAttribute(PDO::ATTR_SERVER_VERSION), $elapsed);
    } finally {
        $fixture->stop();
    }
}
