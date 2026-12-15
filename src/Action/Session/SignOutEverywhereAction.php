<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Action\Session;

use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Silverback\ApiComponentsBundle\Helper\Session\SignOutEverywhere;
use Silverback\ApiComponentsBundle\Helper\Sso\SsoProof;
use Silverback\ApiComponentsBundle\Helper\TwoFactor\TwoFactorCookies;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Silverback\ApiComponentsBundle\Security\Voter\UserManagementVoter;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class SignOutEverywhereAction
{
    public const string SELF_ROUTE = 'api_components_sign_out_everywhere';
    public const string SELF_PATH = '/me/sign_out_everywhere';
    public const string USER_ROUTE = 'api_components_user_sign_out_everywhere';
    public const string USER_PATH = '/users/{id}/sign_out_everywhere';

    public function __construct(
        private AccountRequests $requests,
        private AuthorizationCheckerInterface $authorizationChecker,
        private SignOutEverywhere $signOutEverywhere,
        private JWTCookieProvider $cookieProvider,
        private MercureAuthorization $mercureAuthorization,
        private TwoFactorCookies $twoFactorCookies,
        private ?SsoProof $ssoProof = null,
    ) {
    }

    public function self(): Response
    {
        $user = $this->requests->signedInUser();
        if (null === $user) {
            return ProblemResponses::unauthorized('Sign in to sign out everywhere.');
        }
        $this->signOutEverywhere->signOut($user);
        $response = ProblemResponses::private(new JsonResponse(null, 204));
        $response->headers->setCookie($this->cookieProvider->createCookie('x.x.x', null, 1));
        if (null !== $mercure = $this->mercureAuthorization->getClearAuthorizationCookie()) {
            $response->headers->setCookie($mercure);
        }
        $response->headers->setCookie($this->twoFactorCookies->clearChallenge());
        $response->headers->setCookie($this->twoFactorCookies->clearEnrolment());
        if (null !== $this->ssoProof) {
            $response->headers->setCookie($this->ssoProof->clear());
        }

        return $response;
    }

    public function user(string $id): Response
    {
        if (null === $this->requests->signedInUser()) {
            return ProblemResponses::unauthorized('Sign in to sign a user out everywhere.');
        }
        if (!$this->authorizationChecker->isGranted(AdminRoles::USER_ADMIN)) {
            return ProblemResponses::forbidden('user_admin_required', 'Only a user admin can sign a user out everywhere.');
        }
        $user = $this->requests->find($id, false);
        if (null === $user) {
            return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 404, 'detail' => 'Not Found'], 404, ['Content-Type' => 'application/problem+json']));
        }
        if (!$this->authorizationChecker->isGranted(UserManagementVoter::MANAGE_USER, $user)) {
            return ProblemResponses::forbidden('cannot_manage_user', 'You cannot manage this user.');
        }
        $this->signOutEverywhere->signOut($user);

        return ProblemResponses::private(new JsonResponse(null, 204));
    }
}
