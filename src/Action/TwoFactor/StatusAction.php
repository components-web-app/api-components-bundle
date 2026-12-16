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
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecondFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class StatusAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private TwoFactorStore $store,
        private SecondFactor $secondFactor,
        private Passkeys $passkeys,
        private TwoFactorPolicy $policy,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $user = $this->enrolment->enrollingOrSignedIn($request);
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }

        return ProblemResponses::private(new JsonResponse([
            'enabled' => $user->isTwoFactorEnabled(),
            'methods' => $this->secondFactor->methods($user),
            'enrolMethods' => $this->secondFactor->enrolMethods($user),
            'required' => $this->policy->isRequired($user),
            'recoveryCodesRemaining' => $user->isTwoFactorEnabled() ? $this->store->recoveryCodeCount($user) : 0,
            'passkeysAvailable' => $this->passkeys->isEnabled(),
            'passkeys' => array_map(TwoFactorManageResponses::passkey(...), $this->store->passkeys($user)),
            'trustedDeviceDays' => null === ($lifetime = $this->policy->trustedDeviceLifetime($user)) ? null : intdiv($lifetime, 86400),
            'setupSkipDays' => $this->policy->setupSkipDays(),
            'setupSkip' => $this->policy->setupSkip($user),
            'canSkipSetup' => $this->policy->canSkipSetup($user),
            'setupSkipDeadlineEnforced' => $this->policy->isSetupSkipDeadlineEnforced(),
        ]));
    }
}
