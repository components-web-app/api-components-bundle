<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\EventListener;

use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\AssistantToken;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Security\SignInChallenge;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInRouteLoader;
use Silverback\ApiComponentsBundle\Mcp\SignIn\SignInUrls;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

final readonly class SignInRequestListener
{
    public function __construct(
        private TokenStorageInterface $tokenStorage,
        private AuthorizationCheckerInterface $authorizationChecker,
        private SignInChallenge $challenge,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (SignInUrls::ENDPOINT_ROUTE !== $request->attributes->get('_route')) {
            return;
        }
        if (!$this->tokenStorage->getToken() instanceof AssistantToken) {
            $event->setResponse($this->challenge->create($request));
        } elseif (!$this->authorizationChecker->isGranted(SignInUrls::ROLE)) {
            $event->setResponse(new JsonResponse(['message' => 'Your account can no longer edit this site.'], 403, ['Cache-Control' => 'private, no-store']));
        }
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if ($event->getRequest()->attributes->has(SignInRouteLoader::ROUTE_ATTRIBUTE)) {
            $event->getResponse()->headers->set('Cache-Control', 'private, no-store');
        }
    }
}
