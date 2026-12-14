<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Mcp;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Mcp\ComponentFields;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponentWithRelations;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyNavigationLink;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyPublishableCustomComponent;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadableAndPublishable;

#[CoversClass(ComponentFields::class)]
final class ComponentFieldsTest extends ContentToolsTestCase
{
    public function test_columns_and_relations_the_component_owns_are_accepted(): void
    {
        $this->expectNotToPerformAssertions();

        $this->fields()->assertWritable(DummyPublishableComponent::class, ['reference' => 'a', 'uiComponent' => null, 'uiClassNames' => ['a']]);
        $this->fields()->assertWritable(DummyComponentWithRelations::class, ['photo' => '/x']);
        $this->fields()->assertWritable(DummyComponentWithRelations::class, ['photo' => null]);
        $this->fields()->assertWritable(DummyComponent::class, []);
    }

    public function test_a_links_route_and_raw_path_are_written_like_any_owned_column_and_relation(): void
    {
        $this->expectNotToPerformAssertions();

        $this->fields()->assertWritable(DummyNavigationLink::class, ['route' => '/_/routes//about', 'rawPath' => '#top']);
        $this->fields()->assertWritable(DummyNavigationLink::class, ['route' => null, 'rawPath' => null]);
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
        self::assertRefused(422, 'These fields cannot be set: ' . $field . '. The fields are ', fn () => $this->fields()->assertWritable($class, ['uiComponent' => 'a', $field => null]));
    }

    public function test_the_refusal_lists_the_fields_in_order(): void
    {
        self::assertRefused(422, 'These fields cannot be set: b, a. The fields are photo, uiClassNames, uiComponent.', fn () => $this->fields()->assertWritable(DummyComponentWithRelations::class, ['b' => 1, 'a' => 1]));
    }

    public function test_the_fields_a_tool_cannot_write_are_named_in_the_order_given(): void
    {
        self::assertSame(['main', 'createdAt', 'id'], $this->fields()->refused(DummyComponentWithRelations::class, ['photo', 'main', 'uiComponent', 'createdAt', 'id']));
        self::assertSame([], $this->fields()->refused(DummyComponentWithRelations::class, ['photo']));
        self::assertSame(['reference'], (new ComponentFields(self::createStub(ManagerRegistry::class), $this->publishableAttributeReader, new UploadableAttributeReader($this->registry, true)))->refused(DummyComponent::class, ['reference']));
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

        self::assertSame(['liveAt', 'liveUntil'], (new ComponentFields($registry, $this->publishableAttributeReader, new UploadableAttributeReader($this->registry, true)))->refused(DummyComponent::class, ['html', 'liveAt', 'liveUntil']));
    }

    public function test_a_relation_never_takes_a_document(): void
    {
        self::assertRefused(422, 'photo: send the @id of an existing resource, or null.', fn () => $this->fields()->assertWritable(DummyComponentWithRelations::class, ['photo' => ['@id' => '/x']]));
    }

    public function test_a_class_with_no_entity_manager_is_refused(): void
    {
        $fields = new ComponentFields(self::createStub(ManagerRegistry::class), $this->publishableAttributeReader, new UploadableAttributeReader($this->registry, true));

        self::assertRefused(422, 'This component is not stored in the database.', static fn () => $fields->assertWritable(DummyComponent::class, []));
    }

    private function fields(): ComponentFields
    {
        return new ComponentFields($this->registry, $this->publishableAttributeReader, new UploadableAttributeReader($this->registry, true));
    }
}
