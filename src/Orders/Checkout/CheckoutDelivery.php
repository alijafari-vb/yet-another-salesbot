<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use Faoxima\Payments\Fulfillment\Store;
use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class CheckoutDelivery
{
    private const LEASE_SECONDS = 120;
    private const RETRY_DELAY_SECONDS = 60;

    public static function leaseDdl(): string
    {
        return 'CREATE TABLE IF NOT EXISTS checkout_seller_delivery_lease (
            invoice_id BINARY(16) PRIMARY KEY,
            token BINARY(16) NOT NULL,
            expires_at BIGINT UNSIGNED NOT NULL,
            CONSTRAINT fk_seller_delivery_lease FOREIGN KEY (invoice_id) REFERENCES checkout_seller_delivery(invoice_id)
        ) ENGINE=InnoDB';
    }

    public static function subscriptionUrl(string $endpoint, string $link): string
    {
        if (str_starts_with($link, '/') && !str_starts_with($link, '//')) {
            $link = $endpoint . $link;
        }
        $url = parse_url($link);
        $panel = parse_url($endpoint);
        if (strlen($link) > 2048 || str_contains($link, '\\') || filter_var($link, FILTER_VALIDATE_URL) === false
            || !is_array($url) || array_intersect(['user', 'pass', 'fragment'], array_keys($url)) !== []) {
            throw new RuntimeException('The provider subscription link is invalid');
        }
        $localFixture = $url['scheme'] === 'http' && $panel['scheme'] === 'http' && $url['host'] === '127.0.0.1'
            && ($url['port'] ?? 80) === ($panel['port'] ?? 80);
        if ($url['scheme'] !== 'https' && !$localFixture) {
            throw new RuntimeException('The provider subscription link is invalid');
        }
        return $link;
    }

    public static function run(PDO $pdo, int $sellerId, string $invoiceId, CheckoutDeliveryDriver $driver): string
    {
        return self::process($pdo, $sellerId, $invoiceId, $driver, 0);
    }

    public static function runBatch(PDO $pdo, int $sellerId, CheckoutDeliveryDriver $driver): array
    {
        $select = $pdo->prepare("SELECT LOWER(HEX(j.invoice_id))
            FROM checkout_draft d JOIN checkout_seller_invoice i ON i.draft_id=d.id
            JOIN checkout_seller_delivery j ON j.invoice_id=i.id
            LEFT JOIN checkout_seller_payment p ON p.invoice_id=i.id AND p.tenant_id=d.tenant_id AND p.amount_toman=d.final_price
            LEFT JOIN checkout_owner_item o ON o.item_id=i.id AND o.tenant_id=d.tenant_id AND o.draft_id=d.id
            LEFT JOIN checkout_seller_delivery_lease AS lease ON lease.invoice_id=j.invoice_id
            WHERE d.tenant_id=? AND j.state IN ('ready_for_delivery','delivering')
                AND (p.invoice_id IS NOT NULL OR o.item_id IS NOT NULL)
                AND (lease.invoice_id IS NULL OR lease.expires_at <= ?)
            ORDER BY (lease.invoice_id IS NOT NULL), lease.expires_at, COALESCE(p.received_at,i.issued_at), i.id LIMIT 5");
        $select->execute([$sellerId, time()]);
        $results = ['selected' => 0, 'delivered' => 0, 'retry' => 0, 'busy' => 0,
            'superseded' => 0, 'not_ready' => 0, 'not_found' => 0, 'review_required' => 0];
        $failure = null;
        foreach ($select->fetchAll(PDO::FETCH_COLUMN) as $invoiceId) {
            $results['selected']++;
            try {
                $result = self::process($pdo, $sellerId, $invoiceId, $driver, self::RETRY_DELAY_SECONDS);
                $results[$result]++;
            } catch (PDOException $error) {
                // A rolled-back item keeps its lease. Finish independent jobs, then alert the worker.
                if ($pdo->inTransaction()) throw $error;
                $failure ??= $error;
            }
        }
        if ($failure !== null) throw $failure;
        return $results;
    }

    private static function process(PDO $pdo, int $sellerId, string $invoiceId, CheckoutDeliveryDriver $driver, int $retryDelay): string
    {
        if ($sellerId <= 0 || !preg_match('/\A[0-9a-f]{32}\z/', $invoiceId)) {
            return 'not_found';
        }
        $claim = self::claim($pdo, $sellerId, $invoiceId);
        if ($claim['status'] !== 'claimed') {
            return $claim['status'];
        }

        $link = null;
        try {
            if ($claim['owner_id'] !== null && (!$driver instanceof CheckoutDeliveryLinkDriver
                || !OwnerOrder::active($pdo, $sellerId, (int) $claim['owner_id']))) {
                throw new RuntimeException('Owner connection unavailable');
            }
            // A lease takeover and a retry after a lost response reuse the invoice's key at the provider.
            if ($driver instanceof CheckoutDeliveryLinkDriver) {
                $link = $driver->deliverWithLink($sellerId, $claim['customer'], $claim['target'], 'checkout-' . $invoiceId);
            } else {
                $driver->deliver($sellerId, $claim['customer'], $claim['target'], 'checkout-' . $invoiceId);
            }
        } catch (CheckoutRenewalReview) {
            return self::finish($pdo, $sellerId, $invoiceId, $claim['token'], 'review_required', null, 0);
        } catch (Throwable) {
            return self::finish($pdo, $sellerId, $invoiceId, $claim['token'], 'ready_for_delivery', null, $retryDelay);
        }
        return self::finish($pdo, $sellerId, $invoiceId, $claim['token'], 'delivered', $link, 0);
    }

    private static function claim(PDO $pdo, int $sellerId, string $invoiceId): array
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($sellerId, $invoiceId): array {
            $job = self::lockJob($pdo, $sellerId, $invoiceId);
            if ($job === null) {
                return ['status' => 'not_found'];
            }
            if ($job['state'] === 'delivered') {
                return ['status' => 'delivered'];
            }
            $owner = $job['owner_id'] !== null;
            if ($owner && ($job['customer_id'] !== 'owner:' . $job['owner_id'] || $job['paid'] !== null
                || $job['wholesale_toman'] === null || $job['reserved_cost'] !== $job['wholesale_toman'])) {
                return ['status' => 'not_ready'];
            }
            if ((!$owner && $job['paid'] === null) || !in_array($job['state'], ['ready_for_delivery', 'delivering', 'review_required'], true)) {
                return ['status' => 'not_ready'];
            }
            [$operation, $target] = Checkout::keyParts($job['operation_key']);
            if (!in_array($operation, ['getconfigafterpay', 'getextenduser'], true) || $target === '') {
                return ['status' => 'not_ready'];
            }

            $now = time();
            $read = $pdo->prepare('SELECT expires_at FROM checkout_seller_delivery_lease WHERE invoice_id = UNHEX(?)');
            $read->execute([$invoiceId]);
            if ((int) $read->fetchColumn() > $now) {
                return ['status' => 'busy'];
            }
            $token = bin2hex(random_bytes(16));
            $expires = $now + self::LEASE_SECONDS;
            $pdo->prepare('INSERT INTO checkout_seller_delivery_lease (invoice_id, token, expires_at) VALUES (UNHEX(?), UNHEX(?), ?)
                ON DUPLICATE KEY UPDATE token = UNHEX(?), expires_at = ?')->execute([$invoiceId, $token, $expires, $token, $expires]);
            $pdo->prepare("UPDATE checkout_seller_delivery SET state = 'delivering' WHERE invoice_id = UNHEX(?)")->execute([$invoiceId]);
            return ['status' => 'claimed', 'token' => $token, 'owner_id' => $job['owner_id'], 'customer' => $job['customer_id'], 'target' => $target];
        });
    }

    private static function finish(PDO $pdo, int $sellerId, string $invoiceId, string $token, string $state, ?string $link, int $retryDelay): string
    {
        return Store::tx($pdo, static function (PDO $pdo) use ($sellerId, $invoiceId, $token, $state, $link, $retryDelay): string {
            $job = self::lockJob($pdo, $sellerId, $invoiceId);
            if ($job === null || $job['state'] !== 'delivering') {
                return 'superseded';
            }
            $lease = $pdo->prepare('SELECT LOWER(HEX(token)) FROM checkout_seller_delivery_lease WHERE invoice_id = UNHEX(?) FOR UPDATE');
            $lease->execute([$invoiceId]);
            if ($lease->fetchColumn() !== $token) {
                return 'superseded';
            }
            if ($retryDelay > 0) {
                $pdo->prepare('UPDATE checkout_seller_delivery_lease SET expires_at = ? WHERE invoice_id = UNHEX(?)')
                    ->execute([time() + $retryDelay, $invoiceId]);
            } else {
                $pdo->prepare('DELETE FROM checkout_seller_delivery_lease WHERE invoice_id = UNHEX(?)')->execute([$invoiceId]);
            }
            if ($link !== null) {
                $pdo->prepare('INSERT INTO checkout_seller_delivery_result (invoice_id, subscription_url) VALUES (UNHEX(?), ?)')
                    ->execute([$invoiceId, $link]);
            }
            $deliveredAt = $state === 'delivered' ? time() : null;
            if ($deliveredAt !== null && $job['wholesale_toman'] !== null) {
                SellerCredit::capture($pdo, $sellerId, $invoiceId, $deliveredAt);
            }
            if ($deliveredAt !== null && $job['owner_id'] !== null) {
                if ($link === null || $link === '') throw new RuntimeException('Missing owner delivery link');
                $price = (int) $job['final_price'];
                $cost = (int) $job['wholesale_toman'];
                $pdo->prepare('INSERT INTO checkout_owner_sale
                    (invoice_id,tenant_id,sale_toman,cost_toman,profit_toman,delivered_at)
                    VALUES (UNHEX(?),?,?,?,?,?)')->execute([$invoiceId, $sellerId, $price, $cost, $price - $cost, $deliveredAt]);
            }
            if ($deliveredAt !== null && $job['paid'] !== null) {
                SellerLoyalty::award($pdo, $sellerId, $job['customer_id'], $invoiceId, (int) $job['loyalty_points'], $deliveredAt);
            }
            $pdo->prepare('UPDATE checkout_seller_delivery SET state = ?, delivered_at = ? WHERE invoice_id = UNHEX(?)')
                ->execute([$state, $deliveredAt, $invoiceId]);
            return $state === 'ready_for_delivery' ? 'retry' : $state;
        });
    }

    private static function lockJob(PDO $pdo, int $sellerId, string $invoiceId): ?array
    {
        $statement = $pdo->prepare('SELECT j.state, d.customer_id, d.operation_key, d.final_price, o.owner_id, h.amount_toman AS reserved_cost, d.wholesale_toman, d.loyalty_points, p.invoice_id AS paid
            FROM checkout_seller_delivery AS j
            JOIN checkout_seller_invoice AS i ON i.id = j.invoice_id
            JOIN checkout_draft AS d ON d.id = i.draft_id
            LEFT JOIN checkout_seller_payment AS p ON p.invoice_id = i.id AND p.tenant_id = d.tenant_id
                AND p.amount_toman = d.final_price
            LEFT JOIN checkout_owner_item o ON o.item_id=i.id AND o.draft_id=d.id AND o.tenant_id=d.tenant_id AND (o.reserved=1
                OR EXISTS (SELECT 1 FROM checkout_seller_renewal r WHERE r.invoice_id=i.id))
            LEFT JOIN checkout_seller_credit_hold h ON h.invoice_id=o.item_id AND h.tenant_id=o.tenant_id AND h.state=\'reserved\'
            WHERE j.invoice_id = UNHEX(?) AND d.tenant_id = ? FOR UPDATE');
        $statement->execute([$invoiceId, $sellerId]);
        return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}
