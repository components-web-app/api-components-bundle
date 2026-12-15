<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Psr\Clock\ClockInterface;
use Silverback\ApiComponentsBundle\Security\AttemptCounter;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Symfony\Component\HttpFoundation\Request;

final readonly class SsoRateLimiter
{
    public const string KEY_PREFIX = 'sso:';
    public const int LIMIT = 60;
    public const int WINDOW_SECONDS = 300;

    public function __construct(
        private AttemptCounter $counter,
        private ClientAddressResolverInterface $addresses,
        private ClockInterface $clock,
    ) {
    }

    public function retryAfter(Request $request): ?int
    {
        $limit = $this->counter->consume(self::KEY_PREFIX . RequestLimiter::network($this->addresses->resolve($request)), self::LIMIT, self::WINDOW_SECONDS);

        return $limit->isAccepted() ? null : max(1, $limit->getRetryAfter()->getTimestamp() - $this->clock->now()->getTimestamp());
    }
}
