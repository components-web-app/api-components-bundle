<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\Helper\RefererUrlResolver;

final readonly class SiteLinks
{
    public function __construct(private ?string $frontEndOrigin)
    {
    }

    public function withLinkToDraft(ToolResponse $response, string $path): ToolResponse
    {
        $origin = $this->origin($response);
        $path = preg_replace_callback('/[^\x00-\x7F]+/', static fn (array $match): string => rawurlencode($match[0]), $path);

        return null === $origin ? $response : $response->withNote(\sprintf('Its link is %s%s and it opens only for someone signed in to the site who may edit drafts, until its route is live. Give people exactly this link.', $origin, $path));
    }

    public function withSiteAddress(ToolResponse $response): ToolResponse
    {
        $origin = $this->origin($response);

        return null === $origin ? $response : $response->withNote(\sprintf('The site is at %s. The link to a page is this address followed by the path of its route. Never use another address.', $origin));
    }

    private function origin(ToolResponse $response): ?string
    {
        return $response->response->isSuccessful() ? RefererUrlResolver::normaliseOrigin((string) $this->frontEndOrigin) : null;
    }
}
