<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Serializer\Normalizer;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use ApiPlatform\State\Pagination\Pagination;
use PHPUnit\Framework\TestCase;
use Ramsey\Uuid\Uuid;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Helper\ApiResourceRouteFinder;
use Silverback\ApiComponentsBundle\Helper\Collection\CollectionQueryParameters;
use Silverback\ApiComponentsBundle\Helper\Collection\GetCollectionOperationFinder;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\CollectionNormalizer;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceCollectionMetadata;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Routing\RouterInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class CollectionNormalizerTest extends TestCase
{
    public function test_a_collection_component_is_supported(): void
    {
        self::assertTrue(self::normalizer(new ResourceMetadataProvider())->supportsNormalization($this->collection()));
    }

    public function test_anything_other_than_a_collection_component_is_not_supported(): void
    {
        $normalizer = self::normalizer(new ResourceMetadataProvider());

        self::assertFalse($normalizer->supportsNormalization(['id' => 1]));
        self::assertFalse($normalizer->supportsNormalization(new \ArrayObject(['id' => 1])));
        self::assertFalse($normalizer->supportsNormalization(new \stdClass()));
        self::assertFalse($normalizer->supportsNormalization(new DummyComponent()));
    }

    public function test_a_collection_already_being_normalized_is_not_supported_again(): void
    {
        $normalizer = self::normalizer(new ResourceMetadataProvider());
        $collection = $this->collection();

        self::assertFalse($normalizer->supportsNormalization($collection, null, ['COLLECTION_NORMALIZER_ALREADY_CALLED' => [spl_object_id($collection)]]));
        $other = clone $collection;
        self::assertEquals($collection->getId(), $other->getId());
        self::assertTrue($normalizer->supportsNormalization($other, null, ['COLLECTION_NORMALIZER_ALREADY_CALLED' => [spl_object_id($collection)]]));
    }

    public function test_normalizing_a_collection_marks_its_metadata_and_is_not_supported_within_its_own_normalization(): void
    {
        $metadataProvider = new ResourceMetadataProvider();
        $normalizer = self::normalizer($metadataProvider);
        $collection = $this->collection();
        $supportedWithin = null;
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(static function (object $object, ?string $format, array $context) use ($normalizer, &$supportedWithin): array {
            $supportedWithin = $normalizer->supportsNormalization($object, $format, $context);

            return ['normalized' => true];
        });
        $normalizer->setNormalizer($inner);

        self::assertSame(['normalized' => true], $normalizer->normalize($collection, 'jsonld'));
        self::assertFalse($supportedWithin);
        self::assertEquals(new ResourceCollectionMetadata(['page']), $metadataProvider->findResourceMetadata($collection)->getCollection());
        self::assertSame([Collection::class => false], $normalizer->getSupportedTypes(null));
    }

    public function test_a_subclass_of_the_collection_component_lists_its_query_parameters(): void
    {
        $metadataProvider = new ResourceMetadataProvider();
        $normalizer = self::normalizer($metadataProvider);
        $collection = new class extends Collection {};
        $collection->setResourceIri('/listed');
        $normalizer->setNormalizer($this->createStub(NormalizerInterface::class));

        self::assertTrue($normalizer->supportsNormalization($collection));
        $normalizer->normalize($collection, 'jsonld');

        self::assertEquals(new ResourceCollectionMetadata(['page']), $metadataProvider->findResourceMetadata($collection)->getCollection());
    }

    private static function normalizer(ResourceMetadataProvider $metadataProvider): CollectionNormalizer
    {
        $router = new class implements RouterInterface {
            public function setContext(RequestContext $context): void
            {
            }

            public function getContext(): RequestContext
            {
                return new RequestContext();
            }

            public function getRouteCollection(): RouteCollection
            {
                return new RouteCollection();
            }

            public function generate(string $name, array $parameters = [], int $referenceType = self::ABSOLUTE_PATH): string
            {
                return $name;
            }

            public function match(string $pathinfo): array
            {
                return ['_api_resource_class' => DummyComponent::class, '_api_operation_name' => 'get_collection'];
            }
        };
        $factory = new class implements ResourceMetadataCollectionFactoryInterface {
            public function create(string $resourceClass): ResourceMetadataCollection
            {
                return new ResourceMetadataCollection($resourceClass, [(new ApiResource(class: $resourceClass))->withOperations(new Operations(['get_collection' => new GetCollection()]))]);
            }
        };

        return new CollectionNormalizer($metadataProvider, new CollectionQueryParameters(
            new ApiResourceRouteFinder($router),
            new GetCollectionOperationFinder($factory),
            new ServiceLocator([]),
            new Pagination(),
            new RequestStack(),
        ));
    }

    private function collection(): Collection
    {
        $collection = (new Collection())->setResourceIri('/listed');
        (new \ReflectionProperty($collection, 'id'))->setValue($collection, Uuid::uuid4());

        return $collection;
    }
}
