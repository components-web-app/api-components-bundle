<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Action\TwoFactor;

use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorStore;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class RecoveryCodesAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private AccountRequests $requests,
        private TwoFactorStore $store,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }
        if (!$user->isTwoFactorEnabled()) {
            return TwoFactorManageResponses::off();
        }
        $refusal = $this->enrolment->refuse($user, AccountRequests::json($request), $request);
        if (null !== $refusal) {
            return $refusal;
        }

        return ProblemResponses::private(new JsonResponse(['recoveryCodes' => $this->store->replaceRecoveryCodes($user)]));
    }
}
