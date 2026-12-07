<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\EventListener;

use Lexik\Bundle\JWTAuthenticationBundle\Response\JWTAuthenticationFailureResponse;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\UserResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\EventListener\Api\ApiEventListenerTrait;
use Silverback\ApiComponentsBundle\Mercure\MercureAuthorization;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

class AccessDeniedListener
{
    use ApiEventListenerTrait;

    public function __construct(
        private readonly MercureAuthorization $mercureAuthorization,
    ) {
    }

    public function onPostRespond(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $attributes = $this->getAttributes($request);
        if (
            !UserResourceMetadataCollectionFactory::isMeOperation($attributes['operation'] ?? null)
            || !($response = $event->getResponse()) instanceof JWTAuthenticationFailureResponse) {
            return;
        }
        $clearMercureCookie = $this->mercureAuthorization->getClearAuthorizationCookie();
        if (!$clearMercureCookie || !$request->cookies->has($clearMercureCookie->getName())) {
            return;
        }
        $response->headers->setCookie($clearMercureCookie);
    }
}
