<?php

declare(strict_types=1);

namespace App\Service\Billing\Gateway;

use App\Entity\BillingPayment;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;
use Symfony\Component\HttpFoundation\Request;

/**
 * Payment gateway adapter. The active one is picked by PAYMENT_GATEWAY (see PaymentGatewayRegistry).
 * To add a gateway, implement this interface: autoconfiguration registers it.
 */
#[AutoconfigureTag(self::TAG)]
interface PaymentGatewayInterface
{
    public const TAG = 'app.payment_gateway';

    /** Value of PAYMENT_GATEWAY that selects this adapter, also the {gateway} of its webhook URL. */
    public static function getName(): string;

    /** Fails fast with a readable message when required settings are missing. */
    public function assertConfigured(): void;

    /**
     * Open a hosted checkout for the payment; the user is redirected to the returned URL.
     *
     * @throws PaymentGatewayException
     */
    public function createCheckout(BillingPayment $payment, string $description, string $successUrl, string $cancelUrl): CheckoutSession;

    /**
     * Authenticate and decode a webhook. Returns null for events that do not change a payment.
     *
     * @throws InvalidWebhookException
     */
    public function parseWebhook(Request $request): ?PaymentEvent;

    /**
     * Ask the gateway for the current outcome of a checkout (for when the webhook is late or lost).
     * Returns null while the payment is still open.
     *
     * @throws PaymentGatewayException
     */
    public function fetchOutcome(string $gatewayPaymentId): ?PaymentEvent;
}
