<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Sso;

use Silverback\ApiComponentsBundle\TwoFactor\TwoFactorResponses;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

final class SsoRequests
{
    public const string CROSS_SITE = 'cross_site';

    public static function refusal(Request $request): ?JsonResponse
    {
        if ('cross-site' === strtolower((string) $request->headers->get('Sec-Fetch-Site'))) {
            return TwoFactorResponses::forbidden(self::CROSS_SITE, 'This request must come from the site itself.');
        }
        if (1 !== preg_match('~\Aapplication/(?:ld\+)?json\s*(?:;|\z)~i', (string) $request->headers->get('Content-Type'))) {
            return TwoFactorResponses::private(new JsonResponse(['title' => 'An error occurred', 'status' => 415, 'detail' => 'The content type must be application/json.'], 415, ['Content-Type' => 'application/problem+json']));
        }

        return null;
    }
}
