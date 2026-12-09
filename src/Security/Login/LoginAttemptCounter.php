<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\Login;

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Symfony\Component\Clock\NativeClock;

final readonly class LoginAttemptCounter
{
    public function __construct(private AttemptCounter $counter, private ClockInterface $clock = new NativeClock())
    {
    }

    public function consume(string $key, int $limit, int $windowSeconds): LoginAttempt
    {
        $limit = $this->counter->consume($key, $limit, $windowSeconds);

        return new LoginAttempt($key, $limit->isAccepted(), $limit->isAccepted() ? 0 : max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()), $limit->getWindowStart());
    }

    public function refund(LoginAttempt $attempt): void
    {
        $this->counter->refund($attempt->key, $attempt->windowStart);
    }
}
