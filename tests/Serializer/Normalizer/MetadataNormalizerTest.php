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

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\MetadataNormalizer;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadata;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyIntegerIdUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyIntegerIdUploadableChild;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class MetadataNormalizerTest extends TestCase
{
    public function test_only_an_object_with_resource_metadata_is_supported(): void
    {
        $provider = new ResourceMetadataProvider();
        $normalizer = new MetadataNormalizer('_metadata', $provider);
        $object = new class {
            public int $id;
        };

        self::assertFalse($normalizer->supportsNormalization('/dummy_components/1'));
        self::assertFalse($normalizer->supportsNormalization($object));

        $provider->findResourceMetadata($object);

        self::assertTrue($normalizer->supportsNormalization($object));
    }

    public function test_an_embedded_resource_with_its_parents_id_has_its_own_metadata(): void
    {
        $provider = new ResourceMetadataProvider();
        $normalizer = new MetadataNormalizer('_metadata', $provider);
        $child = new DummyIntegerIdUploadableChild(1);
        $parent = new DummyIntegerIdUploadable(1, $child);
        $provider->findResourceMetadata($parent)->setPersisted(true);
        $provider->findResourceMetadata($child)->setPersisted(false);
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(static function (object $object, ?string $format, array $context) use ($normalizer, $parent, $child): array {
            if ($object instanceof ResourceMetadata) {
                return ['persisted' => $object->getPersisted()];
            }
            self::assertFalse($normalizer->supportsNormalization($object, $format, $context));
            if ($object === $child) {
                self::assertFalse($normalizer->supportsNormalization($parent, $format, $context));

                return [];
            }
            self::assertTrue($normalizer->supportsNormalization($child, $format, $context));

            return ['child' => $normalizer->normalize($child, $format, $context)];
        });
        $normalizer->setNormalizer($inner);

        self::assertSame(['child' => ['_metadata' => ['persisted' => false]], '_metadata' => ['persisted' => true]], $normalizer->normalize($parent, 'jsonld'));
    }
}
