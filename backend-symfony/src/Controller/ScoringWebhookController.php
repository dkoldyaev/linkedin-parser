<?php

declare(strict_types=1);

namespace App\Controller;

use App\Security\ScoringWebhookVerifier;
use App\Service\VacancyScoringService;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Throwable;

/**
 * Receives scoring-api task results. Authenticated by scoring-api's RS256 webhook JWT, not by a user session.
 */
class ScoringWebhookController
{
    public function __construct(
        private readonly ScoringWebhookVerifier $verifier,
        private readonly VacancyScoringService $scoringService,
        private readonly LoggerInterface $logger,
    ) {
    }

    #[Route('/api/v2/webhooks/scoring', name: 'api_v2_webhooks_scoring', methods: ['POST'])]
    public function __invoke(Request $request): JsonResponse
    {
        try {
            $claims = $this->verifier->verifyAuthorizationHeader($request->headers->get('Authorization'));
        } catch (Throwable $e) {
            $this->logger->warning('Rejected scoring webhook: ' . $e->getMessage());
            return new JsonResponse(['detail' => 'Invalid webhook signature'], Response::HTTP_UNAUTHORIZED);
        }

        $payload = json_decode((string)$request->getContent(), true);
        if (!is_array($payload)) {
            return new JsonResponse(['detail' => 'Invalid JSON body'], Response::HTTP_BAD_REQUEST);
        }

        // The signed claims bind the token to this exact task: a valid token cannot be replayed with another body.
        if (($claims['sub'] ?? null) !== ($payload['task_id'] ?? null)
            || ($claims['external_id'] ?? null) !== ($payload['external_id'] ?? null)) {
            return new JsonResponse(['detail' => 'Webhook body does not match its token'], Response::HTTP_UNAUTHORIZED);
        }

        if (!$this->scoringService->applyScoringWebhook($payload)) {
            // Acknowledge so scoring-api stops retrying a result nobody here is waiting for.
            return new JsonResponse(['status' => 'ignored'], Response::HTTP_ACCEPTED);
        }

        return new JsonResponse(['status' => 'ok']);
    }
}
