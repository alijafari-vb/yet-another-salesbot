<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class CheckoutDeliveryRouter implements CheckoutDeliveryLinkDriver
{
    private array $routes;
    private MarzbanCheckoutDelivery $marzban;
    private RebeccaCheckoutDelivery $rebecca;

    public function __construct(private PDO $pdo, string $config)
    {
        [$this->routes, $rebeccaOwners] = self::parse($config);
        $this->marzban = new MarzbanCheckoutDelivery($pdo);
        $this->rebecca = new RebeccaCheckoutDelivery($pdo, $rebeccaOwners);
    }

    public static function plan(string $config, int $seller, string $target): ?array
    {
        [$routes] = self::parse($config);
        return $routes[$seller][$target] ?? null;
    }

    private static function parse(string $config): array
    {
        $routes = json_decode($config, true, 6, JSON_THROW_ON_ERROR);
        if (!is_array($routes) || $routes === []) {
            throw new InvalidArgumentException('Checkout delivery routes are unavailable');
        }
        $panelOwners = [];
        $rebeccaOwners = [];
        foreach ($routes as $seller => $targets) {
            if (!is_int($seller) || $seller <= 0 || !is_array($targets) || $targets === []) {
                throw new InvalidArgumentException('Invalid delivery seller');
            }
            foreach ($targets as $target => $plan) {
                if (!is_string($target) || $target === '' || !is_array($plan)) {
                    throw new InvalidArgumentException('Invalid delivery target');
                }
                $code = $plan['panelCode'] ?? null;
                $bytes = $plan['dataLimitBytes'] ?? null;
                $days = $plan['durationDays'] ?? null;
                $driver = array_key_exists('driver', $plan) ? $plan['driver'] : 'marzban';
                if (!is_string($code) || !preg_match('/\A[A-Za-z0-9._-]{1,64}\z/', $code)
                    || !is_int($bytes) || $bytes <= 0 || !is_int($days) || $days < 1 || $days > 3650
                    || !in_array($driver, ['marzban', 'rebecca'], true)
                    || ($panelOwners[$code] ?? [$seller, $driver]) !== [$seller, $driver]) {
                    throw new InvalidArgumentException('Invalid or shared delivery route');
                }
                if ($driver === 'rebecca') {
                    $adminId = $plan['rebeccaAdminId'] ?? null;
                    $serviceId = $plan['serviceId'] ?? null;
                    if (count($plan) !== 6 || !is_int($adminId) || $adminId <= 0 || !is_int($serviceId) || $serviceId <= 0
                        || ($rebeccaOwners[$code] ?? [$seller, $adminId]) !== [$seller, $adminId]) {
                        throw new InvalidArgumentException('Invalid Rebecca delivery principal or service');
                    }
                    $rebeccaOwners[$code] = [$seller, $adminId];
                } elseif (count($plan) !== (array_key_exists('driver', $plan) ? 4 : 3)) {
                    throw new InvalidArgumentException('Invalid Marzban delivery route');
                }
                $panelOwners[$code] = [$seller, $driver];
                $routes[$seller][$target] = $plan + ['driver' => $driver];
            }
        }
        return [$routes, $rebeccaOwners];
    }

    /** Check the quoted destination without provisioning or extending an account. */
    public function ready(array $draft): bool
    {
        $seller = (int) $draft['tenant_id'];
        $customer = $draft['customer_id'];
        $sold = json_decode($draft['delivery_terms'], true, 6, JSON_THROW_ON_ERROR);
        [$operation, $target] = Checkout::keyParts($draft['operation_key']);
        if ($operation === 'getextenduser') {
            $source = CheckoutRenewals::source($this->pdo, $seller, $customer, $target);
            if (!$source || ($sold['driver'] ?? null) !== 'rebecca') return false;
            $source['source_id'] = $target;
            $target = substr($source['operation_key'], strlen(CheckoutChannels::PURCHASE_KEY));
        } elseif ($operation !== 'getconfigafterpay') {
            return false;
        }
        $plan = $this->routes[$seller][$target] ?? null;
        if (!$plan || !is_array($sold)) return false;
        foreach (['driver', 'panelCode', 'rebeccaAdminId', 'serviceId'] as $binding) {
            if (($sold[$binding] ?? null) !== ($plan[$binding] ?? null)) return false;
        }
        if ($sold['driver'] === 'rebecca') {
            $this->rebecca->checkConnection($seller, $customer, $sold, $source ?? null);
        } else {
            $this->marzban->checkConnection($plan['panelCode']);
        }
        return true;
    }

    public function hasSeller(int $sellerId): bool
    {
        return isset($this->routes[$sellerId]);
    }

    public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void
    {
        $this->deliverWithLink($sellerId, $customerId, $target, $idempotencyKey);
    }

    public function transfer(int $seller, string $customer, string $id, string $old, ?callable $claim): string
    {
        $source = CheckoutRenewals::source($this->pdo, $seller, $customer, $id);
        if (empty($source['panel_name'])) throw new RuntimeException('Missing owner subscription');
        $plan = json_decode($source['delivery_terms'], true, 6, JSON_THROW_ON_ERROR);
        $target = substr($source['operation_key'], strlen(CheckoutChannels::PURCHASE_KEY));
        $route = $this->routes[$seller][$target] ?? [];
        if (($plan['driver'] ?? null) !== 'rebecca' || ($route['driver'] ?? null) !== 'rebecca'
            || $route['panelCode'] !== $plan['panelCode'] || $route['rebeccaAdminId'] !== $plan['rebeccaAdminId']) {
            throw new RuntimeException('Seller connection changed');
        }
        return $this->rebecca->transfer($seller, $customer, $id, $source, $plan, $old, $claim);
    }

    public function refresh(int $seller, string $customer, string $invoice): bool
    {
        $source = CheckoutRenewals::source($this->pdo, $seller, $customer, $invoice);
        if ($source === null) {
            return false;
        }
        $target = substr($source['operation_key'], strlen(CheckoutChannels::PURCHASE_KEY));
        $route = $this->routes[$seller][$target] ?? [];
        $sold = json_decode($source['delivery_terms'] ?? 'null', true, 6, JSON_THROW_ON_ERROR);
        if (($sold['driver'] ?? null) !== 'rebecca' || ($route['driver'] ?? null) !== 'rebecca'
            || $route['panelCode'] !== $sold['panelCode'] || $route['rebeccaAdminId'] !== $sold['rebeccaAdminId']) {
            return false;
        }
        $this->rebecca->refresh($seller, $customer, $invoice, $source, $sold);
        return true;
    }

    public function deliverWithLink(int $sellerId, string $customerId, string $target, string $idempotencyKey): string
    {
        if (!preg_match('/\Acheckout-([0-9a-f]{32})\z/', $idempotencyKey, $invoice)) {
            throw new RuntimeException('Delivery destination is not registered for this seller');
        }
        $read = $this->pdo->prepare('SELECT d.delivery_terms, d.operation_key, intent.invoice_id AS bound, o.panel_name
            FROM checkout_seller_invoice AS i JOIN checkout_draft AS d ON d.id = i.draft_id
            LEFT JOIN checkout_owner_item o ON o.item_id=i.id AND o.draft_id=d.id AND o.tenant_id=d.tenant_id
            LEFT JOIN checkout_seller_delivery_intent AS intent ON intent.invoice_id = i.id
            WHERE i.id = UNHEX(?) AND d.tenant_id = ? AND d.customer_id = ?');
        $read->execute([$invoice[1], $sellerId, $customerId]);
        $purchase = $read->fetch(PDO::FETCH_ASSOC);
        if (($purchase['operation_key'] ?? '') === CheckoutRenewals::KEY . $target) {
            $source = CheckoutRenewals::source($this->pdo, $sellerId, $customerId, $target);
            if ($source === null || $purchase['panel_name'] !== $source['panel_name']) {
                throw new CheckoutRenewalReview('The owned subscription could not be verified');
            }
            $originalTarget = substr($source['operation_key'], strlen(CheckoutChannels::PURCHASE_KEY));
            $planned = $this->routes[$sellerId][$originalTarget] ?? [];
            $sold = json_decode($purchase['delivery_terms'] ?? 'null', true, 6, JSON_THROW_ON_ERROR);
            if (!is_array($sold) || ($sold['driver'] ?? null) !== 'rebecca' || ($planned['driver'] ?? null) !== 'rebecca'
                || $planned['panelCode'] !== $sold['panelCode'] || $planned['rebeccaAdminId'] !== $sold['rebeccaAdminId']) {
                throw new CheckoutRenewalReview('The purchased seller connection is unavailable');
            }
            return $this->rebecca->renew($sellerId, $customerId, $invoice[1], $target, $source, $sold);
        }
        $plan = $this->routes[$sellerId][$target] ?? null;
        if ($plan === null || ($purchase['operation_key'] ?? '') !== CheckoutChannels::PURCHASE_KEY . $target
            || ($purchase['delivery_terms'] === null && $purchase['bound'] === null)) {
            throw new RuntimeException('The purchased delivery terms require review');
        }
        if ($purchase['delivery_terms'] !== null) {
            $sold = json_decode($purchase['delivery_terms'], true, 6, JSON_THROW_ON_ERROR);
            foreach (['driver', 'panelCode', 'rebeccaAdminId'] as $binding) {
                if (($sold[$binding] ?? null) !== ($plan[$binding] ?? null)) {
                    throw new RuntimeException('The purchased seller connection is unavailable');
                }
            }
            $plan = $sold;
        }
        $driver = $plan['driver'] === 'rebecca' ? $this->rebecca : $this->marzban;
        return $driver->deliver($sellerId, $customerId, $target, $invoice[1], $plan, $purchase['panel_name']);
    }
}
