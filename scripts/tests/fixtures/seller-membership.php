<?php

declare(strict_types=1);

use Faoxima\Api\Runtime\SellerEnrollment;
use Faoxima\Api\Runtime\StorefrontAccounts;
use Faoxima\Orders\Checkout\CheckoutDelivery;
use Faoxima\Orders\Checkout\CheckoutDeliveryDriver;
use Faoxima\Orders\Checkout\CheckoutInvoices;
use Faoxima\Orders\Checkout\SellerCredit;
use Faoxima\Orders\Checkout\SellerMembership;
use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Support\StorefrontTickets;

function exerciseSellerMembership(PDO $db): void
{
    $tenant = 9031;
    $ref = strtoupper(bin2hex(random_bytes(16)));
    $owner = bin2hex(random_bytes(16));
    foreach (StorefrontAccounts::schema() as $sql) $db->exec($sql);
    $db->exec('CREATE TABLE admin (username VARCHAR(64) PRIMARY KEY)');
    $db->exec("INSERT INTO admin VALUES ('manager'), ('other')");
    putenv('YASB_SELLER_REVIEWERS=["manager"]');
    $db->prepare("INSERT INTO storefront_account (id, login_key, password_hash) VALUES (UNHEX(?),?,'disabled')")
        ->execute([$owner, $owner]);
    Store::tx($db, static fn () => SellerEnrollment::grant($db, $ref, $owner, 21, 'free-prepaid-v1', 54000));
    SellerCredit::configure($db, $tenant, 180000, false);
    SellerMembership::bind($db, $ref, $tenant);
    SellerMembership::bind($db, $ref, $tenant);
    foreach ([21, 9032] as $wrong) {
        try {
            SellerMembership::bind($db, $ref, $wrong);
            throw new RuntimeException('Unexpected membership reassignment');
        } catch (DomainException) {
        }
    }
    $reader = creditDb();
    $read = static fn () => SellerMembership::read($reader, $ref);
    $change = static fn (int $revision, string $op, int $source = 21, string $admin = 'manager') =>
        SellerMembership::change($db, $source, $ref, $revision, $op, 'بازبینی دورهٔ آزمایشی', $admin);
    $blocked = static function (string $key) use ($db, $tenant): void {
        $draft = creditQuote($db, $tenant, $key);
        checkCredit(creditAttempt(fn () => issueCredit($db, $tenant, $draft)) === ['conflict' => 'seller_suspended'],
            "Membership did not block $key");
    };
    $initial = $read();
    checkCredit($initial['revision'] === 1 && $initial['status'] === 'active' && $initial['level'] === 'standard'
        && $initial['support'] === 'platform' && $initial['expiresAt'] === null, 'Incorrect initial membership');
    $change(1, 'plus');
    $plus = $read();
    checkCredit($plus['level'] === 'plus' && $plus['support'] === 'seller', 'Upgrade did not assign support');
    foreach ([[1, 'suspend'], [2, 'suspend', 22], [2, 'suspend', 21, 'other']] as $invalid) {
        try {
            $change(...$invalid);
            throw new RuntimeException('Stale or unauthorized change accepted');
        } catch (DomainException) {
            checkCredit($read() === $plus, 'Rejected change modified membership');
        }
    }

    $invoice = issueCredit($db, $tenant, creditQuote($db, $tenant, 'paid-before-downgrade'));
    checkCredit(is_string($invoice) && CheckoutInvoices::acceptVerifiedPayment($db, $tenant, $invoice, 'before-change', 95000)
        === 'ready_for_delivery', 'Original purchase was not paid');
    foreach (StorefrontTickets::schema() as $sql) $db->exec($sql);
    $customer = new StorefrontTickets($db, $tenant, 'fixture-customer');
    $seller = new StorefrontTickets($db, $tenant, null, null, 'seller');
    $platform = new StorefrontTickets($db, $tenant, null, null, 'platform');
    $ticket = bin2hex(random_bytes(16));
    checkCredit($customer->create($ticket, 'Paid order', $invoice, null) === 'recorded', 'Ticket creation failed');
    checkCredit($seller->reply($ticket, bin2hex(random_bytes(16)), 'Checking', null) === 'recorded', 'Seller reply failed');
    $change(2, 'standard');
    checkCredit($read()['level'] === 'standard' && $read()['support'] === 'platform', 'Downgrade lost support');
    $change(3, 'suspend');
    checkCredit($read()['status'] === 'suspended' && $read()['support'] === 'platform', 'Suspended membership lost support');
    $blocked('while-suspended');
    checkCredit($seller->reply($ticket, bin2hex(random_bytes(16)), 'Stale', null) === 'missing'
        && $seller->close($ticket) === 'missing', 'Former operator wrote during handoff');
    checkCredit($platform->reply($ticket, bin2hex(random_bytes(16)), 'Handled', null) === 'recorded'
        && count($customer->thread($ticket, '0')['messages']) === 3, 'Ticket history lost at handoff');
    assertStatement($reader, $tenant, 60000, 0, 0, 120000);

    $provider = new class implements CheckoutDeliveryDriver {
        public array $keys = [];
        public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void
        {
            $this->keys[] = [$sellerId, $customerId, $idempotencyKey];
        }
    };
    for ($i = 0; $i < 2; ++$i) {
        checkCredit(CheckoutDelivery::run($db, $tenant, $invoice, $provider) === 'delivered', 'Paid delivery blocked');
    }
    checkCredit($provider->keys === [[$tenant, 'fixture-customer', 'checkout-' . $invoice]], 'Provider effect changed');
    assertStatement($reader, $tenant, 0, 60000, 0, 120000);

    // Lifting membership suspension must not lift a separate financial hold.
    SellerCredit::configure($db, $tenant, 180000, true);
    $change(4, 'resume');
    checkCredit($read()['status'] === 'active', 'Resume failed');
    $blocked('credit-still-suspended');
    SellerCredit::configure($db, $tenant, 180000, false);
    checkCredit(is_string(issueCredit($db, $tenant, creditQuote($db, $tenant, 'after-resume'))), 'No sales after resume');
    $change(5, 'plus');
    $db->prepare('UPDATE seller_membership SET expires_at=? WHERE application_id=UNHEX(?)')->execute([time() - 60, $ref]);
    checkCredit($read()['status'] === 'expired' && $read()['support'] === 'platform', 'Expiry did not transfer support');
    $blocked('while-expired');
    assertStatement($reader, $tenant, 60000, 60000, 0, 60000);
    $now = time();
    $change(6, 'renew');
    $renewed = $read();
    checkCredit($renewed['status'] === 'active' && $renewed['support'] === 'seller'
        && $renewed['expiresAt'] >= $now + 30 * 86400 && $renewed['expiresAt'] <= time() + 30 * 86400,
        'Renewal did not cover 30 days from expiry recovery');
    $change(7, 'renew');
    checkCredit($read()['expiresAt'] === $renewed['expiresAt'] + 30 * 86400, 'Early renewal lost remaining days');
    checkCredit(is_string(issueCredit($db, $tenant, creditQuote($db, $tenant, 'after-renewal'))), 'No sales after renewal');
    assertStatement($reader, $tenant, 120000, 60000, 0, 0);
    $events = $reader->prepare('SELECT revision,operation FROM seller_membership_event WHERE application_id=UNHEX(?) ORDER BY revision');
    $events->execute([$ref]);
    $history = $events->fetchAll(PDO::FETCH_KEY_PAIR);
    checkCredit($history === [2 => 'plus', 3 => 'standard', 4 => 'suspend', 5 => 'resume', 6 => 'plus',
        7 => 'renew', 8 => 'renew'], 'Membership events missing, duplicated or out of order');
    $db->prepare('UPDATE seller_draft_member SET revoked_at=UTC_TIMESTAMP(6) WHERE application_id=UNHEX(?)')->execute([$ref]);
    $blocked('while-revoked');
    checkCredit(SellerMembership::tenant($reader, $tenant)['support'] === 'platform', 'Revoked operator retained support');
    echo "Membership passed: paid delivery once across downgrade and suspension, independent credit hold, expiry and renewal.\n";
}
