<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\TwoFactor\EventListener;

use Silverback\ApiComponentsBundle\Privacy\PersonalDataExportAction;
use Silverback\ApiComponentsBundle\Privacy\UserDeletionAction;
use Silverback\ApiComponentsBundle\Security\Session\SignOutEverywhereAction;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorRequests;
use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpKernel\Event\RequestEvent;

final class CrossSiteRequestListener
{
    public const string ROUTE_PREFIX = 'api_components_two_factor_';
    public const array ROUTES = [SignOutEverywhereAction::SELF_ROUTE, SignOutEverywhereAction::USER_ROUTE, PersonalDataExportAction::SELF_ROUTE, PersonalDataExportAction::USER_ROUTE, UserDeletionAction::SELF_ROUTE, UserDeletionAction::FORGET_ROUTE];

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        $route = $request->attributes->get('_route');
        if (
            !$event->isMainRequest()
            || !$request->isMethod('POST')
            || !\is_string($route)
            || (!str_starts_with($route, self::ROUTE_PREFIX) && !\in_array($route, self::ROUTES, true))
            || 'cross-site' !== $request->headers->get('Sec-Fetch-Site')
            || TwoFactorRequests::isJsonContentType($request)
        ) {
            return;
        }
        $event->setResponse(TwoFactorResponses::forbidden(TwoFactorResponses::CROSS_SITE, 'A cross-site request to this endpoint must send a JSON content type.'));
    }
}
