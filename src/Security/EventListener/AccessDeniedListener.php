<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Security\EventListener;

use Cwa\ApiBundle\ApiPlatform\Metadata\Resource\UserResourceMetadataCollectionFactory;
use Cwa\ApiBundle\EventListener\Api\ApiEventListenerTrait;
use Cwa\ApiBundle\Mercure\MercureAuthorization;
use Lexik\Bundle\JWTAuthenticationBundle\Response\JWTAuthenticationFailureResponse;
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
