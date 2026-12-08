<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;

final class ToolRequest
{
    private const string CALL_ATTRIBUTE = '_cwa_mcp_call';
    private const string READ_ATTRIBUTE = '_cwa_mcp_read';
    private const string REFUSED_LISTING_ATTRIBUTE = '_cwa_mcp_refused_listing';

    public static function mark(?Request $mainRequest, Request $subRequest): void
    {
        $mainRequest?->attributes->set(self::CALL_ATTRIBUTE, true);
        $subRequest->attributes->set(self::READ_ATTRIBUTE, true);
    }

    public static function isReadByTool(?Request $request): bool
    {
        return true === $request?->attributes->get(self::READ_ATTRIBUTE);
    }

    public static function getApiRequest(RequestStack $requestStack): ?Request
    {
        $mainRequest = $requestStack->getMainRequest();

        return true === $mainRequest?->attributes->get(self::CALL_ATTRIBUTE) ? $requestStack->getCurrentRequest() : $mainRequest;
    }

    public static function refuseListing(Request $request, string $iri): void
    {
        $request->attributes->set(self::REFUSED_LISTING_ATTRIBUTE, $iri);
    }

    public static function getRefusedListing(Request $request): ?string
    {
        return $request->attributes->get(self::REFUSED_LISTING_ATTRIBUTE);
    }
}
