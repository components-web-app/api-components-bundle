<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ChangeHistory;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\AttributeReader\TimestampedAttributeReader;
use Cwa\ApiBundle\AttributeReader\UploadableAttributeReader;
use Cwa\ApiBundle\Security\AdminRoles;
use Cwa\ApiBundle\Serializer\CwaGroups;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;

final class RecordedFields
{
    /**
     * @var array<class-string, array{fields: list<string>, relations: list<string>, files: array<string, string>, secured: array<string, list<string>>}>
     */
    private array $fields = [];

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly ClassMetadataFactoryInterface $serializerMetadataFactory,
        private readonly ResourceMetadataCollectionFactoryInterface $resourceMetadataFactory,
        private readonly PropertyMetadataFactoryInterface $propertyMetadataFactory,
        private readonly RoleHierarchyInterface $roleHierarchy,
        private readonly PublishableAttributeReader $publishableAttributeReader,
        private readonly UploadableAttributeReader $uploadableAttributeReader,
        private readonly TimestampedAttributeReader $timestampedAttributeReader,
    ) {
    }

    /**
     * @param class-string $class
     *
     * @return array{fields: list<string>, relations: list<string>, files: array<string, string>, secured: array<string, list<string>>}
     */
    public function of(string $class): array
    {
        return $this->fields[$class] ??= $this->find($class);
    }

    /**
     * @param class-string $class
     *
     * @return array{fields: list<string>, relations: list<string>, files: array<string, string>, secured: array<string, list<string>>}
     */
    private function find(string $class): array
    {
        $entityManager = $this->registry->getManagerForClass($class);
        $metadata = null === $entityManager || $entityManager->getMetadataFactory()->isTransient($class) ? null : $entityManager->getClassMetadata($class);
        if (!$metadata instanceof ClassMetadata) {
            return ['fields' => [], 'relations' => [], 'files' => [], 'secured' => []];
        }
        $reserved = $this->reserved($class, $metadata);
        $fields = array_filter($metadata->getFieldNames(), static fn (string $field): bool => !$metadata->isIdentifier($field) && !\in_array($field, $reserved, true));
        $relations = [];
        foreach ($metadata->getAssociationMappings() as $name => $mapping) {
            if ($mapping->isToOneOwningSide() && !\in_array($name, $reserved, true)) {
                $relations[] = $name;
            }
        }

        $isExposed = $this->exposedFilter($class);
        $fields = array_values(array_filter($fields, $isExposed));
        $relations = array_values(array_filter($relations, $isExposed));
        $files = [];
        if ($this->uploadableAttributeReader->isConfigured($class)) {
            foreach ($this->uploadableAttributeReader->getConfiguredProperties($class) as $property => $field) {
                $files[$property] = $field->property;
            }
        }
        $secured = [];
        foreach ([...$fields, ...$relations, ...array_keys($files)] as $property) {
            $propertyMetadata = $this->propertyMetadataFactory->create($class, $property);
            $expressions = array_values(array_unique(array_filter([$propertyMetadata->getSecurity(), $propertyMetadata->getSecurityPostDenormalize()], \is_string(...))));
            if ([] !== $expressions) {
                $secured[$property] = $expressions;
            }
        }

        return ['fields' => $fields, 'relations' => $relations, 'files' => $files, 'secured' => $secured];
    }

    /**
     * @param class-string $class
     *
     * @return \Closure(string): bool
     */
    private function exposedFilter(string $class): \Closure
    {
        [$readGroups, $writeGroups] = [$this->groups($class, true), $this->groups($class, false)];
        $attributes = $this->serializerMetadataFactory->getMetadataFor($class)->getAttributesMetadata();

        return static function (string $property) use ($readGroups, $writeGroups, $attributes): bool {
            $groups = isset($attributes[$property]) ? $attributes[$property]->getGroups() : [];

            return (null === $readGroups || [] !== array_intersect($groups, $readGroups))
                && (null === $writeGroups || [] !== array_intersect($groups, $writeGroups));
        };
    }

    /**
     * @param class-string $class
     *
     * @return list<string>|null
     */
    private function groups(string $class, bool $isRead): ?array
    {
        $groups = null;
        foreach ($this->resourceMetadataFactory->create($class) as $resource) {
            foreach ($resource->getOperations() ?? [] as $operation) {
                if ($isRead ? !$operation instanceof Get : !$operation instanceof Patch) {
                    continue;
                }
                $context = $isRead ? $operation->getNormalizationContext() : $operation->getDenormalizationContext();
                if (isset($context['groups'])) {
                    $groups = \is_array($context['groups']) ? array_values($context['groups']) : [$context['groups']];
                }
                break 2;
            }
        }

        $cwaGroups = CwaGroups::for($class, $isRead, $this->roleHierarchy->getReachableRoleNames([AdminRoles::CMS_ADMIN]));

        return [] === $cwaGroups ? $groups : [...($groups ?? []), ...$cwaGroups];
    }

    /**
     * @param class-string          $class
     * @param ClassMetadata<object> $metadata
     *
     * @return list<string>
     */
    private function reserved(string $class, ClassMetadata $metadata): array
    {
        $reserved = array_filter([$metadata->versionField]);
        if ($this->timestampedAttributeReader->isConfigured($class)) {
            $timestamped = $this->timestampedAttributeReader->getConfiguration($class);
            array_push($reserved, $timestamped->createdAtField, $timestamped->modifiedAtField);
        }
        if ($this->publishableAttributeReader->isConfigured($class)) {
            $publishable = $this->publishableAttributeReader->getConfiguration($class);
            array_push($reserved, $publishable->fieldName, $publishable->associationName, $publishable->reverseAssociationName);
        }
        if ($this->uploadableAttributeReader->isConfigured($class)) {
            foreach ($this->uploadableAttributeReader->getConfiguredProperties($class) as $property => $field) {
                array_push($reserved, $property, $field->property);
            }
        }

        return $reserved;
    }
}
