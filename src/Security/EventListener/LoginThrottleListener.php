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

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Exception\LoginThrottledException;
use Silverback\ApiComponentsBundle\Helper\Login\LoginAttempt;
use Silverback\ApiComponentsBundle\Helper\Login\LoginAttemptCounter;
use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\DerivedKey;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Event\CheckPassportEvent;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class LoginThrottleListener
{
    public const int USER_LIMIT = 5;
    public const int NETWORK_LIMIT = 50;
    public const int WINDOW_SECONDS = 900;
    public const string USER_KEY_PREFIX = 'login_user:';
    public const string NETWORK_KEY_PREFIX = 'login_network:';

    private readonly string $key;

    /** @var \WeakMap<Passport, list<LoginAttempt>> */
    private \WeakMap $attempts;

    public function __construct(
        private readonly LoginAttemptCounter $counter,
        private readonly ClientAddressResolverInterface $addresses,
        private readonly RequestStack $requestStack,
        #[\SensitiveParameter]
        string $secret,
        private readonly bool $enabled = true,
        private readonly int $userLimit = self::USER_LIMIT,
        private readonly int $networkLimit = self::NETWORK_LIMIT,
    ) {
        $this->key = DerivedKey::from($secret, 'cwa login throttle');
        $this->attempts = new \WeakMap();
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$this->enabled || !$passport->hasBadge(PasswordCredentials::class) || !$passport->hasBadge(UserBadge::class)) {
            return;
        }
        $networkAttempt = $this->counter->consume(self::NETWORK_KEY_PREFIX . $this->hash($this->network()), $this->networkLimit, self::WINDOW_SECONDS);
        if (!$networkAttempt->accepted) {
            throw new LoginThrottledException($networkAttempt->retryAfter);
        }
        $this->attempts[$passport] = [$networkAttempt];
    }

    public function onCheckPassportUser(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!isset($this->attempts[$passport])) {
            return;
        }
        $badge = $passport->getBadge(UserBadge::class);
        \assert($badge instanceof UserBadge);
        try {
            $user = $badge->getUser();
            $subject = 'user:' . ($user instanceof AbstractUser ? (string) $user->getId() : mb_strtolower($user->getUserIdentifier()));
        } catch (UserNotFoundException) {
            $subject = 'name:' . mb_strtolower(trim($badge->getUserIdentifier()));
        }
        $userAttempt = $this->counter->consume(self::USER_KEY_PREFIX . $this->hash($subject . "\0" . $this->network()), $this->userLimit, self::WINDOW_SECONDS);
        if (!$userAttempt->accepted) {
            $this->counter->refund($this->attempts[$passport][0]);
            unset($this->attempts[$passport]);
            throw new LoginThrottledException($userAttempt->retryAfter);
        }
        $this->attempts[$passport] = [...$this->attempts[$passport], $userAttempt];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $passport = $event->getPassport();
        foreach ($this->attempts[$passport] ?? [] as $attempt) {
            $this->counter->refund($attempt);
        }
        unset($this->attempts[$passport]);
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $passport = $event->getPassport();
        if (null !== $passport) {
            unset($this->attempts[$passport]);
        }
    }

    private function network(): string
    {
        $request = $this->requestStack->getMainRequest();

        return RequestLimiter::network(null === $request ? null : $this->addresses->resolve($request));
    }

    private function hash(string $value): string
    {
        return hash_hmac('sha256', $value, $this->key);
    }
}
