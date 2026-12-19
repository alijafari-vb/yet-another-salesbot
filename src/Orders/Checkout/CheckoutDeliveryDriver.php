<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

interface CheckoutDeliveryDriver
{
    /**
     * Resolve the target in the given seller's scope. Acknowledge only a durable delivery.
     * The provider must deduplicate the same key even during concurrent calls or after a lost response.
     */
    public function deliver(int $sellerId, string $customerId, string $target, string $idempotencyKey): void;
}
