<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\BillingGrant;
use App\Entity\BillingPayment;
use App\Entity\ProcessingQueueItem;
use App\Entity\ScoringCharge;
use App\Entity\User;
use App\Service\Billing\BillingQuotaService;
use App\Service\Billing\Gateway\MockPaymentGateway;
use App\Service\Billing\Gateway\TimestampedHmacSignature;
use App\Service\Billing\QuotaExceededException;
use App\Service\VacancyScoringService;
use App\Tests\Support\ApiTestCase;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Quotas and plan purchase. .env.test: BILLING_ENABLED=true, 2 free scorings a day, plan "pro" = 3 scorings,
 * PAYMENT_GATEWAY=mock. User 2 is a regular user (metered), users 1 and 3 are admins (unlimited).
 */
class BillingE2ETest extends ApiTestCase
{
    private const MOCK_SECRET = 'test-mock-secret';

    public function testStatusShowsFreeAllowanceAndPlans(): void
    {
        $this->authenticateClientAs($this->client, 'user2@local.user', 'Regular User');
        $this->client->request('GET', '/api/v2/billing');
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        $data = $this->parseJsonResponse($this->client->getResponse());

        $this->assertTrue($data['quota']['enabled']);
        $this->assertFalse($data['quota']['unlimited']);
        $this->assertSame(2, $data['quota']['free_per_day']);
        $this->assertSame(2, $data['quota']['remaining']);
        $this->assertSame('mock', $data['gateway']);
        $this->assertSame([['code' => 'pro', 'title' => 'Pro', 'scorings' => 3, 'price' => 1200, 'currency' => 'USD', 'period_days' => 30]], $data['plans']);

        $this->authenticateClientAs($this->client, 'dev@local.user', 'Dev User');
        $this->client->request('GET', '/api/v2/billing');
        $this->assertTrue($this->parseJsonResponse($this->client->getResponse())['quota']['unlimited']);
    }

    public function testFreeScoringsThenPlanThenExceededWithRefunds(): void
    {
        $quota = $this->quota();
        $user = $this->user(2);

        $first = $quota->reserve($user, 101);
        $this->assertSame(ScoringCharge::SOURCE_FREE, $first?->getSource());
        // A retried message reuses its reservation instead of spending another scoring
        $this->assertSame($first->getId(), $quota->reserve($user, 101)?->getId());
        $quota->confirm($first, 'task-a');
        $second = $quota->reserve($user, 102);
        $quota->confirm($second, 'task-b');
        $this->assertSame(0, $quota->remaining($user));

        try {
            $quota->reserve($user, 101);
            $this->fail('Third scoring of the day must be refused without a plan');
        } catch (QuotaExceededException $e) {
            $this->assertStringStartsWith('quota_exceeded', $e->getMessage());
        }

        // A failed scoring gives the free scoring back
        $quota->releaseForTask('task-b');
        $this->assertSame(1, $quota->remaining($user));
        $quota->reserve($user, 102);

        $grant = new BillingGrant($user, null, 'pro', 3, new \DateTimeImmutable('-1 day'), new \DateTimeImmutable('+29 days'));
        $this->entityManager->persist($grant);
        $this->entityManager->persist(new BillingGrant($user, null, 'old', 5, new \DateTimeImmutable('-40 days'), new \DateTimeImmutable('-10 days')));
        $this->entityManager->flush();
        $this->assertSame(3, $quota->remaining($user), 'expired grants do not count');

        $paid = $quota->reserve($user, 101);
        $this->assertSame(ScoringCharge::SOURCE_PLAN, $paid?->getSource());
        $this->assertSame(1, $grant->getScoringsUsed());
        $quota->release($paid);
        $this->assertSame(0, $grant->getScoringsUsed());
    }

    public function testScoringMessageIsRefusedOverQuotaAndRefundedWhenSubmissionFails(): void
    {
        $this->addCv(2);
        $user = $this->user(2);
        $quota = $this->quota();
        /** @var VacancyScoringService $scoring */
        $scoring = static::getContainer()->get(VacancyScoringService::class);

        // scoring-api is not configured in tests: the submission fails for good, so the reservation is refunded
        $this->queueItem(101, 2);
        $scoring->handleScoreMessage(101, 2, true);
        $this->assertSame(2, $quota->remaining($user));
        $this->assertSame(ScoringCharge::STATUS_REFUNDED, $this->entityManager->getRepository(ScoringCharge::class)->findOneBy(['vacancyId' => 101])?->getStatus());

        // Over quota: the queue item fails with quota_exceeded and nothing is sent to scoring-api
        $quota->confirm($quota->reserve($user, 1001), 't1');
        $quota->confirm($quota->reserve($user, 1002), 't2');
        $this->queueItem(102, 2);
        $scoring->handleScoreMessage(102, 2, true);
        $item = $this->entityManager->getRepository(ProcessingQueueItem::class)->findOneBy(['taskId' => 'q-102']);
        $this->assertSame('failed', $item?->getStatus());
        $this->assertStringStartsWith('quota_exceeded', (string)$item->getError());
        $this->assertNull($this->entityManager->getRepository(ScoringCharge::class)->findOneBy(['vacancyId' => 102]));
    }

    public function testCompatibilityRequestReturns402WhenNothingIsLeft(): void
    {
        $this->addCv(2);
        $quota = $this->quota();
        $user = $this->user(2);
        $quota->confirm($quota->reserve($user, 1001), 't1');
        $quota->confirm($quota->reserve($user, 1002), 't2');

        $this->authenticateClientAs($this->client, 'user2@local.user', 'Regular User');
        $this->client->request('POST', '/api/v2/vacancies/101/compatibility');
        $this->assertSame(402, $this->client->getResponse()->getStatusCode());
        $data = $this->parseJsonResponse($this->client->getResponse());
        $this->assertSame('quota_exceeded', $data['code']);
        $this->assertSame(0, $data['quota']['remaining']);
    }

    public function testCheckoutThroughMockGatewayAndSignedWebhookGrantPlanOnce(): void
    {
        $sent = [];
        $this->client->disableReboot();
        static::getContainer()->set(MockPaymentGateway::class, new MockPaymentGateway(
            new MockHttpClient(function (string $method, string $url, array $options) use (&$sent) {
                $sent[] = ['url' => $url, 'body' => json_decode((string)$options['body'], true)];
                return new MockResponse((string)json_encode(['id' => 'mcs_test', 'url' => 'http://localhost/mock-pay/checkout/mcs_test', 'status' => 'open']), ['http_code' => 201]);
            }),
            static::getContainer()->get(ClockInterface::class),
            'http://payment-mock.test/mock-pay',
            self::MOCK_SECRET,
            'http://localhost/api/v2/webhooks/payments/mock',
        ));

        $this->authenticateClientAs($this->client, 'user2@local.user', 'Regular User');
        $this->client->request('POST', '/api/v2/billing/checkout', [], [], ['CONTENT_TYPE' => 'application/json'], '{"plan":"nope"}');
        $this->assertSame(422, $this->client->getResponse()->getStatusCode());

        $this->client->request('POST', '/api/v2/billing/checkout', [], [], ['CONTENT_TYPE' => 'application/json'], '{"plan":"pro"}');
        $this->assertSame(201, $this->client->getResponse()->getStatusCode(), (string)$this->client->getResponse()->getContent());
        $data = $this->parseJsonResponse($this->client->getResponse());
        $this->assertSame('http://localhost/mock-pay/checkout/mcs_test', $data['checkout_url']);
        $paymentId = $data['payment']['id'];
        $this->assertSame('http://payment-mock.test/mock-pay/v1/checkout/sessions', $sent[0]['url']);
        $this->assertSame(1200, $sent[0]['body']['amount']);
        $this->assertSame($paymentId, $sent[0]['body']['reference']);
        $this->assertStringEndsWith('/billing?payment=' . $paymentId . '&result=success', $sent[0]['body']['success_url']);

        $body = (string)json_encode(['type' => 'checkout.session.completed', 'data' => [
            'id' => 'mcs_test', 'status' => 'paid', 'reference' => $paymentId, 'amount' => 1200, 'currency' => 'USD',
        ]]);
        $this->client->setServerParameter('HTTP_AUTHORIZATION', '');
        $this->postPaymentWebhook($body, TimestampedHmacSignature::sign($body, 'forged', time()));
        $this->assertSame(400, $this->client->getResponse()->getStatusCode());

        $this->postPaymentWebhook($body, TimestampedHmacSignature::sign($body, self::MOCK_SECRET, time()));
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());
        // Redelivery must not grant twice
        $this->postPaymentWebhook($body, TimestampedHmacSignature::sign($body, self::MOCK_SECRET, time()));
        $this->assertSame(200, $this->client->getResponse()->getStatusCode());

        $this->entityManager->clear();
        $payment = $this->entityManager->getRepository(BillingPayment::class)->findOneBy(['publicId' => $paymentId]);
        $this->assertSame(BillingPayment::STATUS_PAID, $payment?->getStatus());
        $grants = $this->entityManager->getRepository(BillingGrant::class)->findBy(['user' => 2]);
        $this->assertCount(1, $grants);
        $this->assertSame(3, $grants[0]->getScoringsTotal());
        $this->assertSame(5, $this->quota()->remaining($this->user(2)));

        $this->authenticateClientAs($this->client, 'user2@local.user', 'Regular User');
        $this->client->request('GET', '/api/v2/billing/payments/' . $paymentId);
        $this->assertSame('paid', $this->parseJsonResponse($this->client->getResponse())['payment']['status']);

        // Another user cannot read it
        $this->authenticateClientAs($this->client, 'dev@local.user', 'Dev User');
        $this->client->request('GET', '/api/v2/billing/payments/' . $paymentId);
        $this->assertSame(404, $this->client->getResponse()->getStatusCode());
    }

    private function postPaymentWebhook(string $body, string $signature): void
    {
        $this->client->request('POST', '/api/v2/webhooks/payments/mock', [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_MOCK_SIGNATURE' => $signature,
        ], $body);
    }

    private function quota(): BillingQuotaService
    {
        /** @var BillingQuotaService $quota */
        $quota = static::getContainer()->get(BillingQuotaService::class);
        return $quota;
    }

    private function user(int $id): User
    {
        /** @var User $user */
        $user = $this->entityManager->getRepository(User::class)->find($id);
        return $user;
    }

    private function addCv(int $userId): void
    {
        $this->entityManager->getConnection()->executeStatement(
            'INSERT INTO approved_cvs (user_id, content, parsed_profile, revision, approved_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$userId, 'C++ engineer, 10 years of embedded systems.', '{}', 1, '2026-01-01 10:00:00', '2026-01-01 10:00:00', '2026-01-01 10:00:00']
        );
    }

    private function queueItem(int $vacancyId, int $userId): void
    {
        $item = new ProcessingQueueItem('q-' . $vacancyId, 'vacancy://' . $vacancyId, 'pending', 'cv_scoring', 0, new \DateTimeImmutable());
        $item->setUser($this->user($userId));
        $item->setVacancyId($vacancyId);
        $this->entityManager->persist($item);
        $this->entityManager->flush();
    }
}
