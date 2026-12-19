<?php

declare(strict_types=1);

namespace Faoxima\Orders\Checkout;

interface CheckoutDeliveryLinkDriver extends CheckoutDeliveryDriver
{
    public function deliverWithLink(int $sellerId, string $customerId, string $target, string $idempotencyKey): string;
}
