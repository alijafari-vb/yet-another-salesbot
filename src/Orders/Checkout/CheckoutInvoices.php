<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use Faoxima\Telegram\Gateway\Notices;
use PDO;
use PDOException;
use RuntimeException;

/** Seller invoices and delivery jobs share the immutable scope and terms of their quote. */
final class CheckoutInvoices
{
    private const EXPORT_PAGE_SIZE = 100;
    private const INVOICE_COLUMNS = 'LOWER(HEX(i.id)) AS invoice_id, d.customer_id,
        i.issued_at, d.final_price, d.operation_key, d.expires_at, d.expired_at, d.delivery_terms AS delivery_terms, delivery.state,
        COALESCE((SELECT SUM(r.amount_toman) FROM checkout_seller_refund AS r
            WHERE r.invoice_id = i.id AND r.tenant_id = d.tenant_id), 0) AS refunded_toman,
        (SELECT r.state FROM checkout_card_receipt AS r WHERE r.invoice_id = i.id
            AND r.tenant_id = d.tenant_id LIMIT 1) AS receipt_state,
        (SELECT r.review_started_at FROM checkout_card_receipt AS r WHERE r.invoice_id = i.id
            AND r.tenant_id = d.tenant_id LIMIT 1) AS receipt_review_started_at,
        (SELECT h.reason FROM checkout_card_receipt AS r JOIN checkout_receipt_review AS h
            ON h.receipt_id = r.receipt_id AND h.tenant_id = r.tenant_id
            WHERE r.invoice_id = i.id AND r.tenant_id = d.tenant_id LIMIT 1) AS receipt_review_reason';
    private const INVOICE_JOINS = ' FROM checkout_seller_invoice AS i
        JOIN checkout_draft AS d ON d.id = i.draft_id
        JOIN checkout_seller_delivery AS delivery ON delivery.invoice_id = i.id';
    private const INVOICE_SCOPE = self::INVOICE_JOINS . ' WHERE d.tenant_id = ?';
    private const OWNER_FIELDS = ', LOWER(HEX(o.item_id)) AS owner_item, os.sale_toman AS owner_sale,
        os.cost_toman AS owner_cost, os.profit_toman AS owner_profit';
    private const SELLER_SCOPE = self::INVOICE_JOINS . '
        LEFT JOIN checkout_owner_item o ON o.item_id=i.id AND o.tenant_id=d.tenant_id AND o.draft_id=d.id
        LEFT JOIN checkout_owner_sale os ON os.invoice_id=o.item_id AND os.tenant_id=o.tenant_id
        WHERE d.tenant_id = ?';
    private const SELECT_TENANT_INVOICE = 'SELECT ' . self::INVOICE_COLUMNS . self::INVOICE_SCOPE;
    private const SELECT_INVOICE = self::SELECT_TENANT_INVOICE . ' AND d.customer_id = ?';

    public static function schema(): array
    {
        return [
            'CREATE TABLE IF NOT EXISTS checkout_seller_invoice (
                id BINARY(16) PRIMARY KEY,
                draft_id BIGINT UNSIGNED NOT NULL,
                issued_at BIGINT UNSIGNED NOT NULL,
                UNIQUE KEY uniq_seller_invoice_draft (draft_id),
                CONSTRAINT fk_seller_invoice_draft FOREIGN KEY (draft_id) REFERENCES checkout_draft(id)
            ) ENGINE=InnoDB',
            "CREATE TABLE IF NOT EXISTS checkout_seller_delivery (
                invoice_id BINARY(16) PRIMARY KEY,
                state VARCHAR(24) NOT NULL DEFAULT 'awaiting_payment',
                delivered_at BIGINT UNSIGNED NULL,
                CONSTRAINT fk_seller_delivery_invoice FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'CREATE TABLE IF NOT EXISTS checkout_seller_payment (
                tenant_id BIGINT UNSIGNED NOT NULL,
                payment_id VARBINARY(128) NOT NULL,
                invoice_id BINARY(16) NOT NULL,
                amount_toman BIGINT UNSIGNED NOT NULL,
                received_at BIGINT UNSIGNED NOT NULL,
                PRIMARY KEY (tenant_id, payment_id),
                UNIQUE KEY uniq_seller_payment_invoice (invoice_id),
                CONSTRAINT fk_seller_payment_invoice FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS checkout_transfer_card (
                tenant_id BIGINT UNSIGNED PRIMARY KEY, destination VARBINARY(16) NOT NULL,
                registered_by VARBINARY(64) NOT NULL, registered_at BIGINT UNSIGNED NOT NULL
            ) ENGINE=InnoDB',
            'CREATE TABLE IF NOT EXISTS checkout_transfer_holder (
                tenant_id BIGINT UNSIGNED PRIMARY KEY, holder VARCHAR(80) CHARACTER SET utf8mb4 NOT NULL,
                recorded_by VARBINARY(64) NOT NULL, recorded_at BIGINT UNSIGNED NOT NULL,
                FOREIGN KEY (tenant_id) REFERENCES checkout_transfer_card(tenant_id)
            ) ENGINE=InnoDB',
            "CREATE TABLE IF NOT EXISTS checkout_card_receipt (
                invoice_id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
                receipt_id BINARY(16) NOT NULL UNIQUE, photo MEDIUMBLOB NULL,
                photo_hash BINARY(32) NOT NULL, state ENUM('pending','approved','rejected') NOT NULL,
                submitted_at BIGINT UNSIGNED NOT NULL, reviewed_at BIGINT UNSIGNED NULL, reviewed_by VARBINARY(64) NULL,
                review_started_at BIGINT UNSIGNED NULL,
                notice_state ENUM('pending','sending','sent','review') NOT NULL DEFAULT 'pending',
                notice_token BINARY(16) NULL,
                KEY card_inbox (tenant_id,state,submitted_at),
                FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
            ) ENGINE=InnoDB",
            ...TransferDestination::schema(),
            ...SellerLocalPolicy::schema(),
            ...ResellerCardPolicy::schema(),
            'CREATE TABLE IF NOT EXISTS checkout_receipt_review (
                receipt_id BINARY(16) PRIMARY KEY, tenant_id BIGINT UNSIGNED NOT NULL,
                invoice_id BINARY(16) NOT NULL, photo_hash BINARY(32) NOT NULL,
                submitted_at BIGINT UNSIGNED NOT NULL, decision VARBINARY(16) NOT NULL,
                reviewed_by VARBINARY(64) NOT NULL, reviewed_at BIGINT UNSIGNED NOT NULL, reason VARBINARY(24) NULL,
                FOREIGN KEY (invoice_id) REFERENCES checkout_seller_invoice(id)
            ) ENGINE=InnoDB',
            CheckoutDelivery::leaseDdl(),
            CheckoutDeliveryIntent::schema(),
            ...OwnerQuote::schema(),
            OwnerOrder::schema(),
            SubscriptionTransfer::schema(),
            AgentServices::schema(),
            CheckoutSubscriptions::schema(),
            'CREATE TABLE IF NOT EXISTS checkout_seller_delivery_result (
                invoice_id BINARY(16) PRIMARY KEY,
                subscription_url VARBINARY(2048) NOT NULL,
                CONSTRAINT fk_seller_delivery_result FOREIGN KEY (invoice_id) REFERENCES checkout_seller_delivery(invoice_id)
            ) ENGINE=InnoDB',
            ...SellerCredit::schema(),
            ...BankFunding::schema(),
            SellerPeriodClose::schema(),
            CheckoutRefunds::schema(),
            ...CustomerWallet::schema(),
            SellerLoyalty::schema(),
            CheckoutFunnel::schema(),
            ...SellerCampaigns::schema(),
            CheckoutRenewals::schema(),
            Notices::schema(),
            ...\Faoxima\Telegram\Gateway\Routes::schema(),
            ...StorefrontIdentityLink::schema(),
            ...OwnerCustomers::schema(),
            ...OwnerReport::schema(),
        ];
    }

    public static function issue(PDO $pdo, int $tenantId, string $customerId, int $draftId, int $now, ?string $gatewayChannel = null, bool $bindCard = false, bool $manualCard = false, bool $web = false, bool $wallet = false): ?array
    {
        // An owner preview cannot enter the retail payment flow.
        if (str_starts_with($customerId, 'owner:')) return null;
        // Telegram I/O must never hold ledger locks. Recheck requirements after acquiring the policy lock.
        $member = $web ? null : PolicyEntry::membership($pdo,$tenantId,$bindCard || $manualCard,$customerId,$draftId);
        if ($member) $now = time();
        // MariaDB may invalidate the invoice snapshot while waiting for the seller's
        // last credit. Retry only this rolled-back, database-only operation.
        for ($attempt = 1; ; ++$attempt) {
            try {
                return self::issueOnce($pdo, $tenantId, $customerId, $draftId, $now, $gatewayChannel, $bindCard, $manualCard, $web, $member, $wallet);
            } catch (PDOException $error) {
                if (($error->errorInfo[1] ?? null) !== 1020 || $attempt >= 3 || $pdo->inTransaction()) {
                    throw $error;
                }
            }
        }
    }

    private static function issueOnce(PDO $pdo, int $tenantId, string $customerId, int $draftId, int $now, ?string $gatewayChannel, bool $bindCard, bool $manualCard, bool $web, ?string $member, bool $wallet): ?array
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($tenantId, $customerId, $draftId, $now, $gatewayChannel, $bindCard, $manualCard, $web, $member, $wallet): ?array {
            // Serialize issuance on the draft before starting the invoice read snapshot.
            $draft = CheckoutDrafts::lockActive($pdo, $tenantId, $customerId, $draftId, $now);
            $statement = $pdo->prepare(self::SELECT_INVOICE . ' AND d.id = ?');
            $scope = [$tenantId, $customerId, $draftId];
            $statement->execute($scope);
            $existing = $statement->fetch(PDO::FETCH_ASSOC);
            if ($existing !== false || $draft === null) {
                return $existing ?: null;
            }
            [$operation, $target] = Checkout::keyParts($draft['operation_key']);
            if (!in_array($operation, ['getconfigafterpay', 'getextenduser'], true)) {
                return null;
            }

            if (!$bindCard) {
                // A temporary change of channel settings must never create a new legacy invoice.
                $managed = $pdo->prepare('SELECT revision FROM checkout_card_policy WHERE tenant_id=? LIMIT 1 LOCK IN SHARE MODE');
                $managed->execute([$tenantId]);
                if ($managed->fetchColumn() !== false) throw new SellerPaymentUnavailable();
            }
            $id = bin2hex(random_bytes(16));
            $pdo->prepare('INSERT INTO checkout_seller_invoice (id, draft_id, issued_at) VALUES (UNHEX(?), ?, ?)')
                ->execute([$id, $draftId, $now]);
            $pdo->prepare('INSERT INTO checkout_seller_delivery (invoice_id) VALUES (UNHEX(?))')->execute([$id]);
            if ($operation === 'getextenduser') {
                CheckoutRenewals::attach($pdo, $tenantId, $customerId, $id, $target, $now);
            }
            $wholesale = $draft['wholesale_toman'];
            SellerCredit::reserve($pdo, $tenantId, $id, $wholesale === null ? null : (int) $wholesale, $now);

            // Match the policy writer's membership -> card -> revision lock order.
            // A refusal rolls back the provisional invoice, renewal attachment and credit hold.
            SellerLocalPolicy::permitNewInvoice($pdo, $tenantId);
            $reseller = $bindCard || $manualCard;
            $flags = StorePolicy::effective($pdo,$tenantId,$reseller);
            if (($reseller && !$flags['card']) || ($web && !$flags['web'])) {
                throw new SellerPaymentUnavailable();
            }
            if (!$web && (($flags['channel'] && (!$member || PolicyEntry::channel($pdo,true)!==$member))
                || ($flags['phone'] && !PolicyEntry::verified($pdo,$customerId)))) throw new SellerPaymentUnavailable();
            if (!$flags['online'] && $draft['forapp_account'] !== null) {
                if (!$wallet || !$flags['wallet'] || !$flags['spend']) throw new SellerPaymentUnavailable();
                $pdo->prepare('INSERT INTO checkout_wallet_only VALUES (UNHEX(?))')->execute([$id]);
            }
            if ($bindCard) TransferDestination::bind($pdo, $tenantId, $id);
            if ($gatewayChannel !== null) {
                Notices::invoice($pdo, $gatewayChannel, $tenantId, $customerId, $id, $operation === 'getextenduser', $now);
            }
            $statement->execute($scope);
            $invoice = $statement->fetch(PDO::FETCH_ASSOC);
            if ($invoice === false) {
                throw new RuntimeException('invoice_mapping_unavailable');
            }
            return $invoice;
        });
    }

    public static function find(PDO $pdo, int $tenantId, string $customerId, string $invoiceId, ?string $linked = null): ?array
    {
        $statement = $pdo->prepare(self::SELECT_TENANT_INVOICE . ' AND d.customer_id IN (?, ?) AND i.id = UNHEX(?)');
        $statement->execute([$tenantId, $customerId, $linked ?? $customerId, $invoiceId]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function findSellerSale(PDO $pdo, int $tenantId, string $invoiceId): ?array
    {
        $statement = $pdo->prepare('SELECT sale.*, p.payment_id, p.amount_toman, p.received_at,
            CAST(p.amount_toman AS DECIMAL(32,0)) - CAST(sale.final_price AS DECIMAL(32,0)) AS price_difference_toman,
            CAST(COALESCE(sale.owner_sale, p.amount_toman, 0) AS DECIMAL(32,0)) - CAST(sale.refunded_toman AS DECIMAL(32,0)) AS net_toman
            FROM (SELECT ' . self::INVOICE_COLUMNS . ', d.wholesale_toman,
                (SELECT h.amount_toman FROM checkout_seller_credit_hold h WHERE h.invoice_id=i.id AND h.tenant_id=d.tenant_id) AS hold_amount,
                (SELECT h.state FROM checkout_seller_credit_hold h WHERE h.invoice_id=i.id AND h.tenant_id=d.tenant_id) AS hold_state'
                . self::OWNER_FIELDS . self::SELLER_SCOPE . ' AND i.id = UNHEX(?)) AS sale
            LEFT JOIN checkout_seller_payment AS p ON p.tenant_id = ? AND p.invoice_id = UNHEX(?)');
        $statement->execute([$tenantId, $invoiceId, $tenantId, $invoiceId]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public static function recent(PDO $pdo, int $tenantId, string $customerId): array
    {
        $statement = $pdo->prepare(self::SELECT_INVOICE . ' ORDER BY i.issued_at DESC, i.id DESC LIMIT 6');
        $statement->execute([$tenantId, $customerId]);
        return $statement->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function exportPage(PDO $pdo, int $tenantId, string $customerId, ?string $after, ?string $linked = null): ?array
    {
        return self::exportByScope($pdo, self::SELECT_TENANT_INVOICE . ' AND d.customer_id IN (?, ?)',
            [$tenantId, $customerId, $linked ?? $customerId], $after);
    }

    public static function services(PDO $pdo, int $tenantId, string $customerId, ?string $after, ?string $linked): ?array
    {
        $scope = self::SELECT_TENANT_INVOICE . " AND d.customer_id IN (?, ?) AND delivery.state = 'delivered'
            AND d.operation_key NOT LIKE ?";
        return self::exportByScope($pdo, $scope, [$tenantId, $customerId, $linked ?? $customerId, CheckoutRenewals::KEY . '%'], $after, true);
    }

    public static function exportSellerPage(PDO $pdo, int $tenantId, ?string $after): ?array
    {
        return self::exportByScope($pdo, 'SELECT ' . self::INVOICE_COLUMNS . self::OWNER_FIELDS . self::SELLER_SCOPE, [$tenantId], $after);
    }

    private static function exportByScope(PDO $pdo, string $sql, array $params, ?string $after, bool $newestFirst = false): ?array
    {
        if ($after !== null) {
            $cursor = $pdo->prepare($sql . ' AND i.id = UNHEX(?)');
            $cursor->execute([...$params, $after]);
            $row = $cursor->fetch(PDO::FETCH_ASSOC);
            $cursor->closeCursor();
            if ($row === false) {
                return null;
            }
            $op = $newestFirst ? '<' : '>';
            $sql .= " AND (i.issued_at $op ? OR (i.issued_at = ? AND i.id $op UNHEX(?)))";
            array_push($params, $row['issued_at'], $row['issued_at'], $after);
        }
        $order = $newestFirst ? ' ORDER BY i.issued_at DESC, i.id DESC' : ' ORDER BY i.issued_at, i.id';
        $statement = $pdo->prepare($sql . $order . ' LIMIT ' . (self::EXPORT_PAGE_SIZE + 1));
        $statement->execute($params);
        $invoices = $statement->fetchAll(PDO::FETCH_ASSOC);
        $next = null;
        if (count($invoices) > self::EXPORT_PAGE_SIZE) {
            array_pop($invoices);
            $next = $invoices[self::EXPORT_PAGE_SIZE - 1]['invoice_id'];
        }
        return ['invoices' => $invoices, 'next' => $next];
    }

    public static function subscriptionUrl(PDO $pdo, int $tenantId, string $customerId, string $invoiceId): ?string
    {
        try {
            $statement = $pdo->prepare("SELECT result.subscription_url FROM checkout_seller_delivery_result AS result
                JOIN checkout_seller_delivery AS delivery ON delivery.invoice_id = result.invoice_id
                JOIN checkout_seller_invoice AS i ON i.id = delivery.invoice_id
                JOIN checkout_draft AS d ON d.id = i.draft_id
                JOIN checkout_seller_payment AS p ON p.invoice_id = i.id AND p.tenant_id = d.tenant_id
                    AND p.amount_toman = d.final_price
                WHERE d.tenant_id = ? AND d.customer_id = ? AND i.id = UNHEX(?) AND delivery.state = 'delivered'");
            $statement->execute([$tenantId, $customerId, $invoiceId]);
            $url = $statement->fetchColumn();
            return $url === false ? null : $url;
        } catch (PDOException $error) {
            if ($error->getCode() === '42S02') {
                return null; // Existing installations can still read older deliveries before the schema upgrade.
            }
            throw $error;
        }
    }

    /** The caller authenticates the seller's payment verifier before entering this transaction. */
    public static function acceptVerifiedPayment(PDO $pdo, int $tenantId, string $invoiceId, string $paymentId, int $amount): string
    {
        return Store::tx($pdo, static fn (PDO $pdo): string => self::recordVerifiedPayment($pdo, $tenantId, $invoiceId, $paymentId, $amount));
    }

    /** Lets an authenticated verifier commit its own receipt evidence with the checkout payment. */
    public static function recordVerifiedPayment(PDO $pdo, int $tenantId, string $invoiceId, string $paymentId, int $amount, bool $wallet = false): string
    {
        if (!$pdo->inTransaction()) {
            throw new \LogicException('A payment transition requires a transaction');
        }
        $lock = $pdo->prepare('SELECT d.final_price, d.expires_at, d.expired_at, delivery.state
            FROM checkout_seller_invoice AS i
            JOIN checkout_draft AS d ON d.id = i.draft_id
            JOIN checkout_seller_delivery AS delivery ON delivery.invoice_id = i.id
            WHERE i.id = UNHEX(?) AND d.tenant_id = ? FOR UPDATE');
        $lock->execute([$invoiceId, $tenantId]);
        $invoice = $lock->fetch(PDO::FETCH_ASSOC);
        if ($invoice === false) {
            return 'not_found';
        }
        if (!$wallet && StorePolicy::walletOnly($pdo,$invoiceId)) return 'conflict';
        if ((int) $invoice['final_price'] !== $amount) {
            return 'conflict';
        }

        $existing = $pdo->prepare('SELECT tenant_id, payment_id, amount_toman FROM checkout_seller_payment WHERE invoice_id = UNHEX(?)');
        $existing->execute([$invoiceId]);
        $recorded = $existing->fetch(PDO::FETCH_ASSOC);
        if ($recorded !== false) {
            return (int) $recorded['tenant_id'] === $tenantId && (int) $recorded['amount_toman'] === $amount
                && hash_equals($recorded['payment_id'], $paymentId) ? $invoice['state'] : 'conflict';
        }

        $now = time();
        if ($invoice['state'] !== 'awaiting_payment' || $invoice['expired_at'] !== null || (int) $invoice['expires_at'] <= $now) {
            return 'conflict';
        }

        try {
            $pdo->prepare('INSERT INTO checkout_seller_payment (tenant_id, payment_id, invoice_id, amount_toman, received_at)
                VALUES (?, ?, UNHEX(?), ?, ?)')->execute([$tenantId, $paymentId, $invoiceId, $amount, $now]);
        } catch (PDOException $error) {
            if ((int) ($error->errorInfo[1] ?? 0) === 1062) {
                return 'conflict';
            }
            throw $error;
        }

        $update = $pdo->prepare("UPDATE checkout_seller_delivery SET state = 'ready_for_delivery'
            WHERE invoice_id = UNHEX(?) AND state = 'awaiting_payment'");
        $update->execute([$invoiceId]);
        if ($update->rowCount() !== 1) {
            throw new RuntimeException('delivery_transition_unavailable');
        }
        return 'ready_for_delivery';
    }
}
