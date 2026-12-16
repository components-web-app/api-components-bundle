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

use Silverback\ApiComponentsBundle\Helper\TwoFactor\Passkeys;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class PasskeyCreationOptionsAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private Passkeys $passkeys,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $user = $this->enrolment->enrollingOrSignedIn($request);
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }
        if (!$this->passkeys->isEnabled()) {
            return TwoFactorManageResponses::noPasskeys();
        }
        $refusal = $this->enrolment->refuseToEnrol($user, $request);
        if (null !== $refusal) {
            return $refusal;
        }

        return ProblemResponses::private(new JsonResponse($this->passkeys->creationOptions($user, $this->enrolment->registrationBinding($request, $user))));
    }
}
