<?php

declare(strict_types=1);

namespace App\Service\Billing\Gateway;

use App\Entity\BillingPayment;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientException;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Adapter for the payment-mock service (services/payment-mock): a hosted test checkout page where the payer
 * picks the outcome. Same flow as a real gateway: create session → redirect → signed webhook → reconcile.
 *
 * PAYMENT_MOCK_API_URL     service base URL reachable from this backend (e.g. http://payment-mock:4010/mock-pay)
 * PAYMENT_MOCK_SECRET      shared secret: API bearer token and webhook HMAC key
 * PAYMENT_MOCK_WEBHOOK_URL where the service posts outcomes (e.g. http://app:8000/api/v2/webhooks/payments/mock)
 */
final class MockPaymentGateway implements PaymentGatewayInterface
{
    public const SIGNATURE_HEADER = 'Mock-Signature';

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ClockInterface $clock,
        private readonly string $apiUrl,
        private readonly string $secret,
        private readonly string $webhookUrl,
    ) {
    }

    public static function getName(): string
    {
        return 'mock';
    }

    public function assertConfigured(): void
    {
        foreach (['PAYMENT_MOCK_API_URL' => $this->apiUrl, 'PAYMENT_MOCK_SECRET' => $this->secret, 'PAYMENT_MOCK_WEBHOOK_URL' => $this->webhookUrl] as $name => $value) {
            if (trim($value) === '') {
                throw new PaymentGatewayException(sprintf('Mock payment gateway is not configured: set %s.', $name));
            }
        }
    }

    public function createCheckout(BillingPayment $payment, string $description, string $successUrl, string $cancelUrl): CheckoutSession
    {
        $this->assertConfigured();
        $data = $this->call('POST', '/v1/checkout/sessions', [
            'amount' => $payment->getAmount(),
            'currency' => $payment->getCurrency(),
            'description' => $description,
            'reference' => $payment->getPublicId(),
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'webhook_url' => $this->webhookUrl,
        ]);
        if (!is_string($data['id'] ?? null) || !is_string($data['url'] ?? null)) {
            throw new PaymentGatewayException('Mock payment gateway returned no session id/url.');
        }

        return new CheckoutSession($data['id'], $data['url']);
    }

    public function parseWebhook(Request $request): ?PaymentEvent
    {
        $payload = (string)$request->getContent();
        TimestampedHmacSignature::verify($payload, $request->headers->get(self::SIGNATURE_HEADER), $this->secret, $this->clock->now()->getTimestamp());
        $body = json_decode($payload, true);
        if (!is_array($body) || !is_array($body['data'] ?? null)) {
            throw new InvalidWebhookException('Webhook body is not a JSON event.');
        }

        return $this->toEvent($body['data']);
    }

    public function fetchOutcome(string $gatewayPaymentId): ?PaymentEvent
    {
        $this->assertConfigured();

        return $this->toEvent($this->call('GET', '/v1/checkout/sessions/' . rawurlencode($gatewayPaymentId)));
    }

    /**
     * @param array<string, mixed> $session
     */
    private function toEvent(array $session): ?PaymentEvent
    {
        $status = match ($session['status'] ?? null) {
            'paid' => BillingPayment::STATUS_PAID,
            'failed' => BillingPayment::STATUS_FAILED,
            'canceled' => BillingPayment::STATUS_CANCELED,
            default => null,
        };
        if ($status === null || !is_string($session['id'] ?? null)) {
            return null;
        }

        return new PaymentEvent(
            $session['id'],
            $status,
            is_string($session['reference'] ?? null) ? $session['reference'] : null,
            is_int($session['amount'] ?? null) ? $session['amount'] : null,
            is_string($session['currency'] ?? null) ? strtoupper($session['currency']) : null,
        );
    }

    /**
     * @param array<string, mixed>|null $json
     * @return array<string, mixed>
     */
    private function call(string $method, string $path, ?array $json = null): array
    {
        try {
            $response = $this->httpClient->request($method, rtrim($this->apiUrl, '/') . $path, array_filter([
                'json' => $json,
                'headers' => ['Authorization' => 'Bearer ' . $this->secret],
                'timeout' => 15.0,
            ], static fn ($v): bool => $v !== null));
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (HttpClientException $e) {
            throw new PaymentGatewayException('Mock payment gateway is unreachable: ' . $e->getMessage(), 0, $e);
        }
        if ($status >= 400) {
            throw new PaymentGatewayException(sprintf('Mock payment gateway returned HTTP %d: %s', $status, (string)($data['error'] ?? '')));
        }

        return $data;
    }
}
