<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class RequestLimiter
{
    public const string POOL = 'silverback.api_components.mcp.rate_limiter_cache';
    public const array AUTHORIZE = ['id' => 'cwa_assistant_authorize', 'policy' => 'token_bucket', 'limit' => 20, 'rate' => ['interval' => '1 minute', 'amount' => 20]];
    public const array AUTHORIZE_TOTAL = ['id' => 'cwa_assistant_authorize_total', 'policy' => 'token_bucket', 'limit' => 200, 'rate' => ['interval' => '1 minute', 'amount' => 200]];
    public const array TOKEN = ['id' => 'cwa_assistant_token', 'policy' => 'token_bucket', 'limit' => 120, 'rate' => ['interval' => '1 minute', 'amount' => 120]];
    public const array TOKEN_TOTAL = ['id' => 'cwa_assistant_token_total', 'policy' => 'token_bucket', 'limit' => 1200, 'rate' => ['interval' => '1 minute', 'amount' => 1200]];

    public function __construct(
        private RateLimiterFactoryInterface $perNetwork,
        private RateLimiterFactoryInterface $total,
    ) {
    }

    public function consume(Request $request, ?string $totalKey = null): void
    {
        foreach ([$this->perNetwork->create(self::network((string) $request->getClientIp())), $this->total->create(null === $totalKey ? 'all' : hash('sha256', $totalKey))] as $limiter) {
            $limit = $limiter->consume();
            if (!$limit->isAccepted()) {
                throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many requests. Try again shortly.');
            }
        }
    }

    private static function network(string $address): string
    {
        $bytes = (string) @inet_pton($address);

        return bin2hex(16 === \strlen($bytes) ? substr($bytes, 0, 8) : $bytes);
    }
}
