<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Sso;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorCookies;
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

    public function __construct(
        private AuthenticationSuccessHandlerInterface $successHandler,
        private TokenStorageInterface $tokenStorage,
        private UserCheckerInterface $userChecker,
    ) {
    }

    /**
     * @return array{string, list<Cookie>}
     */
    public function start(Request $request, AbstractUser $user): array
    {
        $this->userChecker->checkPreAuth($user);
        $token = new PostAuthenticationToken($user, self::FIREWALL, $user->getRoles());
        $this->userChecker->checkPostAuth($user, $token);
        $previous = $this->tokenStorage->getToken();
        $this->tokenStorage->setToken($token);
        try {
            $cookies = $this->successHandler->onAuthenticationSuccess($request, $token)->headers->getCookies();
        } finally {
            $this->tokenStorage->setToken($previous);
        }
        $names = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $cookies);
        $outcome = match (true) {
            \in_array(TwoFactorCookies::CHALLENGE, $names, true) => self::TWO_FACTOR,
            \in_array(TwoFactorCookies::ENROLMENT, $names, true) => self::TWO_FACTOR_ENROLMENT,
            default => self::SIGNED_IN,
        };

        return [$outcome, array_values($cookies)];
    }
}
