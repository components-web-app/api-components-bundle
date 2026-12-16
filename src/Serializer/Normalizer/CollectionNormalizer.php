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

use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Helper\Collection\CollectionQueryParameters;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\Trait\ObjectStackTrait;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceCollectionMetadata;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Silverback\ApiComponentsBundle\Utility\ClassInfoTrait;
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
