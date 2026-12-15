<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\EventListener;

use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;

final class UnknownUserTimingListener
{
    private ?string $dummyHash = null;

    public function __construct(
        private readonly PasswordHasherFactoryInterface $hasherFactory,
        private readonly string $userClass,
    ) {
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $passport = $event->getPassport();
        if (null === $passport || !$passport->hasBadge(PasswordCredentials::class) || !$this->isUserNotFound($event->getException())) {
            return;
        }
        $credentials = $passport->getBadge(PasswordCredentials::class);
        \assert($credentials instanceof PasswordCredentials);
        if ($credentials->isResolved()) {
            return;
        }
        $hasher = $this->hasherFactory->getPasswordHasher($this->userClass);
        $this->dummyHash ??= $hasher->hash(bin2hex(random_bytes(16)));
        $hasher->verify($this->dummyHash, $credentials->getPassword());
    }

    private function isUserNotFound(?\Throwable $exception): bool
    {
        while (null !== $exception) {
            if ($exception instanceof UserNotFoundException) {
                return true;
            }
            $exception = $exception->getPrevious();
        }

        return false;
    }
}
