<?php

declare(strict_types=1);

namespace App\Service\Billing;

use InvalidArgumentException;

/**
 * Billing rules from the environment (see the "billing" block in .env):
 * BILLING_ENABLED, BILLING_FREE_SCORINGS_PER_DAY, BILLING_DAY_TIMEZONE, BILLING_ADMINS_UNLIMITED,
 * BILLING_CURRENCY, BILLING_PLANS. Invalid values fail at container boot rather than at payment time.
 */
final class BillingConfig
{
    public readonly bool $enabled;
    public readonly int $freeScoringsPerDay;
    public readonly \DateTimeZone $timezone;
    public readonly bool $adminsUnlimited;
    public readonly string $currency;
    /** @var list<BillingPlan> */
    public readonly array $plans;

    public function __construct(
        bool $enabled,
        int $freeScoringsPerDay,
        string $dayTimezone,
        bool $adminsUnlimited,
        string $currency,
        string $plansJson,
    ) {
        if ($freeScoringsPerDay < 0) {
            throw new InvalidArgumentException('BILLING_FREE_SCORINGS_PER_DAY must be >= 0.');
        }
        if (preg_match('/^[A-Za-z]{3}$/', $currency) !== 1) {
            throw new InvalidArgumentException('BILLING_CURRENCY must be an ISO 4217 code, e.g. USD.');
        }
        $this->enabled = $enabled;
        $this->freeScoringsPerDay = $freeScoringsPerDay;
        $this->timezone = new \DateTimeZone($dayTimezone !== '' ? $dayTimezone : 'UTC');
        $this->adminsUnlimited = $adminsUnlimited;
        $this->currency = strtoupper($currency);
        $this->plans = self::parsePlans($plansJson);
    }

    public function findPlan(string $code): ?BillingPlan
    {
        foreach ($this->plans as $plan) {
            if ($plan->code === $code) {
                return $plan;
            }
        }
        return null;
    }

    /** Calendar day (in BILLING_DAY_TIMEZONE) that a free scoring made at $at counts against. */
    public function billingDay(\DateTimeImmutable $at): string
    {
        return $at->setTimezone($this->timezone)->format('Y-m-d');
    }

    public function nextDayStart(\DateTimeImmutable $at): \DateTimeImmutable
    {
        return $at->setTimezone($this->timezone)->modify('tomorrow');
    }

    /**
     * @return list<BillingPlan>
     */
    private static function parsePlans(string $json): array
    {
        if (trim($json) === '') {
            return [];
        }
        try {
            $raw = json_decode($json, true, 16, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new InvalidArgumentException('BILLING_PLANS is not valid JSON: ' . $e->getMessage(), 0, $e);
        }
        if (!is_array($raw) || !array_is_list($raw)) {
            throw new InvalidArgumentException('BILLING_PLANS must be a JSON list of plans.');
        }
        $plans = [];
        foreach ($raw as $i => $item) {
            $code = is_array($item) ? (string)($item['code'] ?? '') : '';
            if (preg_match('/^[a-z0-9_-]{1,32}$/', $code) !== 1) {
                throw new InvalidArgumentException(sprintf('BILLING_PLANS[%d].code must match [a-z0-9_-]{1,32}.', $i));
            }
            foreach (['scorings', 'price', 'period_days'] as $field) {
                if (!is_int($item[$field] ?? null) || $item[$field] <= 0) {
                    throw new InvalidArgumentException(sprintf('BILLING_PLANS[%d].%s must be a positive integer.', $i, $field));
                }
            }
            if (isset($plans[$code])) {
                throw new InvalidArgumentException(sprintf('BILLING_PLANS has a duplicate code "%s".', $code));
            }
            $plans[$code] = new BillingPlan(
                $code,
                is_string($item['title'] ?? null) && $item['title'] !== '' ? $item['title'] : ucfirst($code),
                $item['scorings'],
                $item['price'],
                $item['period_days'],
            );
        }
        return array_values($plans);
    }
}
