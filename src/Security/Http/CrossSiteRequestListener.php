<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\Http;

use Symfony\Component\HttpKernel\Event\RequestEvent;

final class CrossSiteRequestListener
{
    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !CrossSiteGuard::requiresJsonFromAnotherSite($request) || !CrossSiteGuard::refusesWithoutJson($request)) {
            return;
        }
        $event->setResponse(ProblemResponses::forbidden(ProblemResponses::CROSS_SITE, 'A cross-site request to this endpoint must send a JSON content type.'));
    }
}
