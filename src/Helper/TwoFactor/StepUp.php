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
use Symfony\Component\HttpFoundation\RequestStack;

final readonly class StepUp
{
    public function __construct(
        private SecondFactor $secondFactor,
        private AccountRequests $requests,
        private RequestStack $requestStack,
    ) {
    }

    public function actingUser(): ?AbstractUser
    {
        return $this->requests->signedInUser();
    }

    /**
     * @return list<string>|null
     */
    public function missingFactor(AbstractUser $user, #[\SensitiveParameter] mixed $factor): ?array
    {
        if (!$user->isTwoFactorEnabled() || (null !== $factor && '' !== $factor)) {
            return null;
        }

        return $this->secondFactor->methods($user);
    }

    /**
     * @return array{methods: list<string>, wasSent: bool}|null
     */
    public function refusal(AbstractUser $user, #[\SensitiveParameter] mixed $factor): ?array
    {
        $missing = $this->missingFactor($user, $factor);
        if (null !== $missing) {
            return ['methods' => $missing, 'wasSent' => false];
        }
        if (!$user->isTwoFactorEnabled()) {
            return null;
        }
        $request = $this->requestStack->getMainRequest() ?? new Request();
        if (null === $this->secondFactor->verify($user, $factor, $this->requests->sessionBinding(), $request)) {
            return ['methods' => $this->secondFactor->methods($user), 'wasSent' => true];
        }

        return null;
    }

    public function refuse(AbstractUser $user, #[\SensitiveParameter] mixed $factor): ?JsonResponse
    {
        $refusal = $this->refusal($user, $factor);

        return null === $refusal ? null : ProblemResponses::codeViolation($refusal['methods'], $refusal['wasSent']);
    }
}
