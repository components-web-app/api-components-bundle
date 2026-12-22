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

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\McpTool;
use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Helper\RichText\RichTextCleaner;
use Cwa\ApiBundle\Helper\SubRequest\SubRequestKernel;
use Cwa\ApiBundle\Mcp\ApiResource\AddComponent;
use Cwa\ApiBundle\Mcp\ApiResource\CreateComponentGroup;
use Cwa\ApiBundle\Mcp\ApiResource\CreatePage;
use Cwa\ApiBundle\Mcp\ApiResource\GetResource;
use Cwa\ApiBundle\Mcp\ApiResource\ListChanges;
use Cwa\ApiBundle\Mcp\ApiResource\ListPages;
use Cwa\ApiBundle\Mcp\ApiResource\ListRoutes;
use Cwa\ApiBundle\Mcp\ApiResource\MoveComponent;
use Cwa\ApiBundle\Mcp\ApiResource\PublishComponent;
use Cwa\ApiBundle\Mcp\ApiResource\ReorderComponentGroup;
use Cwa\ApiBundle\Mcp\ApiResource\RestoreVersion;
use Cwa\ApiBundle\Mcp\ApiResource\SetRouteLiveAt;
use Cwa\ApiBundle\Mcp\ApiResource\SetRouteLiveUntil;
use Cwa\ApiBundle\Mcp\ApiResource\UpdateComponent;
use Cwa\ApiBundle\Mcp\ApiResource\UpdatePage;
use Cwa\ApiBundle\Mcp\AssistantContext;
use Cwa\ApiBundle\Mcp\ContentApi;
use Cwa\ApiBundle\Mcp\InputCleaner;
use Cwa\ApiBundle\Mcp\PageDataComponents;
use Cwa\ApiBundle\Mcp\SiteLinks;
use Cwa\ApiBundle\Mcp\State\ContentToolsProcessor;
use Cwa\ApiBundle\Mcp\State\HistoryToolsProcessor;
use Cwa\ApiBundle\Mcp\State\LiveToolsProcessor;
use Cwa\ApiBundle\Mcp\State\ReadToolsProcessor;
use Cwa\ApiBundle\Mcp\ToolGate;
use Cwa\ApiBundle\Mcp\ToolRefusedException;
use Cwa\ApiBundle\Mcp\ToolRequest;
use Cwa\ApiBundle\Mcp\ToolResponse;
use Cwa\ApiBundle\Mcp\ToolRunner;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyImageComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\User;
use Mcp\Schema\Content\TextContent;
use Mcp\Schema\Result\CallToolResult;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;

#[CoversClass(ReadToolsProcessor::class)]
#[CoversClass(ContentToolsProcessor::class)]
#[CoversClass(LiveToolsProcessor::class)]
#[CoversClass(HistoryToolsProcessor::class)]
#[CoversClass(ToolRunner::class)]
#[CoversClass(ToolRequest::class)]
#[CoversClass(ToolResponse::class)]
final class ContentToolsTest extends ContentToolsTestCase
{
    private const string LISTING_NOTE = 'The listing of /users was refused: assistants can only read site content.';

    private ?Request $sent = null;
    private Response $response;
    private ?string $refusedListing = null;
    private ?string $frontEndOrigin = null;
    private RequestStack $requestStack;

    protected function setUp(): void
    {
        parent::setUp();
        $this->response = new Response('{"@id":"/saved"}', 201);
        $this->useMainRequest('/mcp');
    }

    public function test_the_lists_send_only_the_filters_given(): void
    {
        $this->tools()->call(new ListRoutes());
        self::assertSame(['GET', $this->iri(Route::class), ['page' => '1']], $this->sentQuery());

        $this->tools()->call(self::tool(ListPages::class, ['search' => 'a', 'isTemplate' => false, 'page' => 2]));
        self::assertSame(['GET', $this->iri(Page::class), ['search' => 'a', 'isTemplate' => '0', 'page' => '2']], $this->sentQuery());
    }

    public function test_the_change_history_is_listed_and_restored_through_its_own_endpoints(): void
    {
        $this->tools()->call(self::tool(ListChanges::class, ['resource' => '/a', 'kind' => 'update']));
        self::assertSame(['GET', '/_/change_history_entries', ['resource' => '/a', 'kind' => 'update', 'page' => '1']], $this->sentQuery());

        $this->tools()->call(self::tool(ListChanges::class, ['mine' => true, 'page' => 3]));
        self::assertSame(['GET', '/_/change_history_entries', ['mine' => 'true', 'page' => '3']], $this->sentQuery());
        $this->tools()->call(self::tool(ListChanges::class, ['mine' => false]));
        self::assertSame(['GET', '/_/change_history_entries', ['page' => '1']], $this->sentQuery());
        self::assertFalse(property_exists(ListChanges::class, 'user'));

        $this->tools()->call(self::tool(RestoreVersion::class, ['id' => '6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b']));
        $this->assertSent('POST', '/_/change_history_entries/6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b/restore', []);
        self::assertSame('application/ld+json', $this->sent->headers->get('Content-Type'));

        $this->tools()->call(self::tool(RestoreVersion::class, ['id' => '6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b', 'version' => 'before']));
        self::assertSame(['POST', '/_/change_history_entries/6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b/restore', ['version' => 'before']], $this->sentQuery());
    }

    public function test_a_restore_of_something_that_is_not_a_change_is_refused_before_anything_is_sent(): void
    {
        $this->assertNothingSent(404, 'There is no such change.', self::tool(RestoreVersion::class, ['id' => '../../users/1']), null);
    }

    public function test_the_change_history_tools_are_refused_when_the_history_is_off(): void
    {
        foreach ([new ListChanges(), self::tool(RestoreVersion::class, ['id' => '6f9a4b8e-2c1d-4e5f-8a9b-0c1d2e3f4a5b'])] as $tool) {
            $this->sent = null;
            try {
                $this->tools(false)->call($tool);
                self::fail('The call was not refused.');
            } catch (ToolRefusedException $exception) {
                self::assertSame(['The change history is not turned on for this site.', 404, null], [$exception->getMessage(), $exception->status, $exception->iri]);
            }
            self::assertNull($this->sent);
        }
    }

    public function test_only_content_is_read(): void
    {
        $iri = $this->iri(Page::class) . '/1';
        $this->tools()->call(self::tool(GetResource::class, ['iri' => $iri]));
        self::assertSame(['GET', $iri, []], $this->sentQuery());
        self::assertTrue(ToolRequest::isReadByTool($this->sent));

        $this->assertNothingSent(404, 'is not the @id', self::tool(GetResource::class, ['iri' => $this->iri(User::class) . '/1']), null);
    }

    /**
     * @return iterable<string, array{class-string, bool}>
     */
    public static function readClasses(): iterable
    {
        yield 'a page' => [Page::class, true];
        yield 'page data' => [PageDataWithComponent::class, true];
        yield 'a route' => [Route::class, true];
        yield 'a layout' => [Layout::class, false];
        yield 'a component' => [DummyComponent::class, false];
    }

    /**
     * @param class-string $class
     */
    #[DataProvider('readClasses')]
    public function test_reading_something_with_a_path_gives_the_site_address(string $class, bool $hasAddress): void
    {
        $this->frontEndOrigin = 'https://www.example.com';
        $this->response = new Response('{}');

        $notes = $this->tools()->call(self::tool(GetResource::class, ['iri' => $this->iri($class) . '/1']))->notes;

        self::assertCount($hasAddress ? 1 : 0, $notes);
        self::assertStringContainsString($hasAddress ? 'https://www.example.com' : '', $notes[0] ?? '');
    }

    public function test_a_page_is_always_created_on_a_draft_route(): void
    {
        $layout = $this->layout();
        $parent = $this->page();
        $parentData = new PageDataWithComponent();
        $parentData->page = $parent;
        $this->persist($parentData);
        $this->entityManager->flush();
        $arguments = ['reference' => 'r', 'title' => 'T', 'path' => '/p', 'layout' => $this->iri($layout), 'uiComponent' => 'Primary', 'uiClassNames' => ['a'], 'metaDescription' => 'm'];
        $expected = ['reference' => 'r', 'title' => 'T', 'metaDescription' => 'm', 'layout' => $this->iri($layout), 'uiComponent' => 'Primary', 'uiClassNames' => ['a'], 'parentPage' => null, 'parentPageData' => null, 'isTemplate' => false, 'isReachableWithoutRoute' => false, 'route' => ['path' => '/p', 'liveAt' => null]];

        $this->tools()->call(self::tool(CreatePage::class, $arguments));
        $this->assertSent('POST', $this->iri(Page::class), $expected);
        $this->tools()->call(self::tool(CreatePage::class, [...$arguments, 'parent' => $this->iri($parent)]));
        $this->assertSent('POST', $this->iri(Page::class), [...$expected, 'parentPage' => $this->iri($parent)]);
        $this->tools()->call(self::tool(CreatePage::class, [...$arguments, 'parent' => $this->iri($parentData)]));
        $this->assertSent('POST', $this->iri(Page::class), [...$expected, 'parentPageData' => $this->iri($parentData)]);

        $this->assertNothingSent(404, 'existing Layout.', self::tool(CreatePage::class, [...$arguments, 'layout' => $this->iri($parent)]), null);
        $this->assertNothingSent(404, 'existing Page or PageData.', self::tool(CreatePage::class, [...$arguments, 'parent' => $this->iri($layout)]), null);
    }

    public function test_a_group_is_created_only_where_visitors_cannot_see_it(): void
    {
        [$hidden, $live] = [$this->page(), $this->page()];
        $this->routeTo($live, new \DateTimeImmutable());
        $published = new DummyPublishableComponent();
        $group = $this->group('g');
        $hidden->addComponentGroup($group);
        $this->position($group, $published);
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));
        $unplaced = $this->persist(new DummyComponent());
        $this->entityManager->flush();

        $this->tools()->call(self::tool(CreateComponentGroup::class, ['owner' => $this->iri($hidden), 'name' => 'n', 'allowedComponents' => ['/a'], 'allowedComponentUi' => ['/a' => ['ui' => ['B']]], 'maxComponents' => 2]));
        $this->assertSent('POST', $this->iri(ComponentGroup::class), ['reference' => 'n_' . $this->iri($hidden), 'location' => $this->iri($hidden), 'pages' => [$this->iri($hidden)], 'allowedComponents' => ['/a'], 'allowedComponentUi' => ['/a' => ['ui' => ['B']]], 'maxComponents' => 2]);
        $this->tools()->call(self::tool(CreateComponentGroup::class, ['owner' => $this->iri($draft), 'name' => 'n']));
        $this->assertSent('POST', $this->iri(ComponentGroup::class), ['reference' => 'n_' . $this->iri($published), 'location' => $this->iri($published), 'components' => [$this->iri($published)], 'allowedComponents' => null, 'allowedComponentUi' => null, 'maxComponents' => null]);

        foreach ([$live, $unplaced] as $owner) {
            $this->assertNothingSent(409, 'a new component group has no draft', self::tool(CreateComponentGroup::class, ['owner' => $this->iri($owner), 'name' => 'n']), $this->iri($owner));
        }
    }

    public function test_a_component_is_added_as_a_draft_or_only_where_visitors_cannot_see_it(): void
    {
        [$hidden, $public] = [$this->pageGroup(), $this->group('public')];
        $this->entityManager->flush();
        $this->entityManager->refresh($hidden);
        $position = fn (ComponentGroup $group): array => ['componentPositions' => [['componentGroup' => $this->iri($group)]]];

        $this->tools()->call(self::tool(AddComponent::class, ['group' => $this->iri($hidden), 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'a']]));
        $this->assertSent('POST', $this->iri(DummyPublishableComponent::class), ['reference' => 'a', ...$position($hidden), 'publishedAt' => null]);
        $this->assertNothingSent(409, 'takes a place visitors see even while it is a draft', self::tool(AddComponent::class, ['group' => $this->iri($public), 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'a']]), $this->iri($public));
        $this->tools()->call(self::tool(AddComponent::class, ['group' => $this->iri($hidden), 'type' => 'DummyComponent']));
        $this->assertSent('POST', $this->iri(DummyComponent::class), $position($hidden));
        $this->tools()->call(self::tool(AddComponent::class, ['group' => $this->iri($hidden), 'type' => 'Collection', 'fields' => ['resourceIri' => $this->iri(Page::class)]]));
        $this->assertSent('POST', $this->iri(Collection::class), ['resourceIri' => $this->iri(Page::class), ...$position($hidden)]);

        $this->assertNothingSent(409, 'this type of component has no draft', self::tool(AddComponent::class, ['group' => $this->iri($public), 'type' => 'DummyComponent']), $this->iri($public));
        $this->assertNothingSent(422, 'These fields cannot be set: publishedAt.', self::tool(AddComponent::class, ['group' => $this->iri($hidden), 'type' => 'DummyPublishableComponent', 'fields' => ['publishedAt' => 'now']]), $this->iri($hidden));
        $this->assertNothingSent(403, 'does not list site content', self::tool(AddComponent::class, ['group' => $this->iri($hidden), 'type' => 'Collection', 'fields' => ['resourceIri' => $this->iri(User::class)]]), $this->iri($hidden));
        $this->isLive = true;
        $this->tools()->call(self::tool(AddComponent::class, ['group' => $this->iri($public), 'type' => 'DummyPublishableComponent']));
        $this->assertSent('POST', $this->iri(DummyPublishableComponent::class), [...$position($public), 'publishedAt' => null]);
        $this->isGranted = false;
        $this->assertNothingSent(403, 'You may not edit drafts', self::tool(AddComponent::class, ['group' => $this->iri($hidden), 'type' => 'DummyPublishableComponent']), $this->iri($hidden));
    }

    public function test_a_component_is_updated_as_a_draft_or_only_where_visitors_cannot_see_it(): void
    {
        [$hidden, $listing, $public] = [new DummyComponent(), (new Collection())->setResourceIri('/x'), $this->persist(new DummyComponent())];
        $group = $this->pageGroup();
        $this->position($group, $hidden);
        $this->position($group, $listing);
        [$publishable, $scheduled] = [$this->persist(new DummyPublishableComponent()), new DummyPublishableComponent()];
        $scheduled->setPublishedAt(new \DateTime('+1 day'));
        $this->persist($scheduled);
        $this->entityManager->flush();

        foreach ([$hidden, $publishable] as $component) {
            $this->tools()->call(self::tool(UpdateComponent::class, ['iri' => $this->iri($component), 'fields' => ['uiComponent' => 'A']]));
            $this->assertSent('PATCH', $this->iri($component), ['uiComponent' => 'A']);
        }

        $this->assertNothingSent(409, 'this type of component has no draft', self::tool(UpdateComponent::class, ['iri' => $this->iri($public)]), $this->iri($public));
        $this->assertNothingSent(409, 'scheduled to be published', self::tool(UpdateComponent::class, ['iri' => $this->iri($scheduled)]), $this->iri($scheduled));
        $this->assertNothingSent(403, 'does not list site content', self::tool(UpdateComponent::class, ['iri' => $this->iri($listing), 'fields' => ['resourceIri' => $this->iri(User::class)]]), $this->iri($listing));
        $this->assertNothingSent(422, 'These fields cannot be set: id.', self::tool(UpdateComponent::class, ['iri' => $this->iri($hidden), 'fields' => ['id' => 1]]), $this->iri($hidden));
        $this->isGranted = false;
        $this->assertNothingSent(403, 'You may not edit drafts', self::tool(UpdateComponent::class, ['iri' => $this->iri($publishable)]), $this->iri($publishable));
    }

    public function test_a_page_is_updated_only_where_visitors_cannot_see_it_unless_live_changes_are_allowed(): void
    {
        [$page, $live] = [$this->persist($this->page()), $this->persist($this->page())];
        $entry = new PageDataWithComponent();
        $entry->page = $page;
        $this->persist($entry);
        $this->routeTo($page, null);
        $this->routeTo($live, new \DateTimeImmutable('+1 day'));
        $this->entityManager->flush();

        $this->tools()->call(self::tool(UpdatePage::class, ['iri' => $this->iri($page), 'title' => 'New']));
        $this->assertSent('PATCH', $this->iri($page), ['title' => 'New']);
        $this->tools()->call(self::tool(UpdatePage::class, ['iri' => $this->iri($entry), 'title' => '', 'metaDescription' => 'About']));
        $this->assertSent('PATCH', $this->iri($entry), ['title' => '', 'metaDescription' => 'About']);

        $this->sent = null;
        $this->assertNothingSent(409, 'Visitors can see this page', self::tool(UpdatePage::class, ['iri' => $this->iri($live), 'title' => 'New']), $this->iri($live));
        $this->assertNothingSent(422, 'Send a title, a metaDescription or fields to change.', self::tool(UpdatePage::class, ['iri' => $this->iri($page)]), $this->iri($page));
        $this->assertNothingSent(422, 'A page has no fields of its own.', self::tool(UpdatePage::class, ['iri' => $this->iri($page), 'title' => 'New', 'fields' => ['reference' => 'a']]), $this->iri($page));
        $this->assertNothingSent(422, 'These fields cannot be set: route.', self::tool(UpdatePage::class, ['iri' => $this->iri($entry), 'fields' => ['route' => null]]), $this->iri($entry));
        $this->assertNothingSent(404, 'is not the @id of an existing', self::tool(UpdatePage::class, ['iri' => $this->iri($this->persist(new DummyComponent())), 'title' => 'New']), null);
    }

    public function test_a_copied_file_is_sent_in_the_same_write_as_the_fields(): void
    {
        $group = $this->pageGroup();
        $this->position($group, $target = new DummyImageComponent());
        $source = $this->image('photo.txt', 'photo');
        $this->entityManager->refresh($group);
        $this->response = new Response(json_encode(['@id' => $source]));
        $arguments = ['fields' => ['caption' => 'A'], 'copyFiles' => ['file' => ['from' => $source]]];
        $file = 'data:text/plain;base64,' . base64_encode('photo');

        $this->tools()->call(self::tool(AddComponent::class, ['group' => $this->iri($group), 'type' => 'DummyImageComponent', ...$arguments]));
        $this->assertSent('POST', $this->iri(DummyImageComponent::class), ['caption' => 'A', 'componentPositions' => [['componentGroup' => $this->iri($group)]], 'file' => $file]);

        $this->tools()->call(self::tool(UpdateComponent::class, ['iri' => $this->iri($target), ...$arguments]));
        $this->assertSent('PATCH', $this->iri($target), ['caption' => 'A', 'file' => $file]);
    }

    public function test_the_live_tools_are_refused_without_the_live_changes_permission(): void
    {
        $group = $this->group('public');
        $component = $this->persist(new DummyComponent());
        [$published] = $this->publishedWithDraft();
        $this->entityManager->flush();

        foreach ([
            self::tool(PublishComponent::class, ['iri' => $this->iri($published)]),
            self::tool(SetRouteLiveAt::class, ['iri' => '/x', 'liveAt' => 'now']),
            self::tool(SetRouteLiveUntil::class, ['iri' => '/x', 'liveUntil' => 'now']),
            self::tool(SetRouteLiveUntil::class, ['iri' => '/x', 'liveUntil' => null]),
            self::tool(MoveComponent::class, ['iri' => $this->iri($component)]),
            self::tool(ReorderComponentGroup::class, ['group' => $this->iri($group)]),
        ] as $tool) {
            $this->assertNothingSent(403, 'This needs the permission to make live changes', $tool, null);
        }
        $this->isLive = true;
        $this->isGranted = false;
        $this->assertNothingSent(403, 'This needs the permission to make live changes', self::tool(ReorderComponentGroup::class, ['group' => $this->iri($group)]), null);
    }

    public function test_with_the_live_changes_permission_the_live_tools_are_sent_and_public_places_are_written(): void
    {
        $this->isLive = true;
        $public = $this->group('public');
        $component = $this->persist(new DummyComponent());
        [$published, $draft] = $this->publishedWithDraft();
        $unpublished = $this->persist(new DummyPublishableComponent());
        $live = $this->persist((new DummyPublishableComponent())->setPublishedAt(new \DateTime('-1 day')));
        $this->entityManager->flush();
        $this->entityManager->refresh($published);

        foreach ([$published, $draft] as $either) {
            $this->tools()->call(self::tool(PublishComponent::class, ['iri' => $this->iri($either)]));
            $this->assertSent('PATCH', $this->iri($draft), ['publishedAt' => 'now']);
        }
        $this->tools()->call(self::tool(PublishComponent::class, ['iri' => $this->iri($unpublished), 'at' => '2030-01-01T00:00:00+00:00']));
        $this->assertSent('PATCH', $this->iri($unpublished), ['publishedAt' => '2030-01-01T00:00:00+00:00']);
        $this->assertNothingSent(409, 'no draft to publish', self::tool(PublishComponent::class, ['iri' => $this->iri($live)]), $this->iri($live));
        $this->assertNothingSent(409, 'no draft to publish', self::tool(PublishComponent::class, ['iri' => $this->iri($component)]), $this->iri($component));

        $route = $this->persist((new Route())->setPath('/route')->setName('route'));
        $this->entityManager->flush();
        $this->tools()->call(self::tool(SetRouteLiveUntil::class, ['iri' => $this->iri($route), 'liveUntil' => '2030-01-01T00:00:00+00:00']));
        $this->assertSent('PATCH', $this->iri($route), ['liveUntil' => '2030-01-01T00:00:00+00:00']);
        $this->tools()->call(self::tool(SetRouteLiveUntil::class, ['iri' => $this->iri($route), 'liveUntil' => null]));
        $this->assertSent('PATCH', $this->iri($route), ['liveUntil' => null]);
        $this->tools()->call(self::tool(SetRouteLiveUntil::class, ['iri' => $this->iri($route), 'liveUntil' => 'now']));
        self::assertSame(['liveUntil'], array_keys(json_decode((string) $this->sent->getContent(), true)));
        self::assertLessThanOrEqual(time(), strtotime(json_decode((string) $this->sent->getContent(), true)['liveUntil']));
        $this->tools()->call(self::tool(SetRouteLiveAt::class, ['iri' => $this->iri($route), 'liveAt' => null]));
        $this->assertSent('PATCH', $this->iri($route), ['liveAt' => null]);
        $this->assertNothingSent(404, '', self::tool(SetRouteLiveUntil::class, ['iri' => $this->iri($component), 'liveUntil' => null]), null);

        $this->tools()->call(self::tool(MoveComponent::class, ['iri' => $this->iri($component), 'from' => ['componentPosition' => '/p'], 'to' => ['componentGroup' => $this->iri($public)]]));
        $this->assertSent('POST', $this->iri($component) . '/move', ['from' => ['componentPosition' => '/p'], 'to' => ['componentGroup' => $this->iri($public)]]);
        $this->tools()->call(self::tool(ReorderComponentGroup::class, ['group' => $this->iri($public), 'componentPositions' => ['/b', '/a']]));
        $this->assertSent('PATCH', $this->iri($public) . '/order', ['componentPositions' => ['/b', '/a']]);
        $this->tools()->call(self::tool(UpdateComponent::class, ['iri' => $this->iri($component), 'fields' => ['uiComponent' => 'A']]));
        $this->assertSent('PATCH', $this->iri($component), ['uiComponent' => 'A']);
        $page = $this->persist($this->page());
        $this->routeTo($page, new \DateTimeImmutable('-1 day'));
        $this->entityManager->flush();
        $this->tools()->call(self::tool(UpdatePage::class, ['iri' => $this->iri($page), 'title' => 'New']));
        $this->assertSent('PATCH', $this->iri($page), ['title' => 'New']);
        $this->tools()->call(self::tool(AddComponent::class, ['group' => $this->iri($public), 'type' => 'DummyComponent']));
        $this->assertSent('POST', $this->iri(DummyComponent::class), ['componentPositions' => [['componentGroup' => $this->iri($public)]]]);
        $this->tools()->call(self::tool(CreateComponentGroup::class, ['owner' => $this->iri($component), 'name' => 'n']));
        $this->assertSame('POST', $this->sent->getMethod());
    }

    public function test_cleaned_values_are_sent_and_every_change_is_noted(): void
    {
        $component = $this->persist(new DummyPublishableComponent());
        $this->entityManager->flush();
        $tool = self::tool(UpdateComponent::class, ['iri' => $this->iri($component), 'fields' => ['reference' => '<b onclick="x">a</b>', 'uiComponent' => '<i id="x">a</i>']]);
        $this->refusedListing = '/users';

        $response = $this->tools()->call($tool);

        $this->assertSent('PATCH', $this->iri($component), ['reference' => '<b>a</b>', 'uiComponent' => '<i>a</i>']);
        self::assertSame('<b onclick="x">a</b>', $tool->fields['reference']);
        self::assertSame($this->response, $response->response);
        self::assertSame([self::LISTING_NOTE, 'Markup that is not allowed was removed or rewritten in: fields.reference, fields.uiComponent. Check the saved values.'], $response->notes);
    }

    public function test_anything_else_is_not_a_tool(): void
    {
        $this->expectExceptionObject(new \LogicException('stdClass is not a content tool.'));

        $this->tools()->call(new \stdClass());
    }

    public function test_each_processor_runs_only_the_tools_of_its_family(): void
    {
        $this->isLive = true;
        $refusals = [];
        foreach ($this->processors() as $processor) {
            try {
                $processor->call(new \stdClass());
            } catch (\LogicException $exception) {
                $refusals[] = $exception->getMessage();
            }
        }

        self::assertSame(['stdClass is not a read tool.', 'stdClass is not a content tool.', 'stdClass is not a live changes tool.', 'stdClass is not a change history tool.'], $refusals);
        self::assertNull($this->sent);
    }

    public function test_a_tool_result_carries_the_response_its_notes_and_what_is_logged(): void
    {
        $this->refusedListing = '/users';
        $result = $this->process(new ListPages(), ['page' => 1]);

        self::assertSame(['{"@id":"/saved"}', self::LISTING_NOTE], array_map(static fn (TextContent $content): string => $content->text, $result->content));
        self::assertFalse($result->isError);
        self::assertSame(['cwa.rocks/status' => 201, 'cwa.rocks/iri' => '/saved'], $result->meta);

        $this->refusedListing = null;
        $this->response = new Response('', 404);
        $result = $this->process(new ListPages());
        self::assertTrue($result->isError);
        self::assertSame(['cwa.rocks/status' => 404, 'cwa.rocks/iri' => null], $result->meta);
    }

    public function test_unknown_arguments_and_a_query_string_are_refused(): void
    {
        $result = $this->process(new ListPages(), ['page' => 1, 'publishedAt' => 'now', 'x' => 1]);
        self::assertSame('These arguments are not accepted: publishedAt, x.', $result->content[0]->text);
        self::assertTrue($result->isError);
        self::assertSame(['cwa.rocks/status' => 422, 'cwa.rocks/iri' => null], $result->meta);

        $this->useMainRequest('/mcp?published=true');
        $result = $this->process(new ListPages());
        self::assertSame('The MCP endpoint takes no query string.', $result->content[0]->text);
        self::assertSame(400, $result->meta['cwa.rocks/status']);
        self::assertNull($this->sent);
    }

    public function test_a_tool_called_through_another_server_is_refused_before_it_runs(): void
    {
        $result = $this->process(new ListPages(), route: '_mcp_endpoint_default');

        self::assertTrue($result->isError);
        self::assertSame('This tool runs only at the MCP endpoint of the site.', $result->content[0]->text);
        self::assertSame(403, $result->meta['cwa.rocks/status']);
        self::assertNull($this->sent);
    }

    public function test_the_api_request_is_the_main_request_unless_a_tool_is_called(): void
    {
        [$main, $sub] = [Request::create('/a'), Request::create('/b')];
        $stack = new RequestStack();
        self::assertNull(ToolRequest::getApiRequest($stack));
        $stack->push($main);
        $stack->push($sub);
        self::assertSame($main, ToolRequest::getApiRequest($stack));
        self::assertFalse(ToolRequest::isReadByTool($sub));
        self::assertFalse(ToolRequest::isReadByTool(null));

        ToolRequest::mark($main, $sub);
        self::assertSame($sub, ToolRequest::getApiRequest($stack));
        self::assertTrue(ToolRequest::isReadByTool($sub));
        self::assertFalse(ToolRequest::isReadByTool($main));
        self::assertNull(ToolRequest::getRefusedListing($sub));
    }

    private function useMainRequest(string $uri): void
    {
        $this->requestStack = new RequestStack();
        $this->requestStack->push(Request::create($uri, 'POST'));
    }

    private function process(object $tool, array $arguments = [], string $route = ToolGate::ENDPOINT_ROUTE): CallToolResult
    {
        $this->requestStack->getMainRequest()?->attributes->set('_route', $route);

        $tools = $this->processors();

        return $tools[ReadToolsProcessor::class]->process($tool, new McpTool(), [], ['mcp_data' => $arguments]);
    }

    /**
     * @return array<class-string, ReadToolsProcessor|ContentToolsProcessor|LiveToolsProcessor|HistoryToolsProcessor>
     */
    private function processors(bool $changeHistoryEnabled = true): array
    {
        $this->sent = null;
        $kernel = self::createStub(HttpKernelInterface::class);
        $kernel->method('handle')->willReturnCallback(function (Request $request): Response {
            $this->sent = $request;
            if (null !== $this->refusedListing) {
                ToolRequest::refuseListing($request, $this->refusedListing);
            }

            return $this->response;
        });
        $runner = new ToolRunner($this->requestStack, new ToolGate(new AssistantContext($this->requestStack, new TokenStorage()), false));
        $contentApi = new ContentApi(new SubRequestKernel($kernel), $this->requestStack, $this->registry, []);
        $iriResolver = $this->iriResolver();
        $publishableComponents = $this->publishableComponents();
        $liveChanges = $this->liveChanges();

        return [
            ReadToolsProcessor::class => new ReadToolsProcessor($runner, $contentApi, $iriResolver, $this->pageDataTypes(), new SiteLinks($this->frontEndOrigin)),
            ContentToolsProcessor::class => new ContentToolsProcessor(
                $runner,
                new InputCleaner(new RichTextCleaner()),
                $contentApi,
                $iriResolver,
                $this->componentFields(),
                $publishableComponents,
                $this->hiddenContentChecker(),
                $liveChanges,
                $this->fileCopies($contentApi),
                $this->pageDataTypes(),
                new PageDataComponents($contentApi, $iriResolver, $this->pageDataTypes(), $publishableComponents, $this->hiddenContentChecker(), $liveChanges),
                new SiteLinks($this->frontEndOrigin),
            ),
            LiveToolsProcessor::class => new LiveToolsProcessor($runner, $contentApi, $iriResolver, $publishableComponents, $liveChanges),
            HistoryToolsProcessor::class => new HistoryToolsProcessor($runner, $contentApi, $changeHistoryEnabled),
        ];
    }

    private function tools(bool $changeHistoryEnabled = true): object
    {
        $processors = $this->processors($changeHistoryEnabled);

        return new class($processors) {
            public function __construct(private readonly array $processors)
            {
            }

            public function call(object $tool): ToolResponse
            {
                $resource = (new \ReflectionClass($tool))->getAttributes(ApiResource::class)[0] ?? null;
                $processor = null === $resource ? ContentToolsProcessor::class : array_values($resource->newInstance()->getMcp())[0]->getProcessor();

                return $this->processors[$processor]->call($tool);
            }
        };
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private static function tool(string $class, array $arguments): object
    {
        $tool = new $class();
        foreach ($arguments as $name => $value) {
            $tool->{$name} = $value;
        }

        return $tool;
    }

    /**
     * @return array{DummyPublishableComponent, DummyPublishableComponent}
     */
    private function publishedWithDraft(): array
    {
        $published = $this->persist((new DummyPublishableComponent())->setPublishedAt(new \DateTime('-1 day')));
        $draft = $this->persist((new DummyPublishableComponent())->setPublishedResource($published));

        return [$published, $draft];
    }

    private function sentQuery(): array
    {
        return [$this->sent->getMethod(), $this->sent->getPathInfo(), $this->sent->query->all()];
    }

    private function assertSent(string $method, string $path, array $body): void
    {
        self::assertSame([$method, $path, []], $this->sentQuery());
        self::assertEquals($body, json_decode($this->sent->getContent(), true));
    }

    private function assertNothingSent(int $status, string $message, object $tool, ?string $iri): void
    {
        $tools = $this->tools();
        try {
            $tools->call($tool);
            self::fail('The call was not refused.');
        } catch (ToolRefusedException $exception) {
            self::assertStringContainsString($message, $exception->getMessage());
            self::assertSame([$status, $iri], [$exception->status, $exception->iri]);
        }
        self::assertNull($this->sent);
    }
}
