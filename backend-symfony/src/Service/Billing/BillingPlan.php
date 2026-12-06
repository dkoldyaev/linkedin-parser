<?php

declare(strict_types=1);

namespace App\Service\Billing;

/**
 * A paid plan from BILLING_PLANS: a pool of scorings valid for a period, bought with a one-off payment.
 */
final class BillingPlan
{
    public function __construct(
        public readonly string $code,
        public readonly string $title,
        public readonly int $scorings,
        /** Price in minor units (cents) of BillingConfig::$currency */
        public readonly int $price,
        public readonly int $periodDays,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(string $currency): array
    {
        return [
            'code' => $this->code,
            'title' => $this->title,
            'scorings' => $this->scorings,
            'price' => $this->price,
            'currency' => $currency,
            'period_days' => $this->periodDays,
        ];
    }
}
