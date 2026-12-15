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

use ApiPlatform\Metadata\ResourceClassResolverInterface;
use Doctrine\ORM\EntityManagerInterface;
use Silverback\ApiComponentsBundle\Entity\Utility\VersionedInterface;
use Silverback\ApiComponentsBundle\Helper\Realtime\LastWriteResolver;
use Silverback\ApiComponentsBundle\Serializer\Normalizer\Trait\ObjectStackTrait;
use Silverback\ApiComponentsBundle\Serializer\ResourceMetadata\ResourceMetadataProvider;
use Silverback\ApiComponentsBundle\Utility\ClassInfoTrait;
use Symfony\Component\PropertyInfo\Extractor\ReflectionExtractor;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareInterface;
use Symfony\Component\Serializer\Normalizer\NormalizerAwareTrait;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class PersistedNormalizer implements NormalizerInterface, NormalizerAwareInterface
{
    use ClassInfoTrait;
    use NormalizerAwareTrait;
    use ObjectStackTrait;

    private const ALREADY_CALLED = 'PERSISTED_NORMALIZER_ALREADY_CALLED';

    /** @var array<string, bool> */
    private array $classesWithId = [];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private ResourceClassResolverInterface $resourceClassResolver,
        private ResourceMetadataProvider $resourceMetadataProvider,
        private ?LastWriteResolver $lastWriteResolver = null,
    ) {
    }

    public function normalize($object, $format = null, array $context = []): float|array|\ArrayObject|bool|int|string|null
    {
        $context = self::withObjectBeingNormalized($object, $context);

        $resourceMetadata = $this->resourceMetadataProvider->findResourceMetadata($object);
        $resourceMetadata->setPersisted($this->entityManager->contains($object));
        $resourceMetadata->setLastWrite(\array_key_exists(LastWriteResolver::CONTEXT_KEY, $context) ? $context[LastWriteResolver::CONTEXT_KEY] : $this->lastWriteResolver?->resolve());
        if ($object instanceof VersionedInterface) {
            $resourceMetadata->setVersion($object->getResourceVersion());
        }

        return $this->normalizer->normalize($object, $format, $context);
    }

    public function supportsNormalization($data, $format = null, $context = []): bool
    {
        if (!\is_object($data) || $data instanceof \Traversable) {
            return false;
        }

        return !self::isBeingNormalized($data, $context)
            && $this->resourceClassResolver->isResourceClass($class = $this->getObjectClass($data))
            && $this->hasId($class);
    }

    private function hasId(string $class): bool
    {
        return $this->classesWithId[$class] ??= null !== (new ReflectionExtractor())->getReadInfo($class, 'id', ['enable_getter_setter_extraction' => true]);
    }

    public function getSupportedTypes(?string $format): array
    {
        return [
            // 'object' => null, // Doesn't support any classes or interfaces
            '*' => false, // Supports any other types, but the result is not cacheable
            // MyCustomClass::class => true, // Supports MyCustomClass and result is cacheable
        ];
    }
}
