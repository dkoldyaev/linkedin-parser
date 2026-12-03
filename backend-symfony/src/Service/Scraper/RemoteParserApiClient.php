<?php

declare(strict_types=1);

namespace App\Service\Scraper;

use App\Security\ParserApiTokenSigner;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Client of the standalone parser-api v1 (github.com/dkoldyaev/parser-api).
 *
 * Sends `url` (parser-api downloads the page itself, SSRF-protected) or `url` + `html`
 * (page captured by the extension) with an RS256 Bearer JWT, see ParserApiTokenSigner.
 *
 * Temporary failures (parser-api unreachable, rate limit / 5xx of the vacancy site) throw
 * ParserApiUnavailableException so that the Messenger handler retries the message later;
 * permanent ones (page cannot be parsed) fall back to a stub built from the URL.
 */
class RemoteParserApiClient
{
    private string $parserApiUrl;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        string $parserApiUrl,
        private readonly ParserApiTokenSigner $tokenSigner,
        private readonly LoggerInterface $logger,
    ) {
        $this->parserApiUrl = rtrim($parserApiUrl, '/');
    }

    /**
     * @return array<string, mixed>
     */
    public function parseJob(string $url, ?string $html): array
    {
        $payload = ['url' => $url];
        if ($html !== null && trim($html) !== '') {
            $payload['html'] = $html;
        }

        if ($this->parserApiUrl === '') {
            $this->logger->warning('RemoteParserApiClient: PARSER_API_URL is not configured.');
        } elseif (!$this->tokenSigner->isEnabled()) {
            $this->logger->warning('RemoteParserApiClient: PARSER_CLIENT_PRIVATE_JWK is not configured.');
        } else {
            try {
                $response = $this->httpClient->request('POST', $this->parserApiUrl . '/api/v1/parse', [
                    'json' => $payload,
                    'headers' => ['Authorization' => 'Bearer ' . $this->tokenSigner->sign()],
                    'timeout' => 45.0,
                ]);
                $statusCode = $response->getStatusCode();
            } catch (TransportExceptionInterface $e) {
                throw new ParserApiUnavailableException(sprintf('parser-api is unreachable: %s', $e->getMessage()), null, $e);
            }

            try {
                $data = $response->toArray(false);
            } catch (\Throwable) {
                $data = [];
            }

            $vacancy = is_array($data['vacancy'] ?? null) ? $data['vacancy'] : null;
            if ($statusCode === 200 && $vacancy !== null && !empty($vacancy['source'])) {
                if (empty($vacancy['url'])) {
                    $vacancy['url'] = is_string($data['url'] ?? null) ? $data['url'] : $url;
                }

                return $vacancy;
            }

            $detail = is_string($data['detail'] ?? null) ? $data['detail'] : 'no vacancy';
            // Temporary: parser-api overloaded/crashed (5xx, 429) or the site refused for now (502 retryable: 429, 5xx, timeout)
            $retryable = $statusCode === 429
                || ($statusCode >= 500 && ($statusCode !== 502 || ($data['retryable'] ?? true) !== false));
            if ($retryable) {
                $retryAfter = is_int($data['retry_after'] ?? null) ? $data['retry_after'] : null;
                throw new ParserApiUnavailableException(
                    sprintf('parser-api returned HTTP %d for %s: %s', $statusCode, $url, $detail),
                    $retryAfter,
                );
            }
            $this->logger->warning(sprintf('RemoteParserApiClient: parser-api returned HTTP %d for %s: %s', $statusCode, $url, $detail));
        }

        // Permanent failure or parser-api not configured: stub built from the URL
        $parsedUrl = parse_url($url);
        $domain = isset($parsedUrl['host']) ? str_replace('www.', '', (string)$parsedUrl['host']) : 'Unknown';

        return [
            'url' => $url,
            'source' => str_contains($url, 'linkedin.com') ? 'LinkedIn' : (str_contains($url, 'upwork.com') ? 'Upwork' : $domain),
            'title' => null,
            'company' => str_contains($url, 'upwork.com') ? 'Upwork' : null,
            'description' => null,
            'location' => null,
        ];
    }
}
