<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Security\EventListener\SignInAuditListener;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final readonly class SsoSessionStarter
{
    public const string FIREWALL = 'sso';
    public const string SIGNED_IN = 'signed_in';
    public const string TWO_FACTOR = 'two_factor';
    public const string TWO_FACTOR_ENROLMENT = 'two_factor_enrolment';
    public const string METHODS = 'two_factor_methods';
    public const string TRUSTED_DEVICE_DAYS = 'trusted_device_days';

    public function __construct(
        private AuthenticationSuccessHandlerInterface $successHandler,
        private TokenStorageInterface $tokenStorage,
        private UserCheckerInterface $userChecker,
    ) {
    }

    /**
     * @return array{string, list<Cookie>, array<string, string>}
     */
    public function start(Request $request, AbstractUser $user, string $provider): array
    {
        $this->userChecker->checkPreAuth($user);
        $token = new PostAuthenticationToken($user, self::FIREWALL, $user->getRoles());
        $this->userChecker->checkPostAuth($user, $token);
        $previous = $this->tokenStorage->getToken();
        $this->tokenStorage->setToken($token);
        $request->attributes->set(SignInAuditListener::SSO_PROVIDER_ATTRIBUTE, $provider);
        try {
            $response = $this->successHandler->onAuthenticationSuccess($request, $token);
        } finally {
            $request->attributes->remove(SignInAuditListener::SSO_PROVIDER_ATTRIBUTE);
            $this->tokenStorage->setToken($previous);
        }
        $cookies = $response->headers->getCookies();
        $names = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $cookies);
        $outcome = match (true) {
            \in_array(TwoFactorCookies::CHALLENGE, $names, true) => self::TWO_FACTOR,
            \in_array(TwoFactorCookies::ENROLMENT, $names, true) => self::TWO_FACTOR_ENROLMENT,
            default => self::SIGNED_IN,
        };

        return [$outcome, array_values($cookies), self::TWO_FACTOR === $outcome ? self::challenge((string) $response->getContent()) : []];
    }

    /**
     * @return array<string, string>
     */
    private static function challenge(string $content): array
    {
        $challenge = json_decode($content, true);
        $challenge = \is_array($challenge) && \is_array($challenge['twoFactor'] ?? null) ? $challenge['twoFactor'] : [];
        $query = [self::METHODS => implode(',', array_filter((array) ($challenge['methods'] ?? []), \is_string(...)))];
        if (\is_int($challenge['trustedDeviceDays'] ?? null)) {
            $query[self::TRUSTED_DEVICE_DAYS] = (string) $challenge['trustedDeviceDays'];
        }

        return $query;
    }
}
