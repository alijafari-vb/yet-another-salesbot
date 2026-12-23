<?php

declare(strict_types=1);

use Faoxima\Admin\Reporting\Statistics;
use Faoxima\Api\Handlers\PendingPaymentsHandler;
use Faoxima\Cashback\RenewalReward;
use Faoxima\Orders\Checkout\Checkout;
use Faoxima\Services\Subscriptions\ServiceSearch;
use Faoxima\Services\Subscriptions\SubscriptionAccess;
use Faoxima\Services\Subscriptions\SubscriptionIdentity;
use Faoxima\Services\Subscriptions\SubscriptionInvoice;
use Faoxima\Services\Subscriptions\SubscriptionStatus;
use Faoxima\Services\Subscriptions\SubscriptionTransfer;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

$dsn = getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable MariaDB/MySQL database.');
$pdo = new PDO($dsn, getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo->exec(str_replace('CREATE TABLE', 'CREATE TEMPORARY TABLE', SubscriptionIdentity::schema()));
$pdo->exec("CREATE TEMPORARY TABLE setting (redis_enabled VARCHAR(10))");
$pdo->exec("INSERT INTO setting VALUES ('off')");
$pdo->exec("CREATE TEMPORARY TABLE Payment_report (
    id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), id_invoice VARCHAR(200), id_order VARCHAR(120),
    time VARCHAR(50), price INT, payment_Status VARCHAR(40), Payment_Method VARCHAR(50),
    source VARCHAR(50), tonpay_gateway_mode VARCHAR(50), atlaspay_gateway_mode VARCHAR(50), dec_not_confirmed TEXT,
    crypto_currency VARCHAR(50), crypto_tx_hash VARCHAR(100), tonpay_invoice_id VARCHAR(100), cubepay_payment_link TEXT,
    blupal_invoice_id VARCHAR(100), atlaspay_order_id VARCHAR(100), rialit_token VARCHAR(120), rialit_status VARCHAR(50),
    rialit_created_at INT, rialit_payer_amount INT, rialit_payer_fee INT, rialit_abandoned_at INT,
    tetraminator_pay_id VARCHAR(100), tetraminator_status VARCHAR(50), tetraminator_created_at INT,
    tetraminator_payment_url TEXT, tetraminator_abandoned_at INT, tonpay_remote_status VARCHAR(50)
) DEFAULT COLLATE=utf8mb4_unicode_ci");
if (($argv[1] ?? '') === 'pending') {
    $pdo->exec('CREATE TEMPORARY TABLE textbot (id_text VARCHAR(100), text TEXT)');
    $insert = $pdo->prepare("INSERT INTO Payment_report (id_user, id_order, time, price, payment_Status, Payment_Method, dec_not_confirmed)
        VALUES (?, ?, ?, 100000, ?, 'plisio', 'receipt-provider-reference')");
    foreach (['waiting', 'processing', 'reconciling', 'manual_review'] as $state) {
        $insert->execute(['20', 'fixture-' . $state, time() - ($state === 'waiting' ? 0 : 172800), $state]);
    }
    $insert->execute(['30', 'fixture-other-owner', time(), 'manual_review']);
    $_SERVER['REQUEST_METHOD'] = 'GET';
    (new PendingPaymentsHandler(['id' => '20'], []))->handle();
    throw new RuntimeException('Expected pending payments response');
}

$pdo->exec("CREATE TEMPORARY TABLE invoice (
    id_invoice VARCHAR(200) PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100), Status VARCHAR(40),
    name_product VARCHAR(100), time_sell VARCHAR(200), price_product VARCHAR(20), discount_amount VARCHAR(20),
    discount_code VARCHAR(20), Service_location VARCHAR(100), user_info TEXT, invalidated_at VARCHAR(20))
    DEFAULT COLLATE=utf8mb4_unicode_ci");
$pdo->exec("CREATE TEMPORARY TABLE marzban_panel (name_panel VARCHAR(100), type VARCHAR(50), shop_features TEXT)");
$pdo->exec("INSERT INTO marzban_panel VALUES ('main', 'rebecca', '{\"changeservice\":\"1\"}')");
$pdo->exec("CREATE TEMPORARY TABLE user (id VARCHAR(40) PRIMARY KEY, Balance INT, User_Status VARCHAR(30))");
$pdo->exec("INSERT INTO user VALUES ('10', 95000, 'Active'), ('20', 0, 'Active')");
$pdo->exec("CREATE TEMPORARY TABLE shopSetting (Namevalue VARCHAR(100), value TEXT)");
$pdo->exec("INSERT INTO shopSetting VALUES ('chashbackextend', '10'), ('chashbackextend_agent', '{\"n2\":15}')");
$pdo->exec("CREATE TEMPORARY TABLE queued_renewal (id_invoice VARCHAR(200), status VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE cancel_service (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40),
    username VARCHAR(100), description TEXT, status VARCHAR(25))");
$pdo->exec("CREATE TEMPORARY TABLE service_other (id INT AUTO_INCREMENT PRIMARY KEY, id_user VARCHAR(40), username VARCHAR(100),
    value VARCHAR(1000), type VARCHAR(30), time VARCHAR(40), price INT, output TEXT, status VARCHAR(30))");
$pdo->exec("CREATE TEMPORARY TABLE DiscountSell (id INT AUTO_INCREMENT PRIMARY KEY, codeDiscount VARCHAR(50), limitDiscount INT, usedDiscount INT, useuser INT)");
$pdo->exec("INSERT INTO DiscountSell (codeDiscount, limitDiscount, usedDiscount, useuser) VALUES ('one-slot', 1, 0, 1)");
$pdo->exec("CREATE TEMPORARY TABLE Giftcodeconsumed (id INT AUTO_INCREMENT PRIMARY KEY,
    id_user VARCHAR(40), code VARCHAR(70), kind VARCHAR(10), consumed_at VARCHAR(30), related_order VARCHAR(60), released INT DEFAULT 0)");

$id = 'audit-' . bin2hex(random_bytes(8));
$insert = $pdo->prepare("INSERT INTO invoice VALUES (?, '10', 'alice', 'active', 'plan', ?, 100000, 0, '', 'main', '{\"panel_user_id\":46}', NULL)");
$settledAt = 3500000000;
$insert->execute([$id, $settledAt - 30]);
Statistics::snapshotPurchase($pdo, $id, $settledAt);
Statistics::snapshotPurchase($pdo, $id, $settledAt + 30);
$sale = $pdo->prepare('SELECT time_sell FROM ' . Statistics::rx_stats_sales_source($pdo) . ' s WHERE id_invoice = ?');
$sale->execute([$id]);
check((int) $sale->fetchColumn() === $settledAt, 'Sales use original settlement time, not draft or later reconciliation');
check(RenewalReward::amount($pdo, ['id' => '10', 'agent' => 'f'], 100000, 100000) === 10000, 'Renewal payable fits wallet before channel selection');
check(RenewalReward::amount($pdo, ['id' => '10', 'agent' => 'n2'], 100000, 10000) === 10000, 'Role reward is capped at the payable amount');

$provider = new class {
    public string $status = 'active';
    public bool $apply = true;
    public int $rotations = 0;
    public bool $observed = false;
    public function rotationFingerprint(string $panel, string $name, string $id): string
    {
        return hash('sha256', $this->observed ? 'rotated' : 'original');
    }
    public int $changes = 0;
    public function DataUser(...$args): array
    {
        return ['status' => $this->status, 'username' => 'alice', 'panel_user_id' => '46'];
    }
    public function HasLiveConnectionHistory(...$args): bool { return true; }
    public function Change_status(string $username, string $panel, bool $enable): array
    {
        $this->changes++;
        if ($this->apply) {
            $this->status = $enable ? 'active' : 'disabled';
        }
        return ['status' => 'successful'];
    }
    public function Revoke_sub(string $panel, string $username): array
    {
        ++$this->rotations;
        throw new RuntimeException('Lost reply after rotation');
    }
};

$invoice = SubscriptionInvoice::find($pdo, '10', 'alice', $id);
check(SubscriptionStatus::change($pdo, $provider, $invoice, 'disabled')['code'] === 200, 'First confirmation sets exact requested status');
check(SubscriptionStatus::change($pdo, $provider, $invoice, 'disabled')['code'] === 200
    && $provider->changes === 1 && $provider->status === 'disabled', 'Retry cannot re-enable the subscription');
check(SubscriptionStatus::change($pdo, $provider, $invoice, 'disabled', asAdmin: true)['code'] === 200
    && SubscriptionStatus::change($pdo, $provider, $invoice, 'active')['code'] === 409, 'An administrator lock survives a customer action');
$provider->apply = false;
check(SubscriptionStatus::change($pdo, $provider, $invoice, 'active', asAdmin: true)['code'] === 502
    && SubscriptionInvoice::find($pdo, '10', 'alice', $id)['Status'] === 'disablebyadmin', 'An unconfirmed provider result cannot lift the lock');
$provider->apply = true;
check(SubscriptionStatus::change($pdo, $provider, $invoice, 'active', asAdmin: true)['code'] === 200, 'Administrator can explicitly lift the lock');
check(SubscriptionAccess::lookup($pdo, $id, ServiceSearch::VISIBLE_STATUS) !== null, 'Existing links resolve before transfer');
check(SubscriptionTransfer::toUser($pdo, $provider, $invoice, '10', '20') !== ''
    && SubscriptionInvoice::find($pdo, '10', 'alice', $id) !== null, 'An unconfirmed Rebecca rotation keeps the original owner');
check(SubscriptionTransfer::toUser($pdo, $provider, $invoice, '10', '20') !== ''
    && $provider->rotations === 1, 'No repeated change while provider state is uncertain');
$provider->observed = true;
check(SubscriptionTransfer::toUser($pdo, $provider, $invoice, '10', '20') === '', 'Transfer rotates access and preserves the internal order');
check($provider->rotations === 1 && SubscriptionInvoice::find($pdo, '10', 'alice', $id) === null,
    'Lost rotation reply is reconciled without a second write or access by the former owner');
$saleOwner = $pdo->prepare('SELECT id_user, price_product FROM ' . Statistics::rx_stats_sales_source($pdo) . ' s WHERE id_invoice = ?');
$saleOwner->execute([$id]);
check($saleOwner->fetch(PDO::FETCH_NUM) === ['10', '100000'], 'Original sale owner and amount remain unchanged');
$new = SubscriptionInvoice::find($pdo, '20', 'alice', $id);
check($new !== null && !empty($new['subscription_token'])
    && SubscriptionAccess::lookup($pdo, $id, ServiceSearch::VISIBLE_STATUS) === null
    && SubscriptionAccess::lookup($pdo, $new['subscription_token'], ServiceSearch::VISIBLE_STATUS)['id_invoice'] === $id,
    'After transfer only the new proxy token resolves');

$open = static function (string $name) use ($pdo, $id): string {
    $checkout = Checkout::open($pdo, [
        'id_user' => '10', 'operation' => 'getconfigafterpay', 'op_key' => 'getconfigafterpay|' . $id . '-' . $name,
        'target' => $name, 'final_price' => 100000, 'source' => 'miniapp',
        'meta' => ['confirmation_id' => $id . '-' . $name, 'discount_code' => 'one-slot'],
    ]);
    $checkoutId = (string) $checkout['checkout_id'];
    check(Checkout::confirm($pdo, $checkoutId, '10', 'none')['ok'], 'Payment choice recorded');
    return $checkoutId;
};
$first = $open('first');
$second = $open('second');
check(Checkout::validatePayment($pdo, $first, '10', 'plisio')['ok'], 'Reserve coupon before gateway initialization');
check(Checkout::validatePayment($pdo, $first, '10', 'plisio')['ok'], 'The same checkout reuses the coupon reservation');
check(Checkout::validatePayment($pdo, $second, '10', 'plisio')['code'] === 'discount_unavailable', 'A second checkout cannot claim the last coupon');
check(Checkout::cancel($pdo, $first, '10')['ok'], 'A cancelled checkout releases its unused coupon');
check(Checkout::validatePayment($pdo, $second, '10', 'plisio')['ok'], 'Another checkout can reserve the released coupon');
$pdo->prepare("UPDATE checkout_order SET expires_at = ? WHERE checkout_id = ?")->execute([time() - 1, $second]);
Checkout::expireStale($pdo, true);
check((int) $pdo->query("SELECT usedDiscount FROM DiscountSell WHERE codeDiscount = 'one-slot'")->fetchColumn() === 0,
    'An expired checkout without a started payment releases the coupon');

echo "Explicit status, administrator lock, Rebecca link rotation, settlement date and discount reservation passed.\n";
