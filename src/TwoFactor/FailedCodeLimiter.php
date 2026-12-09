<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class FailedCodeLimiter
{
    public const array CONFIG = ['id' => 'cwa_two_factor_code', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '15 minutes'];
    public const array NETWORK = ['id' => 'cwa_two_factor_network', 'policy' => 'fixed_window', 'limit' => 30, 'interval' => '1 minute'];

    public function __construct(private RateLimiterFactoryInterface $factory)
    {
    }

    /**
     * @param \Closure(): bool $isValid
     */
    public function verify(AbstractUser $user, \Closure $isValid): bool
    {
        $limiter = $this->factory->create(hash('sha256', (string) $user->getId()));
        if (0 === $limiter->consume(0)->getRemainingTokens()) {
            self::refuse($limiter->consume());
        }
        if ($isValid()) {
            return true;
        }
        $limit = $limiter->consume();
        if (!$limit->isAccepted()) {
            self::refuse($limit);
        }

        return false;
    }

    private static function refuse(RateLimit $limit): never
    {
        throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many two-factor attempts. Try again later.');
    }
}
