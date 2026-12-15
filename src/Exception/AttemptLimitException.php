<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Exception;

use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;

final class AttemptLimitException extends TooManyRequestsHttpException
{
    public const string LOCKED = 'two_factor_locked';
    public const string TOO_MANY_ATTEMPTS = 'too_many_attempts';
    public const string TOO_MANY_REQUESTS = 'too_many_requests';

    public function __construct(public readonly string $reason, public readonly int $retryAfterSeconds, string $message, public readonly ?\DateTimeImmutable $until = null)
    {
        parent::__construct($retryAfterSeconds, $message);
    }
}
