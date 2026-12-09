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

use Silverback\ApiComponentsBundle\Exception\RequestLimitReachedException;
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

    /** @var \WeakMap<Request, LoginAttempt> */
    private \WeakMap $attempts;

    public function __construct(
        private readonly LoginAttemptCounter $counter,
        private readonly ClientAddressResolverInterface $addresses,
        #[\SensitiveParameter]
        string $secret,
        private readonly int $limit = self::LIMIT,
    ) {
        $this->key = DerivedKey::from($secret, 'cwa email request limit');
        $this->attempts = new \WeakMap();
    }

    public function consume(Request $request): ?RequestLimitReachedException
    {
        $attempt = $this->counter->consume(self::KEY_PREFIX . hash_hmac('sha256', RequestLimiter::network($this->addresses->resolve($request)), $this->key), $this->limit, self::WINDOW_SECONDS);
        if (!$attempt->accepted) {
            return new RequestLimitReachedException($attempt->retryAfter);
        }
        $this->attempts[$request] = $attempt;

        return null;
    }

    public function refund(Request $request): void
    {
        if (isset($this->attempts[$request])) {
            $this->counter->refund($this->attempts[$request]);
            unset($this->attempts[$request]);
        }
    }
}
