<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Jwt;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTExpiredEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Event\JWTInvalidEvent;
use Lexik\Bundle\JWTAuthenticationBundle\Security\Http\Cookie\JWTCookieProvider;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\UserResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Silverback\ApiComponentsBundle\Security\Session\SessionEndedException;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class JWTClearTokenListener
{
    public function __construct(
        private readonly JWTCookieProvider $cookieProvider,
        private readonly MercureAuthorization $mercureAuthorization,
        private readonly ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory,
        private readonly ?CwaCollectorData $collectorData = null,
    ) {
    }

    public function onJwtInvalid(JWTInvalidEvent $event): void
    {
        if (null !== $ended = SessionEndedException::find($event->getException())) {
            $event->setResponse(TwoFactorResponses::private(new JsonResponse(
                ['title' => 'An error occurred', 'status' => Response::HTTP_UNAUTHORIZED, 'detail' => $ended->getMessage(), 'reason' => $ended->reason],
                Response::HTTP_UNAUTHORIZED,
                ['Content-Type' => 'application/problem+json'],
            )));
        }
        $this->clearJwtCookie($event->getResponse());
    }

    public function onJwtExpired(JWTExpiredEvent $event): void
    {
        $this->clearJwtCookie($event->getResponse());
    }

    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $request = $event->getRequest();
        if (!UserResourceMetadataCollectionFactory::isMeOperation($this->findOperation($request))) {
            return;
        }
        $response = $event->getResponse();
        if ($response->isSuccessful()) {
            return;
        }
        $clearCookie = $this->cookieProvider->createCookie('x.x.x', null, 1);
        $hasJwtCookie = $request->cookies->has($clearCookie->getName());
        if ($hasJwtCookie) {
            $response->headers->setCookie($clearCookie);
        }
        $clearMercureCookie = $this->mercureAuthorization->getClearAuthorizationCookie();
        if ($clearMercureCookie && ($hasJwtCookie || $request->cookies->has($clearMercureCookie->getName()))) {
            $response->headers->setCookie($clearMercureCookie);
        }
    }

    private function findOperation(Request $request): ?Operation
    {
        $resourceClass = $request->attributes->get('_api_resource_class');
        if (!\is_string($resourceClass)) {
            return null;
        }

        return $request->attributes->get('_api_operation')
            ?? $this->resourceMetadataCollectionFactory->create($resourceClass)->getOperation($request->attributes->get('_api_operation_name'));
    }

    private function clearJwtCookie(Response $response): void
    {
        $response->headers->setCookie($this->cookieProvider->createCookie('x.x.x', null, 1));
        if ($clearMercureCookie = $this->mercureAuthorization->getClearAuthorizationCookie()) {
            $response->headers->setCookie($clearMercureCookie);
        }
        $this->collectorData?->recordJwtCookieCleared();
    }
}
