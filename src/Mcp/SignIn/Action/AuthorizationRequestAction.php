<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Action;

use Silverback\ApiComponentsBundle\Mcp\SignIn\AllowedHosts;
use Silverback\ApiComponentsBundle\Mcp\SignIn\AuthorizationRequests;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Connections;
use Silverback\ApiComponentsBundle\Mcp\SignIn\CsrfTokens;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\AssistantAuthorizationRequest;
use Silverback\ApiComponentsBundle\Mcp\SignIn\LiveChangesGrant;
use Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth\AssistantOAuthServer;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

final readonly class AuthorizationRequestAction
{
    private const string HOST_NOT_ALLOWED = 'host_not_allowed';

    public function __construct(
        private SignedInAdmin $admin,
        private AuthorizationRequests $requests,
        private AllowedHosts $allowedHosts,
        private Connections $connections,
        private CsrfTokens $csrfTokens,
        private AssistantOAuthServer $server,
        private LiveChangesGrant $liveChanges,
    ) {
    }

    public function read(Request $request, string $id): JsonResponse
    {
        $user = $this->admin->get();
        $authorizationRequest = $this->find($request, $id);
        if ($authorizationRequest->isRefused || !$this->allowedHosts->isAllowed($user, $authorizationRequest->redirectHost)) {
            $this->requests->refuse($authorizationRequest);

            return new JsonResponse(['id' => $id, 'status' => self::HOST_NOT_ALLOWED, 'redirectHost' => $authorizationRequest->redirectHost]);
        }

        return new JsonResponse([
            'id' => $id,
            'status' => 'pending',
            'clientName' => $authorizationRequest->clientName,
            'clientHost' => $authorizationRequest->clientHost,
            'redirectHost' => $authorizationRequest->redirectHost,
            'redirectUri' => $authorizationRequest->redirectUri,
            'permissions' => SignInUrls::PERMISSIONS,
            'liveChangesOffered' => $this->liveChanges->isOffered(),
            'expiresAt' => $authorizationRequest->expiresAt->format(\DATE_ATOM),
            'csrfToken' => $this->csrfTokens->forRequest($authorizationRequest, $user),
        ]);
    }

    public function decide(Request $request, string $id): JsonResponse
    {
        $user = $this->admin->get();
        $body = SignedInAdmin::json($request);
        $authorizationRequest = $this->find($request, $id);
        $isApproved = $body['approved'] ?? null;
        $csrfToken = $body['csrfToken'] ?? null;
        if (!\is_bool($isApproved) || !\is_string($csrfToken)) {
            throw new UnprocessableEntityHttpException('Send approved as a boolean and csrfToken as a string.');
        }
        if (!hash_equals($this->csrfTokens->forRequest($authorizationRequest, $user), $csrfToken)) {
            throw new AccessDeniedHttpException('The csrfToken is not valid.');
        }
        if ($authorizationRequest->isRefused || !$this->allowedHosts->isAllowed($user, $authorizationRequest->redirectHost)) {
            $this->requests->refuse($authorizationRequest);

            return new JsonResponse(['status' => self::HOST_NOT_ALLOWED, 'redirectHost' => $authorizationRequest->redirectHost], 409);
        }
        $refusal = $isApproved ? $this->liveChanges->refuse($user, $body) : null;
        if (null !== $refusal) {
            return $refusal;
        }
        if (!$this->requests->decide($authorizationRequest)) {
            throw new NotFoundHttpException();
        }

        return new JsonResponse(['redirectUrl' => $isApproved
            ? $this->server->approve($authorizationRequest, $this->connections->create($user, $authorizationRequest, true === ($body['liveChanges'] ?? false)))
            : $this->server->deny($authorizationRequest)]);
    }

    private function find(Request $request, string $id): AssistantAuthorizationRequest
    {
        $secret = $request->cookies->all()[AuthorizeAction::COOKIE_PREFIX . $id] ?? null;

        return $this->requests->findUndecided($id, \is_string($secret) ? $secret : null) ?? throw new NotFoundHttpException();
    }
}
