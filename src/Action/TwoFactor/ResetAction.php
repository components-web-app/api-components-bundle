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

use Cwa\ApiBundle\Helper\TwoFactor\StepUp;
use Cwa\ApiBundle\Helper\TwoFactor\TwoFactorReset;
use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Security\Http\AccountRequests;
use Cwa\ApiBundle\Security\Http\ProblemResponses;
use Cwa\ApiBundle\Security\Voter\UserManagementVoter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class ResetAction
{
    public function __construct(
        private AccountRequests $requests,
        private AuthorizationCheckerInterface $authorizationChecker,
        private TwoFactorReset $reset,
        private StepUp $stepUp,
    ) {
    }

    public function __invoke(string $id, Request $request): Response
    {
        $admin = $this->requests->signedInUser();
        if (null === $admin) {
            return ProblemResponses::unauthorized('Sign in to reset two-factor sign-in.');
        }
        if (!$this->authorizationChecker->isGranted(AdminRoles::USER_ADMIN)) {
            return ProblemResponses::forbidden('user_admin_required', 'Only a user admin can reset two-factor sign-in.');
        }
        $user = $this->requests->find($id, false);
        if (null === $user) {
            return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
        }
        if (!$this->authorizationChecker->isGranted(UserManagementVoter::MANAGE_USER, $user)) {
            return ProblemResponses::forbidden('cannot_manage_user', 'You cannot manage this user.');
        }
        if ((string) $user->getId() === (string) $admin->getId()) {
            return ProblemResponses::forbidden(ProblemResponses::USE_DISABLE, 'Turn off your own two-factor sign-in with your password and a second factor instead.');
        }
        if ($admin->isTwoFactorEnabled()) {
            $body = AccountRequests::json($request);
            if (!$this->requests->isPasswordValid($admin, $body['password'] ?? null)) {
                return AccountRequests::passwordViolation($admin, $body['password'] ?? null);
            }
            $refusal = $this->stepUp->refusal($admin, $body[ProblemResponses::CODE_PROPERTY] ?? null);
            if (null !== $refusal) {
                return ProblemResponses::codeViolation($refusal['methods'], $refusal['wasSent']);
            }
        }
        $this->reset->reset($user, $admin->getUsername());

        return ProblemResponses::private(new JsonResponse(null, 204));
    }
}
