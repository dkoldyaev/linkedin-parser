<?php

declare(strict_types=1);

namespace App\Service\Billing\Gateway;

use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * Resolves the adapter named by PAYMENT_GATEWAY among the tagged PaymentGatewayInterface services.
 */
final class PaymentGatewayRegistry
{
    /**
     * @param ServiceLocator<PaymentGatewayInterface> $gateways
     */
    public function __construct(
        #[AutowireLocator(PaymentGatewayInterface::TAG, defaultIndexMethod: 'getName')]
        private readonly ServiceLocator $gateways,
        private readonly string $activeGateway,
    ) {
    }

    public function activeName(): string
    {
        return $this->activeGateway;
    }

    /** The configured adapter. */
    public function active(): PaymentGatewayInterface
    {
        return $this->get($this->activeGateway);
    }

    public function get(string $name): PaymentGatewayInterface
    {
        if (!$this->gateways->has($name)) {
            throw new PaymentGatewayException(sprintf(
                'Unknown payment gateway "%s" (PAYMENT_GATEWAY); available: %s.',
                $name,
                implode(', ', array_keys($this->gateways->getProvidedServices()))
            ));
        }

        return $this->gateways->get($name);
    }
}
