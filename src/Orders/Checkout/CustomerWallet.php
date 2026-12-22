<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/** Customer funds held by one storefront. Never read the legacy user balance or seller credit. */
final class CustomerWallet
{
    public static function schema(): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS checkout_customer_wallet (
                tenant_id BIGINT UNSIGNED NOT NULL, customer_id VARBINARY(128) NOT NULL,
                balance_toman BIGINT NOT NULL DEFAULT 0,
                PRIMARY KEY (tenant_id,customer_id)
            ) ENGINE=InnoDB",
            "CREATE TABLE IF NOT EXISTS checkout_customer_wallet_entry (
                tenant_id BIGINT UNSIGNED NOT NULL, customer_id VARBINARY(128) NOT NULL,
                kind ENUM('topup','purchase','refund') NOT NULL,
                reference_id VARBINARY(128) NOT NULL, invoice_id BINARY(16) NULL,
                delta_toman BIGINT NOT NULL, posted_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id,kind,reference_id),
                KEY wallet_customer (tenant_id,customer_id,posted_at),
                FOREIGN KEY (tenant_id,customer_id) REFERENCES checkout_customer_wallet(tenant_id,customer_id),
                FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
            ) ENGINE=InnoDB",
        ];
    }

    public static function balance(PDO $db, int $seller, string $customer): int
    {
        $read = $db->prepare('SELECT balance_toman FROM checkout_customer_wallet WHERE tenant_id=? AND customer_id=?');
        $read->execute([$seller, $customer]);
        return (int) $read->fetchColumn();
    }

    /** Internal only. The verifier must consume its unique receipt in this same transaction. */
    public static function verifiedTopUp(PDO $db, int $seller, string $customer, string $receipt, int $amount): string
    {
        if (!$db->inTransaction() || $seller <= 0 || $customer === '' || strlen($customer) > 128 || $amount <= 0
            || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,127}\z/', $receipt)) {
            throw new InvalidArgumentException('Invalid wallet receipt');
        }
        $db->prepare('INSERT INTO checkout_customer_wallet (tenant_id,customer_id) VALUES (?,?)
            ON DUPLICATE KEY UPDATE balance_toman=balance_toman')->execute([$seller, $customer]);
        try {
            self::post($db, $seller, $customer, 'topup', $receipt, null, $amount);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) !== 1062) throw $error;
            $prior = $db->prepare("SELECT customer_id,delta_toman FROM checkout_customer_wallet_entry
                WHERE tenant_id=? AND kind='topup' AND reference_id=? FOR UPDATE");
            $prior->execute([$seller, $receipt]);
            $row = $prior->fetch(PDO::FETCH_ASSOC);
            if (!$row || $row['customer_id'] !== $customer || (int) $row['delta_toman'] !== $amount) {
                throw new InvalidArgumentException('Conflicting wallet receipt');
            }
            return 'replayed';
        }
        return 'recorded';
    }

    public static function pay(PDO $db, int $seller, string $customer, string $invoice): string
    {
        if (!preg_match('/\A[a-f0-9]{32}\z/', $invoice)) return 'not_found';
        return Store::tx($db, static function () use ($db, $seller, $customer, $invoice): string {
            // Lock in invoice -> wallet order, shared with refunds. The client never supplies the amount.
            $lock = $db->prepare('SELECT d.final_price FROM checkout_seller_invoice i
                JOIN checkout_draft d ON d.id=i.draft_id
                WHERE i.id=UNHEX(?) AND d.tenant_id=? AND d.customer_id=? FOR UPDATE');
            $lock->execute([$invoice, $seller, $customer]);
            $row = $lock->fetch(PDO::FETCH_ASSOC);
            if (!$row) return 'not_found';
            // Receipt submission locks the same invoice first. Never debit while a transfer is disputed.
            $proof = $db->prepare('SELECT state FROM checkout_card_receipt WHERE tenant_id=? AND invoice_id=UNHEX(?) FOR UPDATE');
            $proof->execute([$seller,$invoice]);
            if ($proof->fetchColumn() !== false) return 'conflict';
            $reference = 'wallet/' . $invoice;
            $amount = (int) $row['final_price'];
            $funds = $db->prepare('SELECT balance_toman FROM checkout_customer_wallet
                WHERE tenant_id=? AND customer_id=? FOR UPDATE');
            $funds->execute([$seller, $customer]);
            $balance = (int) $funds->fetchColumn();
            // The invoice lock serializes payment writers. Locking a missing payment
            // would also lock its index gap while another invoice waits on this wallet.
            $existing = $db->prepare('SELECT payment_id FROM checkout_seller_payment WHERE invoice_id=UNHEX(?)');
            $existing->execute([$invoice]);
            $payment = $existing->fetchColumn();
            if ($payment !== false) return $payment === $reference ? 'replayed' : 'conflict';
            // Only primary channels have a customer wallet. Never suppress a refund or replay.
            $policy = StorePolicy::effective($db,$seller,false);
            if (!$policy['wallet'] || !$policy['spend']) return 'conflict';
            if ($amount <= 0 || $balance < $amount) return 'insufficient';
            $result = CheckoutInvoices::recordVerifiedPayment($db, $seller, $invoice, $reference, $amount, wallet: true);
            if ($result !== 'ready_for_delivery') return $result;
            self::post($db, $seller, $customer, 'purchase', $invoice, $invoice, -$amount);
            return 'paid';
        });
    }

    /** Called only after recording the bounded refund under the original payment lock. */
    public static function returnFunds(PDO $db, int $seller, string $invoice, string $reference): void
    {
        if (!$db->inTransaction()) throw new RuntimeException('Wallet refund outside transaction');
        $read = $db->prepare("SELECT e.customer_id,r.amount_toman FROM checkout_seller_refund r
            JOIN checkout_customer_wallet_entry e ON e.tenant_id=r.tenant_id AND e.invoice_id=r.invoice_id
            AND e.kind='purchase' AND e.reference_id=?
            WHERE r.tenant_id=? AND r.invoice_id=UNHEX(?) AND r.receipt_reference=? AND r.payment_id=?");
        $read->execute([$invoice, $seller, $invoice, $reference, 'wallet/' . $invoice]);
        $row = $read->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('Wallet payment evidence missing');
        self::post($db, $seller, $row['customer_id'], 'refund', $reference, $invoice, (int) $row['amount_toman']);
    }

    private static function post(PDO $db, int $seller, string $customer, string $kind, string $reference,
        ?string $invoice, int $delta): void
    {
        $db->prepare('INSERT INTO checkout_customer_wallet_entry
            (tenant_id,customer_id,kind,reference_id,invoice_id,delta_toman,posted_at) VALUES (?,?,?,?,UNHEX(?),?,?)')
            ->execute([$seller, $customer, $kind, $reference, $invoice, $delta, time()]);
        $write = $db->prepare('UPDATE checkout_customer_wallet SET balance_toman=balance_toman+?
            WHERE tenant_id=? AND customer_id=? AND balance_toman BETWEEN ? AND ?');
        $write->execute([$delta, $seller, $customer, max(0, -$delta), PHP_INT_MAX - max(0, $delta)]);
        if ($write->rowCount() !== 1) throw new RuntimeException('Wallet balance out of bounds');
    }
}
