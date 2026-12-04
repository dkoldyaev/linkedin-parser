<?php

declare(strict_types=1);

namespace App\Service\Scoring;

use App\Security\ParserApiTokenSigner;
use RuntimeException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client for the standalone scoring-api (github.com/dkoldyaev/scoring-api).
 *
 * Tasks are processed asynchronously; scoring-api POSTs the final report (schema v3.1) to
 * SCORING_WEBHOOK_URL, which ScoringWebhookController handles.
 */
class ScoringApiClient
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly ParserApiTokenSigner $tokenSigner,
        private readonly string $scoringApiUrl,
        private readonly string $webhookUrl,
        private readonly string $llmProvider = '',
        private readonly string $llmModel = '',
    ) {
    }

    public function isConfigured(): bool
    {
        return trim($this->scoringApiUrl) !== '' && trim($this->webhookUrl) !== '' && $this->tokenSigner->isEnabled();
    }

    /**
     * Create a scoring task and return scoring-api's task_id.
     *
     * @throws ScoringApiUnavailableException when the failure is temporary (network, 429, 5xx) and worth retrying
     * @throws RuntimeException for permanent failures (misconfiguration, 4xx)
     */
    public function createTask(string $vacancyText, string $cvText, string $language, string $externalId): string
    {
        if (!$this->isConfigured()) {
            throw new RuntimeException('scoring-api is not configured: set SCORING_API_URL, SCORING_WEBHOOK_URL and SCORING_CLIENT_PRIVATE_JWK.');
        }

        $payload = [
            'vacancy_text' => $vacancyText,
            'cv_text' => $cvText,
            'language' => $language,
            'webhook_url' => $this->webhookUrl,
            'external_id' => $externalId,
        ];
        if (trim($this->llmProvider) !== '') {
            $payload['llm_provider'] = trim($this->llmProvider);
        }
        if (trim($this->llmModel) !== '') {
            $payload['llm_model'] = trim($this->llmModel);
        }

        try {
            $response = $this->httpClient->request('POST', rtrim($this->scoringApiUrl, '/') . '/api/v1/scoring/tasks', [
                'json' => $payload,
                'headers' => ['Authorization' => 'Bearer ' . $this->tokenSigner->sign()],
                'timeout' => 30.0,
            ]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (TransportExceptionInterface $e) {
            throw new ScoringApiUnavailableException('scoring-api is unreachable: ' . $e->getMessage(), 0, $e);
        }

        if ($status === 429 || $status >= 500) {
            throw new ScoringApiUnavailableException(sprintf('scoring-api returned HTTP %d: %s', $status, mb_substr($body, 0, 500)));
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException(sprintf('scoring-api rejected the task with HTTP %d: %s', $status, mb_substr($body, 0, 500)));
        }

        $data = json_decode($body, true);
        $taskId = is_array($data) ? ($data['task_id'] ?? null) : null;
        if (!is_string($taskId) || $taskId === '') {
            throw new RuntimeException('scoring-api response has no task_id.');
        }

        return $taskId;
    }
}
