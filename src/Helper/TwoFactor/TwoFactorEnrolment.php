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

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final readonly class TwoFactorEnrolment
{
    public function __construct(
        private AccountRequests $requests,
        private TwoFactorCookies $cookies,
        private SecondFactor $secondFactor,
    ) {
    }

    public function enrolling(Request $request): ?AbstractUser
    {
        $token = $this->enrolmentToken($request);

        return null === $token ? null : $this->requests->find($token['sub']);
    }

    public function enrollingOrSignedIn(Request $request): ?AbstractUser
    {
        return $this->enrolling($request) ?? $this->requests->signedInUser();
    }

    /**
     * @param array<array-key, mixed> $body
     */
    public function refuse(AbstractUser $user, array $body, Request $request): ?JsonResponse
    {
        if (!$this->requests->isPasswordValid($user, $body['password'] ?? null)) {
            return AccountRequests::passwordViolation($user, $body['password'] ?? null);
        }
        $factor = $body['code'] ?? null;
        $methods = $this->secondFactor->methods($user);
        if (null === $factor || '' === $factor) {
            return ProblemResponses::codeViolation($methods, false, 'code');
        }

        return null === $this->secondFactor->verify($user, $factor, $this->requests->sessionBinding(), $request) ? ProblemResponses::codeViolation($methods, true, 'code') : null;
    }

    public function refuseToEnrol(AbstractUser $user, Request $request): ?JsonResponse
    {
        if (null !== $this->enrolling($request)) {
            return null;
        }
        $body = AccountRequests::json($request);
        if ($user->isTwoFactorEnabled()) {
            return $this->refuse($user, $body, $request);
        }

        return $this->requests->isPasswordValid($user, $body['password'] ?? null) ? null : AccountRequests::passwordViolation($user, $body['password'] ?? null);
    }

    public function registrationBinding(Request $request, AbstractUser $user): string
    {
        $token = $this->enrolmentToken($request);

        return (null === $token ? $this->requests->sessionBinding() : 'enrolment:' . $token['n']) . '|stamp:' . $user->getTwoFactorStamp();
    }

    /**
     * @return array{sub: string, iat: int, exp: int, n: string, c: array<string, scalar>}|null
     */
    private function enrolmentToken(Request $request): ?array
    {
        $token = $this->cookies->readEnrolment($request);
        if (null === $token) {
            return null;
        }
        $user = $this->requests->find($token['sub']);

        return null !== $user && TwoFactorCookies::isCurrentFor($token, $user) ? $token : null;
    }
}
