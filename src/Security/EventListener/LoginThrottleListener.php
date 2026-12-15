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
use Silverback\ApiComponentsBundle\Exception\AttemptLimitException;
use Silverback\ApiComponentsBundle\Exception\LoginThrottledException;
use Silverback\ApiComponentsBundle\Security\Attempt;
use Silverback\ApiComponentsBundle\Security\AttemptLimiter;
use Silverback\ApiComponentsBundle\Security\AttemptPolicy;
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
    private readonly AttemptPolicy $userPolicy;
    private readonly AttemptPolicy $networkPolicy;

    /** @var \WeakMap<Passport, list<Attempt>> */
    private \WeakMap $attempts;

    public function __construct(
        private readonly AttemptLimiter $limiter,
        private readonly ClientAddressResolverInterface $addresses,
        private readonly RequestStack $requestStack,
        #[\SensitiveParameter]
        string $secret,
        private readonly bool $enabled = true,
        int $userLimit = self::USER_LIMIT,
        int $networkLimit = self::NETWORK_LIMIT,
    ) {
        $this->key = DerivedKey::from($secret, 'cwa login throttle');
        $this->userPolicy = new AttemptPolicy(self::USER_KEY_PREFIX, $userLimit, self::WINDOW_SECONDS, AttemptLimitException::TOO_MANY_ATTEMPTS, 'Too many sign-in attempts. Try again later.', failOpen: true);
        $this->networkPolicy = new AttemptPolicy(self::NETWORK_KEY_PREFIX, $networkLimit, self::WINDOW_SECONDS, AttemptLimitException::TOO_MANY_ATTEMPTS, 'Too many sign-in attempts. Try again later.', failOpen: true);
        $this->attempts = new \WeakMap();
    }

    public function onCheckPassport(CheckPassportEvent $event): void
    {
        $passport = $event->getPassport();
        if (!$this->enabled || !$passport->hasBadge(PasswordCredentials::class) || !$passport->hasBadge(UserBadge::class)) {
            return;
        }
        try {
            $this->attempts[$passport] = [$this->limiter->attempt($this->networkPolicy, $this->hash($this->network()))];
        } catch (AttemptLimitException $exception) {
            throw new LoginThrottledException($exception->retryAfterSeconds);
        }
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
        try {
            $userAttempt = $this->limiter->attempt($this->userPolicy, $this->hash($subject . "\0" . $this->network()));
        } catch (AttemptLimitException $exception) {
            $this->limiter->refund(...$this->attempts[$passport]);
            unset($this->attempts[$passport]);
            throw new LoginThrottledException($exception->retryAfterSeconds);
        }
        $this->attempts[$passport] = [...$this->attempts[$passport], $userAttempt];
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $passport = $event->getPassport();
        $this->limiter->refund(...$this->attempts[$passport] ?? []);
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
