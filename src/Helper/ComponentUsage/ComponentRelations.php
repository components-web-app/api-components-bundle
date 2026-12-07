<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\ComponentUsage;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\Query;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentInterface;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

/**
 * @phpstan-type Relation array{class: class-string, field: string, target: class-string}
 * @phpstan-type RelationUse array{held: string, class: class-string, holder: UuidInterface, property: string}
 *
 * @author Daniel West <daniel@silverback.is>
 */
final class ComponentRelations
{
    use ClassMetadataTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly PublishableAttributeReader $publishableAttributeReader,
    ) {
        $this->initRegistry($registry);
    }

    /**
     * @return list<array{holder: string, publishedHolder: ?string, held: string}>
     */
    public function findAll(): array
    {
        $found = [];
        foreach ($this->relations() as $relation) {
            $queryBuilder = $this->createQueryBuilder($relation)->addSelect('t.id AS held');
            $holderAliases = $this->selectPublished($queryBuilder, 'h', $relation['class']);
            $heldAliases = $this->selectPublished($queryBuilder, 't', $relation['target']);
            foreach ($this->getRows($queryBuilder) as $row) {
                $found[] = [
                    'holder' => (string) $row['holder'],
                    'publishedHolder' => $this->publishedId($row, $holderAliases),
                    'held' => $this->publishedId($row, $heldAliases) ?? (string) $row['held'],
                ];
            }
        }

        return $found;
    }

    /**
     * @return list<RelationUse>
     */
    public function findUsesOf(ComponentInterface $component): array
    {
        if (!$component instanceof AbstractComponent || null === $component->getId()) {
            return [];
        }
        $componentClass = $this->getClassMetadata($component)->getName();
        $held = $component->getId()->toString();
        $ids = [$held];
        $draft = $this->findDraft($component);
        if (null !== $draft) {
            $ids[] = (string) $draft->getId();
        }

        $uses = [];
        foreach ($this->relations() as $relation) {
            if (!is_a($componentClass, $relation['target'], true)) {
                continue;
            }
            $classes = $this->deepestClassesFirst($relation['class']);
            $type = 'CASE';
            foreach ($classes as $index => $class) {
                $type .= \sprintf(' WHEN h INSTANCE OF %s THEN %d', $class, $index);
            }
            $queryBuilder = $this->createQueryBuilder($relation)
                ->addSelect($type . ' ELSE 0 END AS type')
                ->where('t.id IN (:ids)')
                ->setParameter('ids', $ids, ArrayParameterType::STRING);
            $holderAliases = $this->selectPublished($queryBuilder, 'h', $relation['class']);
            foreach ($this->getRows($queryBuilder) as $row) {
                $holder = $this->publishedId($row, $holderAliases) ?? (string) $row['holder'];
                if ($holder !== $held) {
                    $uses[$holder . $relation['field']] = ['held' => $held, 'class' => $classes[$row['type']], 'holder' => Uuid::fromString($holder), 'property' => $relation['field']];
                }
            }
        }

        return array_values($uses);
    }

    /**
     * @return list<string>
     */
    public function holderSubqueries(): array
    {
        $subqueries = [];
        foreach ($this->relations() as $relation) {
            $selects = [[$relation['class'], 'h%1$d.id']];
            foreach ($this->publishedAssociations($relation['class']) as $class => $field) {
                $selects[] = [is_a($class, $relation['class'], true) ? $class : $relation['class'], 'IDENTITY(h%1$d.' . $field . ')'];
            }
            foreach ($selects as [$class, $select]) {
                $subqueries[] = \sprintf('SELECT ' . $select . ' FROM %2$s h%1$d JOIN h%1$d.%3$s t%1$d', \count($subqueries), $class, $relation['field']);
            }
        }

        return $subqueries;
    }

    /**
     * @param class-string $relatedTo
     *
     * @return array<class-string, string>
     */
    public function publishedAssociations(string $relatedTo = AbstractComponent::class): array
    {
        $associations = [];
        foreach ($this->getEntityManager(AbstractComponent::class)->getMetadataFactory()->getAllMetadata() as $metadata) {
            $class = $metadata->getName();
            if ($metadata->isMappedSuperclass || !is_a($class, AbstractComponent::class, true) || !$this->publishableAttributeReader->isConfigured($class)) {
                continue;
            }
            $field = $this->publishableAttributeReader->getConfiguration($class)->associationName;
            if ((is_a($class, $relatedTo, true) || is_a($relatedTo, $class, true)) && $metadata->hasAssociation($field) && !$metadata->isInheritedAssociation($field)) {
                $associations[$class] = $field;
            }
        }

        return $associations;
    }

    /**
     * @return list<Relation>
     */
    private function relations(): array
    {
        $relations = [];
        foreach ($this->getEntityManager(AbstractComponent::class)->getMetadataFactory()->getAllMetadata() as $metadata) {
            $class = $metadata->getName();
            if ($metadata->isMappedSuperclass || !is_a($class, AbstractComponent::class, true)) {
                continue;
            }
            $draftFields = [];
            if ($this->publishableAttributeReader->isConfigured($class)) {
                $configuration = $this->publishableAttributeReader->getConfiguration($class);
                $draftFields = [$configuration->associationName, $configuration->reverseAssociationName];
            }
            foreach (array_diff($metadata->getAssociationNames(), $draftFields) as $field) {
                $target = $metadata->getAssociationTargetClass($field);
                if (!$metadata->isInheritedAssociation($field) && is_a($target, AbstractComponent::class, true)) {
                    $relations[] = ['class' => $class, 'field' => $field, 'target' => $target];
                }
            }
        }

        return $relations;
    }

    /**
     * @param Relation $relation
     */
    private function createQueryBuilder(array $relation): QueryBuilder
    {
        return $this->getEntityManager(AbstractComponent::class)->createQueryBuilder()
            ->select('h.id AS holder')
            ->from($relation['class'], 'h')
            ->innerJoin('h.' . $relation['field'], 't');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function getRows(QueryBuilder $queryBuilder): array
    {
        return $queryBuilder->getQuery()->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)->getResult();
    }

    /**
     * @param class-string $class
     *
     * @return list<string>
     */
    private function selectPublished(QueryBuilder $queryBuilder, string $componentAlias, string $class): array
    {
        $aliases = [];
        foreach ($this->publishedAssociations($class) as $publishableClass => $field) {
            $alias = $componentAlias . 'published' . \count($aliases);
            $aliases[] = $alias;
            $queryBuilder->addSelect(\sprintf('(SELECT IDENTITY(d%1$s.%2$s) FROM %3$s d%1$s WHERE d%1$s.id = %4$s.id) AS %1$s', $alias, $field, $publishableClass, $componentAlias));
        }

        return $aliases;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string>         $aliases
     */
    private function publishedId(array $row, array $aliases): ?string
    {
        $published = null;
        foreach ($aliases as $alias) {
            $published ??= $row[$alias];
        }

        return $published;
    }

    private function findDraft(AbstractComponent $component): ?AbstractComponent
    {
        if (!$this->publishableAttributeReader->isConfigured($component)) {
            return null;
        }
        $this->getEntityManager($component)->initializeObject($component);
        $draft = $this->getClassMetadata($component)->getFieldValue($component, $this->publishableAttributeReader->getConfiguration($component)->reverseAssociationName);

        return $draft instanceof AbstractComponent ? $draft : null;
    }

    /**
     * @param class-string $class
     *
     * @return list<class-string>
     */
    private function deepestClassesFirst(string $class): array
    {
        $classes = array_filter(
            $this->getClassMetadata(AbstractComponent::class)->discriminatorMap,
            static fn (string $componentClass): bool => is_a($componentClass, $class, true),
        );
        usort($classes, static fn (string $a, string $b): int => \count(class_parents($b)) <=> \count(class_parents($a)));

        return $classes;
    }
}
