<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security;

final readonly class AttemptLimit
{
    public function __construct(
        private bool $accepted,
        private int $remaining,
        private \DateTimeImmutable $windowStart,
        private \DateTimeImmutable $retryAfter,
    ) {
    }

    public function isAccepted(): bool
    {
        return $this->accepted;
    }

    public function getRemaining(): int
    {
        return $this->remaining;
    }

    public function getWindowStart(): \DateTimeImmutable
    {
        return $this->windowStart;
    }

    public function getRetryAfter(): \DateTimeImmutable
    {
        return $this->retryAfter;
    }
}
