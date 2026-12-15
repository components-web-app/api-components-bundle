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

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;

final readonly class PasswordAttemptLimiter
{
    public const string KEY_PREFIX = 'live_changes_password:';
    public const int LIMIT = 5;
    public const int WINDOW_SECONDS = 900;

    private AttemptPolicy $policy;

    public function __construct(private AttemptLimiter $limiter, string $keyPrefix = self::KEY_PREFIX)
    {
        $this->policy = new AttemptPolicy($keyPrefix, self::LIMIT, self::WINDOW_SECONDS, AttemptLimitException::TOO_MANY_ATTEMPTS, 'Too many password attempts. Try again later.');
    }

    /**
     * @param \Closure(): bool $isPasswordValid
     */
    public function verify(AbstractUser $user, \Closure $isPasswordValid): bool
    {
        $attempt = $this->limiter->attempt($this->policy, (string) ($user->getId() ?? $user->getUserIdentifier()));
        if (!$isPasswordValid()) {
            return false;
        }
        $this->limiter->refund($attempt);

        return true;
    }
}
