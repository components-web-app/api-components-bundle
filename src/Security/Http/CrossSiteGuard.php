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

use Symfony\Component\HttpFoundation\Request;

final class CrossSiteGuard
{
    public const string ROUTE_ATTRIBUTE = '_cwa_cross_site';
    public const string JSON_ONLY = 'json_only';
    public const array JSON_ONLY_ROUTE_DEFAULTS = [self::ROUTE_ATTRIBUTE => self::JSON_ONLY];

    public static function isCrossSite(Request $request): bool
    {
        return 'cross-site' === strtolower((string) $request->headers->get('Sec-Fetch-Site'));
    }

    public static function refusesWithoutJson(Request $request): bool
    {
        return self::isCrossSite($request) && !AccountRequests::isJsonContentType($request);
    }

    public static function requiresJsonFromAnotherSite(Request $request): bool
    {
        return $request->isMethod('POST') && self::JSON_ONLY === $request->attributes->get(self::ROUTE_ATTRIBUTE);
    }
}
