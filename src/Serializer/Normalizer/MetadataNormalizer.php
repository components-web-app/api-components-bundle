<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Serializer\Normalizer;

use Silverback\ApiComponentsBundle\Serializer\Normalizer\Trait\ObjectStackTrait;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class MetadataNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use NormalizerAwareTrait;
    use ObjectStackTrait;

    private const ALREADY_CALLED = 'METADATA_NORMALIZER_ALREADY_CALLED';

    public function __construct(private string $metadataKey, private readonly ResourceMetadataProvider $resourceMetadataProvider)
    {
    }

    public function supportsNormalization($data, $format = null, array $context = []): bool
    {
        if (!\is_object($data)) {
            return false;
        }
        if (!$this->resourceMetadataProvider->resourceMetadataExists($data)) {
            return false;
        }

        return !self::isBeingNormalized($data, $context);
    }

    public function normalize($object, $format = null, array $context = []): float|array|\ArrayObject|bool|int|string|null
    {
        $context = self::withObjectBeingNormalized($object, $context);
        $metadataContext = $context;
        unset($metadataContext['operation'], $metadataContext['operation_name'], $metadataContext['resource_class']);
        if (isset($metadataContext['groups'])) {
            $metadataContext['groups'][] = 'cwa_resource:metadata';
        } else {
            $metadataContext['groups'] = ['cwa_resource:metadata'];
        }

        $resourceMetadata = $this->resourceMetadataProvider->findResourceMetadata($object);

        $metadataContext['api_sub_level'] = true;
        $normalizedResourceMetadata = $this->normalizer->normalize($resourceMetadata, $format, $metadataContext);
        $data = $this->normalizer->normalize($object, $format, $context);

        if (!\is_array($data)) {
            return $data;
        }

        $data[$this->metadataKey] = empty($normalizedResourceMetadata) ? null : $normalizedResourceMetadata;

        return $data;
    }

    /**
     * Returns the types potentially supported by this normalizer.
     *
     * For each supported formats (if applicable), the supported types should be
     * returned as keys, and each type should be mapped to a boolean indicating
     * if the result of supportsNormalization() can be cached or not
     * (a result cannot be cached when it depends on the context or on the data.)
     * A null value means that the normalizer does not support the corresponding
     * type.
     *
     * Use type "object" to match any classes or interfaces,
     * and type "*" to match any types.
     */
    public function getSupportedTypes(?string $format): array
    {
        return ['object' => false];
    }
}
