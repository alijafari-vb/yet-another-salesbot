<?php

declare(strict_types=1);

use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutDrafts;
use Faoxima\Orders\Checkout\CheckoutFunnel;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\CheckoutRefunds;
use Faoxima\Orders\Checkout\SellerCampaigns;
use Faoxima\Orders\Checkout\SellerLoyalty;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$mode = $argv[1] ?? '';
$clock = (int) ($argv[2] ?? 0);
$schema = getenv('YASB_BENCH_SCHEMA') ?: '';
if (!in_array($mode, ['seed', 'replay'], true) || $clock <= 0 || !preg_match(
    '/\Ayasb_(?:clean_[0-9a-f]{8}|receipt_rehearsal_[0-9a-f]{8}_upgrade(?:_restored)?)\z/', $schema
)) {
    throw new RuntimeException('Use a disposable release database and a valid fixture clock.');
}

require dirname(__DIR__, 3) . '/src/bootstrap.php';
restore_exception_handler();
$pdo = new PDO("mysql:host=127.0.0.1;dbname=$schema;charset=utf8mb4", 'root', getenv('MYSQL_PWD'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_EMULATE_PREPARES => false,
]);

function requireGrowth(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$driver = new class implements CheckoutDeliveryDriver {
    public int $calls = 0;

    public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void
    {
        $this->calls++;
    }
};
$campaign = 'release-growth';
$payment = 'fixture-growth-payment';
$refund = 'fixture-growth-refund';
$message = 'Synthetic release rehearsal';
$start = $clock - 3600;
$end = $clock + 3600;
$customer = '420101';
$chats = [420101, 420102, 420103, 420104];
$evidence = [];

foreach (['alpha' => [931, '131', 11, 450, 4], 'beta' => [932, '132', 13, 700, 9]] as $name => $case) {
    [$seller, $bot, $points, $refunded, $reversed] = $case;
    $scope = [$seller, $bot, $campaign];
    $sent = [];
    $send = static function (int $chat) use (&$sent): bool {
        $sent[] = $chat;
        return true;
    };

    if ($mode === 'seed') {
        foreach ($chats as $chat) {
            CheckoutFunnel::observe(static fn () => $pdo, $seller, (string) $chat, 'miniapp', $chat <= 420102);
            SellerCampaigns::setPreference($pdo, $seller, $bot, $chat, true, 0);
        }
        // Give the synthetic events the same order and window on every run.
        $pdo->prepare('UPDATE checkout_funnel_entry SET entered_at=?, viewed_at=IF(viewed_at IS NULL,NULL,?) WHERE tenant_id=?')
            ->execute([$clock - 40, $clock - 35, $seller]);
        $draft = CheckoutDrafts::open($pdo, $seller, $customer, 'fixture-growth-quote', 'getconfigafterpay|fixture-growth',
            1000, $clock - 30, loyaltyPoints: $points);
        requireGrowth($draft !== null, "$name quote unavailable");
        $invoice = CheckoutInvoices::issue($pdo, $seller, $customer, (int) $draft['id'], $clock - 20)['invoice_id'] ?? null;
        requireGrowth($invoice !== null && CheckoutInvoices::acceptVerifiedPayment($pdo, $seller, $invoice, $payment, 1000)
            === 'ready_for_delivery', "$name payment was not accepted");
        $pdo->prepare('UPDATE checkout_seller_payment SET received_at=? WHERE tenant_id=? AND payment_id=?')
            ->execute([$clock - 10, $seller, $payment]);
        $before = $driver->calls;
        requireGrowth(CheckoutDelivery::run($pdo, $seller, $invoice, $driver) === 'delivered' && $driver->calls === $before + 1,
            "$name initial delivery was not performed once");
        requireGrowth(CheckoutRefunds::record($pdo, $seller, $invoice, $payment, $refund, $refunded, $clock) === 'recorded',
            "$name refund was not recorded");

        requireGrowth(SellerCampaigns::create($pdo, ...[...$scope, 4, $message, $start, $end]) === 'created',
            "$name campaign was not created");
        if ($name === 'alpha') {
            $member = $pdo->prepare("SELECT chat_id FROM checkout_campaign_member
                WHERE tenant_id=? AND bot_id=? AND campaign_ref=? AND state='pending' ORDER BY chat_id LIMIT 1");
            $member->execute($scope);
            $chat = (int) $member->fetchColumn();
            requireGrowth(in_array($chat, $chats, true), 'Expected a treatment member to revoke consent');
            SellerCampaigns::setPreference($pdo, $seller, $bot, $chat, false, 1);
        }
        SellerCampaigns::dispatch($pdo, ...[...$scope, $send]);
        requireGrowth(count($sent) === ($name === 'alpha' ? 1 : 2), "$name attempted an unexpected number of sends");
    }

    // Load the existing order before replaying. This path never recreates missing records.
    $invoice = CheckoutInvoices::recent($pdo, $seller, $customer)[0]['invoice_id'] ?? null;
    $before = $driver->calls;
    requireGrowth($invoice !== null && CheckoutInvoices::acceptVerifiedPayment($pdo, $seller, $invoice, $payment, 1000) === 'delivered'
        && CheckoutDelivery::run($pdo, $seller, $invoice, $driver) === 'delivered' && $driver->calls === $before,
        "$name payment replay did not preserve the delivered order");
    requireGrowth(CheckoutRefunds::record($pdo, $seller, $invoice, $payment, $refund, $refunded, $clock) === 'replayed',
        "$name refund replay changed the recorded refund");
    $loyalty = SellerLoyalty::summary($pdo, $seller);
    requireGrowth($loyalty === ['unit' => 'points', 'earnedPoints' => (string) $points, 'reversedPoints' => (string) $reversed,
        'balancePoints' => (string) ($points - $reversed), 'earnEvents' => 1, 'refundEvents' => 1]
        && SellerLoyalty::summary($pdo, $seller, $customer, $invoice) === $loyalty, "$name loyalty entries did not reconcile");

    $funnel = CheckoutFunnel::report($pdo, $seller, $start, $end, $end, 'miniapp');
    $cohorts = CheckoutFunnel::cohorts($pdo, $seller, $start, $end, $end, 'miniapp')['cohorts'];
    requireGrowth($funnel['cohortSize'] === 4 && $funnel['stages']['viewed'] === ['count' => 2, 'denominator' => 4, 'conversionBps' => 5000]
        && $funnel['stages']['verified']['count'] === 1
        && $funnel['events'] === ['quotes' => 1, 'invoices' => 1, 'verifiedPayments' => 1, 'deliveries' => 1],
        "$name funnel counts or denominator changed");
    requireGrowth(count($cohorts) === 1 && $cohorts[0]['customers'] === 4 && $cohorts[0]['payingCustomers'] === 1
        && $cohorts[0]['grossToman'] === '1000' && $cohorts[0]['refundsToman'] === (string) $refunded
        && $cohorts[0]['netToman'] === (string) (1000 - $refunded), "$name cohort funds did not reconcile");

    $campaignReport = SellerCampaigns::report($pdo, ...$scope);
    $groups = $campaignReport['groups'];
    $delivery = $campaignReport['delivery'];
    requireGrowth($groups['control']['assigned'] === 2 && $groups['treatment']['assigned'] === 2
        && $groups['control']['paidCustomers'] + $groups['treatment']['paidCustomers'] === 1
        && $delivery['sent'] === ($name === 'alpha' ? 1 : 2) && $delivery['opted_out'] === ($name === 'alpha' ? 1 : 0)
        && array_sum($delivery) === 2, "$name campaign state or assigned groups changed");
    $sent = [];
    SellerCampaigns::dispatch($pdo, ...[...$scope, $send]);
    requireGrowth($sent === [] && SellerCampaigns::report($pdo, ...$scope) === $campaignReport,
        "$name campaign replay sent an extra message or changed the report");

    $evidence[$name] = ['funnel' => $funnel, 'cohorts' => $cohorts, 'campaign' => $campaignReport, 'loyalty' => $loyalty];
}

echo json_encode($evidence, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
