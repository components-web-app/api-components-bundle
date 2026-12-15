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
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\UuidInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

/**
 * @phpstan-type PlacementAbove array{component: string, group: string, anchored: bool, owner: ?string, ownerClass: ?class-string}
 * @phpstan-type PageDataRow array{id: UuidInterface, key: string, class: class-string, title: ?string, routePath: ?string}
 *
 * @author Daniel West <daniel@silverback.is>
 */
final class ComponentUsageRepository
{
    use ClassMetadataTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly ComponentRelationRepository $componentRelations,
    ) {
        $this->initRegistry($registry);
    }

    /**
     * @param list<string> $components
     *
     * @return list<PlacementAbove>
     */
    public function findPlacementsAbove(array $components): array
    {
        $queryBuilder = $this->getEntityManager(ComponentPosition::class)->createQueryBuilder()
            ->select('IDENTITY(cp.component) AS component', 'g.id AS grp', 'o.id AS owner', 'CASE WHEN g.pages IS EMPTY AND g.layouts IS EMPTY THEN 0 ELSE 1 END AS anchored')
            ->from(ComponentPosition::class, 'cp')
            ->innerJoin('cp.componentGroup', 'g')
            ->leftJoin('g.components', 'o')
            ->where('cp.component IN (:ids)')
            ->setParameter('ids', $components, ArrayParameterType::STRING);
        $classes = $this->componentRelations->selectClass($queryBuilder, 'o', AbstractComponent::class);
        $publishedAliases = $this->componentRelations->selectPublished($queryBuilder, 'o', AbstractComponent::class);

        $placements = [];
        foreach ($queryBuilder->getQuery()->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)->getResult() as $row) {
            $hasOwner = null !== $row['owner'];
            $placements[] = [
                'component' => (string) $row['component'],
                'group' => (string) $row['grp'],
                'anchored' => 1 === (int) $row['anchored'],
                'owner' => $hasOwner ? $this->componentRelations->publishedId($row, $publishedAliases) ?? (string) $row['owner'] : null,
                'ownerClass' => $hasOwner ? $classes[$row['type']] : null,
            ];
        }

        return $placements;
    }

    /**
     * @param list<string> $groups
     *
     * @return list<Page>
     */
    public function findPagesPlacingGroups(array $groups): array
    {
        if ([] === $groups) {
            return [];
        }

        $pages = [];
        foreach (['p.id' => 'pages', 'IDENTITY(p.layout)' => 'layouts'] as $id => $association) {
            array_push($pages, ...$this->getEntityManager(Page::class)->createQueryBuilder()
                ->select('p')
                ->from(Page::class, 'p')
                ->where(\sprintf('%s IN (SELECT a.id FROM %s g JOIN g.%s a WHERE g.id IN (:groups))', $id, ComponentGroup::class, $association))
                ->setParameter('groups', $groups, ArrayParameterType::STRING)
                ->getQuery()
                ->getResult());
        }

        return $pages;
    }

    /**
     * @return list<array{group: string, owner: string, published: ?string}>
     */
    public function findGroupOwners(): array
    {
        $queryBuilder = $this->getEntityManager(AbstractComponent::class)->createQueryBuilder()
            ->select('g.id AS grp', 'c.id AS owner')
            ->from(AbstractComponent::class, 'c')
            ->innerJoin('c.componentGroups', 'g');
        $publishedAliases = [];
        foreach ($this->componentRelations->publishedAssociations() as $class => $field) {
            $alias = 'published' . \count($publishedAliases);
            $publishedAliases[] = $alias;
            $queryBuilder->addSelect(\sprintf('(SELECT IDENTITY(o%1$s.%2$s) FROM %3$s o%1$s WHERE o%1$s.id = c.id) AS %1$s', $alias, $field, $class));
        }

        $owners = [];
        foreach ($queryBuilder->getQuery()->getResult() as $row) {
            $published = null;
            foreach ($publishedAliases as $alias) {
                if (null !== $row[$alias]) {
                    $published = $row[$alias];
                }
            }
            $owners[] = ['group' => $row['grp']->toString(), 'owner' => $row['owner']->toString(), 'published' => $published];
        }

        return $owners;
    }

    /**
     * @return list<array{component: string, group: string, pageDataProperty: ?string}>
     */
    public function findPositionsHoldingGroupOwnersOrRelationHolders(): array
    {
        $holdsAnOwner = [\sprintf('IDENTITY(p.component) IN (SELECT o.id FROM %s o WHERE o.componentGroups IS NOT EMPTY)', AbstractComponent::class)];
        foreach ($this->componentRelations->holderSubqueries() as $subquery) {
            $holdsAnOwner[] = \sprintf('IDENTITY(p.component) IN (%s)', $subquery);
        }
        $index = 0;
        foreach ($this->componentRelations->publishedAssociations() as $class => $field) {
            $holdsAnOwner[] = \sprintf('IDENTITY(p.component) IN (SELECT IDENTITY(d%1$s.%2$s) FROM %3$s d%1$s WHERE d%1$s.componentGroups IS NOT EMPTY)', 'published' . $index++, $field, $class);
        }

        $rows = $this->getEntityManager(ComponentPosition::class)->createQueryBuilder()
            ->select('IDENTITY(p.component) AS component', 'IDENTITY(p.componentGroup) AS grp', 'p.pageDataProperty AS pageDataProperty')
            ->from(ComponentPosition::class, 'p')
            ->where(implode(' OR ', $holdsAnOwner))
            ->getQuery()
            ->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)
            ->getResult();

        return array_map(static fn (array $row): array => ['component' => $row['component'], 'group' => $row['grp'], 'pageDataProperty' => $row['pageDataProperty']], $rows);
    }

    /**
     * @param list<string> $groups
     *
     * @return list<array{group: string, id: UuidInterface, isTemplate: bool, title: ?string, routePath: ?string}>
     */
    public function findPagesOwningGroups(array $groups): array
    {
        if ([] === $groups) {
            return [];
        }

        $rows = $this->getEntityManager(Page::class)->createQueryBuilder()
            ->select('g.id AS grp', 'pg.id AS id', 'pg.isTemplate AS isTemplate', 'pg.title AS title', 'r.path AS routePath')
            ->from(Page::class, 'pg')
            ->innerJoin('pg.componentGroups', 'g')
            ->leftJoin('pg.route', 'r')
            ->where('g.id IN (:groups)')
            ->setParameter('groups', $groups, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): array => ['group' => $row['grp']->toString(), 'id' => $row['id'], 'isTemplate' => $row['isTemplate'], 'title' => $row['title'], 'routePath' => $row['routePath']], $rows);
    }

    /**
     * @param list<string> $groups
     *
     * @return list<array{group: string, id: UuidInterface, reference: string}>
     */
    public function findLayoutsOwningGroups(array $groups): array
    {
        if ([] === $groups) {
            return [];
        }

        $rows = $this->getEntityManager(Layout::class)->createQueryBuilder()
            ->select('g.id AS grp', 'l.id AS id', 'l.reference AS reference')
            ->from(Layout::class, 'l')
            ->innerJoin('l.componentGroups', 'g')
            ->where('g.id IN (:groups)')
            ->setParameter('groups', $groups, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): array => ['group' => $row['grp']->toString(), 'id' => $row['id'], 'reference' => $row['reference']], $rows);
    }

    /**
     * @param list<string> $templates
     *
     * @return list<PageDataRow>
     */
    public function findPageDataUsingTemplates(array $templates): array
    {
        return $this->findPageDataWhere('IDENTITY(pd.page)', $templates);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<PageDataRow>
     */
    public function findPageDataByIds(array $ids): array
    {
        return $this->findPageDataWhere('pd.id', $ids);
    }

    /**
     * @param list<string> $components
     *
     * @return array<string, list<string>>
     */
    public function findPageDataIdsByComponent(array $components): array
    {
        if ([] === $components) {
            return [];
        }

        $entityManager = $this->getEntityManager(AbstractPageData::class);
        $byComponent = [];
        foreach ($this->pageDataComponentAssociations($entityManager) as $class => $fields) {
            $queryBuilder = $entityManager->createQueryBuilder()
                ->select('pd.id AS id')
                ->from($class, 'pd')
                ->setParameter('components', $components, ArrayParameterType::STRING);
            $holdsAComponent = [];
            foreach ($fields as $index => $field) {
                $queryBuilder->addSelect(\sprintf('IDENTITY(pd.%s) AS field%d', $field, $index));
                $holdsAComponent[] = \sprintf('IDENTITY(pd.%s) IN (:components)', $field);
            }
            $queryBuilder->where(implode(' OR ', $holdsAComponent));
            foreach ($queryBuilder->getQuery()->getResult() as $row) {
                foreach (array_keys($fields) as $index) {
                    $component = $row['field' . $index];
                    if (\in_array($component, $components, true)) {
                        $byComponent[$component][] = $row['id']->toString();
                    }
                }
            }
        }

        return $byComponent;
    }

    /**
     * @param array<string, class-string> $candidates
     *
     * @return array<string, list<string>>
     */
    public function findOverriddenPageDataProperties(array $candidates): array
    {
        $entityManager = $this->getEntityManager(AbstractPageData::class);
        $overridden = [];
        foreach ($this->pageDataComponentAssociations($entityManager) as $class => $fields) {
            $pageDataIds = array_keys($candidates, $class, true);
            if ([] === $pageDataIds) {
                continue;
            }
            $queryBuilder = $entityManager->createQueryBuilder()
                ->select('pd.id AS id')
                ->from($class, 'pd')
                ->where('pd.id IN (:ids)')
                ->setParameter('ids', $pageDataIds, ArrayParameterType::STRING);
            foreach ($fields as $index => $field) {
                $queryBuilder->addSelect(\sprintf('IDENTITY(pd.%s) AS field%d', $field, $index));
            }
            foreach ($queryBuilder->getQuery()->getResult() as $row) {
                foreach ($fields as $index => $field) {
                    if (null !== $row['field' . $index]) {
                        $overridden[$row['id']->toString()][] = $field;
                    }
                }
            }
        }

        return $overridden;
    }

    /**
     * @param list<string> $values
     *
     * @return list<PageDataRow>
     */
    private function findPageDataWhere(string $column, array $values): array
    {
        if ([] === $values) {
            return [];
        }

        $entityManager = $this->getEntityManager(AbstractPageData::class);
        $classes = $entityManager->getClassMetadata(AbstractPageData::class)->discriminatorMap;
        usort($classes, static fn (string $a, string $b): int => \count(class_parents($b)) <=> \count(class_parents($a)));
        $type = 'CASE';
        foreach ($classes as $index => $class) {
            $type .= \sprintf(' WHEN pd INSTANCE OF %s THEN %d', $class, $index);
        }
        $type .= ' ELSE 0 END';

        $rows = $entityManager->createQueryBuilder()
            ->select('pd.id AS id', $type . ' AS type', 'pd.title AS title', 'r.path AS routePath', \sprintf('%s AS keyed', $column))
            ->from(AbstractPageData::class, 'pd')
            ->leftJoin('pd.route', 'r')
            ->where(\sprintf('%s IN (:values)', $column))
            ->setParameter('values', $values, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'key' => (string) $row['keyed'],
            'class' => $classes[$row['type']],
            'title' => $row['title'],
            'routePath' => $row['routePath'],
        ], $rows);
    }

    /**
     * @return array<class-string, non-empty-list<string>>
     */
    private function pageDataComponentAssociations(EntityManagerInterface $entityManager): array
    {
        $associations = [];
        foreach ($entityManager->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || !is_a($metadata->getName(), AbstractPageData::class, true)) {
                continue;
            }
            foreach ($metadata->getAssociationNames() as $field) {
                if ($metadata->isAssociationWithSingleJoinColumn($field) && is_a($metadata->getAssociationTargetClass($field), AbstractComponent::class, true)) {
                    $associations[$metadata->getName()][] = $field;
                }
            }
        }

        return $associations;
    }
}
