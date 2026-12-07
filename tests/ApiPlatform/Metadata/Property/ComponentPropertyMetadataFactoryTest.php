<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\ApiPlatform\Metadata\Property;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Property\ComponentPropertyMetadataFactory;
use Silverback\ApiComponentsBundle\Entity\Component\Form;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Page;

#[CoversClass(ComponentPropertyMetadataFactory::class)]
class ComponentPropertyMetadataFactoryTest extends TestCase
{
    public static function components(): iterable
    {
        yield 'the abstract component' => [AbstractComponent::class];
        yield 'a component' => [Form::class];
    }

    #[DataProvider('components')]
    public function test_a_components_positions_accept_nested_documents(string $resourceClass): void
    {
        $metadata = new ApiProperty(description: 'decorated', writableLink: false);

        $created = $this->create($metadata, $resourceClass, 'componentPositions');

        self::assertTrue($created->isWritableLink());
        self::assertSame('decorated', $created->getDescription());
    }

    public static function otherProperties(): iterable
    {
        foreach ([null, false, true] as $writableLink) {
            $name = var_export($writableLink, true);
            yield "another property of a component, $name" => [$writableLink, Form::class, 'componentGroups'];
            yield "the positions of a component group, $name" => [$writableLink, ComponentGroup::class, 'componentPositions'];
            yield "a property of a page, $name" => [$writableLink, Page::class, 'layout'];
            yield "a property of an application resource, $name" => [$writableLink, \stdClass::class, 'user'];
        }
    }

    #[DataProvider('otherProperties')]
    public function test_every_other_property_keeps_its_own_writable_link(?bool $writableLink, string $resourceClass, string $property): void
    {
        $metadata = new ApiProperty(writableLink: $writableLink);

        self::assertSame($metadata, $this->create($metadata, $resourceClass, $property));
    }

    private function create(ApiProperty $metadata, string $resourceClass, string $property): ApiProperty
    {
        $options = ['serializer_groups' => ['group']];
        $decorated = $this->createMock(PropertyMetadataFactoryInterface::class);
        $decorated->expects(self::once())->method('create')->with($resourceClass, $property, $options)->willReturn($metadata);

        return (new ComponentPropertyMetadataFactory($decorated))->create($resourceClass, $property, $options);
    }
}
