<?php

declare(strict_types=1);

namespace App\Service\Billing\Gateway;

use App\Entity\BillingPayment;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Stripe Checkout (one-off payment, hosted page) over Stripe's REST API.
 *
 * STRIPE_SECRET_KEY      sk_test_… / sk_live_…
 * STRIPE_WEBHOOK_SECRET  whsec_… of the endpoint {APP_URL}/api/v2/webhooks/payments/stripe; subscribe it to
 *                        checkout.session.completed, checkout.session.async_payment_succeeded,
 *                        checkout.session.async_payment_failed, checkout.session.expired
 */
final class StripePaymentGateway implements PaymentGatewayInterface
{
    private const API_URL = 'https://api.stripe.com';
    public const SIGNATURE_HEADER = 'Stripe-Signature';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface $clock,
        private readonly string $secretKey,
        private readonly string $webhookSecret,
    ) {
    }

    public static function getName(): string
    {
        return 'stripe';
    }

    public function assertConfigured(): void
    {
        foreach (['STRIPE_SECRET_KEY' => $this->secretKey, 'STRIPE_WEBHOOK_SECRET' => $this->webhookSecret] as $name => $value) {
            if (trim($value) === '') {
                throw new PaymentGatewayException(sprintf('Stripe is not configured: set %s.', $name));
            }
        }
    }

    public function createCheckout(BillingPayment $payment, string $description, string $successUrl, string $cancelUrl): CheckoutSession
    {
        $this->assertConfigured();
        $data = $this->call('POST', '/v1/checkout/sessions', [
            'mode' => 'payment',
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'client_reference_id' => $payment->getPublicId(),
            'metadata[payment_id]' => $payment->getPublicId(),
            'line_items[0][quantity]' => '1',
            'line_items[0][price_data][currency]' => strtolower($payment->getCurrency()),
            'line_items[0][price_data][unit_amount]' => (string)$payment->getAmount(),
            'line_items[0][price_data][product_data][name]' => $description,
        ], ['Idempotency-Key' => 'checkout-' . $payment->getPublicId()]);
        if (!is_string($data['id'] ?? null) || !is_string($data['url'] ?? null)) {
            throw new PaymentGatewayException('Stripe returned no checkout session id/url.');
        }

        return new CheckoutSession($data['id'], $data['url']);
    }

    public function parseWebhook(Request $request): ?PaymentEvent
    {
        $payload = (string)$request->getContent();
        TimestampedHmacSignature::verify($payload, $request->headers->get(self::SIGNATURE_HEADER), $this->webhookSecret, $this->clock->now()->getTimestamp());
        $event = json_decode($payload, true);
        $session = is_array($event) ? ($event['data']['object'] ?? null) : null;
        if (!is_array($session)) {
            throw new InvalidWebhookException('Webhook body is not a Stripe event.');
        }

        return match ($event['type'] ?? null) {
            'checkout.session.completed', 'checkout.session.async_payment_succeeded' => $this->toEvent($session),
            'checkout.session.async_payment_failed' => $this->toEvent($session, BillingPayment::STATUS_FAILED),
            'checkout.session.expired' => $this->toEvent($session, BillingPayment::STATUS_CANCELED),
            default => null,
        };
    }

    public function fetchOutcome(string $gatewayPaymentId): ?PaymentEvent
    {
        $this->assertConfigured();
        $session = $this->call('GET', '/v1/checkout/sessions/' . rawurlencode($gatewayPaymentId));
        if (($session['status'] ?? null) === 'expired') {
            return $this->toEvent($session, BillingPayment::STATUS_CANCELED);
        }

        return $this->toEvent($session);
    }

    /**
     * @param array<string, mixed> $session a Checkout Session object
     */
    private function toEvent(array $session, ?string $forcedStatus = null): ?PaymentEvent
    {
        // A completed session may still be awaiting an asynchronous payment method (payment_status "unpaid").
        $status = $forcedStatus ?? (($session['payment_status'] ?? null) === 'paid' ? BillingPayment::STATUS_PAID : null);
        if ($status === null || !is_string($session['id'] ?? null)) {
            return null;
        }
        $reference = $session['client_reference_id'] ?? ($session['metadata']['payment_id'] ?? null);

        return new PaymentEvent(
            $session['id'],
            $status,
            is_string($reference) ? $reference : null,
            is_int($session['amount_total'] ?? null) ? $session['amount_total'] : null,
            is_string($session['currency'] ?? null) ? strtoupper($session['currency']) : null,
        );
    }

    /**
     * @param array<string, string>|null $form
     * @param array<string, string> $headers
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $form = null, array $headers = []): array
    {
        try {
            $options = [
                'auth_bearer' => $this->secretKey,
                'headers' => $headers,
                'timeout' => 20.0,
            ];
            if ($form !== null) {
                $options['body'] = $form;
            }
            $response = $this->httpClient->request($method, self::API_URL . $path, $options);
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (HttpClientException $e) {
            throw new PaymentGatewayException('Stripe is unreachable: ' . $e->getMessage(), 0, $e);
        }
        if ($status >= 400) {
            throw new PaymentGatewayException(sprintf('Stripe returned HTTP %d: %s', $status, (string)($data['error']['message'] ?? '')));
        }

        return $data;
    }
}
