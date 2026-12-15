<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\TwoFactor;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecondFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SessionIssuer;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Security\EventListener\SignInAuditListener;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class SignInAction
{
    public function __construct(
        private TwoFactorCookies $cookies,
        private AccountRequests $requests,
        private SecondFactor $secondFactor,
        private Passkeys $passkeys,
        private SessionIssuer $sessions,
        private TwoFactorPolicy $policy,
    ) {
    }

    public function verify(Request $request): Response
    {
        [$user, $binding] = $this->challenged($request);
        if (null === $user) {
            return self::expired();
        }
        $body = AccountRequests::json($request);
        $factor = $body['code'] ?? null;
        if (null === $factor || '' === $factor) {
            return ProblemResponses::codeViolation($this->secondFactor->methods($user), false, 'code');
        }
        if (null === $this->secondFactor->verify($user, $factor, $binding, $request, AuditLog::SIGN_IN)) {
            return ProblemResponses::codeViolation($this->secondFactor->methods($user), true, 'code');
        }
        $provider = TwoFactorCookies::ssoProvider($this->cookies->readChallenge($request) ?? ['c' => []]);
        if (null !== $provider) {
            $request->attributes->set(SignInAuditListener::SSO_PROVIDER_ATTRIBUTE, $provider);
        }
        $response = $this->sessions->issue($user, true);
        $response->headers->setCookie($this->cookies->clearChallenge());
        $lifetime = $this->policy->trustedDeviceLifetime($user);
        if (true === ($body['trustDevice'] ?? false) && null !== $lifetime) {
            foreach ($this->cookies->trustedDevices($user, $lifetime) as $cookie) {
                $response->headers->setCookie($cookie);
            }
        }

        return $response;
    }

    public function passkeyOptions(Request $request): Response
    {
        if (!$this->passkeys->isEnabled()) {
            return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Passkeys are not set up for this site.'], 404, ['Content-Type' => 'application/problem+json']));
        }
        [$user, $binding] = $this->challenged($request);
        if (null === $user) {
            $user = $this->requests->signedInUser();
            $binding = $this->requests->sessionBinding();
        }
        if (null === $user || !$user->isTwoFactorEnabled()) {
            return self::expired();
        }

        return ProblemResponses::private(new JsonResponse($this->passkeys->requestOptions($user, $binding)));
    }

    /**
     * @return array{AbstractUser|null, string}
     */
    private function challenged(Request $request): array
    {
        $token = $this->cookies->readChallenge($request);
        if (null === $token) {
            return [null, ''];
        }
        $user = $this->requests->find($token['sub']);
        if (null === $user || !$user->isTwoFactorEnabled() || !TwoFactorCookies::isCurrentFor($token, $user)) {
            return [null, ''];
        }

        return [$user, 'challenge:' . $token['n']];
    }

    private static function expired(): JsonResponse
    {
        return ProblemResponses::unauthorized('The sign-in has expired. Sign in again.');
    }
}
