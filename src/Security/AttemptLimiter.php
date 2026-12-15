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

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;

final readonly class AttemptLimiter
{
    public function __construct(
        private AttemptCounter $counter,
        private ClockInterface $clock,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @throws AttemptLimitException
     */
    public function attempt(AttemptPolicy $policy, string $subject): Attempt
    {
        $key = $policy->key($subject);
        try {
            $limit = $this->counter->consume($key, $policy->limit, $policy->windowSeconds);
        } catch (\LogicException $exception) {
            if (!$policy->failOpen) {
                throw $exception;
            }
            $this->logger?->error('An attempt limit could not be counted, so the request was let through ({exception}).', ['exception' => $exception::class]);

            return new Attempt($policy, $key, 0, null);
        }
        if (!$limit->isAccepted()) {
            throw new AttemptLimitException($policy->reason, max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp()), $policy->message, $policy->showsUntil ? $limit->getRetryAfter() : null);
        }

        return new Attempt($policy, $key, $limit->getRemaining(), $limit->getWindowStart());
    }

    /**
     * @param list<array{AttemptPolicy, string}> $attempts
     *
     * @throws AttemptLimitException
     *
     * @return list<Attempt>
     */
    public function attemptAll(array $attempts): array
    {
        $accepted = [];
        foreach ($attempts as [$policy, $subject]) {
            try {
                $accepted[] = $this->attempt($policy, $subject);
            } catch (AttemptLimitException $exception) {
                $this->refund(...$accepted);

                throw $exception;
            }
        }

        return $accepted;
    }

    public function refund(Attempt ...$attempts): void
    {
        foreach ($attempts as $attempt) {
            if (null === $attempt->windowStart) {
                continue;
            }
            try {
                $this->counter->refund($attempt->key, $attempt->windowStart);
            } catch (\LogicException $exception) {
                if (!$attempt->policy->failOpen) {
                    throw $exception;
                }
                $this->logger?->error('An attempt could not be given back ({exception}).', ['exception' => $exception::class]);
            }
        }
    }
}
