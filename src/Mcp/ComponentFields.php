<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use ApiPlatform\Metadata\Exception\PropertyNotFoundException;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Metadata\Factory\PageDataMetadataFactoryInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;

final readonly class ComponentFields
{
    private const array NEVER_WRITTEN = ['createdAt', 'modifiedAt', 'publishedAt', 'liveAt', 'liveUntil'];

    public function __construct(
        private ManagerRegistry $registry,
        private PublishableAttributeReader $publishableAttributeReader,
        private UploadableAttributeReader $uploadableAttributeReader,
        private PropertyMetadataFactoryInterface $propertyMetadataFactory,
        private PageDataMetadataFactoryInterface $pageDataMetadataFactory,
    ) {
    }

    /**
     * @param class-string<AbstractComponent|AbstractPageData> $class
     * @param array<array-key, mixed>                          $fields
     */
    public function assertWritable(string $class, array $fields): void
    {
        $metadata = $this->metadata($class) ?? throw new ToolRefusedException('This type is not stored in the database.');
        $writable = $this->writable($metadata, $class);
        $refused = array_values(array_diff(array_map(strval(...), array_keys($fields)), $writable));
        if ([] !== $refused) {
            $hint = [] === array_intersect($refused, $this->uploadFields($class)) ? '' : ' An upload field is set with copyFiles.';
            $hint .= [] === array_intersect($refused, array_keys($this->componentProperties($class))) ? '' : ' A component property is filled with add_component, pageData and property.';
            throw new ToolRefusedException(\sprintf('These fields cannot be set: %s. %s.%s', implode(', ', $refused), [] === $writable ? 'There are no fields to set' : 'The fields are ' . implode(', ', $writable), $hint));
        }

        foreach (array_intersect_key($fields, array_flip($this->relations($metadata))) as $relation => $value) {
            if (null !== $value && !\is_string($value)) {
                throw new ToolRefusedException(\sprintf('%s: send the @id of an existing resource, or null.', $relation));
            }
        }
    }

    /**
     * @param class-string $class
     *
     * @return array<string, string>|null
     */
    public function types(string $class): ?array
    {
        $metadata = $this->metadata($class);
        if (null === $metadata) {
            return null;
        }
        $types = [];
        foreach ($this->writable($metadata, $class) as $field) {
            $types[$field] = $metadata->hasField($field) ? (string) $metadata->getTypeOfField($field) : \sprintf('@id of a %s', ContentClasses::nameOf($metadata->getAssociationTargetClass($field)));
        }

        return $types;
    }

    /**
     * @param class-string $class
     *
     * @return array<string, class-string<AbstractComponent>>
     */
    public function componentProperties(string $class): array
    {
        $metadata = $this->metadata($class);
        $properties = [];
        foreach ($this->pageDataRelations($class) as $name => $target) {
            if (is_a($target, AbstractComponent::class, true) && true === $metadata?->getAssociationMapping($name)->isToOneOwningSide() && $this->isWritable($class, $name)) {
                $properties[$name] = $target;
            }
        }
        ksort($properties);

        return $properties;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    public function uploadFields(string $class): array
    {
        return $this->uploadableAttributeReader->isConfigured($class) ? array_keys(iterator_to_array($this->uploadableAttributeReader->getConfiguredProperties($class))) : [];
    }

    /**
     * @param class-string $class
     * @param list<string> $fields
     *
     * @return list<string>
     */
    public function refused(string $class, array $fields): array
    {
        $metadata = $this->metadata($class);

        return array_values(null === $metadata ? $fields : array_diff($fields, $this->writable($metadata, $class)));
    }

    /**
     * @param class-string $class
     *
     * @return ClassMetadata<object>|null
     */
    private function metadata(string $class): ?ClassMetadata
    {
        $metadata = $this->registry->getManagerForClass($class)?->getClassMetadata($class);

        return $metadata instanceof ClassMetadata ? $metadata : null;
    }

    /**
     * @param ClassMetadata<object> $metadata
     * @param class-string          $class
     *
     * @return list<string>
     */
    private function writable(ClassMetadata $metadata, string $class): array
    {
        $writable = array_values(array_filter(
            array_diff([...$this->columns($metadata), ...$this->relations($metadata)], $this->reserved($class)),
            fn (string $field): bool => $this->isWritable($class, $field),
        ));
        sort($writable);

        return $writable;
    }

    /**
     * @param class-string $class
     */
    private function isWritable(string $class, string $field): bool
    {
        try {
            return false !== $this->propertyMetadataFactory->create($class, $field)->isWritable();
        } catch (PropertyNotFoundException) {
            return false;
        }
    }

    /**
     * @param class-string $class
     *
     * @return array<string, class-string>
     */
    private function pageDataRelations(string $class): array
    {
        $relations = [];
        if (is_a($class, AbstractPageData::class, true)) {
            foreach ($this->pageDataMetadataFactory->create($class)->getProperties() as $property) {
                $relations[$property->getProperty()] = $property->getComponentClass();
            }
        }

        return $relations;
    }

    /**
     * @param ClassMetadata<object> $metadata
     *
     * @return list<string>
     */
    private function columns(ClassMetadata $metadata): array
    {
        return array_values(array_filter(
            $metadata->getFieldNames(),
            static fn (string $field): bool => !$metadata->isIdentifier($field) && $field !== $metadata->versionField,
        ));
    }

    /**
     * @param ClassMetadata<object> $metadata
     *
     * @return list<string>
     */
    private function relations(ClassMetadata $metadata): array
    {
        $relations = [];
        foreach ($metadata->getAssociationMappings() as $name => $mapping) {
            if ($mapping->isToOneOwningSide() && null === $mapping->inversedBy) {
                $relations[] = $name;
            }
        }

        return $relations;
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function reserved(string $class): array
    {
        $reserved = self::NEVER_WRITTEN;
        if ($this->publishableAttributeReader->isConfigured($class)) {
            $publishable = $this->publishableAttributeReader->getConfiguration($class);
            array_push($reserved, $publishable->fieldName, $publishable->associationName, $publishable->reverseAssociationName);
        }
        if ($this->uploadableAttributeReader->isConfigured($class)) {
            foreach ($this->uploadableAttributeReader->getConfiguredProperties($class) as $field) {
                $reserved[] = $field->property;
            }
        }

        if (is_a($class, AbstractPageData::class, true)) {
            $root = $this->metadata(AbstractPageData::class);
            $settable = array_filter($this->pageDataRelations($class), static fn (string $target): bool => !is_a($target, AbstractComponent::class, true));
            array_push($reserved, ...($root?->getFieldNames() ?? []), ...($root?->getAssociationNames() ?? []), ...array_diff($this->metadata($class)?->getAssociationNames() ?? [], array_keys($settable)));
        }

        return $reserved;
    }
}
