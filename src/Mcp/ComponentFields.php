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

use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;

final readonly class ComponentFields
{
    private const array NEVER_WRITTEN = ['createdAt', 'modifiedAt', 'publishedAt', 'liveAt', 'liveUntil'];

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
        $metadata = $this->metadata($class) ?? throw new ToolRefusedException('This component is not stored in the database.');
        $writable = $this->writable($metadata, $class);
        $refused = array_values(array_diff(array_map(strval(...), array_keys($fields)), $writable));
        if ([] !== $refused) {
            $hint = [] === array_intersect($refused, $this->uploadFields($class)) ? '' : ' An upload field is set with copyFiles.';
            throw new ToolRefusedException(\sprintf('These fields cannot be set: %s. The fields are %s.%s', implode(', ', $refused), implode(', ', $writable), $hint));
        }

        foreach (array_intersect_key($fields, array_flip($this->relations($metadata))) as $relation => $value) {
            if (null !== $value && !\is_string($value)) {
                throw new ToolRefusedException(\sprintf('%s: send the @id of an existing resource, or null.', $relation));
            }
        }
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
        $writable = array_values(array_diff([...$this->columns($metadata), ...$this->relations($metadata)], $this->reserved($class)));
        sort($writable);

        return $writable;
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
    private function uploadFields(string $class): array
    {
        return $this->uploadableAttributeReader->isConfigured($class) ? array_keys(iterator_to_array($this->uploadableAttributeReader->getConfiguredProperties($class))) : [];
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
