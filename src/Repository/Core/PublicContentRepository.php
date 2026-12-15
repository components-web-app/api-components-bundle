<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Repository\Core;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class PublicContentRepository
{
    /**
     * @return list<array<string, mixed>>
     */
    public function findPageRows(EntityManagerInterface $entityManager): array
    {
        $rows = [];
        foreach ($this->selectPages($entityManager, Page::class)->addSelect('IDENTITY(p.layout) AS layout')->getQuery()->getResult() as $row) {
            $rows[] = ['class' => Page::class] + $row;
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function findPageDataRows(EntityManagerInterface $entityManager): array
    {
        [$classes, $type] = $this->classCase($entityManager, AbstractPageData::class, 'p');
        $rows = [];
        foreach ($this->selectPages($entityManager, AbstractPageData::class)->addSelect('IDENTITY(p.page) AS template', $type)->getQuery()->getResult() as $row) {
            $rows[] = ['class' => $classes[$row['type']]] + $row;
        }

        return $rows;
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, class-string>
     */
    public function findComponentClasses(EntityManagerInterface $entityManager, array $ids): array
    {
        return $this->findClassesOfComponents($entityManager, $ids, static fn (QueryBuilder $queryBuilder): QueryBuilder => $queryBuilder
            ->from(AbstractComponent::class, 'c')
            ->where('c.id IN (:ids)'));
    }

    /**
     * @param class-string<Page|Layout|AbstractComponent|ComponentGroup> $ownerClass
     * @param list<string>                                               $ownerIds
     *
     * @return array<string, class-string>
     */
    public function findComponentClassesPlacedIn(EntityManagerInterface $entityManager, string $ownerClass, array $ownerIds): array
    {
        return $this->findClassesOfComponents($entityManager, $ownerIds, static function (QueryBuilder $queryBuilder) use ($ownerClass): QueryBuilder {
            $group = 'o';
            $queryBuilder->from($ownerClass, 'o');
            if (ComponentGroup::class !== $ownerClass) {
                $group = 'g';
                $queryBuilder->innerJoin('o.componentGroups', 'g');
            }

            return $queryBuilder
                ->innerJoin($group . '.componentPositions', 'cp')
                ->innerJoin('cp.component', 'c')
                ->where('o.id IN (:ids)');
        });
    }

    /**
     * @param class-string           $class
     * @param non-empty-list<string> $fields
     * @param list<string>           $ids
     *
     * @return list<mixed>
     */
    public function findComponentIdsHeldBy(EntityManagerInterface $entityManager, string $class, array $fields, array $ids): array
    {
        $rows = $entityManager->createQueryBuilder()
            ->select(...array_map(static fn (string $field): string => \sprintf('IDENTITY(p.%s)', $field), $fields))
            ->from($class, 'p')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        $componentIds = [];
        foreach ($rows as $row) {
            array_push($componentIds, ...array_values(array_filter($row)));
        }

        return $componentIds;
    }

    /**
     * @param list<string> $resourceIris
     *
     * @return list<string>
     */
    public function findCollectionComponentIds(EntityManagerInterface $entityManager, array $resourceIris): array
    {
        $rows = $entityManager->createQueryBuilder()
            ->select('c.id AS id')
            ->from(Collection::class, 'c')
            ->where('c.resourceIri IN (:iris)')
            ->setParameter('iris', $resourceIris, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): string => (string) $row['id'], $rows);
    }

    /**
     * @return list<mixed>
     */
    public function findStoredItemIds(EntityManagerInterface $entityManager, object $owner, string $field): array
    {
        return $entityManager->createQueryBuilder()
            ->select('item.id')
            ->from($entityManager->getClassMetadata($owner::class)->getName(), 'owner')
            ->innerJoin('owner.' . $field, 'item')
            ->where('owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleColumnResult();
    }

    /**
     * @param class-string $class
     */
    private function selectPages(EntityManagerInterface $entityManager, string $class): QueryBuilder
    {
        return $entityManager->createQueryBuilder()
            ->select('p.id AS id', 'IDENTITY(p.parentPage) AS parentPage', 'IDENTITY(p.parentPageData) AS parentPageData', 'p.isReachableWithoutRoute AS isReachableWithoutRoute', 'r.path AS routePath', 'r.liveAt AS liveAt', 'r.liveUntil AS liveUntil')
            ->from($class, 'p')
            ->leftJoin('p.route', 'r');
    }

    /**
     * @param list<string>                         $ids
     * @param \Closure(QueryBuilder): QueryBuilder $from
     *
     * @return array<string, class-string>
     */
    private function findClassesOfComponents(EntityManagerInterface $entityManager, array $ids, \Closure $from): array
    {
        [$classes, $type] = $this->classCase($entityManager, AbstractComponent::class, 'c');
        $rows = $from($entityManager->createQueryBuilder()->select('c.id AS id', $type))
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        $components = [];
        foreach ($rows as $row) {
            $components[(string) $row['id']] = $classes[$row['type']];
        }

        return $components;
    }

    /**
     * @param class-string $root
     *
     * @return array{list<class-string>, string}
     */
    private function classCase(EntityManagerInterface $entityManager, string $root, string $alias): array
    {
        $classes = array_values($entityManager->getClassMetadata($root)->discriminatorMap);
        usort($classes, static fn (string $a, string $b): int => \count(class_parents($b)) <=> \count(class_parents($a)));
        $case = 'CASE';
        foreach ($classes as $index => $class) {
            $case .= \sprintf(' WHEN %s INSTANCE OF %s THEN %d', $alias, $class, $index);
        }

        return [$classes, $case . \sprintf(' ELSE %d END AS type', \count($classes) - 1)];
    }
}
