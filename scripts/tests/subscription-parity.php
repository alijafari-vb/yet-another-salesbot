<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Core\Support\Formatting;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Services\Subscriptions\ExtraPurchase;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionIdentity;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionRelocation;
use Faoxima\Services\Subscriptions\SubscriptionTransfer;
use Faoxima\Telegram\Support\TicketReplies;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

$pdo = new PDO((string) getenv('FAOXIMA_TEST_DSN'), (string) (getenv('FAOXIMA_TEST_USER') ?: 'root'), (string) getenv('FAOXIMA_TEST_PASSWORD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

function expect(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException($label);
    }
}

$pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', SubscriptionIdentity::schema()));
$pdo->exec("CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(10))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TEMPORARY TABLE invoice (id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    Status VARCHAR(40), name_product VARCHAR(100), time_sell VARCHAR(200), price_product VARCHAR(20),
    discount_amount VARCHAR(20), discount_code VARCHAR(20), Service_location VARCHAR(100), inboundid VARCHAR(20), user_info TEXT)
    DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, Balance INT, agent VARCHAR(5), maxbuyagent VARCHAR(20),
    User_Status VARCHAR(40), limitchangeloc INT) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("INSERT INTO user VALUES ('10', 1000, 'f', '0', 'Active', 0), ('20', 0, 'f', '0', 'Active', 0)");
$pdo->exec("CREATE TEMPORARY TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    value VARCHAR(1000), type VARCHAR(30), time VARCHAR(30), price DECIMAL(12,2), output TEXT, status VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40),
    username VARCHAR(100), description TEXT, status VARCHAR(25))");
$pdo->exec("CREATE TEMPORARY TABLE queued_renewal (id_invoice VARCHAR(200), status VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE Payment_report (id_user VARCHAR(40), payment_Status VARCHAR(30), id_invoice VARCHAR(200), id_order VARCHAR(100), id INT AUTO_INCREMENT PRIMARY KEY) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TEMPORARY TABLE wallet_ledger (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), direction VARCHAR(10),
    amount BIGINT, balance_after BIGINT, category VARCHAR(50), description TEXT, id_order VARCHAR(64), ref_table VARCHAR(50), ref_id VARCHAR(100),
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP, fulfillment_key VARCHAR(191) UNIQUE) DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TEMPORARY TABLE support_message (id INT AUTO_INCREMENT PRIMARY KEY, Tracking VARCHAR(30), iduser VARCHAR(40),
    idsupport VARCHAR(40), name_departman VARCHAR(40), status VARCHAR(30), text TEXT, result VARCHAR(20), time VARCHAR(30), reply_to_id INT)");
$pdo->exec("CREATE TEMPORARY TABLE marzban_panel (name_panel VARCHAR(100), type VARCHAR(30))");

$now = time();
$liveId = 'fx-parity-live-' . bin2hex(random_bytes(5));
$insert = $pdo->prepare("INSERT INTO invoice (id_invoice,id_user,username,Status,name_product,time_sell,price_product,Service_location)
    VALUES (?,?,?,?,'طرح نمونه',?,?,?)");
$insert->execute(['archive', '10', 'same', 'removedbyadmin', $now - 1000, 500, 'east']);
$insert->execute([$liveId, '10', 'same', 'active', $now - 300, 1000, 'east']);
$insert->execute(['other-panel', '10', 'same', 'active', $now - 300, 1000, 'west']);
$insert->execute(['unique', '20', 'unique', 'active', $now - 100, 1000, 'west']);

expect(SubscriptionInvoice::find($pdo, '10', 'same') === null, 'Ambiguous username alone cannot select an order');
$live = SubscriptionInvoice::find($pdo, '10', 'same', $liveId);
expect($live['id_invoice'] === $liveId, 'An exact order ignores archived and other panel names');
expect(SubscriptionInvoice::find($pdo, '20', 'same', $liveId) === null, 'Order ID cannot escape owner scope');
expect(SubscriptionInvoice::find($pdo, '10', 'same', 'archive') === null, 'Archived order is unavailable to actions');
expect(SubscriptionInvoice::forPayment($pdo, '10', 'same', [], $now) === null, 'Legacy payment with reused name requires review');
expect(SubscriptionInvoice::forPayment($pdo, '20', 'unique', [], $now - 200) === null, 'Legacy payment cannot target a newer subscription');
expect(SubscriptionInvoice::forPayment($pdo, '20', 'unique', [], $now)['id_invoice'] === 'unique', 'Unique legacy payment can settle');
$reference = SubscriptionInvoice::paymentReference($live);
expect(SubscriptionInvoice::forPayment($pdo, '10', 'same', $reference)['id_invoice'] === $liveId, 'Linked payment keeps the selected target');
expect(SubscriptionInvoice::forPayment($pdo, '10', 'same', ['invoice_panel'=>'old'] + $reference) === null, 'Relocation invalidates the quoted provider reference');

$recent = ServiceSearch::preservePanelUserId(['username'=>'same','user_info'=>'{"username":"same","panel_user_id":"46"}'], ['username'=>'same']);
expect(($recent['panel_user_id'] ?? '') === '46', 'An individual panel response preserves the verified numeric ID');
expect(ExtraPurchase::timeError(['maintime'=>'{"n2":5}','maxtime'=>'{"n2":8}'], 'n2', 4) !== null
    && ExtraPurchase::timeError(['maintime'=>'{"n2":5}','maxtime'=>'{"n2":8}'], 'n2', 8) === null, 'Time limits are validated at both exact boundaries');
expect(ExtraPurchase::unitPrice(['priceextratime'=>'{"f":1200}','pricecustomtime'=>'{"f":5000}'], 'f', 'time') === 1200.0,
    'Extra time uses the extra-time tariff');
expect(ExtraPurchase::finalPrice(1000.0, [], 'volume', 15) === 850, 'Wallet routing uses the price after the personal discount');
expect((int) round(Formatting::rxVolumeToBytes(0.5, 'GB')) === 536870912, 'A fractional subscription is provisioned in exact bytes');

$provider = new class () {
    public bool $creationFails = false;
    public bool $dropFails = false;
    public array $locations = ['east/same'=>true, 'west/same'=>true, 'west/unique'=>true];

    public function DataUser(string $panel, string $username): array
    {
        return isset($this->locations["$panel/$username"])
            ? ['status'=>'active','username'=>$username,'uuid'=>'fixture-' . $panel . '-' . $username,'expire'=>2000000000,'data_limit'=>1073741824,'used_traffic'=>0]
            : ['status'=>'Unsuccessful','msg'=>'User not found','http_code'=>404];
    }

    public function createUser(string $panel, string $plan, string $username, array $payload): array
    {
        if ($this->creationFails) {
            return ['status'=>'Unsuccessful'];
        }
        $this->locations["$panel/$username"] = true;
        return $this->DataUser($panel, $username);
    }

    public function RemoveUser(string $panel, string $username): array
    {
        if ($this->dropFails) {
            return ['status'=>'Unsuccessful'];
        }
        unset($this->locations["$panel/$username"]);
        return ['status'=>'successful'];
    }
};

$pdo->exec("INSERT INTO Payment_report (id_user, payment_Status, id_invoice, id_order) VALUES ('10','processing','getextravolumeuser|same%2','sample-payment')");
expect(SubscriptionTransfer::toUser($pdo, $provider, $live, '10', '20') !== '', 'A payment in progress prevents transfer');
$pdo->exec("DELETE FROM Payment_report");
expect(SubscriptionTransfer::toUser($pdo, $provider, $live, '10', '۲۰') === '', 'Transfer accepts the normalized target');
expect(SubscriptionTransfer::toUser($pdo, $provider, $live, '10', '20') !== '', 'Stale transfer cannot change ownership again');
expect(SubscriptionInvoice::forPayment($pdo, '10', 'same', $reference) === null, 'An old owner payment cannot target the transferred subscription');
expect(SubscriptionInvoice::find($pdo, '20', 'same', $liveId) !== null, 'Transferred invoice appears for the recipient');
$pdo->prepare("UPDATE invoice SET Status='removedbyadmin', time_sell = ?, price_product = '2000' WHERE id_invoice = ?")->execute([$now, $liveId]);
Statistics::snapshotPurchase($pdo, $liveId);
$sales = $pdo->prepare('SELECT id_user,time_sell,price_product FROM ' . Statistics::rx_stats_sales_source($pdo) . ' AS sales WHERE id_invoice = ?');
$sales->execute([$liveId]);
expect($sales->fetch(PDO::FETCH_ASSOC) === ['id_user'=>'10','time_sell'=>(string) ($now - 300),'price_product'=>'1000'],
    'Historical sale preserves the original owner, date and amount after transfer, renewal and removal');

$owner = ['id'=>'20','agent'=>'f','maxbuyagent'=>'0'];
$service = SubscriptionInvoice::find($pdo, '20', 'unique', 'unique');
$source = ['name_panel'=>'west','url_panel'=>'https://west.test','type'=>'rebecca'];
$destination = ['name_panel'=>'east','url_panel'=>'https://east.test','type'=>'rebecca'];
$pdo->exec("UPDATE user SET Balance=1000 WHERE id='20'");
$provider->creationFails = true;
expect(isset(SubscriptionRelocation::move($pdo, $provider, $service, $owner, $source, $destination, [], 100)['error']),
    'Failed move returns an error with no destructive provider invocation');
expect((int) $pdo->query("SELECT Balance FROM user WHERE id='20'")->fetchColumn() === 1000 && isset($provider->locations['west/unique']),
    'Verified creation failure refunds the debit and retains the original account');
$provider->creationFails = false;
$provider->dropFails = true;
expect(isset(SubscriptionRelocation::move($pdo, $provider, $service, $owner, $source, $destination, [], 100)['error']),
    'Unconfirmed removal becomes a review item');
expect(SubscriptionInvoice::find($pdo, '20', 'unique', 'unique')['Service_location'] === 'west',
    'Unconfirmed removal cannot mark the migration complete');
expect((int) $pdo->query("SELECT COUNT(*) FROM service_other WHERE type='change_location' AND status='review'")->fetchColumn() === 1,
    'Ambiguous change has one durable review item');
$moveId = (int) $pdo->query("SELECT id FROM service_other WHERE type='change_location' AND status='review'")->fetchColumn();
SubscriptionRelocation::reconcile($pdo, $provider, $moveId);
expect(isset($provider->locations['west/unique']), 'Background reconciliation never removes the source');
$provider->dropFails = false;
SubscriptionRelocation::reconcile($pdo, $provider, $moveId, resume: true);
expect(SubscriptionInvoice::find($pdo, '20', 'unique', 'unique')['Service_location'] === 'east',
    'Reconciliation completes only after the same destination remains and source is absent');
expect((int) $pdo->query("SELECT limitchangeloc FROM user WHERE id='20'")->fetchColumn() === 1,
    'Reconciliation consumes one move without a second debit');


$pdo->exec("INSERT INTO marzban_panel VALUES ('east','rebecca')");
$pdo->exec("UPDATE invoice SET user_info='{\"username\":\"unique\",\"panel_user_id\":\"51\"}' WHERE id_invoice='unique'");
$renamed = new class {
    public string $remoteId = '52';
    public function DataUser(string $panel, string $username): array
    {
        return ['status'=>'active', 'username'=>$username, 'panel_user_id'=>$this->remoteId];
    }
};
try {
    SubscriptionIdentity::reconcileName($pdo, $renamed, 'unique', '20', 'unique', 'renamed');
    throw new RuntimeException('Unexpected provider change');
} catch (RuntimeException $error) {
    expect($error->getMessage() === 'Provider identity mismatch', 'Reject a different provider account');
}
$renamed->remoteId = '51';
$key = SubscriptionIdentity::reconcileName($pdo, $renamed, 'unique', '20', 'unique', 'renamed');
expect(SubscriptionIdentity::reconcileName($pdo, $renamed, 'unique', '20', 'unique', 'renamed') === $key,
    'Lost rename acknowledgement can be replayed');
$history = $pdo->query("SELECT LOWER(HEX(service_key)), panel, account_name FROM subscription_identity_history
    WHERE invoice_id='unique' ORDER BY sequence_id")->fetchAll(PDO::FETCH_NUM);
expect(array_unique(array_column($history, 0)) === [$key] && $history[0][1] === 'west'
    && end($history) === [$key,'east','renamed'] && count($history) === 4, 'One identity survives panel move and rename');
$insert->execute(['reused', '20', 'unique', 'active', $now, 1000, 'east']);
expect(SubscriptionInvoice::forPayment($pdo, '20', 'unique', [], $now) === null
    && SubscriptionInvoice::forPayment($pdo, '20', 'unique', ['invoice_id'=>'unique']) === null,
    'Recycling the previous name cannot redirect a legacy payment');
expect(SubscriptionInvoice::forPayment($pdo, '20', 'renamed', ['invoice_id'=>'unique'])['id_invoice'] === 'unique'
    && SubscriptionInvoice::forPayment($pdo, '20', 'unique', ['invoice_id'=>'reused'])['id_invoice'] === 'reused',
    'Exact payment references resolve separately after name reuse');

$pdo->exec("INSERT INTO support_message (Tracking,iduser,idsupport,name_departman,status) VALUES ('case-1','10','99','support','close')");
expect(TicketReplies::record($pdo, 'case-1', '10', 'Late') === 'closed', 'Reply cannot reopen a closed ticket');
$pdo->exec("UPDATE support_message SET status='Unseen'");
expect(TicketReplies::record($pdo, 'case-1', '20', 'Wrong owner') === 'missing', 'Ticket owner is checked when writing');
expect(TicketReplies::record($pdo, 'case-1', '10', 'Reply', 1) === 'recorded', 'Open ticket accepts an exact reply reference');

$checkout = [
    'id_user'=>'10', 'operation'=>'getextravolumeuser', 'op_key'=>'getextravolumeuser|same%2%' . $liveId,
    'target'=>'same', 'final_price'=>1000, 'source'=>'miniapp',
    'meta'=>['confirmation_id'=>$liveId, 'invoice_id'=>$liveId],
];
$first = Checkout::open($pdo, $checkout);
expect($first !== null && Checkout::open($pdo, $checkout)['checkout_id'] === $first['checkout_id'],
    'Network retry opens the same checkout');
expect(Checkout::open($pdo, array_replace($checkout, ['op_key'=>'getextravolumeuser|same%3%' . $liveId])) === null,
    'Reusing a confirmation with a changed quantity cannot create a second checkout');
expect(Checkout::confirm($pdo, $first['checkout_id'], '10', 'none', 0, 1000)['ok'], 'The stored checkout can be confirmed');
expect(Checkout::validatePayment($pdo, $first['checkout_id'], '10', 'test')['ok'], 'The first gateway attempt can open');
$attempt = $pdo->prepare("INSERT INTO Payment_report (id_user,payment_Status,id_invoice,id_order) VALUES ('10','Unpaid',?,'first-attempt')");
$attempt->execute([$checkout['op_key']]);
expect(Checkout::attachPayment($pdo, $first['checkout_id'], 'first-attempt'), 'The payment is linked to the matching checkout');
$blocked = Checkout::validatePayment($pdo, $first['checkout_id'], '10', 'test');
expect($blocked['code'] === 'payment_registered' && $blocked['order_id'] === 'first-attempt', 'A live payment is resumed without starting a duplicate');
expect(!Checkout::attachPayment($pdo, $first['checkout_id'], 'second-attempt'), 'A live checkout cannot be attached to a different payment');
$pdo->exec("UPDATE Payment_report SET payment_Status = 'cancelled' WHERE id_order = 'first-attempt'");
expect(Checkout::validatePayment($pdo, $first['checkout_id'], '10', 'test')['ok'], 'Cancelling the old attempt permits an explicit retry');
Checkout::cancel($pdo, $first['checkout_id'], '10');
expect(Checkout::open($pdo, $checkout) === null, 'The same confirmation cannot reopen a cancelled payment');

if (($argv[1] ?? '') === 'locking') {
    $otherConnection = new PDO((string) getenv('FAOXIMA_TEST_DSN'), (string) (getenv('FAOXIMA_TEST_USER') ?: 'root'), (string) getenv('FAOXIMA_TEST_PASSWORD'));
    expect(SubscriptionInvoice::holdChange($pdo, $liveId), 'First request has the subscription lock');
    expect(!SubscriptionInvoice::holdChange($otherConnection, $liveId), 'Other request cannot mutate the same subscription concurrently');
    expect(SubscriptionInvoice::holdChange($otherConnection, 'independent-order'), 'An unrelated subscription is available');
    echo "Concurrent writers on two connections use per-subscription locks.
";
    return;
}

if (($argv[1] ?? '') === 'api-retry') {
    $pdo->exec("ALTER TABLE marzban_panel ADD shop_features TEXT, ADD priceextravolume TEXT, ADD mainvolume TEXT, ADD maxvolume TEXT");
    $panel = $pdo->prepare('INSERT INTO marzban_panel VALUES (?, ?, ?, ?, ?, ?)');
    $panel->execute(['west', 'rebecca', '{"extravolume":"1"}', '{"f":500}', '{"f":1}', '{"f":3}']);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $clientId = 'apiretry-' . bin2hex(random_bytes(8));
    $operationId = 'extra_' . substr(hash('sha256', json_encode(['20', 'unique', 'volume', $clientId], JSON_THROW_ON_ERROR)), 0, 48);
    $opened = Checkout::open($pdo, [
        'id_user' => '20', 'operation' => 'getextravolumeuser', 'op_key' => 'getextravolumeuser|unique%2%' . substr($operationId, 6),
        'target' => 'unique', 'final_price' => 1000, 'source' => 'miniapp',
        'meta' => ['confirmation_id' => $operationId, 'invoice_id' => 'unique', 'invoice_panel' => 'west', 'extra_kind' => 'volume',
            'extra_amount' => 2, 'discount_code' => ''],
    ]);
    expect($opened !== null, 'Fixture has a preexisting checkout');
    $pdo->exec("UPDATE user SET Balance = 10000 WHERE id = '20'");
    $handler = new \Faoxima\Api\Handlers\ServiceExtraHandler(['id' => '20', 'agent' => 'f', 'Balance' => 10000], [
        'order_id' => 'unique', 'username' => 'unique', 'kind' => 'volume', 'amount' => 2, 'operation_id' => $clientId,
    ]);
    $handler->mode = 'confirm';
    $handler->handle();
    throw new RuntimeException('Extra retry should return the checkout before any provider lookup or wallet charge');
}

if (($argv[1] ?? '') === 'api-renewal-retry') {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $clientId = 'renewal-' . bin2hex(random_bytes(8));
    $order = substr(hash('sha256', 'miniapp_renewal:20:unique:' . $clientId), 0, 32);
    $quote = Checkout::open($pdo, [
        'id_user' => '20', 'operation' => 'getextenduser', 'op_key' => 'getextenduser|unique%' . $order,
        'target' => 'unique', 'final_price' => 1500, 'source' => 'miniapp',
        'meta' => [
            'confirmation_id' => $order, 'id_order' => $order, 'invoice_id' => 'unique', 'invoice_panel' => 'west',
            'intent' => hash('sha256', json_encode(['plan-a', [], '', []], JSON_THROW_ON_ERROR)),
        ],
    ]);
    expect($quote !== null, 'Fixture has a stored renewal quote');
    $handler = new \Faoxima\Api\Handlers\ServiceRenewConfirmHandler(['id' => '20', 'agent' => 'f', 'Balance' => 10000], [
        'order_id' => 'unique', 'username' => 'unique', 'product_code' => 'plan-a', 'operation_id' => $clientId,
    ]);
    $handler->handle();
    throw new RuntimeException('Renewal retry should return before resolving the panel again');
}

if (($argv[1] ?? '') === 'api-purchase-retry') {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $clientId = 'purchase-' . bin2hex(random_bytes(8));
    $inputs = ['country_id' => 'west', 'service_id' => 'plan-a'];
    $quote = Checkout::open($pdo, [
        'id_user' => '20', 'operation' => 'getconfigafterpay', 'op_key' => 'getconfigafterpay|purchase-target',
        'target' => 'purchase-target', 'final_price' => 2000, 'source' => 'miniapp',
        'meta' => [
            'confirmation_id' => 'miniapp:' . $clientId, 'invoice_id' => 'purchase-draft', 'invoice_panel' => 'west',
            'intent' => hash('sha256', json_encode($inputs, JSON_THROW_ON_ERROR)),
        ],
    ]);
    expect($quote !== null, 'Fixture has a stored purchase quote');
    $handler = new \Faoxima\Api\Handlers\PurchaseHandler(['id' => '20', 'agent' => 'f', 'Balance' => 10000], $inputs + ['operation_id' => $clientId]);
    $handler->handle();
    throw new RuntimeException('Purchase retry should return before inserting another unpaid invoice');
}

echo "Subscription identity, pricing, transfer, relocation, ticket and checkout regression checks passed.\n";
