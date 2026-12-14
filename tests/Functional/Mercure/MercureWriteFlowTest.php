<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mercure;

use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Realtime\LastWriteResolver;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageDataWithParentTypedComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Stub\HubStub;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CacheTagsTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\MercureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\PublishableTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;
use Symfony\Component\Mercure\Update;

final class MercureWriteFlowTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CacheTagsTrait;
    use MercureTrait;
    use PublishableTrait;
    use SiteTrait;

    private const string CLIENT_ID = '0b9f7a3e-2c4d-4e5f-8a6b-7c8d9e0f1a2b';

    public function test_deleting_a_never_published_draft_publishes_its_deletes_under_the_plain_iri(): void
    {
        $client = static::createClient();
        $admin = self::loginAsAdmin($client);
        $iri = self::iriOf(self::createPublishable());
        HubStub::clearPublished();

        self::requestJsonLd($client, 'DELETE', $iri, null, [LastWriteResolver::HEADER => self::CLIENT_ID]);

        self::assertResponseStatusCodeSame(204);
        self::assertDeletesNameThePlainIri($iri, self::iriOf($admin));
    }

    public function test_discarding_the_draft_of_a_published_component_publishes_its_deletes_under_the_plain_iri(): void
    {
        $client = static::createClient();
        $admin = self::loginAsAdmin($client);
        [, $draft] = self::createPublishedWithDraft();
        $iri = self::iriOf($draft);
        HubStub::clearPublished();

        self::requestJsonLd($client, 'DELETE', $iri, null, [LastWriteResolver::HEADER => self::CLIENT_ID]);

        self::assertResponseStatusCodeSame(204);
        self::assertDeletesNameThePlainIri($iri, self::iriOf($admin));
    }

    public function test_creating_a_page_with_a_draft_route_publishes_no_public_delete(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $layout = self::iriOf(self::createLayout('flow-layout'));
        HubStub::clearPublished();

        $response = self::requestJsonLd($client, 'POST', '/_/pages', ['layout' => $layout, 'reference' => 'new-page', 'title' => 'New', 'uiComponent' => 'Primary', 'isTemplate' => false, 'route' => ['path' => '/new', 'liveAt' => null]], [LastWriteResolver::HEADER => self::CLIENT_ID]);

        self::assertResponseStatusCodeSame(201);
        $page = $response->toArray()['@id'];
        self::assertSame(['private ' . $page . '?draft=1'], self::updateShapes($page), self::describeMercureUpdates());
    }

    public function test_a_resource_created_and_updated_in_one_flush_is_published_once(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $group = self::iriOf(self::createComponentGroupWithComponents(1)['group']);
        HubStub::clearPublished();

        $response = self::requestJsonLd($client, 'POST', '/component/dummy_components', ['componentPositions' => [['componentGroup' => $group]]], [LastWriteResolver::HEADER => self::CLIENT_ID]);

        self::assertResponseStatusCodeSame(201);
        $position = $response->toArray()['componentPositions'][0];
        $position = \is_array($position) ? $position['@id'] : $position;
        self::assertSame(['public ' . $position, 'private ' . $position . '?draft=1'], self::updateShapes($position), self::describeMercureUpdates());
    }

    public function test_a_route_path_cascade_republishes_and_purges_every_page_and_page_data_whose_route_changed(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $layout = self::newLayout('cascade-layout');
        $parent = self::editablePage('cascade-parent', $layout);
        $child = self::editablePage('cascade-child', $layout);
        $child->setParentPage($parent);
        $template = self::newPage('cascade-template', true);
        $pageData = new PageDataWithParentTypedComponent();
        $pageData->page = $template;
        $pageData->setParentPage($parent);
        $parentRoute = self::newRoute('/cascade')->setPage($parent);
        self::persistAndFlush($layout, $parent, $child, $template, $pageData, $parentRoute, self::newRoute('/cascade/child')->setPage($child), self::newRoute('/cascade/data')->setPageData($pageData));
        $pages = [self::iriOf($parent) => '/cascade-renamed', self::iriOf($child) => '/cascade-renamed/child', self::iriOf($pageData) => '/cascade-renamed/data'];
        HubStub::clearPublished();

        self::requestJsonLd($client, 'PATCH', self::iriOf($parentRoute), ['path' => '/cascade-renamed', 'cascadeChildPaths' => true], [LastWriteResolver::HEADER => self::CLIENT_ID]);

        self::assertResponseStatusCodeSame(200);
        self::assertEachPublishedOnceWithItsNewRoute($pages);
    }

    public function test_moving_a_page_republishes_it_and_its_descendants_once_with_their_new_routes(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);
        $layout = self::newLayout('move-layout');
        $target = self::editablePage('move-target', $layout);
        $moved = self::editablePage('move-moved', $layout);
        $child = self::editablePage('move-child', $layout);
        $child->setParentPage($moved);
        self::persistAndFlush($layout, $target, $moved, $child, self::newRoute('/target')->setPage($target), self::newRoute('/moved')->setPage($moved), self::newRoute('/moved/child')->setPage($child));
        $pages = [self::iriOf($moved) => '/target/moved', self::iriOf($child) => '/target/moved/child'];
        HubStub::clearPublished();

        self::requestJsonLd($client, 'PATCH', self::iriOf($moved), ['parentPage' => self::iriOf($target)], [LastWriteResolver::HEADER => self::CLIENT_ID]);

        self::assertResponseStatusCodeSame(200);
        self::assertEachPublishedOnceWithItsNewRoute($pages);
    }

    private static function editablePage(string $reference, Layout $layout): Page
    {
        $page = self::newPage($reference);
        $page->uiComponent = 'CwaPagePrimary';
        $page->layout = $layout;

        return $page;
    }

    /**
     * @param array<string, string> $pages
     */
    private static function assertEachPublishedOnceWithItsNewRoute(array $pages): void
    {
        $purged = self::purgedCacheTags();
        foreach ($pages as $iri => $path) {
            self::assertSame(['public ' . $iri, 'private ' . $iri . '?draft=1'], self::updateShapes($iri), self::describeMercureUpdates());
            $route = self::iriOf(self::routeAt($path));
            foreach (self::mercureUpdatesFor($iri) as $update) {
                self::assertSame($route, self::mercureUpdateData($update)['route'] ?? null, self::describeMercureUpdates());
            }
            self::assertContains($iri, $purged);
        }
    }

    private static function assertDeletesNameThePlainIri(string $iri, string $admin): void
    {
        $updates = self::mercureUpdatesFor($iri);
        self::assertCount(2, $updates, self::describeMercureUpdates());
        self::assertSame(['@id' => $iri], self::mercureUpdateData($updates[0]));
        $echo = self::mercureUpdateData($updates[1]);
        self::assertSame(['@id' => $iri, '_metadata' => ['deleted' => true, 'lastWrite' => ['clientId' => self::CLIENT_ID, 'userId' => $admin, 'at' => $echo['_metadata']['lastWrite']['at'] ?? null]]], $echo);
    }

    /**
     * @return list<string>
     */
    private static function updateShapes(string $iri): array
    {
        return array_map(static fn (Update $update): string => ($update->isPrivate() ? 'private ' : 'public ') . implode(', ', self::mercureTopicsWithoutOrigin($update)), self::mercureUpdatesFor($iri));
    }
}
