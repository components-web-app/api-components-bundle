<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;

final readonly class ComponentFields
{
    private const array NEVER_WRITTEN = ['createdAt', 'modifiedAt', 'publishedAt', 'liveAt'];

    public function __construct(
        private ManagerRegistry $registry,
        private PublishableAttributeReader $publishableAttributeReader,
        private UploadableAttributeReader $uploadableAttributeReader,
    ) {
    }

    /**
     * @param class-string<AbstractComponent> $class
     * @param array<array-key, mixed>         $fields
     */
    public function assertWritable(string $class, array $fields): void
    {
        $metadata = $this->registry->getManagerForClass($class)?->getClassMetadata($class);
        if (!$metadata instanceof ClassMetadata) {
            throw new ToolRefusedException('This component is not stored in the database.');
        }

        $relations = $this->relations($metadata);
        $writable = array_diff([...$this->columns($metadata), ...$relations], $this->reserved($class));
        sort($writable);

        $refused = array_diff(array_map(strval(...), array_keys($fields)), $writable);
        if ([] !== $refused) {
            throw new ToolRefusedException(\sprintf('These fields cannot be set: %s. The fields are %s.', implode(', ', $refused), implode(', ', $writable)));
        }

        foreach (array_intersect_key($fields, array_flip($relations)) as $relation => $value) {
            if (null !== $value && !\is_string($value)) {
                throw new ToolRefusedException(\sprintf('%s: send the @id of an existing resource, or null.', $relation));
            }
        }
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

        return $reserved;
    }
}
