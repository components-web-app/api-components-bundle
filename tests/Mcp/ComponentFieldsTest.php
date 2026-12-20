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

use Cwa\ApiBundle\Mcp\ComponentFields;
use Cwa\ApiBundle\Mcp\ToolRefusedException;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\AnnouncementPageData;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyPublishableCustomComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageDataWithRoute;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

#[CoversClass(ComponentFields::class)]
final class ComponentFieldsTest extends ContentToolsTestCase
{
    public function test_columns_and_relations_the_component_owns_are_accepted(): void
    {
        $this->expectNotToPerformAssertions();

        $this->componentFields()->assertWritable(DummyPublishableComponent::class, ['reference' => 'a', 'uiComponent' => null, 'uiClassNames' => ['a']]);
        $this->componentFields()->assertWritable(DummyComponentWithRelations::class, ['photo' => '/x']);
        $this->componentFields()->assertWritable(DummyComponentWithRelations::class, ['photo' => null]);
        $this->componentFields()->assertWritable(DummyComponent::class, []);
    }

    public function test_a_links_route_and_raw_path_are_written_like_any_owned_column_and_relation(): void
    {
        $this->expectNotToPerformAssertions();

        $this->componentFields()->assertWritable(DummyNavigationLink::class, ['route' => '/_/routes//about', 'rawPath' => '#top']);
        $this->componentFields()->assertWritable(DummyNavigationLink::class, ['route' => null, 'rawPath' => null]);
    }

    public static function refusedFields(): iterable
    {
        foreach (['id', 'resourceVersion', 'publishedAt', 'liveAt', 'createdAt', 'modifiedAt', 'publishedResource', 'draftResource', 'componentPositions', 'componentGroups', 'photos', 'main', 'sides', '@id', '0'] as $field) {
            yield 'field ' . $field => [DummyComponentWithRelations::class, $field];
        }
        yield 'a stored file' => [DummyUploadableAndPublishable::class, 'filename'];
        yield 'an upload' => [DummyUploadableAndPublishable::class, 'file'];
        yield 'a renamed publication date' => [DummyPublishableCustomComponent::class, 'customPublishedAt'];
        yield 'a renamed published version' => [DummyPublishableCustomComponent::class, 'customPublishedResource'];
    }

    #[DataProvider('refusedFields')]
    public function test_any_other_field_is_refused(string $class, string $field): void
    {
        self::assertRefused(422, 'These fields cannot be set: ' . $field . '. The fields are ', fn () => $this->componentFields()->assertWritable($class, ['uiComponent' => 'a', $field => null]));
    }

    public function test_the_refusal_lists_the_fields_in_order(): void
    {
        self::assertRefused(422, 'These fields cannot be set: b, a. The fields are photo, uiClassNames, uiComponent.', fn () => $this->componentFields()->assertWritable(DummyComponentWithRelations::class, ['b' => 1, 'a' => 1]));
    }

    public function test_the_fields_a_tool_cannot_write_are_named_in_the_order_given(): void
    {
        self::assertSame(['main', 'createdAt', 'id'], $this->componentFields()->refused(DummyComponentWithRelations::class, ['photo', 'main', 'uiComponent', 'createdAt', 'id']));
        self::assertSame([], $this->componentFields()->refused(DummyComponentWithRelations::class, ['photo']));
        self::assertSame(['reference'], $this->componentFields(self::createStub(ManagerRegistry::class))->refused(DummyComponent::class, ['reference']));
    }

    public function test_a_component_column_named_as_a_route_publication_date_is_never_written(): void
    {
        $metadata = new ClassMetadata(DummyComponent::class);
        foreach (['html', 'liveAt', 'liveUntil'] as $field) {
            $metadata->mapField(['fieldName' => $field, 'type' => 'string']);
        }
        $entityManager = self::createStub(EntityManagerInterface::class);
        $entityManager->method('getClassMetadata')->willReturn($metadata);
        $registry = self::createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        self::assertSame(['liveAt', 'liveUntil'], $this->componentFields($registry)->refused(DummyComponent::class, ['html', 'liveAt', 'liveUntil']));
    }

    public function test_a_relation_never_takes_a_document(): void
    {
        self::assertRefused(422, 'photo: send the @id of an existing resource, or null.', fn () => $this->componentFields()->assertWritable(DummyComponentWithRelations::class, ['photo' => ['@id' => '/x']]));
    }

    public function test_an_upload_field_is_refused_with_the_argument_that_sets_it(): void
    {
        self::assertRefused(422, 'These fields cannot be set: a, file. The fields are uiClassNames, uiComponent. An upload field is set with copyFiles.', fn () => $this->componentFields()->assertWritable(DummyUploadableAndPublishable::class, ['a' => 1, 'file' => '/x']));
        foreach ([DummyUploadableAndPublishable::class, DummyComponent::class] as $class) {
            try {
                $this->componentFields()->assertWritable($class, ['a' => 1]);
                self::fail('The field was not refused.');
            } catch (ToolRefusedException $exception) {
                self::assertStringNotContainsString('copyFiles', $exception->getMessage());
            }
        }
    }

    public function test_a_class_with_no_entity_manager_is_refused(): void
    {
        $fields = $this->componentFields(self::createStub(ManagerRegistry::class));

        self::assertRefused(422, 'This type is not stored in the database.', static fn () => $fields->assertWritable(DummyComponent::class, []));
    }

    public function test_a_property_the_api_does_not_write_is_refused(): void
    {
        $fields = $this->componentFields(notWritten: ['reference']);

        self::assertSame(['reference'], $fields->refused(DummyPublishableComponent::class, ['reference', 'uiComponent']));
        self::assertSame(['uiClassNames' => 'json', 'uiComponent' => 'string'], $fields->types(DummyPublishableComponent::class));
    }

    public function test_the_fields_of_page_data_leave_out_what_every_page_has_and_its_component_properties(): void
    {
        self::assertSame(['strapline' => 'string'], array_diff_key($this->componentFields()->types(AnnouncementPageData::class), ['internalCode' => true]));
        self::assertSame(['relatedRoute' => '@id of a Route'], $this->componentFields()->types(PageDataWithRoute::class));
        self::assertSame(['title', 'page', 'parentPage', 'parentPageData', 'route', 'isReachableWithoutRoute', 'metaDescription', 'text'], $this->componentFields()->refused(AnnouncementPageData::class, ['title', 'page', 'parentPage', 'parentPageData', 'route', 'isReachableWithoutRoute', 'metaDescription', 'text', 'strapline']));
    }

    public function test_the_component_properties_of_page_data_are_named_in_order_with_the_class_each_takes(): void
    {
        self::assertSame(['picture' => DummyUploadableAndPublishable::class, 'text' => DummyPublishableComponent::class], $this->componentFields()->componentProperties(AnnouncementPageData::class));
        self::assertSame(['picture' => DummyUploadableAndPublishable::class], $this->componentFields(notWritten: ['text'])->componentProperties(AnnouncementPageData::class));
        self::assertSame([], $this->componentFields()->componentProperties(PageDataWithRoute::class));
        self::assertSame([], $this->componentFields()->componentProperties(DummyComponentWithRelations::class));
    }

    public function test_a_component_property_is_refused_as_a_field_with_the_tool_that_fills_it(): void
    {
        self::assertRefused(422, 'A component property is filled with add_component, pageData and property.', fn () => $this->componentFields()->assertWritable(AnnouncementPageData::class, ['text' => '/x']));
    }

    public function test_the_types_of_a_class_with_no_entity_manager_are_unknown(): void
    {
        self::assertNull($this->componentFields(self::createStub(ManagerRegistry::class))->types(DummyComponent::class));
    }
}
