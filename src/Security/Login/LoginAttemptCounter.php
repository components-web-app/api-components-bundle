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
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Symfony\Component\Clock\NativeClock;

final readonly class LoginAttemptCounter
{
    public function __construct(private AttemptCounter $counter, private ClockInterface $clock = new NativeClock(), private ?LoggerInterface $logger = null)
    {
    }

    public function consume(string $key, int $limit, int $windowSeconds): LoginAttempt
    {
        try {
            $limit = $this->counter->consume($key, $limit, $windowSeconds);
        } catch (\LogicException $exception) {
            $this->logger?->error('An attempt limit could not be counted, so the request was let through ({exception}).', ['exception' => $exception::class]);

            return new LoginAttempt($key, true, 0, null);
        }

        return new LoginAttempt($key, $limit->isAccepted(), $limit->isAccepted() ? 0 : max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()), $limit->getWindowStart());
    }

    public function refund(LoginAttempt $attempt): void
    {
        if (null === $attempt->windowStart) {
            return;
        }
        try {
            $this->counter->refund($attempt->key, $attempt->windowStart);
        } catch (\LogicException $exception) {
            $this->logger?->error('An attempt could not be given back ({exception}).', ['exception' => $exception::class]);
        }
    }
}
