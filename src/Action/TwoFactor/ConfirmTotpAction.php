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
use Silverback\ApiComponentsBundle\Helper\TwoFactor\SecondFactor;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorEnrolment;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorManageResponses;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorSessionResponder;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorStore;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final readonly class ConfirmTotpAction
{
    public function __construct(
        private TwoFactorEnrolment $enrolment,
        private AccountRequests $requests,
        private TwoFactorSessionResponder $sessions,
        private TwoFactorStore $store,
        private SecondFactor $secondFactor,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $body = AccountRequests::json($request);
        $enrolling = $this->enrolment->enrolling($request);
        $user = $enrolling ?? $this->requests->signedInUser();
        if (null === $user) {
            return TwoFactorManageResponses::signIn();
        }
        if (StartTotpAction::isTotpOn($user)) {
            return TwoFactorManageResponses::alreadyOn();
        }
        $secret = $this->store->secret($user);
        if (null === $secret) {
            return ProblemResponses::violation('code', 'Start setting up two-factor sign-in first.');
        }
        $code = $body['code'] ?? null;
        if (null === $code || '' === $code) {
            return ProblemResponses::violation('code', 'Enter the code from your authenticator app.');
        }
        if (!$this->secondFactor->verifyTotpSecret($user, $secret, $code, $request)) {
            return ProblemResponses::violation('code', 'That code is not valid. Enter the code your authenticator app shows now.');
        }
        if ($user->isTwoFactorEnabled()) {
            $this->store->bumpStamp($user);
            $this->logger?->notice('An authenticator app was added by {username}.', ['username' => $user->getUsername()]);

            return ProblemResponses::private(new JsonResponse(null, 204));
        }

        return $this->sessions->turnOn($request, $user, null !== $enrolling);
    }
}
