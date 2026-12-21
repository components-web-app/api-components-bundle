<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Mcp;

use Cwa\ApiBundle\Mcp\SiteLinks;
use Cwa\ApiBundle\Mcp\ToolResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Response;

final class SiteLinksTest extends TestCase
{
    public static function paths(): iterable
    {
        yield 'a path' => ['https://www.example.com', '/contact', 'https://www.example.com/contact'];
        yield 'an origin with a trailing slash and a port' => ['http://localhost:3000/', '/shops/cardiff', 'http://localhost:3000/shops/cardiff'];
        yield 'letters outside ASCII are encoded, so the whole link can be clicked' => ['https://www.example.com', '/café/menu', 'https://www.example.com/caf%C3%A9/menu'];
    }

    #[DataProvider('paths')]
    public function test_a_draft_is_linked_at_the_front_end_with_who_can_open_it(string $origin, string $path, string $link): void
    {
        $response = (new SiteLinks($origin))->withLinkToDraft(new ToolResponse(new Response('', 201), ['first']), $path);

        self::assertSame(['first', 'Its link is ' . $link . ' and it opens only for someone signed in to the site who may edit drafts, until its route is live. Give people exactly this link.'], $response->notes);
    }

    public function test_the_site_address_is_given_with_how_to_make_a_link(): void
    {
        $response = (new SiteLinks('https://www.example.com/'))->withSiteAddress(new ToolResponse(new Response()));

        self::assertSame(['The site is at https://www.example.com. The link to a page is this address followed by the path of its route. Never use another address.'], $response->notes);
    }

    public function test_a_failed_call_gets_no_link_and_no_address(): void
    {
        $links = new SiteLinks('https://www.example.com');
        $failed = new ToolResponse(new Response('', 422));

        self::assertSame([], $links->withLinkToDraft($failed, '/contact')->notes);
        self::assertSame([], $links->withSiteAddress($failed)->notes);
    }

    public static function unusableOrigins(): iterable
    {
        yield 'none' => [null];
        yield 'an empty environment variable' => [''];
        yield 'not an origin' => ['https://www.example.com/shop'];
    }

    #[DataProvider('unusableOrigins')]
    public function test_a_site_with_no_front_end_address_gives_none(?string $origin): void
    {
        $links = new SiteLinks($origin);
        $response = new ToolResponse(new Response(), ['first']);

        self::assertSame(['first'], $links->withLinkToDraft($response, '/contact')->notes);
        self::assertSame(['first'], $links->withSiteAddress($response)->notes);
    }
}
