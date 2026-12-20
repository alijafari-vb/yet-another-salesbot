<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\{CheckoutDelivery, CheckoutDeliveryDriver, CheckoutDrafts, CheckoutInvoices, CheckoutRefunds, CustomerWallet, SellerCredit};
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Runtime\CheckoutConversation;

require dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function walletCheck(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Wallet check failed at ' . debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1)[0]['line']);
}
$db = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use an empty test database'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
if (($argv[1] ?? '') === '--pay') {
    echo CustomerWallet::pay($db, 21, '42', $argv[2]);
    exit;
}
$db->exec(CheckoutDrafts::tableDdl());
foreach (CheckoutInvoices::schema() as $sql) $db->exec($sql);
foreach ([21, 22] as $shop) SellerCredit::configure($db, $shop, 1000000, false);
$topup = static fn (int $seller, string $customer, string $reference, int $amount) =>
    Store::tx($db, static fn () => CustomerWallet::verifiedTopUp($db, $seller, $customer, $reference, $amount));
$issue = static function (int $seller = 21) use ($db): string {
    $draft = CheckoutDrafts::open($db, $seller, '42', bin2hex(random_bytes(12)), 'getconfigafterpay|trial', 90000,
        time(), null, null, 60000);
    return CheckoutInvoices::issue($db, $seller, '42', (int) $draft['id'], time())['invoice_id'];
};
$balance = static fn () => CustomerWallet::balance($db, 21, '42');
walletCheck($topup(21, '42', 'bank:1', 100000) === 'recorded');
walletCheck($topup(21, '42', 'bank:1', 100000) === 'replayed');
walletCheck($topup(22, '42', 'bank:1', 2000) === 'recorded');
foreach ([['43', 100000], ['42', 99000]] as [$owner, $amount]) {
    try {
        $topup(21, $owner, 'bank:1', $amount);
        throw new RuntimeException('Receipt conflict accepted');
    } catch (InvalidArgumentException) {
    }
}
walletCheck($balance() === 100000 && CustomerWallet::balance($db, 21, '43') === 0);
walletCheck((int) $db->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn() === 0);
$invoice = $issue();
walletCheck(CustomerWallet::pay($db, 22, '42', $invoice) === 'not_found');
walletCheck(CustomerWallet::pay($db, 21, '43', $invoice) === 'not_found');
walletCheck(CustomerWallet::pay($db, 22, '42', $issue(22)) === 'insufficient');
$channel = ['sellerId' => 21, 'customerWallet' => true, 'botToken' => '101:' . bin2hex(random_bytes(32))];
$chat = static fn (string $callback) => CheckoutConversation::respond($db, $channel, '42', CheckoutConversation::action($callback), 1);
walletCheck(str_contains($chat('ys:w:0')[0], '100,000'));
[$preview, $buttons] = $chat('ys:x:' . $invoice);
walletCheck(str_contains($preview, '90,000') && $balance() === 100000);
$confirm = $buttons[0][0]['callback_data'];
walletCheck(strlen($confirm) <= 64);
walletCheck(CheckoutConversation::action("ys:y:$invoice") === null);
$chat("ys:y:$invoice:" . str_repeat("A", 26));
walletCheck($balance() === 100000);
$db->exec("CREATE TRIGGER wallet_fail BEFORE INSERT ON checkout_customer_wallet_entry FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
try {
    $chat($confirm);
    throw new RuntimeException('Missing rollback');
} catch (PDOException $error) {
    walletCheck($error->getCode() === '45000');
}
$db->exec('DROP TRIGGER wallet_fail');
walletCheck($balance() === 100000 && CheckoutInvoices::find($db, 21, '42', $invoice)['state'] === 'awaiting_payment');
$chat($confirm);
$chat($confirm);
walletCheck($balance() === 10000 && CustomerWallet::pay($db, 21, '42', $invoice) === 'replayed');
walletCheck(CheckoutInvoices::acceptVerifiedPayment($db, 21, $invoice, 'another', 90000) === 'conflict');
$driver = new class implements CheckoutDeliveryDriver {
    public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void {}
};
walletCheck(CheckoutDelivery::run($db, 21, $invoice, $driver) === 'delivered');
$refund = static fn (string $ref, int $amount) => CheckoutRefunds::record($db, 21, $invoice, 'wallet/' . $invoice, $ref, $amount, time());
walletCheck($refund('r1', 30000) === 'recorded' && $refund('r1', 30000) === 'replayed' && $balance() === 40000);
walletCheck($refund('r2', 60001) === 'exceeds_payment' && $refund('r2', 60000) === 'recorded');
walletCheck($balance() === 100000 && CustomerWallet::balance($db, 22, '42') === 2000);
walletCheck((int) $db->query('SELECT SUM(delta_toman) FROM checkout_customer_wallet_entry WHERE tenant_id=21')->fetchColumn() === $balance());
echo "Scoped wallet receipt, preview, rollback, payment, delivery and refunds passed.\n";

// Both processes wait on the same wallet while holding distinct invoices.
$invoices = [$issue(), $issue()];
$db->beginTransaction();
$db->query("SELECT balance_toman FROM checkout_customer_wallet WHERE tenant_id=21 AND customer_id='42' FOR UPDATE")->fetchColumn();
$workers = [];
foreach ($invoices as $id) {
    $process = proc_open([PHP_BINARY, __FILE__, '--pay', $id], [1 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot start payment test');
    $workers[] = [$process, $pipes[1]];
}
usleep(250000);
$db->commit();
$results = [];
foreach ($workers as [$process, $pipe]) {
    $results[] = stream_get_contents($pipe);
    fclose($pipe);
    walletCheck(proc_close($process) === 0);
}
sort($results);
walletCheck($results === ['insufficient', 'paid'] && $balance() === 10000);
walletCheck((int) $db->query('SELECT COUNT(*) FROM checkout_seller_payment')->fetchColumn() === 2);
echo "Two purchases competing for one wallet allowed one debit.\n";
