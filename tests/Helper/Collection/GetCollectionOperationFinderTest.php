<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Collection;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Collection\GetCollectionOperationFinder;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;

final class GetCollectionOperationFinderTest extends TestCase
{
    public function test_the_first_get_collection_operation_of_the_resource_is_found(): void
    {
        $first = new GetCollection(name: 'first');
        $finder = $this->finder(
            new ApiResource(class: DummyComponent::class),
            (new ApiResource(class: DummyComponent::class))->withOperations(new Operations(['get' => new Get(), 'post' => new Post(), 'first' => $first, 'second' => new GetCollection(name: 'second')])),
        );

        self::assertSame($first, $finder->find(DummyComponent::class));
    }

    public function test_a_collection_operation_that_is_not_a_get_is_not_found(): void
    {
        $finder = $this->finder((new ApiResource(class: DummyComponent::class))->withOperations(new Operations(['post' => new Post(), 'get' => new Get(), 'put_collection' => (new GetCollection())->withMethod('PUT')])));

        self::assertNull($finder->find(DummyComponent::class));
    }

    private function finder(ApiResource ...$resources): GetCollectionOperationFinder
    {
        $factory = $this->createMock(ResourceMetadataCollectionFactoryInterface::class);
        $factory->expects(self::once())->method('create')->with(DummyComponent::class)->willReturn(new ResourceMetadataCollection(DummyComponent::class, $resources));

        return new GetCollectionOperationFinder($factory);
    }
}
