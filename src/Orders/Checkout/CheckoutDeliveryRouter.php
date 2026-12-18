<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class CheckoutDeliveryRouter implements CheckoutDeliveryLinkDriver
{
    private array $routes = [];
    private MarzbanCheckoutDelivery $marzban;
    private RebeccaCheckoutDelivery $rebecca;

    public function __construct(PDO $pdo, string $config)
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
                $this->routes[$seller][$target] = $plan + ['driver' => $driver];
            }
        }
        $this->marzban = new MarzbanCheckoutDelivery($pdo);
        $this->rebecca = new RebeccaCheckoutDelivery($pdo, $rebeccaOwners);
    }

    public function hasSeller(int $sellerId): bool
    {
        return isset($this->routes[$sellerId]);
    }

    public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void
    {
        $this->deliverWithLink($sellerId, $customerId, $target, $idempotencyKey);
    }

    public function deliverWithLink(int $sellerId, string $customerId, string $target, string $idempotencyKey): string
    {
        $plan = $this->routes[$sellerId][$target] ?? null;
        if ($plan === null || !preg_match('/\Acheckout-([0-9a-f]{32})\z/', $idempotencyKey, $invoice)) {
            throw new RuntimeException('Delivery destination is not registered for this seller');
        }
        $driver = $plan['driver'] === 'rebecca' ? $this->rebecca : $this->marzban;
        return $driver->deliver($sellerId, $customerId, $target, $invoice[1], $plan);
    }
}
