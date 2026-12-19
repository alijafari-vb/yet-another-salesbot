<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutInvoices;

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';
restore_exception_handler();

function assertDelivery(bool $condition, string $reason): void
{
    if (!$condition) {
        throw new RuntimeException($reason);
    }
}

function fixtureDeliveryDriver(PDO $pdo, ?Closure $before = null, ?Closure $after = null): CheckoutDeliveryDriver
{
    return new class ($pdo, $before, $after) implements CheckoutDeliveryDriver {
        public function __construct(private PDO $pdo, private ?Closure $before, private ?Closure $after)
        {
        }

        public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void
        {
            if ($this->before !== null) {
                ($this->before)();
            }
            $this->pdo->prepare('INSERT INTO fixture_delivery_effect (effect_key,seller_id,customer_id,target)
                VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE requests=requests+1')
                ->execute([$idempotencyKey, $sellerId, $customerId, $target]);
            $read = $this->pdo->prepare('SELECT seller_id,customer_id,target FROM fixture_delivery_effect WHERE effect_key=?');
            $read->execute([$idempotencyKey]);
            assertDelivery(array_map('strval', $read->fetch(PDO::FETCH_NUM)) === [(string) $sellerId, $customerId, $target],
                'A retry must leave the provider payload bound to the original order');
            if ($this->after !== null) {
                ($this->after)();
            }
        }
    };
}

$pdo = new PDO(getenv('FAOXIMA_TEST_DSN') ?: throw new RuntimeException('Use a disposable test database.'),
    getenv('FAOXIMA_TEST_DB_USER') ?: 'root', getenv('FAOXIMA_TEST_DB_PASSWORD') ?: '', [PDO::ATTR_EMULATE_PREPARES => false]);
if (($argv[1] ?? '') === '--competing-worker') {
    echo CheckoutDelivery::run($pdo, 21, $argv[2], fixtureDeliveryDriver($pdo));
    exit;
}

function competingDelivery(string $invoiceId): string
{
    $worker = proc_open([PHP_BINARY, __FILE__, '--competing-worker', $invoiceId],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    assertDelivery(is_resource($worker), 'The independent worker must start');
    $result = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    assertDelivery(proc_close($worker) === 0, 'Independent worker failed: ' . $error);
    return $result;
}

function fixtureDeliveryInvoice(PDO $pdo, int $seller, string $reference, string $target): string
{
    $now = time();
    $draft = CheckoutDrafts::open($pdo, $seller, '420001', $reference, 'getconfigafterpay|' . $target, 1000, $now);
    return CheckoutInvoices::issue($pdo, $seller, '420001', (int) $draft['id'], $now)['invoice_id'];
}

$pdo->exec(CheckoutDrafts::tableDdl());
foreach (CheckoutInvoices::schema() as $statement) {
    $pdo->exec($statement);
}
$pdo->exec('CREATE TABLE fixture_delivery_effect (
    effect_key VARBINARY(128) PRIMARY KEY,
    seller_id BIGINT UNSIGNED NOT NULL,
    customer_id VARBINARY(128) NOT NULL,
    target VARBINARY(500) NOT NULL,
    requests INT UNSIGNED NOT NULL DEFAULT 1
) ENGINE=InnoDB');

$alpha = fixtureDeliveryInvoice($pdo, 21, 'same-request', 'alpha-target');
$beta = fixtureDeliveryInvoice($pdo, 22, 'same-request', 'beta-target');
$driver = fixtureDeliveryDriver($pdo);
assertDelivery(CheckoutDelivery::run($pdo, 21, $beta, $driver) === 'not_found', 'A seller cannot consume another seller’s job');
assertDelivery(CheckoutDelivery::run($pdo, 21, $alpha, $driver) === 'not_ready', 'An unpaid invoice cannot be delivered');
CheckoutInvoices::acceptVerifiedPayment($pdo, 21, $alpha, 'same-payment', 1000);
CheckoutInvoices::acceptVerifiedPayment($pdo, 22, $beta, 'same-payment', 1000);

$contended = fixtureDeliveryDriver($pdo, static function () use ($alpha): void {
    assertDelivery(competingDelivery($alpha) === 'busy', 'A live lease excludes an independent worker');
});
assertDelivery(CheckoutDelivery::run($pdo, 21, $alpha, $contended) === 'delivered', 'A paid job can be delivered');
assertDelivery(CheckoutDelivery::run($pdo, 21, $alpha, $driver) === 'delivered', 'A completed job never calls the driver again');

$beforeEffect = fixtureDeliveryDriver($pdo, static function (): void {
    throw new RuntimeException('fixture failure before the provider applies delivery');
});
assertDelivery(CheckoutDelivery::run($pdo, 22, $beta, $beforeEffect) === 'retry', 'A driver error must allow retry');
assertDelivery(CheckoutInvoices::find($pdo, 22, '420001', $beta)['state'] === 'ready_for_delivery', 'Failure releases the lease');
$lostReply = fixtureDeliveryDriver($pdo, null, static function (): void {
    throw new RuntimeException('fixture lost the provider response');
});
assertDelivery(CheckoutDelivery::run($pdo, 22, $beta, $lostReply) === 'retry', 'An unknown provider outcome remains retryable');
assertDelivery(CheckoutDelivery::run($pdo, 22, $beta, $driver) === 'delivered', 'Reusing the same key recovers a lost reply');

$interrupted = fixtureDeliveryInvoice($pdo, 21, 'expired-lease', 'expired-lease-target');
CheckoutInvoices::acceptVerifiedPayment($pdo, 21, $interrupted, 'lease-payment', 1000);
$overlapping = fixtureDeliveryDriver($pdo, null, static function () use ($pdo, $interrupted): void {
    $pdo->prepare('UPDATE checkout_seller_delivery_lease SET expires_at = 0 WHERE invoice_id = UNHEX(?)')->execute([$interrupted]);
    assertDelivery(competingDelivery($interrupted) === 'delivered', 'An expired lease can be reclaimed using the same key');
});
assertDelivery(CheckoutDelivery::run($pdo, 21, $interrupted, $overlapping) === 'superseded',
    'An old worker cannot finalize a newer claim');
assertDelivery(CheckoutInvoices::find($pdo, 21, '420001', $interrupted)['state'] === 'delivered', 'Recovery preserves delivery state');
$effects = $pdo->query('SELECT seller_id,customer_id,target,requests FROM fixture_delivery_effect ORDER BY target')->fetchAll(PDO::FETCH_NUM);
assertDelivery(array_map(static fn (array $row): array => array_map('strval', $row), $effects) === [
    ['21', '420001', 'alpha-target', '1'],
    ['22', '420001', 'beta-target', '2'],
    ['21', '420001', 'expired-lease-target', '2'],
], 'Each invoice creates one provider effect for the persisted seller, customer and target');
assertDelivery((int) $pdo->query('SELECT COUNT(*) FROM checkout_seller_delivery_lease')->fetchColumn() === 0,
    'Finished jobs release their leases');

echo "2.1 delivery: seller scope, independent workers, lease recovery and one effect per invoice passed.\n";
