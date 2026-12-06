<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\BillingPayment;
use App\Entity\User;
use App\Service\Billing\BillingConfig;
use App\Service\Billing\BillingPaymentService;
use App\Service\Billing\BillingQuotaService;
use App\Service\Billing\Gateway\InvalidWebhookException;
use App\Service\Billing\Gateway\PaymentGatewayException;
use App\Service\Billing\Gateway\PaymentGatewayRegistry;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

class BillingController extends AbstractController
{
    public function __construct(
        private readonly BillingConfig $config,
        private readonly BillingQuotaService $quota,
        private readonly BillingPaymentService $payments,
        private readonly PaymentGatewayRegistry $gateways,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/api/v2/billing', name: 'api_v2_billing', methods: ['GET'])]
    public function status(#[CurrentUser] ?User $user): JsonResponse
    {
        if ($user === null) {
            return new JsonResponse(['detail' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }

        return new JsonResponse([
            'quota' => $this->quota->getStatus($user),
            'plans' => array_map(fn ($plan): array => $plan->toArray($this->config->currency), $this->config->plans),
            'gateway' => $this->gateways->activeName(),
            'payments' => array_map(
                static fn (BillingPayment $p): array => $p->toArray(),
                $this->payments->recentPayments($user)
            ),
        ]);
    }

    #[Route('/api/v2/billing/checkout', name: 'api_v2_billing_checkout', methods: ['POST'])]
    public function checkout(Request $request, #[CurrentUser] ?User $user): JsonResponse
    {
        if ($user === null) {
            return new JsonResponse(['detail' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }
        $body = json_decode((string)$request->getContent(), true);
        $plan = is_array($body) && is_string($body['plan'] ?? null) ? $body['plan'] : '';

        try {
            $result = $this->payments->startCheckout($user, $plan);
        } catch (InvalidArgumentException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } catch (PaymentGatewayException $e) {
            $this->logger->error('Checkout failed: ' . $e->getMessage());
            return new JsonResponse(['detail' => 'Payment gateway is unavailable, try again later.'], Response::HTTP_BAD_GATEWAY);
        }

        return new JsonResponse([
            'payment' => $result['payment']->toArray(),
            'checkout_url' => $result['checkout_url'],
        ], Response::HTTP_CREATED);
    }

    #[Route('/api/v2/billing/payments/{paymentId}', name: 'api_v2_billing_payment', methods: ['GET'])]
    public function payment(string $paymentId, #[CurrentUser] ?User $user): JsonResponse
    {
        if ($user === null) {
            return new JsonResponse(['detail' => 'Unauthorized'], Response::HTTP_UNAUTHORIZED);
        }
        $payment = $this->payments->findAndSync($user, $paymentId);
        if ($payment === null) {
            return new JsonResponse(['detail' => 'Payment not found.'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['payment' => $payment->toArray(), 'quota' => $this->quota->getStatus($user)]);
    }

    /** Gateway → app notifications. Authenticated by the gateway's signature, not a user session. */
    #[Route('/api/v2/webhooks/payments/{gateway}', name: 'api_v2_webhooks_payments', requirements: ['gateway' => '[a-z0-9_-]+'], methods: ['POST'])]
    public function webhook(string $gateway, Request $request): JsonResponse
    {
        try {
            $this->payments->handleWebhook($gateway, $request);
        } catch (InvalidWebhookException $e) {
            $this->logger->warning(sprintf('Rejected %s payment webhook: %s', $gateway, $e->getMessage()));
            return new JsonResponse(['detail' => 'Invalid webhook signature'], Response::HTTP_BAD_REQUEST);
        } catch (PaymentGatewayException $e) {
            return new JsonResponse(['detail' => $e->getMessage()], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['status' => 'ok']);
    }
}
