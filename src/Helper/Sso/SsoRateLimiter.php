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

use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\AttemptPolicy;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Symfony\Component\HttpFoundation\Request;

final readonly class SsoRateLimiter
{
    public const string KEY_PREFIX = 'sso:';
    public const int LIMIT = 60;
    public const int WINDOW_SECONDS = 300;

    public function __construct(
        private AttemptLimiter $limiter,
        private ClientAddressResolverInterface $addresses,
    ) {
    }

    /**
     * @throws AttemptLimitException
     */
    public function attempt(Request $request): void
    {
        $this->limiter->attempt(new AttemptPolicy(self::KEY_PREFIX, self::LIMIT, self::WINDOW_SECONDS, AttemptLimitException::TOO_MANY_REQUESTS, 'Too many requests. Try again shortly.'), RequestLimiter::network($this->addresses->resolve($request)));
    }

    public function isAccepted(Request $request): bool
    {
        try {
            $this->attempt($request);
        } catch (AttemptLimitException) {
            return false;
        }

        return true;
    }
}
