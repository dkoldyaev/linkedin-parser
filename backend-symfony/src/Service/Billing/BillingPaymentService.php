<?php

declare(strict_types=1);

namespace App\Service\Billing;

use App\Entity\BillingGrant;
use App\Entity\BillingPayment;
use App\Entity\User;
use App\Service\Billing\Gateway\PaymentEvent;
use App\Service\Billing\Gateway\PaymentGatewayException;
use App\Service\Billing\Gateway\PaymentGatewayRegistry;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Uid\Uuid;

/**
 * Plan purchase: checkout through the active gateway adapter, then a grant once the gateway confirms payment
 * (by webhook, or by polling when the user comes back before the webhook).
 */
class BillingPaymentService
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly BillingConfig $config,
        private readonly PaymentGatewayRegistry $gateways,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
        private readonly string $appUrl,
    ) {
    }

    /**
     * @return array{payment: BillingPayment, checkout_url: string}
     *
     * @throws InvalidArgumentException unknown plan or billing disabled
     * @throws PaymentGatewayException
     */
    public function startCheckout(User $user, string $planCode): array
    {
        if (!$this->config->enabled) {
            throw new InvalidArgumentException('Billing is disabled (BILLING_ENABLED=false).');
        }
        $plan = $this->config->findPlan($planCode);
        if ($plan === null) {
            throw new InvalidArgumentException(sprintf('Unknown plan "%s".', $planCode));
        }
        $gateway = $this->gateways->active();
        $gateway->assertConfigured();

        $payment = new BillingPayment(
            Uuid::v4()->toRfc4122(),
            $user,
            $plan->code,
            $plan->scorings,
            $plan->periodDays,
            $plan->price,
            $this->config->currency,
            $gateway::getName(),
            $this->clock->now(),
        );
        $this->entityManager->persist($payment);
        $this->entityManager->flush();

        $returnUrl = rtrim($this->appUrl, '/') . '/billing?payment=' . $payment->getPublicId();
        try {
            $session = $gateway->createCheckout(
                $payment,
                sprintf('%s: %d scorings / %d days', $plan->title, $plan->scorings, $plan->periodDays),
                $returnUrl . '&result=success',
                $returnUrl . '&result=cancel',
            );
        } catch (PaymentGatewayException $e) {
            $payment->markClosed(BillingPayment::STATUS_FAILED);
            $this->entityManager->flush();
            throw $e;
        }
        $payment->setGatewayPaymentId($session->gatewayPaymentId);
        $this->entityManager->flush();

        return ['payment' => $payment, 'checkout_url' => $session->url];
    }

    /**
     * @throws \App\Service\Billing\Gateway\InvalidWebhookException
     * @throws PaymentGatewayException unknown gateway name
     */
    public function handleWebhook(string $gatewayName, Request $request): void
    {
        $event = $this->gateways->get($gatewayName)->parseWebhook($request);
        if ($event === null) {
            return;
        }
        $payment = $this->entityManager->getRepository(BillingPayment::class)->findOneBy([
            'gateway' => $gatewayName,
            'gatewayPaymentId' => $event->gatewayPaymentId,
        ]);
        if ($payment === null) {
            $this->logger->warning(sprintf('Payment webhook for unknown %s session %s', $gatewayName, $event->gatewayPaymentId));
            return;
        }
        $this->apply($payment, $event);
    }

    /** Current state of a user's payment, asking the gateway if it is still pending. */
    public function findAndSync(User $user, string $publicId): ?BillingPayment
    {
        $payment = $this->entityManager->getRepository(BillingPayment::class)->findOneBy(['publicId' => $publicId, 'user' => $user]);
        if ($payment === null || $payment->isFinal() || $payment->getGatewayPaymentId() === null) {
            return $payment;
        }
        try {
            $event = $this->gateways->get($payment->getGateway())->fetchOutcome($payment->getGatewayPaymentId());
        } catch (PaymentGatewayException $e) {
            $this->logger->warning(sprintf('Cannot sync payment %s: %s', $publicId, $e->getMessage()));
            return $payment;
        }
        if ($event !== null) {
            $this->apply($payment, $event);
        }

        return $payment;
    }

    /**
     * @return list<BillingPayment>
     */
    public function recentPayments(User $user, int $limit = 20): array
    {
        return $this->entityManager->getRepository(BillingPayment::class)->findBy(['user' => $user], ['id' => 'DESC'], $limit);
    }

    /** Idempotent: webhook redelivery and polling may report the same outcome more than once. */
    private function apply(BillingPayment $payment, PaymentEvent $event): void
    {
        if ($event->reference !== null && $event->reference !== $payment->getPublicId()) {
            $this->logger->error(sprintf('Payment %s: gateway reference %s does not match, ignored', $payment->getPublicId(), $event->reference));
            return;
        }
        if ($event->status === BillingPayment::STATUS_PAID
            && (($event->amount !== null && $event->amount !== $payment->getAmount())
                || ($event->currency !== null && $event->currency !== $payment->getCurrency()))) {
            $this->logger->error(sprintf('Payment %s: paid amount %s %s does not match the order, ignored', $payment->getPublicId(), (string)$event->amount, (string)$event->currency));
            return;
        }

        $this->entityManager->wrapInTransaction(function () use ($payment, $event): void {
            $this->entityManager->refresh($payment, LockMode::PESSIMISTIC_WRITE);
            if ($payment->getStatus() === BillingPayment::STATUS_PAID) {
                return;
            }
            $now = $this->clock->now();
            if ($event->status !== BillingPayment::STATUS_PAID) {
                $payment->markClosed($event->status);
                return;
            }
            $payment->markPaid($now);
            $this->entityManager->persist(new BillingGrant(
                $payment->getUser(),
                $payment,
                $payment->getPlanCode(),
                $payment->getScorings(),
                $now,
                $now->modify(sprintf('+%d days', $payment->getPeriodDays())),
            ));
            $this->logger->info(sprintf('Payment %s paid: %d scorings granted to user %d', $payment->getPublicId(), $payment->getScorings(), (int)$payment->getUser()->getId()));
        });
    }
}
