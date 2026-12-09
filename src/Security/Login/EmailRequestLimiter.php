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

final readonly class EmailRequestLimiter
{
    public const int LIMIT = 10;
    public const int WINDOW_SECONDS = 900;
    public const string KEY_PREFIX = 'email_request_network:';

    private string $key;

    public function __construct(
        private LoginAttemptCounter $counter,
        private ClientAddressResolverInterface $addresses,
        #[\SensitiveParameter]
        string $secret,
    ) {
        $this->key = DerivedKey::from($secret, 'cwa email request limit');
    }

    public function consume(Request $request): ?RequestLimitReachedException
    {
        $attempt = $this->counter->consume(self::KEY_PREFIX . hash_hmac('sha256', RequestLimiter::network($this->addresses->resolve($request)), $this->key), self::LIMIT, self::WINDOW_SECONDS);

        return $attempt->accepted ? null : new RequestLimitReachedException($attempt->retryAfter);
    }
}
