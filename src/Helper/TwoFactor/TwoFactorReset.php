<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\TwoFactor;

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\User\UserMailer;

final readonly class TwoFactorReset
{
    public function __construct(
        private TwoFactorStore $store,
        private SessionIssuer $sessions,
        private UserMailer $mailer,
        private FailedCodeLimiter $limiter,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function reset(AbstractUser $user, string $by): void
    {
        $this->store->disable($user);
        $this->sessions->expireAll($user);
        $this->limiter->clear($user);
        $this->logger?->notice('Two-factor sign-in was reset for {username} by {by}.', ['username' => $user->getUsername(), 'by' => $by]);
        $this->mailer->sendTwoFactorResetEmail($user);
    }
}
