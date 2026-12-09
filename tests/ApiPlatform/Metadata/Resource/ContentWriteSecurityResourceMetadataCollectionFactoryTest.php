<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\ApiPlatform\Metadata\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\ContentWriteSecurityResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\ApiResource\ComponentGroupOrder;
use Silverback\ApiComponentsBundle\ApiResource\OrphanedResourceReport;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataProcessor\StateProcessor\ComponentMoveStateProcessor;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Silverback\ApiComponentsBundle\Entity\Core\CollaborationState;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\Helper\Publishable\DraftWriteGuard;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableWithSecurityGroups;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\User;

final class ContentWriteSecurityResourceMetadataCollectionFactoryTest extends TestCase
{
    private const string PERMISSION = "is_granted('ROLE_ADMIN')";
    private const string DRAFT = "is_granted('ROLE_CMS_EDITOR')";
    private const string PUBLISH = "is_granted('ROLE_CMS_ADMIN')";
    private const string EITHER = "(is_granted('ROLE_CMS_EDITOR')) or (is_granted('ROLE_CMS_ADMIN'))";

    #[DataProvider('draftPermissionClasses')]
    public function test_an_operation_marked_for_the_draft_permission_takes_it_in_place_of_its_own_security(string $resourceClass, string $expected): void
    {
        $collection = $this->factory(self::collection($resourceClass, [
            'marked' => new Get(security: self::PUBLISH, extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::DRAFT_PERMISSION_EXTRA_PROPERTY => true]),
            'unmarked' => new Get(security: self::PUBLISH),
            'opted_out' => new Patch(security: self::PUBLISH, extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::DRAFT_PERMISSION_EXTRA_PROPERTY => true, ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => false]),
        ]), self::DRAFT, self::PUBLISH)->create($resourceClass);

        self::assertSame(['marked' => $expected, 'unmarked' => self::PUBLISH, 'opted_out' => $expected], self::securities($collection));
        self::assertSame(['marked' => null, 'unmarked' => null, 'opted_out' => null], self::messages($collection));
    }

    public static function draftPermissionClasses(): iterable
    {
        yield 'a resource that is not content' => [CollaborationState::class, self::EITHER];
        yield 'a component' => [DummyComponent::class, self::EITHER];
        yield 'a publishable class with its own permission' => [DummyPublishableWithSecurityGroups::class, "is_granted('ROLE_USER')"];
    }

    #[DataProvider('contentClasses')]
    public function test_every_write_operation_of_a_content_class_requires_the_permission_and_reads_are_unchanged(string $resourceClass): void
    {
        $collection = $this->factory(self::collection($resourceClass, self::operations()))->create($resourceClass);

        self::assertSame([
            'get' => null,
            'get_collection' => null,
            'post' => self::PERMISSION,
            'put' => self::PERMISSION,
            'patch' => self::PERMISSION,
            'delete' => self::PERMISSION,
        ], self::securities($collection));
    }

    public static function contentClasses(): iterable
    {
        yield 'a page' => [Page::class];
        yield 'a layout' => [Layout::class];
        yield 'a route' => [Route::class];
        yield 'a component group' => [ComponentGroup::class];
        yield 'a component group order' => [ComponentGroupOrder::class];
        yield 'a component position' => [ComponentPosition::class];
        yield 'page data' => [PageData::class];
    }

    #[DataProvider('componentClasses')]
    public function test_listing_components_requires_the_permission_like_a_write_and_is_never_stored_by_a_cache(string $resourceClass): void
    {
        $collection = $this->factory(self::collection($resourceClass, self::operations()))->create($resourceClass);

        self::assertSame([
            'get' => null,
            'get_collection' => self::PERMISSION,
            'post' => self::PERMISSION,
            'put' => self::PERMISSION,
            'patch' => self::PERMISSION,
            'delete' => self::PERMISSION,
        ], self::securities($collection));
        self::assertSame([
            'get' => null,
            'get_collection' => ['public' => false, 'no_store' => true],
            'post' => null,
            'put' => null,
            'patch' => null,
            'delete' => null,
        ], array_map(static fn ($operation) => $operation->getCacheHeaders(), iterator_to_array($collection[0]->getOperations())));
    }

    public static function componentClasses(): iterable
    {
        yield 'a component' => [DummyComponent::class];
        yield 'a bundle component' => [Form::class];
        yield 'a publishable component using the configured permission' => [DummyPublishableComponent::class];
    }

    public function test_a_component_list_that_opts_out_stays_public_and_cacheable(): void
    {
        $collection = $this->factory(self::collection(DummyComponent::class, [
            'get_collection' => new GetCollection(extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => false]),
        ]))->create(DummyComponent::class);

        self::assertSame(['get_collection' => null], self::securities($collection));
        self::assertNull(iterator_to_array($collection[0]->getOperations())['get_collection']->getCacheHeaders());
    }

    #[DataProvider('otherClasses')]
    public function test_a_class_that_is_not_content_is_unchanged(string $resourceClass): void
    {
        $collection = $this->factory(self::collection($resourceClass, self::operations()))->create($resourceClass);

        self::assertSame([
            'get' => null,
            'get_collection' => null,
            'post' => null,
            'put' => null,
            'patch' => null,
            'delete' => null,
        ], self::securities($collection));
    }

    public static function otherClasses(): iterable
    {
        yield 'a user' => [User::class];
        yield 'a collaboration state' => [CollaborationState::class];
        yield 'a site config parameter' => [SiteConfigParameter::class];
        yield 'an orphaned resource report' => [OrphanedResourceReport::class];
    }

    #[DataProvider('publishOnlyClasses')]
    public function test_with_a_draft_permission_apart_every_write_of_content_that_is_not_a_draft_needs_the_publish_permission(string $resourceClass): void
    {
        $collection = $this->factory(self::collection($resourceClass, self::operations()), self::DRAFT, self::PUBLISH)->create($resourceClass);

        self::assertSame([
            'get' => null,
            'get_collection' => null,
            'post' => self::PUBLISH,
            'put' => self::PUBLISH,
            'patch' => self::PUBLISH,
            'delete' => self::PUBLISH,
        ], self::securities($collection));
        self::assertSame([
            'get' => null,
            'get_collection' => null,
            'post' => DraftWriteGuard::PUBLISH_REQUIRED,
            'put' => DraftWriteGuard::PUBLISH_REQUIRED,
            'patch' => DraftWriteGuard::PUBLISH_REQUIRED,
            'delete' => DraftWriteGuard::PUBLISH_REQUIRED,
        ], self::messages($collection));
        self::assertSame(['get' => false, 'get_collection' => false, 'post' => true, 'put' => true, 'patch' => true, 'delete' => true], self::publishOnly($collection));
    }

    public static function publishOnlyClasses(): iterable
    {
        yield 'a page' => [Page::class];
        yield 'a layout' => [Layout::class];
        yield 'a route' => [Route::class];
        yield 'a component group order' => [ComponentGroupOrder::class];
        yield 'page data' => [PageData::class];
    }

    #[DataProvider('draftCreatedClasses')]
    public function test_with_a_draft_permission_apart_a_new_position_or_group_needs_the_draft_permission_and_changing_one_the_publish_permission(string $resourceClass): void
    {
        $collection = $this->factory(self::collection($resourceClass, self::operations()), self::DRAFT, self::PUBLISH)->create($resourceClass);

        self::assertSame([
            'get' => null,
            'get_collection' => null,
            'post' => self::EITHER,
            'put' => self::PUBLISH,
            'patch' => self::PUBLISH,
            'delete' => self::PUBLISH,
        ], self::securities($collection));
        self::assertSame([
            'get' => null,
            'get_collection' => null,
            'post' => null,
            'put' => DraftWriteGuard::PUBLISH_REQUIRED,
            'patch' => DraftWriteGuard::PUBLISH_REQUIRED,
            'delete' => DraftWriteGuard::PUBLISH_REQUIRED,
        ], self::messages($collection));
        self::assertSame(['get' => false, 'get_collection' => false, 'post' => false, 'put' => true, 'patch' => true, 'delete' => true], self::publishOnly($collection));
    }

    public static function draftCreatedClasses(): iterable
    {
        yield 'a component position' => [ComponentPosition::class];
        yield 'a component group' => [ComponentGroup::class];
    }

    public function test_with_a_draft_permission_apart_a_publishable_component_is_written_with_the_draft_permission_and_moved_with_the_publish_permission(): void
    {
        $collection = $this->factory(self::collection(DummyPublishableComponent::class, [...self::operations(), 'move' => new Post(extraProperties: [ComponentMoveStateProcessor::OPERATION_EXTRA_PROPERTY => true])]), self::DRAFT, self::PUBLISH)->create(DummyPublishableComponent::class);

        self::assertSame([
            'get' => null,
            'get_collection' => self::EITHER,
            'post' => self::EITHER,
            'put' => self::EITHER,
            'patch' => self::EITHER,
            'delete' => self::EITHER,
            'move' => self::PUBLISH,
        ], self::securities($collection));
        self::assertSame(DraftWriteGuard::PUBLISH_REQUIRED, self::messages($collection)['move']);
        self::assertNull(self::messages($collection)['patch']);
        self::assertSame(['get' => false, 'get_collection' => false, 'post' => false, 'put' => false, 'patch' => false, 'delete' => false, 'move' => true], self::publishOnly($collection));
    }

    public function test_with_a_draft_permission_apart_a_component_that_is_not_publishable_is_listed_with_the_draft_permission_and_written_with_the_publish_permission(): void
    {
        $collection = $this->factory(self::collection(DummyComponent::class, self::operations()), self::DRAFT, self::PUBLISH)->create(DummyComponent::class);

        self::assertSame([
            'get' => null,
            'get_collection' => self::EITHER,
            'post' => self::PUBLISH,
            'put' => self::PUBLISH,
            'patch' => self::PUBLISH,
            'delete' => self::PUBLISH,
        ], self::securities($collection));
    }

    public function test_a_publish_only_operation_keeps_its_own_security_message(): void
    {
        $collection = $this->factory(self::collection(Page::class, ['patch' => new Patch(securityMessage: 'Its own.', extraProperties: ['own' => 1])]), self::DRAFT, self::PUBLISH)->create(Page::class);

        self::assertSame(['patch' => 'Its own.'], self::messages($collection));
        self::assertSame(['own' => 1, ContentWriteSecurityResourceMetadataCollectionFactory::PUBLISH_ONLY_EXTRA_PROPERTY => true], $collection->getOperation('patch')->getExtraProperties());
    }

    public function test_with_one_permission_for_both_no_security_message_is_added(): void
    {
        $collection = $this->factory(self::collection(Page::class, self::operations()))->create(Page::class);

        self::assertSame(['get' => null, 'get_collection' => null, 'post' => null, 'put' => null, 'patch' => null, 'delete' => null], self::messages($collection));
        self::assertSame(['get' => false, 'get_collection' => false, 'post' => false, 'put' => false, 'patch' => false, 'delete' => false], self::publishOnly($collection));
    }

    public function test_a_publishable_class_with_its_own_permission_is_moved_with_it_too(): void
    {
        $collection = $this->factory(self::collection(DummyPublishableWithSecurityGroups::class, [
            'patch' => new Patch(),
            'move' => new Post(extraProperties: [ComponentMoveStateProcessor::OPERATION_EXTRA_PROPERTY => true]),
        ]), self::DRAFT, self::PUBLISH)->create(DummyPublishableWithSecurityGroups::class);

        self::assertSame(['patch' => "is_granted('ROLE_USER')", 'move' => "is_granted('ROLE_USER')"], self::securities($collection));
    }

    public function test_an_operation_with_its_own_security_requires_the_permission_as_well(): void
    {
        $collection = $this->factory(self::collection(Route::class, [
            'patch' => new Patch(security: "is_granted('read_route', object)"),
            'get' => new Get(security: "is_granted('read_route', object)"),
        ]))->create(Route::class);

        self::assertSame([
            'patch' => "(is_granted('ROLE_ADMIN')) and (is_granted('read_route', object))",
            'get' => "is_granted('read_route', object)",
        ], self::securities($collection));
    }

    public function test_a_publishable_class_with_its_own_permission_requires_that_permission_instead(): void
    {
        $collection = $this->factory(self::collection(DummyPublishableWithSecurityGroups::class, [
            'patch' => new Patch(),
            'delete' => new Delete(security: "is_granted('something', object)"),
        ]))->create(DummyPublishableWithSecurityGroups::class);

        self::assertSame([
            'patch' => "is_granted('ROLE_USER')",
            'delete' => "(is_granted('ROLE_USER')) and (is_granted('something', object))",
        ], self::securities($collection));
    }

    public function test_an_empty_security_is_replaced_by_the_permission(): void
    {
        $collection = $this->factory(self::collection(Page::class, ['patch' => new Patch(security: '')]))->create(Page::class);

        self::assertSame(['patch' => self::PERMISSION], self::securities($collection));
    }

    public function test_an_operation_that_opts_out_is_left_alone(): void
    {
        $collection = $this->factory(self::collection(Form::class, [
            'submit' => new Post(extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => false]),
            'secured_submit' => new Patch(security: "is_granted('ROLE_USER')", extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => false]),
            'opted_in' => new Patch(extraProperties: [ContentWriteSecurityResourceMetadataCollectionFactory::OPT_OUT_EXTRA_PROPERTY => true]),
            'other_extra_property' => new Delete(extraProperties: ['something' => false]),
        ]))->create(Form::class);

        self::assertSame([
            'submit' => null,
            'secured_submit' => "is_granted('ROLE_USER')",
            'opted_in' => self::PERMISSION,
            'other_extra_property' => self::PERMISSION,
        ], self::securities($collection));
    }

    public function test_every_resource_of_the_class_is_changed_and_one_without_operations_is_kept(): void
    {
        $collection = new ResourceMetadataCollection(Page::class, [
            (new ApiResource())->withOperations(new Operations(['first' => new Patch()])),
            new ApiResource(),
            (new ApiResource())->withOperations(new Operations(['second' => new Delete()])),
        ]);

        $created = $this->factory($collection)->create(Page::class);

        self::assertCount(3, $created);
        self::assertSame(['first' => self::PERMISSION], self::securities(new ResourceMetadataCollection(Page::class, [$created[0]])));
        self::assertNull($created[1]->getOperations());
        self::assertSame(['second' => self::PERMISSION], self::securities(new ResourceMetadataCollection(Page::class, [$created[2]])));
    }

    /**
     * @return array<string, \ApiPlatform\Metadata\HttpOperation>
     */
    private static function operations(): array
    {
        return [
            'get' => new Get(),
            'get_collection' => new GetCollection(),
            'post' => new Post(),
            'put' => new Put(),
            'patch' => new Patch(),
            'delete' => new Delete(),
        ];
    }

    /**
     * @param array<string, \ApiPlatform\Metadata\HttpOperation> $operations
     */
    private static function collection(string $resourceClass, array $operations): ResourceMetadataCollection
    {
        return new ResourceMetadataCollection($resourceClass, [(new ApiResource())->withOperations(new Operations($operations))]);
    }

    private function factory(ResourceMetadataCollection $collection, string $draftPermission = self::PERMISSION, string $publishPermission = self::PERMISSION): ContentWriteSecurityResourceMetadataCollectionFactory
    {
        $decorated = $this->createMock(ResourceMetadataCollectionFactoryInterface::class);
        $decorated->expects(self::once())->method('create')->willReturn($collection);

        return new ContentWriteSecurityResourceMetadataCollectionFactory($decorated, new PublishableAttributeReader($this->createStub(ManagerRegistry::class)), $draftPermission, $publishPermission);
    }

    /**
     * @return array<string, bool>
     */
    private static function publishOnly(ResourceMetadataCollection $collection): array
    {
        $publishOnly = [];
        foreach ($collection as $resource) {
            foreach ($resource->getOperations() ?? [] as $key => $operation) {
                $publishOnly[$key] = $operation->getExtraProperties()[ContentWriteSecurityResourceMetadataCollectionFactory::PUBLISH_ONLY_EXTRA_PROPERTY] ?? false;
            }
        }

        return $publishOnly;
    }

    /**
     * @return array<string, ?string>
     */
    private static function messages(ResourceMetadataCollection $collection): array
    {
        $messages = [];
        foreach ($collection as $resource) {
            foreach ($resource->getOperations() ?? [] as $key => $operation) {
                $messages[$key] = $operation->getSecurityMessage();
            }
        }

        return $messages;
    }

    /**
     * @return array<string, ?string>
     */
    private static function securities(ResourceMetadataCollection $collection): array
    {
        $securities = [];
        foreach ($collection as $resource) {
            foreach ($resource->getOperations() ?? [] as $key => $operation) {
                $securities[$key] = $operation->getSecurity();
            }
        }

        return $securities;
    }
}
