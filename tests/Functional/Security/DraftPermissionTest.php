<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Functional\Security;

use ApiPlatform\Test\Client;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Helper\AuditLog\AuditLog;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Tests\Functional\ChangeHistory\ChangeHistoryTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableCustomComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ApiRequestTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuditLogTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\AuthenticationTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\ResourceTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;

final class DraftPermissionTest extends FunctionalTestCase
{
    use ApiRequestTrait;
    use AuditLogTrait;
    use AuthenticationTrait;
    use ChangeHistoryTrait;
    use ResourceTrait;
    use SiteTrait;

    private const string COMPONENTS = '/component/dummy_publishable_custom_components';

    private static function editor(): Client
    {
        $client = static::createClient();
        self::loginWithRoles($client, ['ROLE_CMS_EDITOR'], 'editor', 'editor@example.com');

        return $client;
    }

    private static function component(?string $publishedAt = null, ?DummyPublishableCustomComponent $publishedResource = null): DummyPublishableCustomComponent
    {
        $component = new DummyPublishableCustomComponent();
        $component->reference = null === $publishedAt ? 'draft' : 'published';
        $component->setCustomPublishedAt(null === $publishedAt ? null : new \DateTime($publishedAt));
        if (null !== $publishedResource) {
            $component->setCustomPublishedResource(static::getEntityManager()->find(DummyPublishableCustomComponent::class, $publishedResource->getId()));
        }
        self::persistAndFlush($component);

        return $component;
    }

    private static function assertRefused(string $detail, string $reason): void
    {
        self::assertResponseStatusCodeSame(403);
        self::assertResponseHeaderSame('content-type', 'application/problem+json');
        self::assertJsonContains(['detail' => $detail, 'reason' => $reason]);
        self::assertResponseHeaderSame('x-content-type-options', 'nosniff');
        self::assertResponseHeaderSame('content-security-policy', "frame-ancestors 'none'");
        self::assertResponseHeaderSame('x-frame-options', 'DENY');
        self::assertSame([], self::auditRows(AuditLog::ACCESS_DENIED));
    }

    public function test_an_editor_creates_a_draft(): void
    {
        $client = self::editor();

        $response = self::requestJsonLd($client, 'POST', self::COMPONENTS, ['reference' => 'new']);

        self::assertResponseStatusCodeSame(201);
        self::assertNull(self::findByIri($response->toArray()['@id'])->getCustomPublishedAt());
    }

    public function test_an_editor_edits_a_draft_and_reads_it(): void
    {
        $client = self::editor();
        $draft = self::iriOf(self::component());

        self::requestJsonLd($client, 'PATCH', $draft, ['reference' => 'changed']);
        self::assertResponseStatusCodeSame(200);

        self::requestJsonLd($client, 'GET', $draft);
        self::assertResponseStatusCodeSame(200);
        self::assertJsonContains(['reference' => 'changed']);
    }

    public function test_an_editors_edit_of_a_published_component_goes_into_a_draft(): void
    {
        $client = self::editor();
        $published = self::component('-1 day');

        $response = self::requestJsonLd($client, 'PATCH', self::iriOf($published), ['reference' => 'edited']);

        self::assertResponseStatusCodeSame(200);
        self::assertNotSame(self::iriOf($published), $response->toArray()['@id']);
        self::assertSame(['published', 'edited'], [self::findByIri(self::iriOf($published))->reference, self::findByIri($response->toArray()['@id'])->reference]);
    }

    public function test_an_editor_adds_a_new_draft_to_a_group_with_the_component(): void
    {
        $client = self::editor();
        $group = self::iriOf(self::createComponentGroupWithComponents(1)['group']);

        self::requestJsonLd($client, 'POST', self::COMPONENTS, ['reference' => 'new', 'componentPositions' => [['componentGroup' => $group]]]);

        self::assertResponseStatusCodeSame(201);
    }

    public function test_an_editor_adds_a_position_holding_a_new_draft(): void
    {
        $client = self::editor();
        $group = self::iriOf(self::createComponentGroupWithComponents(1)['group']);
        $draft = self::iriOf(self::component());

        self::requestJsonLd($client, 'POST', '/_/component_positions', ['componentGroup' => $group, 'component' => $draft]);

        self::assertResponseStatusCodeSame(201);
    }

    public function test_an_editor_creates_an_empty_group(): void
    {
        $client = self::editor();

        self::requestJsonLd($client, 'POST', '/_/component_groups', ['reference' => 'new-group', 'location' => 'primary']);

        self::assertResponseStatusCodeSame(201);
    }

    public function test_an_editor_deletes_a_draft(): void
    {
        $client = self::editor();

        self::requestJsonLd($client, 'DELETE', self::iriOf(self::component()));

        self::assertResponseStatusCodeSame(204);
    }

    public function test_an_editor_is_told_they_cannot_publish_and_an_admin_that_they_can(): void
    {
        $client = self::editor();
        self::requestJsonLd($client, 'GET', '/me');
        self::assertJsonContains(['canPublish' => false]);

        self::loginAsAdmin($client);
        self::requestJsonLd($client, 'GET', '/me');
        self::assertJsonContains(['canPublish' => true]);
    }

    #[DataProvider('publicationDates')]
    public function test_an_editor_may_not_publish_schedule_or_unpublish(?string $current, ?string $sent): void
    {
        $client = self::editor();
        $component = null === $current ? null : self::iriOf(self::component($current));

        self::requestJsonLd($client, null === $component ? 'POST' : 'PATCH', $component ?? self::COMPONENTS, ['reference' => 'x', 'customPublishedAt' => $sent]);

        self::assertRefused(DraftWriteGuard::PUBLICATION_DATE, 'publish_permission_publish');
    }

    public static function publicationDates(): iterable
    {
        yield 'publishing a new component now' => [null, 'now'];
        yield 'scheduling a new component' => [null, '2999-01-01T00:00:00+00:00'];
        yield 'publishing a draft' => ['+1 year', 'now'];
        yield 'unpublishing a published component' => ['-1 day', null];
    }

    public function test_an_editor_may_not_write_to_the_published_version(): void
    {
        $client = self::editor();

        self::requestJsonLd($client, 'PATCH', self::iriOf(self::component('-1 day')) . '?published=true', ['reference' => 'live']);

        self::assertRefused(DraftWriteGuard::PUBLISHED_WRITE, 'publish_permission_published_version');
    }

    public function test_an_editor_may_not_delete_a_published_component(): void
    {
        $client = self::editor();

        self::requestJsonLd($client, 'DELETE', self::iriOf(self::component('-1 day')));

        self::assertRefused(DraftWriteGuard::DELETE_PUBLISHED, 'publish_permission_delete');
    }

    public function test_an_editor_may_not_place_a_published_component(): void
    {
        $client = self::editor();
        $group = self::iriOf(self::createComponentGroupWithComponents(1)['group']);
        $published = self::iriOf(self::component('-1 day'));

        self::requestJsonLd($client, 'POST', '/_/component_positions', ['componentGroup' => $group, 'component' => $published]);

        self::assertRefused(DraftWriteGuard::NEW_DRAFT_ONLY, 'publish_permission_new_draft_only');
    }

    public function test_an_editor_may_not_place_the_draft_of_a_published_component_again(): void
    {
        $client = self::editor();
        $group = self::iriOf(self::createComponentGroupWithComponents(1)['group']);
        $draft = self::iriOf(self::component(null, self::component('-1 day')));

        self::requestJsonLd($client, 'PATCH', $draft, ['componentPositions' => [['componentGroup' => $group]]]);

        self::assertRefused(DraftWriteGuard::NEW_DRAFT_ONLY, 'publish_permission_new_draft_only');
    }

    public function test_an_editor_may_not_create_a_group_holding_positions(): void
    {
        $client = self::editor();
        $position = self::iriOf(self::createComponentGroupWithComponents(1)['positions'][0]);

        self::requestJsonLd($client, 'POST', '/_/component_groups', ['reference' => 'new-group', 'location' => 'primary', 'componentPositions' => [$position]]);

        self::assertRefused(DraftWriteGuard::EMPTY_GROUP_ONLY, 'publish_permission_empty_group');
    }

    #[DataProvider('publishOnlyWrites')]
    public function test_an_editor_may_not_change_what_visitors_see(string $method, string $target, array $body): void
    {
        $client = self::editor();
        $site = self::createRoutedPageWithComponent('/live');
        $pageData = self::createPageDataWithRoute('/page-data');
        $group = $site['group'];
        \assert($group instanceof ComponentGroup);
        $url = match ($target) {
            'order' => self::iriOf($group) . '/order',
            'move' => self::iriOf(self::component()) . '/move',
            'pageData' => self::iriOf($pageData['pageData']),
            'layouts' => '/_/layouts',
            default => self::iriOf($site[$target]),
        };

        self::requestJsonLd($client, $method, $url, $body);

        self::assertRefused(DraftWriteGuard::PUBLISH_REQUIRED, 'publish_permission_live_change');
    }

    public static function publishOnlyWrites(): iterable
    {
        yield 'moving a position' => ['PATCH', 'position', ['componentGroup' => null]];
        yield 'removing a position' => ['DELETE', 'position', []];
        yield 'reordering a group' => ['PATCH', 'order', ['componentPositions' => []]];
        yield 'moving a component' => ['POST', 'move', []];
        yield 'editing a group' => ['PATCH', 'group', ['maxComponents' => 3]];
        yield 'editing a page' => ['PATCH', 'page', ['title' => 'New']];
        yield 'creating a layout' => ['POST', 'layouts', ['reference' => 'new', 'uiComponent' => 'Primary']];
        yield 'making a route live' => ['PATCH', 'route', ['liveAt' => null]];
        yield 'editing page data' => ['PATCH', 'pageData', ['title' => 'New']];
        yield 'editing a component that is not publishable' => ['PATCH', 'component', ['name' => 'New']];
    }

    public function test_an_editors_restore_of_a_published_component_goes_into_its_draft(): void
    {
        $client = self::editor();
        $published = self::iriOf(self::component('-1 day'));
        self::clearHistory();
        static::rebootKernel();
        $draft = self::requestJsonLd($client, 'PATCH', $published, ['reference' => 'second'])->toArray()['@id'];
        $second = self::entriesFor($client, $published)[0]['id'];
        self::loginWithRoles($client, ['ROLE_CMS_EDITOR'], 'other_editor', 'other@example.com');
        self::requestJsonLd($client, 'PATCH', $draft, ['reference' => 'third']);

        $response = self::restore($client, $second);

        self::assertSame(200, $response->getStatusCode(), $response->getContent(false));
        self::assertSame(['draft', $draft], [$response->toArray()['result'], $response->toArray()['resource']['@id']]);
        self::assertSame(['published', 'second'], [self::findByIri($published)->reference, self::findByIri($draft)->reference]);
    }

    public function test_an_editors_restore_that_would_change_the_live_site_is_refused(): void
    {
        $client = static::createClient();
        $component = self::iriOf(self::createRoutedPageWithComponent('/restore', new DummyHtmlContent())['component']);
        self::loginAsAdmin($client);
        self::clearHistory();
        static::rebootKernel();
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>First</p>']);
        $first = self::entriesFor($client, $component)[0]['id'];
        self::loginWithRoles($client, ['ROLE_ADMIN'], 'someone_else', 'else@example.com');
        self::requestJsonLd($client, 'PATCH', $component, ['html' => '<p>Second</p>']);
        self::loginWithRoles($client, ['ROLE_CMS_EDITOR'], 'editor', 'editor@example.com');

        $response = self::restore($client, $first);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame([DraftWriteGuard::PUBLISH_REQUIRED, 'publish_permission_live_change'], [$response->toArray(false)['detail'], $response->toArray(false)['reason'] ?? null]);
        self::assertSame(['nosniff', "frame-ancestors 'none'", 'DENY'], [$response->getHeaders(false)['x-content-type-options'][0] ?? null, $response->getHeaders(false)['content-security-policy'][0] ?? null, $response->getHeaders(false)['x-frame-options'][0] ?? null]);
        self::assertSame('<p>Second</p>', self::findByIri($component)->html);
    }

    public function test_an_editor_reads_which_page_data_property_a_position_is_bound_to(): void
    {
        $client = self::editor();
        $page = static::newPage('bound-page');
        $group = static::newComponentGroup('bound-group');
        $page->addComponentGroup($group);
        $position = static::newComponentPosition($group, new DummyComponent(), 0);
        $position->pageDataProperty = 'component';
        $position->pageDataClass = PageData::class;
        static::persistAndFlush($page, $group, $position->component, $position, static::newRoute('/bound')->setPage($page));

        self::requestJsonLd($client, 'GET', self::iriOf($position));

        self::assertResponseStatusCodeSame(200);
        self::assertJsonContains(['pageDataProperty' => 'component', 'pageDataClass' => PageData::class]);
    }

    public function test_an_editor_reads_collaboration_states_and_where_a_component_is_used(): void
    {
        $client = self::editor();
        $component = self::iriOf(self::component());

        self::requestJsonLd($client, 'GET', '/_/collaboration_states');
        self::assertResponseStatusCodeSame(200);

        self::requestJsonLd($client, 'GET', $component . '/usage');
        self::assertResponseStatusCodeSame(200);
    }

    /**
     * @return array{page: string, component: string}
     */
    private static function unpublishedPage(bool $routed): array
    {
        $page = static::newPage($routed ? 'draft-route-page' : 'routeless-page');
        $group = static::newComponentGroup($routed ? 'draft-route-group' : 'routeless-group');
        $page->addComponentGroup($group);
        $component = self::component('-1 day');
        $component = static::getEntityManager()->find(DummyPublishableCustomComponent::class, $component->getId());
        $position = static::newComponentPosition($group, $component, 0);
        $entities = [$page, $group, $position];
        if ($routed) {
            $entities[] = static::newRoute('/not-live-yet')->setPage($page)->setLiveAt(null);
        }
        static::persistAndFlush(...$entities);

        return ['page' => self::iriOf($page), 'component' => self::iriOf($component)];
    }

    public static function unpublishedPages(): iterable
    {
        yield 'a routeless page' => [false];
        yield 'a page on a draft route' => [true];
    }

    #[DataProvider('unpublishedPages')]
    public function test_an_editor_reads_a_page_that_is_not_live_and_edits_the_draft_of_a_component_only_it_reaches(bool $routed): void
    {
        $client = self::editor();
        $site = self::unpublishedPage($routed);

        self::requestJsonLd($client, 'GET', $site['page']);
        self::assertResponseStatusCodeSame(200);
        self::requestJsonLd($client, 'GET', $site['component']);
        self::assertResponseStatusCodeSame(200);
        $draft = self::requestJsonLd($client, 'PATCH', $site['component'], ['reference' => 'edited'])->toArray()['@id'];

        self::assertResponseStatusCodeSame(200);
        self::assertNotSame($site['component'], $draft);
        self::assertSame(['published', 'edited'], [self::findByIri($site['component'])->reference, self::findByIri($draft)->reference]);
    }

    #[DataProvider('unpublishedPages')]
    public function test_anyone_who_may_not_edit_drafts_is_refused_a_page_that_is_not_live_and_what_only_it_reaches(bool $routed): void
    {
        $client = static::createClient();
        $site = self::unpublishedPage($routed);

        foreach ([401 => null, 403 => ['ROLE_USER']] as $status => $roles) {
            if (null !== $roles) {
                self::loginWithRoles($client, $roles);
            }
            foreach ($site as $iri) {
                self::requestJsonLd($client, 'GET', $iri);
                self::assertResponseStatusCodeSame($status, $iri);
            }
        }
    }

    public function test_an_admin_publishes(): void
    {
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'PATCH', self::iriOf(self::component()), ['customPublishedAt' => 'now']);

        self::assertResponseStatusCodeSame(200);
    }
}
