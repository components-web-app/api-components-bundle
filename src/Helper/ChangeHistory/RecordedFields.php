<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ChangeHistory;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\TimestampedAttributeReader;
use Silverback\ApiComponentsBundle\AttributeReader\UploadableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Security\AdminRoles;
use Silverback\ApiComponentsBundle\Serializer\MappingLoader\CwaResourceLoader;
use Symfony\Component\Security\Core\Role\RoleHierarchyInterface;
use Symfony\Component\Serializer\Mapping\Factory\ClassMetadataFactoryInterface;

final class RecordedFields
{
    /**
     * @var array<class-string, array{fields: list<string>, relations: list<string>, secured: array<string, list<string>>}>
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
     * @return array{fields: list<string>, relations: list<string>, secured: array<string, list<string>>}
     */
    public function of(string $class): array
    {
        return $this->fields[$class] ??= $this->find($class);
    }

    /**
     * @param class-string $class
     *
     * @return array{fields: list<string>, relations: list<string>, secured: array<string, list<string>>}
     */
    private function find(string $class): array
    {
        $entityManager = $this->registry->getManagerForClass($class);
        $metadata = null === $entityManager || $entityManager->getMetadataFactory()->isTransient($class) ? null : $entityManager->getClassMetadata($class);
        if (!$metadata instanceof ClassMetadata) {
            return ['fields' => [], 'relations' => [], 'secured' => []];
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
        $secured = [];
        foreach ([...$fields, ...$relations] as $property) {
            $propertyMetadata = $this->propertyMetadataFactory->create($class, $property);
            $expressions = array_values(array_unique(array_filter([$propertyMetadata->getSecurity(), $propertyMetadata->getSecurityPostDenormalize()], \is_string(...))));
            if ([] !== $expressions) {
                $secured[$property] = $expressions;
            }
        }

        return ['fields' => $fields, 'relations' => $relations, 'secured' => $secured];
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

        $rw = $isRead ? 'read' : 'write';
        $roles = array_map(strtolower(...), $this->roleHierarchy->getReachableRoleNames([AdminRoles::CMS_ADMIN]));
        if (is_a($class, AbstractComponent::class, true) || is_a($class, AbstractPageData::class, true)) {
            $reflection = new \ReflectionClass($class);
            $shortName = $reflection->getShortName();
            do {
                $groups[] = \sprintf('%s:%s:%s', $reflection->getShortName(), CwaResourceLoader::GROUP_NAME, $rw);
            } while ($reflection = $reflection->getParentClass());
            foreach ($roles as $role) {
                $groups[] = \sprintf('%s:%s:%s:%s', $shortName, CwaResourceLoader::GROUP_NAME, $rw, $role);
            }
        }
        if (ComponentPosition::class === $class) {
            $groups[] = 'ComponentPosition:' . $rw;
            foreach ($roles as $role) {
                $groups[] = \sprintf('ComponentPosition:%s:%s', $rw, $role);
            }
        }

        return $groups;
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
            foreach ($this->uploadableAttributeReader->getConfiguredProperties($class) as $field) {
                $reserved[] = $field->property;
            }
        }

        return $reserved;
    }
}
