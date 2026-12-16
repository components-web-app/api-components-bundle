<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Security;

use Cwa\ApiBundle\Entity\User\AbstractUser;
use Cwa\ApiBundle\Helper\TwoFactor\SecondFactor;
use Cwa\ApiBundle\Helper\TwoFactor\SessionIssuer;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorCookies;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorPolicy;
use Cwa\ApiBundle\Security\EventListener\SignInAuditListener;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

final readonly class TwoFactorAuthenticationSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private AuthenticationSuccessHandlerInterface $inner,
        private TwoFactorPolicy $policy,
        private SecondFactor $secondFactor,
        private TwoFactorCookies $cookies,
        private SessionIssuer $sessions,
    ) {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $user = $token->getUser();
        if (!$user instanceof AbstractUser) {
            return $this->inner->onAuthenticationSuccess($request, $token);
        }
        if ($user->isTwoFactorEnabled()) {
            if (null !== $this->policy->trustedDeviceLifetime($user) && $this->cookies->isTrustedDevice($request, $user)) {
                return $this->sessions->issue($user, true);
            }
            $response = ProblemResponses::challenge($this->secondFactor->methods($user), $this->policy->trustedDeviceDays($user));
            $response->headers->setCookie($this->cookies->challenge($user, self::ssoProvider($request)));

            return $response;
        }
        if ($this->policy->isRequiredNow($user)) {
            $response = ProblemResponses::forbidden(ProblemResponses::ENROLMENT_REQUIRED, 'Set up two-factor sign-in to continue.');
            $response->headers->setCookie($this->cookies->enrolment($user, self::ssoProvider($request)));

            return $response;
        }

        return $this->inner->onAuthenticationSuccess($request, $token);
    }

    private static function ssoProvider(Request $request): ?string
    {
        $provider = $request->attributes->get(SignInAuditListener::SSO_PROVIDER_ATTRIBUTE);

        return \is_string($provider) ? $provider : null;
    }
}
