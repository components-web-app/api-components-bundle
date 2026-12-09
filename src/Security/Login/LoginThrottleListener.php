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

use Silverback\ApiComponentsBundle\Security\ClientAddressResolverInterface;
use Silverback\ApiComponentsBundle\Security\DerivedKey;
use Silverback\ApiComponentsBundle\Security\RequestLimiter;
use Symfony\Component\HttpFoundation\RequestStack;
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
        $badge = $passport->getBadge(UserBadge::class);
        \assert($badge instanceof UserBadge);
        $request = $this->requestStack->getMainRequest();
        $network = RequestLimiter::network(null === $request ? null : $this->addresses->resolve($request));
        $identifier = mb_strtolower(trim($badge->getUserIdentifier()));

        $networkAttempt = $this->counter->consume(self::NETWORK_KEY_PREFIX . $this->hash($network), self::NETWORK_LIMIT, self::WINDOW_SECONDS);
        if (!$networkAttempt->accepted) {
            throw new LoginThrottledException($networkAttempt->retryAfter);
        }
        $userAttempt = $this->counter->consume(self::USER_KEY_PREFIX . $this->hash($identifier . "\0" . $network), self::USER_LIMIT, self::WINDOW_SECONDS);
        if (!$userAttempt->accepted) {
            $this->counter->refund($networkAttempt);
            throw new LoginThrottledException($userAttempt->retryAfter);
        }
        $this->attempts[$passport] = [$networkAttempt, $userAttempt];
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

    private function hash(string $value): string
    {
        return hash_hmac('sha256', $value, $this->key);
    }
}
