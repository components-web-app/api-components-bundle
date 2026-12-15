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

use Lexik\Bundle\JWTAuthenticationBundle\Event\AuthenticationSuccessEvent;
use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SessionIssuer;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LogoutEvent;

final readonly class SignInAuditListener
{
    public const string INVALID_CREDENTIALS = 'invalid_credentials';
    public const string ACCOUNT_STATUS = 'account_status';
    public const string TOO_MANY_ATTEMPTS = 'too_many_attempts';
    public const string INVALID_CODE = 'invalid_code';
    public const string SSO_PROVIDER_ATTRIBUTE = '_cwa_sso_provider';
    public const string SSO_REASON_PREFIX = 'sso_';

    public function __construct(private AuditLog $auditLog, private RequestStack $requestStack)
    {
    }

    public function onAuthenticationSuccess(AuthenticationSuccessEvent $event): void
    {
        $user = $event->getUser();
        $attributes = $this->requestStack->getCurrentRequest()?->attributes;
        if ($user instanceof AbstractUser && true !== $attributes?->get(SessionIssuer::REISSUE_ATTRIBUTE)) {
            $provider = $attributes?->get(self::SSO_PROVIDER_ATTRIBUTE);
            $this->auditLog->record(AuditLog::SIGN_IN, $user, reason: \is_string($provider) ? self::SSO_REASON_PREFIX . $provider : null, actor: $user);
        }
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $passport = $event->getPassport();
        if (null === $passport || !$passport->hasBadge(PasswordCredentials::class) || !$passport->hasBadge(UserBadge::class)) {
            return;
        }
        $badge = $passport->getBadge(UserBadge::class);
        \assert($badge instanceof UserBadge);
        $user = self::knownUser($badge);
        $this->auditLog->record(
            AuditLog::SIGN_IN,
            $user,
            AuditLog::FAILURE,
            self::reason($event->getException()),
            attemptedIdentifier: null === $user ? $badge->getUserIdentifier() : null,
        );
    }

    public function onLogout(LogoutEvent $event): void
    {
        $user = $event->getToken()?->getUser();
        if ($user instanceof AbstractUser) {
            $this->auditLog->record(AuditLog::SIGN_OUT, $user, actor: $user);
        }
    }

    private static function knownUser(UserBadge $badge): ?AbstractUser
    {
        try {
            $user = $badge->getUser();
        } catch (AuthenticationException) {
            return null;
        }

        return $user instanceof AbstractUser ? $user : null;
    }

    private static function reason(AuthenticationException $exception): string
    {
        return match (true) {
            $exception instanceof TooManyLoginAttemptsAuthenticationException => self::TOO_MANY_ATTEMPTS,
            $exception instanceof AccountStatusException => self::ACCOUNT_STATUS,
            $exception instanceof UserNotFoundException, $exception->getPrevious() instanceof UserNotFoundException => self::INVALID_CREDENTIALS,
            $exception->getPrevious() instanceof AccountStatusException => self::ACCOUNT_STATUS,
            default => self::INVALID_CREDENTIALS,
        };
    }
}
