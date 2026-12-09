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

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Symfony\Component\HttpKernel\Exception\TooManyRequestsHttpException;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

final readonly class PasswordAttemptLimiter
{
    public const array CONFIG = ['id' => 'cwa_assistant_live_changes_password', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '15 minutes'];

    public function __construct(private RateLimiterFactoryInterface $factory)
    {
    }

    public function consume(AbstractUser $user): void
    {
        $limit = $this->factory->create(hash('sha256', (string) ($user->getId() ?? $user->getUserIdentifier())))->consume();
        if (!$limit->isAccepted()) {
            throw new TooManyRequestsHttpException(max(1, $limit->getRetryAfter()->getTimestamp() - time()), 'Too many password attempts. Try again later.');
        }
    }
}
