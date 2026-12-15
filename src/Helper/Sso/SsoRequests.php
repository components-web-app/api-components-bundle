<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Sso;

use Silverback\ApiComponentsBundle\Security\Http\AccountRequests;
use Silverback\ApiComponentsBundle\Security\Http\CrossSiteGuard;
use Silverback\ApiComponentsBundle\Security\Http\ProblemResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class SsoRequests
{
    public static function refusal(Request $request): ?JsonResponse
    {
        if (CrossSiteGuard::isCrossSite($request)) {
            return ProblemResponses::forbidden(ProblemResponses::CROSS_SITE, 'This request must come from the site itself.');
        }
        if (!AccountRequests::isJsonContentType($request)) {
            return ProblemResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 415, 'detail' => 'The content type must be application/json.'], 415, ['Content-Type' => 'application/problem+json']));
        }

        return null;
    }
}
