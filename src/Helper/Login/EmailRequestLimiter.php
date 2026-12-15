<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Login;

use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Exception\RequestLimitReachedException;
use Silverback\ApiComponentsBundle\Security\Attempt;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\AttemptPolicy;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\DerivedKey;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Symfony\Component\HttpFoundation\Request;

final class EmailRequestLimiter
{
    public const int LIMIT = 10;
    public const int WINDOW_SECONDS = 900;
    public const string KEY_PREFIX = 'email_request_network:';

    private readonly string $key;
    private readonly AttemptPolicy $policy;

    /** @var \WeakMap<Request, Attempt> */
    private \WeakMap $attempts;

    public function __construct(
        private readonly AttemptLimiter $limiter,
        private readonly ClientAddressResolverInterface $addresses,
        #[\SensitiveParameter]
        string $secret,
        int $limit = self::LIMIT,
    ) {
        $this->key = DerivedKey::from($secret, 'cwa email request limit');
        $this->policy = new AttemptPolicy(self::KEY_PREFIX, $limit, self::WINDOW_SECONDS, AttemptLimitException::TOO_MANY_REQUESTS, 'Too many requests. Try again shortly.', failOpen: true);
        $this->attempts = new \WeakMap();
    }

    public function consume(Request $request): ?RequestLimitReachedException
    {
        try {
            $this->attempts[$request] = $this->limiter->attempt($this->policy, hash_hmac('sha256', RequestLimiter::network($this->addresses->resolve($request)), $this->key));
        } catch (AttemptLimitException $exception) {
            return new RequestLimitReachedException($exception->retryAfterSeconds);
        }

        return null;
    }

    public function refund(Request $request): void
    {
        if (isset($this->attempts[$request])) {
            $this->limiter->refund($this->attempts[$request]);
            unset($this->attempts[$request]);
        }
    }
}
