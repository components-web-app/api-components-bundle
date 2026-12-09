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

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class RequestLimiter
{
    public const string POOL = 'silverback.api_components.security.rate_limiter_cache';
    public const array AUTHORIZE = ['id' => 'cwa_assistant_authorize', 'policy' => 'token_bucket', 'limit' => 20, 'rate' => ['interval' => '1 minute', 'amount' => 20]];
    public const array TOKEN = ['id' => 'cwa_assistant_token', 'policy' => 'token_bucket', 'limit' => 120, 'rate' => ['interval' => '1 minute', 'amount' => 120]];

    public function __construct(private RateLimiterFactoryInterface $perNetwork, private ClientAddressResolverInterface $addresses)
    {
    }

    public function consume(Request $request): void
    {
        $limit = $this->perNetwork->create(self::network($this->addresses->resolve($request)))->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests. Try again shortly.');
        }
    }

    private static function network(?string $address): string
    {
        $bytes = @inet_pton((string) $address);
        if (false === $bytes) {
            return 'unknown';
        }

        return bin2hex(16 === \strlen($bytes) ? substr($bytes, 0, 8) : $bytes);
    }
}
