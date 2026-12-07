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

use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Tests\Functional\FunctionalTestCase;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelated;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyHtmlContent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyRelationHolder;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Silverback\ApiComponentsBundle\Tests\Functional\Trait\SiteTrait;
use Silverback\ApiComponentsBundle\Tests\Functional\User\UserTrait;

final class NestedWriteSecurityTest extends FunctionalTestCase
{
    use SiteTrait;
    use UserTrait;

    private const string HOLDERS = '/dummy_relation_holders';

    public static function userProperties(): iterable
    {
        yield 'a plain relation' => ['user'];
        yield 'a relation the application made link only' => ['linkOnlyUser'];
        yield 'a relation the application made embeddable' => ['embeddableUser'];
    }

    #[DataProvider('userProperties')]
    public function test_a_user_cannot_change_their_own_roles_through_another_resource(string $property): void
    {
        $client = static::createClient();
        $user = self::loginAsUser($client);

        self::requestJsonLd($client, 'POST', self::HOLDERS, [$property => ['@id' => self::iriOf($user), 'roles' => ['ROLE_SUPER_ADMIN']]]);

        self::assertNestedWriteRefused();
        self::assertSame(['ROLE_USER'], self::findUserByUsername('new_user')?->getRoles());
    }

    #[DataProvider('userProperties')]
    public function test_a_user_cannot_change_another_user_through_another_resource(string $property): void
    {
        $client = static::createClient();
        $other = self::createUserWithRole('other_user', self::generatedSecret(), 'ROLE_USER', 'other@example.com');
        self::loginAsUser($client);

        self::requestJsonLd($client, 'POST', self::HOLDERS, [$property => ['@id' => self::iriOf($other), 'roles' => ['ROLE_SUPER_ADMIN'], 'emailAddress' => 'changed@example.com']]);

        self::assertNestedWriteRefused();
        $stored = self::findUserByUsername('other_user');
        self::assertSame(['ROLE_USER'], $stored?->getRoles());
        self::assertSame('other@example.com', $stored->getEmailAddress());
    }

    public static function heldUserWrites(): iterable
    {
        foreach (self::userProperties() as $name => [$property]) {
            if ('embeddableUser' !== $property) {
                yield $name . ' with no identifier' => [$property, null];
            }
            yield $name . ' by id' => [$property, 'id'];
            yield $name . ' by @id' => [$property, '@id'];
        }
    }

    #[DataProvider('heldUserWrites')]
    public function test_a_patch_cannot_change_the_user_a_resource_already_holds(string $property, ?string $identifier): void
    {
        $client = static::createClient();
        $user = self::loginAsUser($client);
        $holder = new DummyRelationHolder();
        $holder->{$property} = self::findUserByUsername('new_user');
        self::persistAndFlush($holder);
        $document = ['roles' => ['ROLE_SUPER_ADMIN']];
        if (null !== $identifier) {
            $document[$identifier] = self::iriOf($user);
        }

        self::requestJsonLd($client, 'PATCH', self::iriOf($holder), [$property => $document]);

        self::assertNestedWriteRefused();
        self::assertSame(['ROLE_USER'], self::findUserByUsername('new_user')?->getRoles());
    }

    public function test_a_patch_with_no_identifier_never_changes_the_user_an_embeddable_relation_holds(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);
        $holder = new DummyRelationHolder();
        $holder->embeddableUser = self::findUserByUsername('new_user');
        self::persistAndFlush($holder);

        self::requestJsonLd($client, 'PATCH', self::iriOf($holder), ['embeddableUser' => ['roles' => ['ROLE_SUPER_ADMIN']]]);

        self::assertGreaterThanOrEqual(400, $client->getResponse()?->getStatusCode());
        self::assertSame(['ROLE_USER'], self::findUserByUsername('new_user')?->getRoles());
    }

    public function test_a_user_without_the_publishable_permission_cannot_change_a_page_through_another_resource(): void
    {
        $page = self::createPage('original');
        $client = static::createClient();
        self::loginAsUser($client);

        self::requestJsonLd($client, 'POST', self::HOLDERS, ['page' => ['@id' => self::iriOf($page), 'title' => 'Changed']]);

        self::assertNestedWriteRefused();
        $stored = self::findByIri(self::iriOf($page));
        self::assertInstanceOf(Page::class, $stored);
        self::assertNotSame('Changed', $stored->getTitle());
    }

    public function test_a_user_without_the_publishable_permission_cannot_change_a_route_through_another_resource(): void
    {
        $routeIri = self::iriOf(self::createRouteWithPage('/original'));
        $client = static::createClient();
        self::loginAsUser($client);

        self::requestJsonLd($client, 'POST', self::HOLDERS, ['route' => ['@id' => $routeIri, 'path' => '/changed']]);

        self::assertNestedWriteRefused();
        self::assertRoutePaths('/original');
    }

    public function test_a_resource_can_still_link_a_user_a_page_and_a_route_by_iri(): void
    {
        $route = self::createRouteWithPage('/linked');
        $page = self::createPage('linked');
        $client = static::createClient();
        $user = self::loginAsUser($client);
        $links = ['user' => self::iriOf($user), 'linkOnlyUser' => self::iriOf($user), 'embeddableUser' => self::iriOf($user), 'page' => self::iriOf($page), 'route' => self::iriOf($route)];

        self::requestJsonLd($client, 'POST', self::HOLDERS, $links);

        self::assertResponseStatusCodeSame(201);
        $holder = self::findByIri(self::jsonNode('@id'));
        self::assertInstanceOf(DummyRelationHolder::class, $holder);
        foreach ($links as $property => $iri) {
            self::assertSame($iri, self::iriOf($holder->{$property}));
        }
    }

    public function test_an_application_can_still_create_and_update_its_own_resources_through_an_embeddable_relation(): void
    {
        $client = static::createClient();
        self::loginAsUser($client);

        self::requestJsonLd($client, 'POST', self::HOLDERS, ['embeddable' => ['name' => 'created']]);

        self::assertResponseStatusCodeSame(201);
        $embedded = self::findByIri(self::jsonNode('@id'))?->embeddable;
        self::assertSame('created', $embedded?->name);
        $embeddedIri = self::iriOf($embedded);

        self::requestJsonLd($client, 'POST', self::HOLDERS, ['embeddable' => ['@id' => $embeddedIri, 'name' => 'updated']]);

        self::assertResponseStatusCodeSame(201);
        self::assertSame('updated', self::findByIri($embeddedIri)?->name);
    }

    public static function routeIdentifiers(): iterable
    {
        yield 'with no identifier' => [null];
        yield 'by @id' => ['@id'];
        yield 'by id' => ['id'];
    }

    #[DataProvider('routeIdentifiers')]
    public function test_an_existing_route_cannot_be_rewritten_through_its_page(?string $identifier): void
    {
        $site = self::createRoutedPageWithComponent('/original');
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['page']), ['route' => self::changedRoute($identifier)]);

        self::assertNestedWriteRefused();
        self::assertRoutePaths('/original');
    }

    #[DataProvider('routeIdentifiers')]
    public function test_an_existing_route_cannot_be_rewritten_through_its_page_data(?string $identifier): void
    {
        $site = self::createPageDataWithRoute('/original');
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'PATCH', self::iriOf($site['pageData']), ['route' => self::changedRoute($identifier)]);

        self::assertNestedWriteRefused();
        self::assertRoutePaths('/original');
    }

    public function test_a_new_page_cannot_take_and_rewrite_an_existing_route(): void
    {
        self::createRouteWithPage('/original');
        $layout = self::createLayout('layout');
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', '/_/pages', ['layout' => self::iriOf($layout), 'reference' => 'new', 'uiComponent' => 'Primary', 'isTemplate' => false, 'route' => self::changedRoute('@id')]);

        self::assertNestedWriteRefused();
        self::assertRoutePaths('/original');
    }

    public function test_a_page_with_no_route_can_be_patched_with_a_new_route(): void
    {
        $page = self::newPage('unrouted');
        $page->uiComponent = 'CwaPagePrimary';
        $page->layout = self::newLayout('layout');
        self::persistAndFlush($page->layout, $page);
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'PATCH', self::iriOf($page), ['route' => ['path' => '/new']]);

        self::assertResponseStatusCodeSame(200);
        self::assertRoutePaths('/new');
    }

    public function test_an_existing_position_cannot_be_changed_by_a_document_nested_in_a_component(): void
    {
        $created = self::createComponentGroupWithComponents(1);
        $other = self::newComponentGroup('other');
        self::persistAndFlush($other);
        $positionIri = self::iriOf($created['positions'][0]);
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'POST', '/component/dummy_html_contents', ['html' => '<p>New</p>', 'componentPositions' => [['@id' => $positionIri, 'componentGroup' => self::iriOf($other)]]]);

        self::assertNestedWriteRefused();
        $stored = self::findByIri($positionIri);
        self::assertInstanceOf(ComponentPosition::class, $stored);
        self::assertSame(self::iriOf($created['group']), self::iriOf($stored->componentGroup));
    }

    public static function componentWrites(): iterable
    {
        yield 'a POST' => ['POST'];
        yield 'a PATCH' => ['PATCH'];
    }

    #[DataProvider('componentWrites')]
    public function test_an_existing_component_cannot_be_changed_by_a_document_nested_in_another_component(string $method): void
    {
        $related = new DummyHtmlContent();
        $related->html = '<p>Original</p>';
        $related->uiComponent = 'Original';
        $holder = new DummyComponentWithRelated();
        $holder->related = $related;
        self::persistAndFlush($related, $holder);
        $relatedIri = self::iriOf($related);
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, $method, 'POST' === $method ? '/component/dummy_component_with_relateds' : self::iriOf($holder), ['related' => ['@id' => $relatedIri, 'uiComponent' => 'Changed']]);

        self::assertNestedWriteRefused();
        self::assertSame('Original', self::findByIri($relatedIri)?->uiComponent);
    }

    public function test_an_existing_page_data_cannot_be_changed_by_a_document_nested_in_its_child(): void
    {
        $template = self::newPage('template', true);
        $parent = new PageData();
        $parent->page = $template;
        $parent->setTitle('Original');
        $child = new PageData();
        $child->page = $template;
        $child->setParentPageData($parent);
        self::persistAndFlush($template, $parent, $child);
        $parentIri = self::iriOf($parent);
        $client = static::createClient();
        self::loginAsAdmin($client);

        self::requestJsonLd($client, 'PATCH', self::iriOf($child), ['parentPageData' => ['@id' => $parentIri, 'title' => 'Changed']]);

        self::assertNestedWriteRefused();
        self::assertSame('Original', self::findByIri($parentIri)?->getTitle());
    }

    /**
     * @return array<string, string>
     */
    private static function changedRoute(?string $identifier): array
    {
        return ['path' => '/changed'] + (null === $identifier ? [] : [$identifier => self::iriOf(self::routeAt('/original'))]);
    }

    private static function assertRoutePaths(string ...$paths): void
    {
        $manager = self::getEntityManager();
        $manager->clear();

        self::assertSame($paths, array_map(static fn (Route $route): string => $route->getPath(), $manager->getRepository(Route::class)->findAll()));
    }

    private static function assertNestedWriteRefused(): void
    {
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Use IRIs instead', self::jsonNode('detail'));
    }
}
