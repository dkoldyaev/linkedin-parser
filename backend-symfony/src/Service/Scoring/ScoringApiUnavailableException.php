<?php

declare(strict_types=1);

namespace App\Service\Scoring;

use RuntimeException;

/**
 * A temporary scoring-api failure (network error, HTTP 429 or 5xx): the request may be retried.
 */
class ScoringApiUnavailableException extends RuntimeException
{
}
