<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Entity\BillingPayment;
use App\Entity\User;
use App\Service\Billing\BillingConfig;
use App\Service\Billing\Gateway\InvalidWebhookException;
use App\Service\Billing\Gateway\MockPaymentGateway;
use App\Service\Billing\Gateway\StripePaymentGateway;
use App\Service\Billing\Gateway\TimestampedHmacSignature;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;

class BillingGatewaysTest extends TestCase
{
    private const NOW = '2026-12-06 12:00:00';

    public function testSignatureRejectsTamperingStaleTimestampsAndWrongSecret(): void
    {
        $now = 1_800_000_000;
        $header = TimestampedHmacSignature::sign('{"a":1}', 'secret', $now);
        TimestampedHmacSignature::verify('{"a":1}', $header, 'secret', $now + 10);

        foreach ([
            ['{"a":2}', $header, 'secret', $now],
            ['{"a":1}', $header, 'other', $now],
            ['{"a":1}', $header, 'secret', $now + 301],
            ['{"a":1}', null, 'secret', $now],
            ['{"a":1}', 'garbage', 'secret', $now],
        ] as [$body, $sig, $secret, $at]) {
            try {
                TimestampedHmacSignature::verify($body, $sig, $secret, $at);
                $this->fail('Signature must be rejected');
            } catch (InvalidWebhookException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testStripeCheckoutRequestAndWebhookMapping(): void
    {
        $requests = [];
        $http = new MockHttpClient(function (string $method, string $url, array $options) use (&$requests) {
            $requests[] = [$method, $url, $options];
            return new MockResponse((string)json_encode(['id' => 'cs_test_1', 'url' => 'https://checkout.stripe.com/c/pay/cs_test_1']));
        });
        $gateway = new StripePaymentGateway($http, new MockClock(self::NOW), 'sk_test_x', 'whsec_x');
        $payment = $this->payment('stripe');

        $session = $gateway->createCheckout($payment, 'Pro: 600 scorings / 30 days', 'https://app/ok', 'https://app/no');
        $this->assertSame('cs_test_1', $session->gatewayPaymentId);
        [$method, $url, $options] = $requests[0];
        $this->assertSame('POST', $method);
        $this->assertSame('https://api.stripe.com/v1/checkout/sessions', $url);
        parse_str($options['body'], $form);
        $this->assertSame('payment', $form['mode']);
        $this->assertSame('usd', $form['line_items'][0]['price_data']['currency']);
        $this->assertSame('1200', $form['line_items'][0]['price_data']['unit_amount']);
        $this->assertSame('pay-1', $form['client_reference_id']);
        $this->assertContains('Authorization: Bearer sk_test_x', $options['headers']);
        $this->assertContains('Idempotency-Key: checkout-pay-1', $options['headers']);

        $paid = $gateway->parseWebhook($this->stripeWebhook('checkout.session.completed', ['payment_status' => 'paid']));
        $this->assertSame(BillingPayment::STATUS_PAID, $paid?->status);
        $this->assertSame('pay-1', $paid->reference);
        $this->assertSame(1200, $paid->amount);
        $this->assertSame('USD', $paid->currency);

        // Completed but still awaiting an async payment method: not paid yet
        $this->assertNull($gateway->parseWebhook($this->stripeWebhook('checkout.session.completed', ['payment_status' => 'unpaid'])));
        $this->assertSame(BillingPayment::STATUS_CANCELED, $gateway->parseWebhook($this->stripeWebhook('checkout.session.expired', []))?->status);
        $this->assertSame(BillingPayment::STATUS_FAILED, $gateway->parseWebhook($this->stripeWebhook('checkout.session.async_payment_failed', []))?->status);
        $this->assertNull($gateway->parseWebhook($this->stripeWebhook('customer.created', [])));
    }

    public function testMockGatewayParsesSignedWebhook(): void
    {
        $gateway = new MockPaymentGateway(new MockHttpClient(), new MockClock(self::NOW), 'http://mock/mock-pay', 'mock-secret', 'http://app/hook');
        $body = (string)json_encode(['type' => 'checkout.session.completed', 'data' => [
            'id' => 'mcs_1', 'status' => 'failed', 'reference' => 'pay-1', 'amount' => 1200, 'currency' => 'USD',
        ]]);
        $request = Request::create('/hook', 'POST', [], [], [], [], $body);
        $request->headers->set('Mock-Signature', TimestampedHmacSignature::sign($body, 'mock-secret', (new MockClock(self::NOW))->now()->getTimestamp()));

        $event = $gateway->parseWebhook($request);
        $this->assertSame('mcs_1', $event?->gatewayPaymentId);
        $this->assertSame(BillingPayment::STATUS_FAILED, $event->status);

        $request->headers->set('Mock-Signature', TimestampedHmacSignature::sign($body, 'wrong', (new MockClock(self::NOW))->now()->getTimestamp()));
        $this->expectException(InvalidWebhookException::class);
        $gateway->parseWebhook($request);
    }

    public function testBillingConfigValidatesPlans(): void
    {
        $config = new BillingConfig(true, 10, 'Europe/Moscow', true, 'usd', '[{"code":"pro","scorings":600,"price":1200,"period_days":30}]');
        $this->assertSame('USD', $config->currency);
        $this->assertSame('Pro', $config->findPlan('pro')?->title);
        // Midnight in Moscow (UTC+3) is 21:00 UTC: free scorings renew by the configured day, not by UTC
        $this->assertSame('2026-12-07', $config->billingDay(new \DateTimeImmutable('2026-12-06 21:30:00+00:00')));

        foreach ([
            'not json',
            '{"code":"pro"}',
            '[{"code":"Pro!","scorings":1,"price":1,"period_days":1}]',
            '[{"code":"pro","scorings":0,"price":1,"period_days":1}]',
            '[{"code":"pro","scorings":1,"price":"12.00","period_days":1}]',
            '[{"code":"pro","scorings":1,"price":1,"period_days":1},{"code":"pro","scorings":1,"price":1,"period_days":1}]',
        ] as $plans) {
            try {
                new BillingConfig(true, 10, 'UTC', true, 'USD', $plans);
                $this->fail('Invalid BILLING_PLANS accepted: ' . $plans);
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    private function stripeWebhook(string $type, array $session): Request
    {
        $body = (string)json_encode(['type' => $type, 'data' => ['object' => $session + [
            'id' => 'cs_test_1', 'client_reference_id' => 'pay-1', 'amount_total' => 1200, 'currency' => 'usd', 'status' => 'complete',
        ]]]);
        $request = Request::create('/api/v2/webhooks/payments/stripe', 'POST', [], [], [], [], $body);
        $request->headers->set('Stripe-Signature', TimestampedHmacSignature::sign($body, 'whsec_x', (new MockClock(self::NOW))->now()->getTimestamp()));

        return $request;
    }

    private function payment(string $gateway): BillingPayment
    {
        $user = new User('u@example.com', 'U', null, false, ['ROLE_USER'], new \DateTimeImmutable());

        return new BillingPayment('pay-1', $user, 'pro', 600, 30, 1200, 'USD', $gateway, new \DateTimeImmutable());
    }
}
