<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Serializer\Normalizer;

use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\Helper\Timestamped\TimestampedDataPersister;
use Cwa\ApiBundle\Utility\ClassMetadataTrait;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\DenormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\DenormalizerInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class TimestampedNormalizer implements DenormalizerInterface, DenormalizerAwareInterface
{
    use ClassMetadataTrait;

    use DenormalizerAwareTrait;

    private const ALREADY_CALLED = 'TIMESTAMPED_NORMALIZER_ALREADY_CALLED';

    private TimestampedAttributeReader $annotationReader;
    private TimestampedDataPersister $timestampedDataPersister;

    public function __construct(ManagerRegistry $registry, TimestampedAttributeReader $annotationReader, TimestampedDataPersister $timestampedDataPersister)
    {
        $this->initRegistry($registry);
        $this->annotationReader = $annotationReader;
        $this->timestampedDataPersister = $timestampedDataPersister;
    }

    public function supportsDenormalization($data, $type, $format = null, array $context = []): bool
    {
        if (!isset($context[self::ALREADY_CALLED])) {
            $context[self::ALREADY_CALLED] = [];
        }
        $id = $type;

        return !\in_array($id, $context[self::ALREADY_CALLED], true) && $this->annotationReader->isConfigured($type);
    }

    public function denormalize($data, $type, $format = null, array $context = []): mixed
    {
        $context[self::ALREADY_CALLED][] = $type;

        if (!\is_array($data)) {
            return $this->denormalizer->denormalize($data, $type, $format, $context);
        }

        $objectToPopulate = $context[AbstractNormalizer::OBJECT_TO_POPULATE] ?? null;
        $isNew = !$objectToPopulate instanceof $type;

        $persistedCreatedAt = $objectToPopulate instanceof $type ? $this->getCreatedAt($objectToPopulate) : null;

        $object = $this->denormalizer->denormalize($data, $type, $format, $context);
        if (!$object instanceof $type) {
            return $object;
        }

        if (null !== $persistedCreatedAt) {
            $configuration = $this->annotationReader->getConfiguration($object);
            $this->getClassMetadata($object)->setFieldValue($object, $configuration->createdAtField, $persistedCreatedAt);
        }

        $this->timestampedDataPersister->persistTimestampedFields($object, $isNew);

        return $object;
    }

    private function getCreatedAt(object $object): ?\DateTimeInterface
    {
        $configuration = $this->annotationReader->getConfiguration($object);

        return $this->getClassMetadata($object)->getFieldValue($object, $configuration->createdAtField);
    }

    public function getSupportedTypes(?string $format): array
    {
        return ['object' => false];
    }
}
