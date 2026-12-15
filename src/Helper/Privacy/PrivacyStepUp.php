<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Privacy;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class PrivacyStepUp
{
    public function __construct(
        private AccountRequests $requests,
        private StepUp $stepUp,
    ) {
    }

    public function refusal(AbstractUser $caller, Request $request): ?Response
    {
        $body = AccountRequests::json($request);
        if (!$this->requests->isPasswordValid($caller, $body['password'] ?? null)) {
            return AccountRequests::passwordViolation($caller, $body['password'] ?? null);
        }

        return $this->stepUp->refuse($caller, $body[ProblemResponses::CODE_PROPERTY] ?? null);
    }
}
