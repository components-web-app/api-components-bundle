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
use Symfony\Contracts\Service\ResetInterface;

final class StepUp implements ResetInterface
{
    /** @var \WeakMap<AbstractUser, array<string, true>> */
    private \WeakMap $verified;

    public function __construct(
        private readonly SecondFactor $secondFactor,
        private readonly AccountRequests $requests,
        private readonly RequestStack $requestStack,
    ) {
        $this->verified = new \WeakMap();
    }

    public function actingUser(): ?AbstractUser
    {
        return $this->requests->signedInUser();
    }

    /**
     * @return array{methods: list<string>, wasSent: bool}|null
     */
    public function refusal(AbstractUser $user, #[\SensitiveParameter] mixed $factor): ?array
    {
        if (!$user->isTwoFactorEnabled()) {
            return null;
        }
        $methods = $this->secondFactor->methods($user);
        if (null === $factor || '' === $factor) {
            return ['methods' => $methods, 'wasSent' => false];
        }
        $key = hash('sha256', (string) json_encode($factor));
        if (isset($this->verified[$user][$key])) {
            return null;
        }
        $request = $this->requestStack->getMainRequest() ?? new Request();
        if (null === $this->secondFactor->verify($user, $factor, $this->requests->sessionBinding(), $request)) {
            return ['methods' => $methods, 'wasSent' => true];
        }
        $this->verified[$user] = [...($this->verified[$user] ?? []), $key => true];

        return null;
    }

    public function refuse(AbstractUser $user, #[\SensitiveParameter] mixed $factor): ?JsonResponse
    {
        $refusal = $this->refusal($user, $factor);

        return null === $refusal ? null : ProblemResponses::codeViolation($refusal['methods'], $refusal['wasSent']);
    }

    public function reset(): void
    {
        $this->verified = new \WeakMap();
    }
}
