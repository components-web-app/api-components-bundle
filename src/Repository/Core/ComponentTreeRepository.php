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
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class ComponentTreeRepository
{
    /**
     * @param class-string $ownerClass
     * @param list<string> $ownerIds
     */
    public function loadGroupsPositionsAndComponentsOf(EntityManagerInterface $manager, string $ownerClass, array $ownerIds): void
    {
        $manager->createQueryBuilder()
            ->select('o', 'g', 'p', 'c')
            ->from($ownerClass, 'o')
            ->leftJoin('o.componentGroups', 'g')
            ->leftJoin('g.componentPositions', 'p')
            ->leftJoin('p.component', 'c')
            ->where('o.id IN (:ids)')
            ->setParameter('ids', $ownerIds, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param class-string                          $ownerClass
     * @param list<string>                          $ownerIds
     * @param list<class-string<AbstractComponent>> $publishableClasses
     *
     * @return array<string, int> the index in $publishableClasses of each component's class, by component id
     */
    public function findPublishableComponentClassesPlacedIn(EntityManagerInterface $manager, string $ownerClass, array $ownerIds, array $publishableClasses): array
    {
        $type = 'CASE';
        foreach ($publishableClasses as $index => $publishableClass) {
            $type .= \sprintf(' WHEN c INSTANCE OF %s THEN %d', $publishableClass, $index + 1);
        }
        $type .= ' ELSE 0 END';

        $rows = $manager->createQueryBuilder()
            ->select('c.id AS id', $type . ' AS type')
            ->from($ownerClass, 'o')
            ->innerJoin('o.componentGroups', 'g')
            ->innerJoin('g.componentPositions', 'p')
            ->innerJoin('p.component', 'c')
            ->where('o.id IN (:ids)')
            ->andWhere(\sprintf('c INSTANCE OF (%s)', implode(', ', $publishableClasses)))
            ->setParameter('ids', $ownerIds, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();

        $classes = [];
        foreach ($rows as $row) {
            $classes[(string) $row['id']] = (int) $row['type'] - 1;
        }

        return $classes;
    }

    /**
     * @param class-string<AbstractComponent> $publishableClass
     * @param list<string>                    $ids
     *
     * @return list<AbstractComponent>
     */
    public function findWithDrafts(EntityManagerInterface $manager, string $publishableClass, string $draftField, array $ids): array
    {
        return $manager->createQueryBuilder()
            ->select('c', 'd', 'dd')
            ->from($publishableClass, 'c')
            ->leftJoin('c.' . $draftField, 'd')
            ->leftJoin('d.' . $draftField, 'dd')
            ->where('c.id IN (:ids)')
            ->setParameter('ids', $ids, ArrayParameterType::STRING)
            ->getQuery()
            ->getResult();
    }
}
