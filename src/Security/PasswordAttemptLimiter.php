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
use Silverback\ApiComponentsBundle\Security\Exception\AttemptLimitException;

final readonly class PasswordAttemptLimiter
{
    public const string KEY_PREFIX = 'live_changes_password:';
    public const int LIMIT = 5;
    public const int WINDOW_SECONDS = 900;

    public function __construct(private AttemptCounter $counter, private string $keyPrefix = self::KEY_PREFIX)
    {
    }

    /**
     * @param \Closure(): bool $isPasswordValid
     */
    public function verify(AbstractUser $user, \Closure $isPasswordValid): bool
    {
        $key = $this->keyPrefix . ($user->getId() ?? $user->getUserIdentifier());
        $attempt = $this->counter->consume($key, self::LIMIT, self::WINDOW_SECONDS);
        if (!$attempt->isAccepted()) {
            throw new AttemptLimitException(AttemptLimitException::TOO_MANY_ATTEMPTS, max(1, $attempt->getRetryAfter()->getTimestamp() - time()), 'Too many password attempts. Try again later.');
        }
        if (!$isPasswordValid()) {
            return false;
        }
        $this->counter->refund($key, $attempt->getWindowStart());

        return true;
    }
}
