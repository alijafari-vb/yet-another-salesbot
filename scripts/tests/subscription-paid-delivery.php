<?php

declare(strict_types=1);

namespace Faoxima\Services\Fulfillment {
    function sendmessage(...$args): array
    {
        return \captureDeliveryMessage($args);
    }
}

namespace Faoxima\Services\Delivery {
    function sendmessage(...$args): array
    {
        return \captureDeliveryMessage($args);
    }
}

namespace {
    use Faoxima\Admin\Web\Pages\DashboardQueue;
    use Faoxima\Admin\Web\Pages\PaymentRequest;
    use Faoxima\Orders\Checkout\Schema;
    use Faoxima\Payments\Fulfillment\Claims;
    use Faoxima\Payments\Fulfillment\PaymentBinding;
    use Faoxima\Payments\Fulfillment\Recovery;
    use Faoxima\Payments\Fulfillment\Store;
    use Faoxima\Payments\Settlement\Confirmation;
    use Faoxima\Services\Fulfillment\PaymentDelivery;
    use Faoxima\Services\Subscriptions\SubscriptionInvoice;
    use Faoxima\Telegram\Support\PaymentPresentation;

    require dirname(__DIR__, 2) . '/src/bootstrap.php';
    require dirname(__DIR__, 2) . '/jdf.php';
    restore_exception_handler();
    set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
        if (($severity & error_reporting()) !== 0) {
            throw new ErrorException($message, 0, $severity, $file, $line);
        }
        return false;
    }, E_WARNING | E_USER_WARNING);

    function check(bool $condition, string $description): void
    {
        if (!$condition) {
            throw new RuntimeException($description);
        }
    }

    function captureDeliveryMessage(array $args): array
    {
        $GLOBALS['deliveryMessages'][] = $args;
        return ['ok' => true, 'result' => ['message_id' => 1], '_rx_confirmed_text_chunks' => 1];
    }

    final class SubscriptionProviderFixture
    {
        public array $accounts = [];
        public array $mutations = [];

        public function DataUser(string $panel, string $username): array
        {
            check($panel === 'Fixture panel', 'Reads are confined to the fixture panel');
            return $this->accounts[$username] ?? ['status' => 'Unsuccessful', 'msg' => 'user not found'];
        }

        public function createUser(string $panel, string $code, string $username, array $params): never
        {
            check($panel === 'Fixture panel' && $params['id_invoice'] === 'fixture-subscription', 'Provision the exact order');
            $this->mutations[] = ['buy', $username];
            $this->accounts[$username] = ['username' => $username, 'panel_user_id' => '9007199254740997',
                'status' => 'active', 'expire' => $params['expire'], 'data_limit' => $params['data_limit'],
                'used_traffic' => 0, 'configs' => [], 'subscription_url' => 'https://service.invalid/fixture'];
            throw new RuntimeException('fixture: response lost after provisioning');
        }

        public function extend(string $method, mixed $volume, mixed $days, string $username, string $code,
            string $panelCode, array $target, array $options): never
        {
            check($panelCode === 'fixture' && $username === 'fixture-customer' && $options['id_user'] === '101',
                'Renew the original service for its recorded owner');
            $this->mutations[] = [$options['ref'], $username];
            $this->accounts[$username]['expire'] = $target['expire'];
            $this->accounts[$username]['data_limit'] = $target['data_limit'];
            $this->accounts[$username]['used_traffic'] = $target['target_used_traffic'];
            if ($options['ref'] === 'ambiguous') {
                $this->accounts[$username]['data_limit'] += 10 * RX_PF_GIB;
            }
            throw new RuntimeException('fixture: response lost after renewal');
        }

        public function rxRenewalLocalSuccess(array $panel, string $username, string $invoice): void
        {
            check($invoice === 'fixture-subscription' && isset($this->accounts[$username]), 'Reconcile the same subscription locally');
        }
    }

    $pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty test database.'),
        getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '',
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
    $GLOBALS['pdo'] = $pdo;
    $setting = ['keyboardmain' => '{}'];
    $ManagePanel = new SubscriptionProviderFixture();
    $deliveryMessages = [];

    $pdo->exec("CREATE TABLE Payment_report (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_order VARCHAR(191) NOT NULL UNIQUE,
        id_user VARCHAR(30), id_invoice VARCHAR(191), payment_Status VARCHAR(30), Payment_Method VARCHAR(20),
        price INT, direct_payment_done INT NOT NULL DEFAULT 0, time VARCHAR(30), dec_not_confirmed TEXT, crypto_check_count INT DEFAULT 0)");
    $pdo->exec("CREATE TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, username VARCHAR(80), id_user VARCHAR(30),
        Status VARCHAR(20), Service_location VARCHAR(100), code_product VARCHAR(40), name_product VARCHAR(80), Volume INT,
        Service_time INT, price_product INT, time_sell VARCHAR(30), discount_amount INT DEFAULT 0, discount_code VARCHAR(30),
        user_info TEXT, invalidated_at INT UNSIGNED NULL)");
    $pdo->exec("CREATE TABLE user (id VARCHAR(30) PRIMARY KEY, username VARCHAR(50), Balance BIGINT, agent VARCHAR(5), number VARCHAR(30))");
    $pdo->exec("CREATE TABLE marzban_panel (name_panel VARCHAR(100), code_panel VARCHAR(20), type VARCHAR(20),
        config VARCHAR(15), sublink VARCHAR(15), MethodUsername VARCHAR(50), Methodextend VARCHAR(100))");
    $pdo->exec("CREATE TABLE setting (Channel_Report VARCHAR(15), scorestatus VARCHAR(5))");
    $pdo->exec("CREATE TABLE topicid (idreport INT, report VARCHAR(20))");
    $pdo->exec("CREATE TABLE admin (id_admin VARCHAR(30))");
    $pdo->exec("CREATE TABLE textbot (id_text VARCHAR(100), text TEXT)");
    $pdo->exec("CREATE TABLE shopSetting (Namevalue VARCHAR(50), value VARCHAR(50))");
    $pdo->exec("CREATE TABLE affiliates (porsant_one_buy VARCHAR(30))");
    $pdo->exec("CREATE TABLE service_other (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(30),
        username VARCHAR(80), type VARCHAR(30), status VARCHAR(20), price INT, value TEXT, output TEXT, time VARCHAR(30))");
    $pdo->exec("CREATE TABLE sale_ledger (id_user VARCHAR(30), id_invoice VARCHAR(200), Service_location VARCHAR(100),
        kind VARCHAR(30), name_product VARCHAR(100), amount BIGINT, source VARCHAR(20), created_at VARCHAR(30))");
    $pdo->exec("INSERT INTO topicid VALUES (1,'buyreport'), (2,'otherservice'), (3,'otherreport'), (4,'errorreport'), (5,'porsantreport')");
    $pdo->exec("INSERT INTO setting VALUES ('','0')");
    $pdo->exec("INSERT INTO shopSetting VALUES ('infocard_status','0'),('qrcode_status','0')");
    $pdo->exec("INSERT INTO user VALUES ('101','customer',5000,'f','fixture')");
    $pdo->exec("INSERT INTO marzban_panel VALUES ('Fixture panel','fixture','rebecca','offconfig','offsublink','','اضافه شدن زمان و حجم به ماه بعد')");
    $pdo->prepare("INSERT INTO invoice VALUES ('fixture-subscription','fixture-customer','101','unpaid','Fixture panel',
        'customvolume','Fixture plan',2,14,2317,?,0,NULL,NULL,NULL)")->execute([time() - 10]);
    check(Schema::ensureSchema($pdo), 'Checkout and wallet tables are available');

    $read = static function (string $sql, array $params = []) use ($pdo): array {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    };
    $seed = static function (string $order, string $type, string $tag, array $meta, int $paid, int $wallet) use ($pdo): void {
        $now = time();
        $pdo->prepare("INSERT INTO Payment_report (id_order,id_user,id_invoice,payment_Status,Payment_Method,price,time)
            VALUES (?,'101',?,'Unpaid','rialit',?,?)")->execute([$order, $tag, $paid, $now]);
        $pdo->prepare("INSERT INTO checkout_order (checkout_id,id_user,operation,op_key,final_price,wallet_choice,wallet_amount,external_amount,
            status,payment_order_id,meta,created_at,updated_at) VALUES (?,'101',?,?,?,'use',?,?,'awaiting_payment',?,?,?,?)")
            ->execute([$order, $type, $tag, $paid + $wallet, $wallet, $paid, $order, json_encode($meta, JSON_THROW_ON_ERROR), $now, $now]);
    };
    $deliver = static function (string $order, ?string $token = null) use ($pdo, $ManagePanel): array {
        $language = ['users' => ['stateus' => ['Unlimited' => 'unlimited', 'backlist' => 'orders', 'backservice' => 'service']]];
        $templates = ['textafterpay' => 'Provisioned {username}'];
        $renewalKeyboard = $keyboard = $confirmation = $messageId = null;
        $actor = '101';
        $presentation = new PaymentPresentation($language, $renewalKeyboard, $keyboard, $confirmation, $actor, $messageId, $templates, []);
        // Each delivery stands in for a separate request closing its subscription lock.
        try {
            return PaymentDelivery::deliver($pdo, $ManagePanel, $presentation, $order, rxToken: $token);
        } finally {
            if ($order !== 'buy') {
                SubscriptionInvoice::releaseChange($pdo, 'fixture-subscription');
            }
        }
    };
    $recover = static function (string $order) use ($pdo, $deliver): array {
        $pdo->prepare('UPDATE payment_fulfillment SET lease_expires_at = 1 WHERE id_order=?')->execute([$order]);
        $claim = Recovery::recover($pdo, $order);
        check($claim['status'] === 'reconcile', 'An expired lease resumes the same operation');
        return $deliver($order, $claim['token']);
    };
    $queue = static fn (): array => $pdo->query('SELECT id_order FROM Payment_report WHERE ' . DashboardQueue::deliveryScope()
        . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    $reference = ['invoice_id' => 'fixture-subscription', 'invoice_panel' => 'Fixture panel'];
    $seed('buy', 'getconfigafterpay', 'getconfigafterpay|fixture-customer', $reference, 2000, 317);

    $buyProof = PaymentBinding::fingerprint($read("SELECT * FROM Payment_report WHERE id_order = 'buy'")[0]);
    check(Confirmation::recordPaid($pdo, $pdo, 'buy', $buyProof)['transitioned'], 'External purchase amount is acknowledged');
    $purchase = $deliver('buy');
    check($purchase['status'] === 'requires_reconciliation' && $queue() === ['buy'], 'Lost purchase response queues reconciliation');
    check(!Confirmation::recordPaid($pdo, $pdo, 'buy')['transitioned'], 'Replay cannot confirm the same purchase again');
    check($recover('buy')['status'] === 'completed' && $deliver('buy')['status'] === 'already_completed', 'Recover and replay an existing purchase');
    check(count($ManagePanel->mutations) === 1 && count($deliveryMessages) === 1 && $queue() === [],
        'Purchase creates one provider account, emits one customer message and leaves the queue');
    $invoice = $read('SELECT * FROM invoice')[0];
    $purchasePayment = $read("SELECT * FROM Payment_report WHERE id_order = 'buy'")[0];
    check($invoice['Status'] === 'active' && Claims::decode($invoice['user_info'])['panel_user_id'] === '9007199254740997'
        && PaymentRequest::purchaseLinks($pdo, [$purchasePayment]) === [(int) $purchasePayment['id'] => 'fixture-subscription'],
        'Recovery retains the exact provider ID and the order link');
    check((int) $read('SELECT price_product FROM invoice_sales_history')[0]['price_product'] === 2317, 'One purchase snapshot saves the quoted total');

    $initial = $ManagePanel->accounts['fixture-customer'];
    foreach (['renew', 'ambiguous'] as $order) {
        $quote = ['id_order' => $order . '-quote', 'code_product' => 'custom_volume', 'name_product' => 'Fixture plan',
            'volumebuy' => 1, 'Service_time' => 7, 'renewal_bonus_applied' => true] + $reference;
        $pdo->prepare("INSERT INTO service_other (id_user,username,type,status,price,value,time)
            VALUES ('101','fixture-customer','extend_user','pending',1641,?,?)")->execute([json_encode($quote, JSON_THROW_ON_ERROR), time()]);
        $seed($order, 'getextenduser', 'getextenduser|fixture-customer%' . $quote['id_order'], $reference, 1200, 441);
        if ($order === 'renew') {
            $pdo->exec("UPDATE invoice SET Status = 'end_of_time', invalidated_at = 1");
        }
        $renewalProof = PaymentBinding::fingerprint($read('SELECT * FROM Payment_report WHERE id_order = ?', [$order])[0]);
        check(Confirmation::recordPaid($pdo, $pdo, $order, $renewalProof)['transitioned'], 'External renewal amount is acknowledged');
        $renewal = $deliver($order);
        check($renewal['status'] === 'requires_reconciliation' && $queue() === [$order], 'Lost renewal response queues reconciliation');
        if ($order === 'renew') {
            $pdo->exec("CREATE TRIGGER fixture_fail_activation BEFORE UPDATE ON invoice FOR EACH ROW
                SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'fixture invoice temporarily unwritable'");
            check($recover($order)['status'] === 'requires_reconciliation', 'A failed activation stays recoverable');
            check($queue() === ['renew'] && $read("SELECT status FROM checkout_order WHERE checkout_id = 'renew'")[0]['status'] === 'awaiting_payment'
                && $read(
                    'SELECT status FROM service_other WHERE BINARY JSON_UNQUOTE(JSON_EXTRACT(value, ?)) = ?',
                    ['$.id_order', 'renew-quote']
                )[0]['status'] === 'pending', 'An activation failure rolls back checkout and renewal history together');
            $pdo->exec('DROP TRIGGER fixture_fail_activation');
        }
        $expected = $order === 'renew' ? 'completed' : 'manual_review';
        check($recover($order)['status'] === $expected, 'Only the measured target state can settle the renewal');
        check(Confirmation::recordPaid($pdo, $pdo, $order)['ok']
            && $deliver($order)['status'] === ($order === 'renew' ? 'already_completed' : 'manual_review'), 'Renewal replay has no side effects');

        if ($order === 'renew') {
            $renewed = $ManagePanel->accounts['fixture-customer'];
            check($renewed['data_limit'] - $initial['data_limit'] === RX_PF_GIB
                && $renewed['expire'] - $initial['expire'] === 7 * 86400, 'One renewal adds exactly the quoted traffic and time');
            check($read('SELECT Status, invalidated_at FROM invoice')[0] === ['Status' => 'active', 'invalidated_at' => null],
                'Settlement reactivates the original subscription and clears its invalidation marker');
            check($queue() === [], 'Verified renewal clears the delivery queue');
        }
    }
    check(array_column($ManagePanel->mutations, 0) === ['buy', 'renew', 'ambiguous'] && $queue() === ['ambiguous'],
        'Each operation applies at most once and ambiguous renewal remains in review');
    check($read('SELECT status, resolution, settle_order_id FROM checkout_order ORDER BY id') === [
        ['status' => 'completed', 'resolution' => 'service', 'settle_order_id' => 'buy'],
        ['status' => 'completed', 'resolution' => 'service', 'settle_order_id' => 'renew'],
        ['status' => 'awaiting_payment', 'resolution' => null, 'settle_order_id' => 'ambiguous'],
    ], 'Unverified renewal stays open and completed checkouts record exactly one settlement');
    check($read('SELECT id_order, amount, balance_after FROM wallet_ledger ORDER BY id') === [
        ['id_order' => 'buy', 'amount' => 317, 'balance_after' => 4683],
        ['id_order' => 'renew', 'amount' => 441, 'balance_after' => 4242],
        ['id_order' => 'ambiguous', 'amount' => 441, 'balance_after' => 3801],
    ] && (int) $read('SELECT Balance FROM user')[0]['Balance'] === 3801, 'Original wallet shares are booked exactly once');
    $paidRenewals = $read("SELECT price, value FROM service_other WHERE status = 'paid'");
    check(count($paidRenewals) === 1 && (int) $paidRenewals[0]['price'] === 1641
        && Claims::decode($paidRenewals[0]['value'])['payment_order_id'] === 'renew'
        && count($read("SELECT * FROM sale_ledger WHERE kind = 'renewal'")) === 1
        && Store::fetch($pdo, 'ambiguous')['state'] === 'manual_review', 'Only the verified renewal enters sales history');

    echo "Paid purchase and renewal recovery, provider mutation counts, order linkage, wallet and manual review passed.\n";
}
