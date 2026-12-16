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
use Silverback\ApiComponentsBundle\Security\EventListener\SignInAuditListener;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class TwoFactorSessionResponder
{
    public function __construct(
        private TwoFactorCookies $cookies,
        private TwoFactorStore $store,
        private SessionIssuer $sessions,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function turnOn(Request $request, AbstractUser $user, bool $isEnrolling): JsonResponse
    {
        $codes = $this->store->enable($user);
        $this->sessions->expireAll($user);
        $this->logger?->notice('Two-factor sign-in was turned on by {username}.', ['username' => $user->getUsername()]);
        $response = $this->withSession($request, new JsonResponse(['recoveryCodes' => $codes]), $user, true, $isEnrolling);
        if ($isEnrolling) {
            $response->headers->setCookie($this->cookies->clearEnrolment());
        }

        return $response;
    }

    public function withSession(Request $request, JsonResponse $response, AbstractUser $user, bool $isTwoFactorVerified, bool $isSignIn): JsonResponse
    {
        $provider = $isSignIn ? TwoFactorCookies::ssoProvider($this->cookies->readEnrolment($request) ?? ['c' => []]) : null;
        if (null !== $provider) {
            $request->attributes->set(SignInAuditListener::SSO_PROVIDER_ATTRIBUTE, $provider);
        }
        $session = $isSignIn ? $this->sessions->issue($user, $isTwoFactorVerified) : $this->sessions->reissue($request, $user, $isTwoFactorVerified);
        foreach ($session->headers->getCookies() as $cookie) {
            $response->headers->setCookie($cookie);
        }

        return ProblemResponses::private($response);
    }
}
