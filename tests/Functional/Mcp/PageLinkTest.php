<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\Mcp;

use ApiPlatform\Test\Client;
use Cwa\ApiBundle\Fixture\CwaFixtureBuilder;
use Cwa\ApiBundle\Tests\Functional\FunctionalTestCase;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementPageData;
use Cwa\ApiBundle\Tests\Functional\Trait\ApiRequestTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\AuthenticationTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Cwa\ApiBundle\Tests\Functional\Trait\EmailTrait;

final class PageLinkTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CwaFixtureTrait;
    use EmailTrait;
    use McpTrait;

    private const string DRAFT = 'Its link is %s and it opens only for someone signed in to the site who may edit drafts, until its route is live. Give people exactly this link.';
    private const string SITE = 'The site is at https://www.example.com. The link to a page is this address followed by the path of its route. Never use another address.';

    public function test_the_assistant_is_given_real_links_to_what_it_creates_and_reads(): void
    {
        self::setEmailLinkDefaultOrigin('https://www.example.com');
        $client = self::createSite();
        $shops = self::callToolSuccessfully($client, 'list_pages', ['search' => 'shops'])['member'][0];

        $page = self::callTool($client, 'create_page', self::contactPage($shops));
        self::assertContains(\sprintf(self::DRAFT, 'https://www.example.com/contact'), self::notes($page));
        $visitor = static::createClient();
        self::assertSame(404, $visitor->request('GET', '/_/routes//contact')->getStatusCode());
        self::assertSame(404, $visitor->request('GET', '/_/resource_manifest//contact')->getStatusCode());

        $entry = self::callTool($client, 'create_page_data', ['type' => 'AnnouncementPageData', 'title' => 'Hampers', 'path' => '/shops/announcements/hampers', 'parent' => $shops['@id']]);
        self::assertContains(\sprintf(self::DRAFT, 'https://www.example.com/shops/announcements/hampers'), self::notes($entry));

        $refused = self::callTool($client, 'create_page', self::contactPage($shops));
        self::assertTrue($refused['result']['isError']);
        self::assertSame([], self::notes($refused));

        self::assertSame([self::SITE], self::notes(self::callTool($client, 'list_pages')));
        self::assertSame([self::SITE], self::notes(self::callTool($client, 'list_routes')));
        self::assertSame([self::SITE], self::notes(self::callTool($client, 'get_resource', ['iri' => $shops['@id']])));
        self::assertSame([self::SITE], self::notes(self::callTool($client, 'get_resource', ['iri' => $shops['route']])));
        self::assertSame([self::SITE], self::notes(self::callTool($client, 'get_resource', ['iri' => self::created($entry)])));
        self::assertSame([], self::notes(self::callTool($client, 'get_resource', ['iri' => $shops['layout']])));
        self::assertSame([], self::notes(self::callTool($client, 'list_page_data_types')));
    }

    public function test_a_site_with_no_front_end_address_leaves_links_out(): void
    {
        $client = self::createSite();
        $shops = self::callTool($client, 'list_pages', ['search' => 'shops']);

        $page = self::callTool($client, 'create_page', self::contactPage(json_decode($shops['result']['content'][0]['text'], true)['member'][0]));

        self::assertFalse($page['result']['isError']);
        self::assertSame([[], []], [self::notes($shops), self::notes($page)]);
    }

    private static function createSite(): Client
    {
        $client = self::createMcpClient();
        self::buildSite(static function (CwaFixtureBuilder $cwa): void {
            $cwa->layout('main', 'Main');
            $cwa->page('shops', 'Shop', 'main', route: '/shops')->title('Shops');
            $cwa->page('announcement', 'Announcement', 'main', isTemplate: true)->group('text', static function ($group): void {
                $group->pageDataPosition(AnnouncementPageData::class, 'text');
            });
        });
        self::loginToMcp($client);

        return $client;
    }

    /**
     * @param array<string, mixed> $like
     *
     * @return array<string, mixed>
     */
    private static function contactPage(array $like): array
    {
        return ['reference' => 'contact', 'title' => 'Contact', 'path' => '/contact', 'layout' => $like['layout'], 'uiComponent' => $like['uiComponent']];
    }

    /**
     * @param array<string, mixed> $message
     */
    private static function created(array $message): string
    {
        return json_decode($message['result']['content'][0]['text'], true)['@id'];
    }

    /**
     * @param array<string, mixed> $message
     *
     * @return list<string>
     */
    private static function notes(array $message): array
    {
        return array_column(\array_slice($message['result']['content'], 1), 'text');
    }
}
