<?php

declare(strict_types=1);

namespace App\Service\Billing;

use RuntimeException;

final class QuotaExceededException extends RuntimeException
{
    public const ERROR_CODE = 'quota_exceeded';

    public function __construct(public readonly \DateTimeImmutable $freeResetsAt)
    {
        parent::__construct(sprintf(
            '%s: the daily free scorings are used up and there is no paid plan; free scorings renew at %s.',
            self::ERROR_CODE,
            $freeResetsAt->format(DATE_ATOM)
        ));
    }
}
