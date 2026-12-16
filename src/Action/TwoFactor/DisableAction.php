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

use Psr\Log\LoggerInterface;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SessionIssuer;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorPolicy;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class DisableAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private AccountRequests $requests,
        private TwoFactorSessionResponder $responder,
        private SessionIssuer $sessions,
        private TwoFactorStore $store,
        private TwoFactorPolicy $policy,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }
        if (!$user->isTwoFactorEnabled()) {
            return ProblemResponses::private(new JsonResponse(null, 204));
        }
        if ($this->policy->isRequiredNow($user)) {
            return ProblemResponses::forbidden(ProblemResponses::REQUIRED, 'Two-factor sign-in is required for your account, so it cannot be turned off.');
        }
        $refusal = $this->enrolment->refuse($user, AccountRequests::json($request), $request);
        if (null !== $refusal) {
            return $refusal;
        }
        $this->store->disable($user);
        $this->sessions->expireAll($user);
        $this->logger?->notice('Two-factor sign-in was turned off by {username}.', ['username' => $user->getUsername()]);

        return $this->responder->withSession($request, new JsonResponse(null, 204), $user, false, false);
    }
}
