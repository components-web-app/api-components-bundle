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

use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Annotation\UploadableField;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReaderInterface;
use Silverback\ApiComponentsBundle\Factory\Uploadable\MediaObjectFactory;
use Silverback\ApiComponentsBundle\Helper\Uploadable\UploadableFileManager;
use Silverback\ApiComponentsBundle\HttpCache\CwaTagCollector;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\UploadableNormalizer;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadata;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyIntegerIdUploadable;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyIntegerIdUploadableChild;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\DummyUploadable;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

class UploadableNormalizerTest extends TestCase
{
    public function test_normalizing_leaves_the_file_fields_of_the_object_unchanged(): void
    {
        $object = new DummyUploadable();
        $object->setFilename('image-1a2b3c4d.png');
        $file = new File(__FILE__);
        $object->file = $file;

        $this->buildNormalizer(['other' => 'kept'])->normalize($object, 'jsonld');

        self::assertSame('image-1a2b3c4d.png', $object->getFilename());
        self::assertSame($file, $object->file);
    }

    public function test_the_file_field_and_its_stored_path_are_left_out_of_the_output(): void
    {
        $object = new DummyUploadable();
        $object->setFilename('image-1a2b3c4d.png');

        $normalized = $this->buildNormalizer(['file' => null, 'filename' => 'image-1a2b3c4d.png', 'other' => 'kept'])->normalize($object, 'jsonld');

        self::assertSame(['other' => 'kept'], $normalized);
    }

    public function test_an_array_object_output_has_the_file_fields_removed_too(): void
    {
        $object = new DummyUploadable();

        $normalized = $this->buildNormalizer(new \ArrayObject(['file' => null, 'filename' => 'image-1a2b3c4d.png', 'other' => 'kept']))->normalize($object, 'jsonld');

        self::assertInstanceOf(\ArrayObject::class, $normalized);
        self::assertSame(['other' => 'kept'], $normalized->getArrayCopy());
    }

    public function test_a_scalar_output_is_returned_unchanged(): void
    {
        self::assertSame('/dummy_uploadables/1', $this->buildNormalizer('/dummy_uploadables/1')->normalize(new DummyUploadable(), 'jsonld'));
    }

    public function test_media_objects_are_set_on_the_resource_metadata(): void
    {
        $metadata = new ResourceMetadata();
        $metadataProvider = $this->createStub(ResourceMetadataProvider::class);
        $metadataProvider->method('findResourceMetadata')->willReturn($metadata);

        $mediaObjectFactory = $this->createStub(MediaObjectFactory::class);
        $mediaObjectFactory->method('createMediaObjects')->willReturn(new ArrayCollection(['file' => []]));

        $this->buildNormalizer(['media' => 'normalized'], $mediaObjectFactory, $metadataProvider)->normalize(new DummyUploadable(), 'jsonld');

        self::assertSame(['media' => 'normalized'], $metadata->getMediaObjects());
    }

    public function test_a_manifest_builds_no_media_objects_and_still_leaves_out_the_file_fields(): void
    {
        $mediaObjectFactory = $this->createMock(MediaObjectFactory::class);
        $mediaObjectFactory->expects(self::never())->method('createMediaObjects');
        $metadataProvider = $this->createMock(ResourceMetadataProvider::class);
        $metadataProvider->expects(self::never())->method('findResourceMetadata');

        $normalized = $this->buildNormalizer(['file' => null, 'filename' => 'image-1a2b3c4d.png', 'other' => 'kept'], $mediaObjectFactory, $metadataProvider)
            ->normalize(new DummyUploadable(), 'jsonld', [CwaTagCollector::MANIFEST_CONTEXT_KEY => true]);

        self::assertSame(['other' => 'kept'], $normalized);
    }

    public function test_a_context_with_the_manifest_key_unset_to_false_still_builds_media_objects(): void
    {
        $metadata = new ResourceMetadata();
        $metadataProvider = $this->createStub(ResourceMetadataProvider::class);
        $metadataProvider->method('findResourceMetadata')->willReturn($metadata);
        $mediaObjectFactory = $this->createStub(MediaObjectFactory::class);
        $mediaObjectFactory->method('createMediaObjects')->willReturn(new ArrayCollection(['file' => []]));

        $this->buildNormalizer(['media' => 'normalized'], $mediaObjectFactory, $metadataProvider)
            ->normalize(new DummyUploadable(), 'jsonld', [CwaTagCollector::MANIFEST_CONTEXT_KEY => false]);

        self::assertSame(['media' => 'normalized'], $metadata->getMediaObjects());
    }

    public function test_an_uploadable_is_supported_whatever_its_id_unless_that_object_is_already_being_normalized(): void
    {
        $attributeReader = $this->createStub(UploadableAttributeReaderInterface::class);
        $attributeReader->method('isConfigured')->willReturn(true);
        $normalizer = new UploadableNormalizer($this->createStub(MediaObjectFactory::class), $attributeReader, $this->createStub(UploadableFileManager::class), $this->createStub(ResourceMetadataProvider::class));
        $child = new DummyIntegerIdUploadableChild(1);
        $parent = new DummyIntegerIdUploadable(1, $child);
        $withoutAnIdSet = new class {
            public int $id;
        };
        $supported = [];
        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturnCallback(static function (object $object, ?string $format, array $context) use ($normalizer, $parent, $child, &$supported): string {
            $supported = [$normalizer->supportsNormalization($parent, $format, $context), $normalizer->supportsNormalization($child, $format, $context)];

            return '/dummy_integer_id_uploadables/1';
        });
        $normalizer->setNormalizer($inner);
        $normalizer->normalize($parent, 'jsonld');

        self::assertSame([false, true], $supported);
        self::assertTrue($normalizer->supportsNormalization($parent));
        self::assertTrue($normalizer->supportsNormalization($withoutAnIdSet));
        self::assertFalse($normalizer->supportsNormalization('/dummy_uploadables/1'));
        self::assertFalse($normalizer->supportsNormalization(new ArrayCollection()));
    }

    private function buildNormalizer(array|\ArrayObject|string $innerOutput, ?MediaObjectFactory $mediaObjectFactory = null, ?ResourceMetadataProvider $metadataProvider = null): UploadableNormalizer
    {
        $fieldConfiguration = new UploadableField(adapter: 'local');
        $fieldConfiguration->property = 'filename';

        $attributeReader = $this->createStub(UploadableAttributeReaderInterface::class);
        $attributeReader->method('getConfiguredProperties')->willReturn(['file' => $fieldConfiguration]);

        $inner = $this->createStub(NormalizerInterface::class);
        $inner->method('normalize')->willReturn($innerOutput);

        $normalizer = new UploadableNormalizer(
            $mediaObjectFactory ?? $this->createStub(MediaObjectFactory::class),
            $attributeReader,
            $this->createStub(UploadableFileManager::class),
            $metadataProvider ?? $this->createStub(ResourceMetadataProvider::class),
        );
        $normalizer->setNormalizer($inner);

        return $normalizer;
    }
}
