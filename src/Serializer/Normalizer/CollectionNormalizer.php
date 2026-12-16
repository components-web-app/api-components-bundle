<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Serializer\Normalizer;

use Cwa\ApiBundle\Entity\Component\Collection;
use Cwa\ApiBundle\Helper\Collection\CollectionQueryParameters;
use Cwa\ApiBundle\Serializer\Normalizer\Trait\ObjectStackTrait;
use Cwa\ApiBundle\Serializer\ResourceMetadata\ResourceCollectionMetadata;
use Cwa\ApiBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Cwa\ApiBundle\Utility\ClassInfoTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class CollectionNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use ClassInfoTrait;
    use NormalizerAwareTrait;
    use ObjectStackTrait;

    private const ALREADY_CALLED = 'COLLECTION_NORMALIZER_ALREADY_CALLED';

    public function __construct(
        private readonly ResourceMetadataProvider $resourceMetadataProvider,
        private readonly CollectionQueryParameters $collectionQueryParameters,
    ) {
    }

    public function normalize($object, $format = null, array $context = []): float|array|\ArrayObject|bool|int|string|null
    {
        $context = self::withObjectBeingNormalized($object, $context);

        $resourceMetadata = $this->resourceMetadataProvider->findResourceMetadata($object);
        $resourceMetadata->setCollection(new ResourceCollectionMetadata($this->collectionQueryParameters->of($object)));

        return $this->normalizer->normalize($object, $format, $context);
    }

    public function supportsNormalization($data, $format = null, $context = []): bool
    {
        if (!\is_object($data) || $data instanceof \Traversable) {
            return false;
        }

        return !self::isBeingNormalized($data, $context)
            && $data instanceof Collection;
    }

    public function getSupportedTypes(?string $format): array
    {
        return [Collection::class => false];
    }
}
