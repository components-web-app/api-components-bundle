<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\Privacy;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\LastSuperAdminStateProcessor;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Privacy\ErasedUser;
use Silverback\ApiComponentsBundle\Helper\Privacy\PrivacyStepUp;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserDeleter;
use Silverback\ApiComponentsBundle\Helper\Privacy\UserErasure;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Security\Voter\UserManagementVoter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class UserDeletionAction
{
    public const string SELF_ROUTE = 'api_components_delete_self';
    public const string SELF_PATH = '/me/delete';
    public const string FORGET_ROUTE = 'api_components_user_forget';
    public const string FORGET_PATH = '/users/{id}/forget';
    public const string USE_SELF_DELETE = 'use_self_delete';

    public function __construct(
        private AccountRequests $requests,
        private AuthorizationCheckerInterface $authorizationChecker,
        private PrivacyStepUp $stepUp,
        private UserDeleter $deleter,
        private UserErasure $erasure,
        private AuditLog $auditLog,
        private TwoFactorCookies $twoFactorCookies,
        private JWTCookieProvider $cookieProvider,
        private bool $selfDeleteEnabled = true,
        private ?MercureAuthorization $mercureAuthorization = null,
        private ?SsoProof $ssoProof = null,
    ) {
    }

    public function self(Request $request): Response
    {
        if (!$this->selfDeleteEnabled) {
            return self::notFound();
        }
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return ProblemResponses::unauthorized('Sign in to delete your account.');
        }
        $refusal = $this->stepUp->refusal($user, $request);
        if (null !== $refusal) {
            return $refusal;
        }
        if (!$this->deleter->delete($user)) {
            return self::lastSuperAdmin();
        }
        $response = ProblemResponses::private(new JsonResponse(null, 204));
        $response->headers->setCookie($this->cookieProvider->createCookie('x.x.x', null, 1));
        if (null !== $mercure = $this->mercureAuthorization?->getClearAuthorizationCookie()) {
            $response->headers->setCookie($mercure);
        }
        $response->headers->setCookie($this->twoFactorCookies->clearChallenge());
        $response->headers->setCookie($this->twoFactorCookies->clearEnrolment());
        if (null !== $this->ssoProof) {
            $response->headers->setCookie($this->ssoProof->clear());
        }

        return $response;
    }

    public function forget(string $id, Request $request): Response
    {
        $caller = $this->requests->signedInUser();
        if (null === $caller) {
            return ProblemResponses::unauthorized('Sign in to forget a user.');
        }
        if (!$this->authorizationChecker->isGranted(AdminRoles::USER_ADMIN)) {
            return ProblemResponses::forbidden('user_admin_required', 'Only a user admin can forget a user.');
        }
        $user = $this->requests->find($id, false);
        if (null === $user && !Uuid::isValid($id)) {
            return self::notFound();
        }
        if (null !== $user && !$this->authorizationChecker->isGranted(UserManagementVoter::MANAGE_USER, $user)) {
            return ProblemResponses::forbidden('cannot_manage_user', 'You cannot manage this user.');
        }
        if (null !== $user && (string) $user->getId() === (string) $caller->getId()) {
            return ProblemResponses::forbidden(self::USE_SELF_DELETE, 'Delete your own account instead.');
        }
        $refusal = $this->stepUp->refusal($caller, $request);
        if (null !== $refusal) {
            return $refusal;
        }
        if (null === $user) {
            $erased = $this->erasure->deletedUser($id);
        } else {
            $erased = ErasedUser::of($user, $this->auditLog->iri($user));
            if (!$this->deleter->delete($user)) {
                return self::lastSuperAdmin();
            }
        }
        $this->erasure->forget($erased);
        $this->auditLog->record(AuditLog::USER_FORGOTTEN);

        return ProblemResponses::private(new JsonResponse(null, 204));
    }

    private static function notFound(): Response
    {
        return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
    }

    private static function lastSuperAdmin(): Response
    {
        return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 422, 'detail' => LastSuperAdminStateProcessor::MESSAGE, 'violations' => [['propertyPath' => '', 'message' => LastSuperAdminStateProcessor::MESSAGE, 'code' => null]]], 422, ['Content-Type' => 'application/problem+json']));
    }
}
