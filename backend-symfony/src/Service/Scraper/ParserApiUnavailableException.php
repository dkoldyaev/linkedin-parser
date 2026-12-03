<?php

declare(strict_types=1);

namespace App\Service\Scraper;

/**
 * Temporary parser-api failure: the service is unreachable, or the vacancy site refused for now
 * (rate limit, 5xx, timeout). The caller (Messenger handler) should retry the message later.
 */
class ParserApiUnavailableException extends \RuntimeException
{
    public function __construct(string $message, private readonly ?int $retryAfterSeconds = null, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    /** Upstream Retry-After passed through by parser-api, seconds. */
    public function getRetryAfterSeconds(): ?int
    {
        return $this->retryAfterSeconds;
    }
}
