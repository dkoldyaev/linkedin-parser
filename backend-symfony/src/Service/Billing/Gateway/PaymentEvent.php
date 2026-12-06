<?php

declare(strict_types=1);

namespace App\Service\Billing\Gateway;

use App\Entity\BillingPayment;

/** A final outcome reported by a gateway for one checkout. */
final class PaymentEvent
{
    public function __construct(
        public readonly string $gatewayPaymentId,
        /** One of BillingPayment::STATUS_PAID, STATUS_FAILED, STATUS_CANCELED */
        public readonly string $status,
        /** Our BillingPayment public id, when the gateway echoes it back */
        public readonly ?string $reference = null,
        public readonly ?int $amount = null,
        public readonly ?string $currency = null,
    ) {
        if (!in_array($status, [BillingPayment::STATUS_PAID, BillingPayment::STATUS_FAILED, BillingPayment::STATUS_CANCELED], true)) {
            throw new \InvalidArgumentException('Unsupported payment event status: ' . $status);
        }
    }
}
