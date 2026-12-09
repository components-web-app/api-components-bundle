<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Mcp;

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Fixture\CwaFixtureBuilder;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\CwaFixtureTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\PublishableTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

class PublicContentSafetyTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuthenticationTrait;
    use CwaFixtureTrait;
    use McpTrait;
    use PublishableTrait;
    use SiteTrait;

    public static function placements(): iterable
    {
        yield 'a draft route' => [null, '/place', false, true];
        yield 'a live route' => ['-1 day', '/place', false, false];
        yield 'a scheduled route' => ['+1 day', '/place', false, false];
        yield 'a live route only members can read' => ['-1 day', '/user-area/place', false, false];
        yield 'a draft route with a live child page' => [null, '/place', true, false];
    }

    #[DataProvider('placements')]
    public function test_a_component_without_drafts_is_written_only_where_no_visitor_can_see_it(?string $liveAt, string $path, bool $hasLiveChild, bool $isAllowed): void
    {
        $client = self::createMcpClient();
        self::buildSite(static function (CwaFixtureBuilder $cwa) use ($liveAt, $path): void {
            $cwa->layout('main', 'Main');
            $page = $cwa->page('place', 'Primary', 'main', route: $path);
            $page->title('Place')->liveAt(null === $liveAt ? null : new \DateTimeImmutable($liveAt));
            $page->group('primary', static function ($group): void {
                $group->add(new DummyHtmlContent());
            });
        });
        if ($hasLiveChild) {
            $child = self::newPage('child');
            $child->setParentPage(self::page('place'));
            $child->layout = self::page('place')->layout;
            $route = self::newRoute($path . '/child');
            $child->setRoute($route);
            self::persistAndFlush($child->layout, $route, $child);
        }
        self::loginToMcp($client);
        $component = self::iriOf(self::getEntityManager()->getRepository(DummyHtmlContent::class)->findOneBy([]));
        $page = self::iriOf(self::page('place'));
        $group = self::iriOf(self::getEntityManager()->getRepository(ComponentGroup::class)->findOneBy([]));
        $calls = [
            ['update_component', ['iri' => $component, 'fields' => ['html' => 'Cardiff']]],
            ['add_component', ['group' => $group, 'type' => 'DummyHtmlContent', 'fields' => ['html' => 'Cardiff']]],
            ['create_component_group', ['owner' => $page, 'name' => 'secondary']],
            ['create_component_group', ['owner' => $component, 'name' => 'nested']],
        ];

        foreach ($calls as [$tool, $arguments]) {
            if ($isAllowed) {
                self::callToolSuccessfully($client, $tool, $arguments);
            } else {
                self::assertToolRefuses('Visitors can see this place', $client, $tool, $arguments);
            }
        }

        self::assertSame($isAllowed ? 2 : 1, self::countEntities(DummyHtmlContent::class));
        self::assertSame($isAllowed ? 3 : 1, self::countEntities(ComponentGroup::class));
        self::assertSame($isAllowed ? 'Cardiff' : null, self::findByIri($component)->html);
    }

    public function test_a_component_placed_nowhere_is_public_so_it_is_not_edited(): void
    {
        $client = self::createMcpClient();
        $component = new DummyHtmlContent();
        self::persistAndFlush($component);
        self::loginToMcp($client);

        self::assertToolRefuses('Visitors can see this place', $client, 'update_component', ['iri' => self::iriOf($component), 'fields' => ['html' => 'Cardiff']]);
    }

    public function test_nothing_without_a_draft_is_added_to_a_layout(): void
    {
        $client = self::createMcpClient();
        $layout = self::newLayout('main');
        $group = self::newComponentGroup('header');
        $group->addLayout($layout);
        self::persistAndFlush($layout, $group);
        self::loginToMcp($client);

        self::assertToolRefuses('Visitors can see this place', $client, 'add_component', ['group' => self::iriOf($group), 'type' => 'DummyHtmlContent', 'fields' => ['html' => 'Cardiff']]);
        self::assertToolRefuses('is not the @id of an existing Page or Component', $client, 'create_component_group', ['owner' => self::iriOf($layout), 'name' => 'footer']);
    }

    public function test_a_publishable_component_is_not_added_to_a_live_page_because_its_place_is_seen(): void
    {
        $client = self::createMcpClient();
        self::createRoutedPageWithComponent('/live', new DummyHtmlContent());
        $group = self::iriOf(self::getEntityManager()->getRepository(ComponentGroup::class)->findOneBy([]));
        self::loginToMcp($client);

        self::assertToolRefuses('Visitors can see this place', $client, 'add_component', ['group' => $group, 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'Cardiff']]);
        self::assertSame(0, self::countEntities(DummyPublishableComponent::class));
        self::assertSame(1, self::countEntities(ComponentPosition::class));
        self::setRouteLiveAt('/live', null);

        $draft = self::callToolSuccessfully($client, 'add_component', ['group' => $group, 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'Cardiff']]);

        self::assertFalse($draft['_metadata']['publishable']['published']);
        self::assertSame(404, self::requestJsonLd(static::createClient(), 'GET', $draft['@id'])->getStatusCode());
    }

    public static function forbiddenArguments(): iterable
    {
        yield 'publishedAt as a field of an update' => ['update_component', ['iri' => 'COMPONENT', 'fields' => ['publishedAt' => 'now']], 'These fields cannot be set: publishedAt'];
        yield 'publishedAt as an argument of an update' => ['update_component', ['iri' => 'COMPONENT', 'fields' => ['reference' => 'a'], 'publishedAt' => 'now'], 'These arguments are not accepted: publishedAt'];
        yield 'publishedAt as a field of a new component' => ['add_component', ['group' => 'GROUP', 'type' => 'DummyPublishableComponent', 'fields' => ['publishedAt' => 'now']], 'These fields cannot be set: publishedAt'];
        yield 'a custom publication field' => ['add_component', ['group' => 'GROUP', 'type' => 'DummyPublishableCustomComponent', 'fields' => ['customPublishedAt' => 'now']], 'These fields cannot be set: customPublishedAt'];
        yield 'liveAt of a new page' => ['create_page', ['reference' => 'a', 'title' => 'a', 'path' => '/a', 'layout' => '/x', 'uiComponent' => 'a', 'liveAt' => '2020-01-01'], 'These arguments are not accepted: liveAt'];
        yield 'the published version' => ['update_component', ['iri' => 'COMPONENT', 'fields' => ['publishedResource' => null]], 'These fields cannot be set: publishedResource'];
        yield 'positions' => ['update_component', ['iri' => 'COMPONENT', 'fields' => ['componentPositions' => []]], 'These fields cannot be set: componentPositions'];
        yield 'groups' => ['update_component', ['iri' => 'COMPONENT', 'fields' => ['componentGroups' => []]], 'These fields cannot be set: componentGroups'];
    }

    #[DataProvider('forbiddenArguments')]
    public function test_the_caller_cannot_publish_schedule_or_rearrange(string $tool, array $arguments, string $expected): void
    {
        $client = self::createMcpClient();
        $component = self::newPublishable(new \DateTimeImmutable('-1 day'));
        $group = self::newComponentGroup('group');
        self::persistAndFlush($component, $group);
        $names = ['COMPONENT' => self::iriOf($component), 'GROUP' => self::iriOf($group)];
        self::loginToMcp($client);

        self::assertToolRefuses($expected, $client, $tool, array_map(static fn (mixed $value): mixed => \is_string($value) ? strtr($value, $names) : $value, $arguments));

        self::assertSame(1, self::countEntities(DummyPublishableComponent::class));
        self::assertSame(0, self::countEntities(Route::class));
    }

    public function test_relations_that_change_the_other_side_and_nested_documents_are_refused(): void
    {
        $client = self::createMcpClient();
        $component = new DummyComponentWithRelations();
        self::persistAndFlush($component);
        $iri = self::iriOf($component);
        self::loginToMcp($client);

        self::assertToolRefuses('These fields cannot be set: main, photos, sides', $client, 'update_component', ['iri' => $iri, 'fields' => ['main' => null, 'photos' => [], 'sides' => []]]);
        self::assertToolRefuses('photo: send the @id of an existing resource, or null.', $client, 'update_component', ['iri' => $iri, 'fields' => ['photo' => ['@id' => $iri]]]);
    }

    public function test_a_draft_scheduled_to_be_published_is_not_edited(): void
    {
        $client = self::createMcpClient();
        $iris = array_map(self::iriOf(...), array_values(self::createPublishedWithDraft(new \DateTimeImmutable('+1 day'))));
        self::loginToMcp($client);

        self::assertCount(2, $iris);
        foreach ($iris as $iri) {
            self::assertToolRefuses('scheduled to be published', $client, 'update_component', ['iri' => $iri, 'fields' => ['reference' => 'Cardiff']]);
        }
    }

    public function test_a_query_string_on_the_endpoint_cannot_make_an_edit_live(): void
    {
        $client = self::createMcpClient();
        $iri = self::iriOf(self::createPublishable(new \DateTimeImmutable('-1 day')));
        self::loginToMcp($client);

        self::assertToolRefuses('The MCP endpoint takes no query string.', $client, 'update_component', ['iri' => $iri, 'fields' => ['reference' => 'Cardiff']], '/mcp?published=true');

        self::assertSame('is_published', self::findByIri($iri)->reference);
    }

    public function test_a_refused_write_in_a_batch_is_not_saved_by_the_next_one(): void
    {
        $client = self::createMcpClient();
        $first = self::newPublishable();
        $second = self::newPublishable();
        self::persistAndFlush($first, $second);
        [$firstIri, $secondIri] = [self::iriOf($first), self::iriOf($second)];
        self::loginToMcp($client);
        $session = self::startMcpSession($client, '/mcp', '2025-03-26');

        $response = self::postJsonRpc($client, '/mcp', [
            self::toolCall('update_component', ['iri' => $firstIri, 'fields' => ['reference' => 'Refused', 'uiComponent' => str_repeat('a', 256)]], 'one'),
            self::toolCall('update_component', ['iri' => $secondIri, 'fields' => ['reference' => 'Saved']], 'two'),
        ], $session);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertNotSame('Refused', self::find($first)->reference);
        self::assertSame('Saved', self::find($second)->reference);
    }

    public function test_a_position_the_group_refuses_leaves_no_component_behind(): void
    {
        $client = self::createMcpClient();
        $page = self::newPage('unrouted');
        $group = self::newComponentGroup('group');
        $group->allowedComponents = ['/component/dummy_html_contents'];
        $group->addPage($page);
        self::persistAndFlush($page, $group);
        self::loginToMcp($client);

        self::assertToolRefuses('componentPositions[0]: ', $client, 'add_component', ['group' => self::iriOf($group), 'type' => 'DummyPublishableComponent', 'fields' => ['reference' => 'Cardiff']]);

        self::assertSame(0, self::countEntities(DummyPublishableComponent::class));
        self::assertSame(0, self::countEntities(ComponentPosition::class));
    }

    private static function find(DummyPublishableComponent $component): DummyPublishableComponent
    {
        self::getEntityManager()->clear();

        return self::getEntityManager()->find(DummyPublishableComponent::class, $component->getId());
    }

    private static function page(string $reference): Page
    {
        return self::getEntityManager()->getRepository(Page::class)->findOneBy(['reference' => $reference]);
    }
}
