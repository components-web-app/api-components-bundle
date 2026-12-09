<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Privacy;

use Silverback\ApiComponentsBundle\Entity\User\AbstractUser;
use Silverback\ApiComponentsBundle\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class PrivacyStepUp
{
    public function __construct(
        private TwoFactorRequests $requests,
        private StepUp $stepUp,
    ) {
    }

    public function refusal(AbstractUser $caller, Request $request): ?Response
    {
        $body = TwoFactorRequests::json($request);
        if (!$this->requests->isPasswordValid($caller, $body['password'] ?? null)) {
            return TwoFactorRequests::passwordViolation($caller, $body['password'] ?? null);
        }

        return $this->stepUp->refuse($caller, $body[TwoFactorResponses::CODE_PROPERTY] ?? null);
    }
}
