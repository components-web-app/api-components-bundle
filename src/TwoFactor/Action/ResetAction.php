<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor\Action;

use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Voter\UserManagementVoter;
use Silverback\ApiComponentsBundle\TwoFactor\StepUp;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorReset;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class ResetAction
{
    public function __construct(
        private TwoFactorRequests $requests,
        private AuthorizationCheckerInterface $authorizationChecker,
        private TwoFactorReset $reset,
        private StepUp $stepUp,
    ) {
    }

    public function __invoke(string $id, Request $request): Response
    {
        $admin = $this->requests->signedInUser();
        if (null === $admin) {
            return TwoFactorResponses::unauthorized('Sign in to reset two-factor sign-in.');
        }
        if (!$this->authorizationChecker->isGranted(AdminRoles::USER_ADMIN)) {
            return TwoFactorResponses::forbidden('user_admin_required', 'Only a user admin can reset two-factor sign-in.');
        }
        $user = $this->requests->find($id, false);
        if (null === $user) {
            return TwoFactorResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
        }
        if (!$this->authorizationChecker->isGranted(UserManagementVoter::MANAGE_USER, $user)) {
            return TwoFactorResponses::forbidden('cannot_manage_user', 'You cannot manage this user.');
        }
        if ((string) $user->getId() === (string) $admin->getId()) {
            return TwoFactorResponses::forbidden(TwoFactorResponses::USE_DISABLE, 'Turn off your own two-factor sign-in with your password and a second factor instead.');
        }
        if ($admin->isTwoFactorEnabled()) {
            $body = TwoFactorRequests::json($request);
            if (!$this->requests->isPasswordValid($admin, $body['password'] ?? null)) {
                return TwoFactorRequests::passwordViolation($admin, $body['password'] ?? null);
            }
            $refusal = $this->stepUp->refusal($admin, $body[TwoFactorResponses::CODE_PROPERTY] ?? null);
            if (null !== $refusal) {
                return TwoFactorResponses::codeViolation($refusal['methods'], $refusal['wasSent']);
            }
        }
        $this->reset->reset($user, $admin->getUsername());

        return TwoFactorResponses::private(new JsonResponse(null, 204));
    }
}
