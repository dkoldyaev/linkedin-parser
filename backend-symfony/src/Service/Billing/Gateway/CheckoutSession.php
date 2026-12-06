<?php

declare(strict_types=1);

namespace App\Service\Billing\Gateway;

final class CheckoutSession
{
    public function __construct(
        public readonly string $gatewayPaymentId,
        public readonly string $url,
    ) {
    }
}
