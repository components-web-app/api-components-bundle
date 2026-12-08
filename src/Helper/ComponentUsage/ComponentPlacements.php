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
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class ComponentPlacements
{
    use ClassMetadataTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly ComponentRelations $componentRelations,
        private readonly PageDataProvider $pageDataProvider,
    ) {
        $this->initRegistry($registry);
    }

    /**
     * @return array{pages: list<Page>, pageData: list<AbstractPageData>}
     */
    public function find(AbstractComponent $component): array
    {
        if (null === $component->getId()) {
            return ['pages' => [], 'pageData' => []];
        }

        $visited = [];
        $groups = [];
        $pageData = [];
        $next = [$component->getId()->toString() => $this->getClassMetadata($component)->getName()];

        while ([] !== $next) {
            $climbed = [];
            $unplaced = [];
            while ([] !== $next) {
                $visited += $next;
                $climbed += $next;
                $above = $this->findAbove($next);
                $groups += $above['groups'];
                $unplaced += array_diff_key($next, $above['placed']);
                $next = array_diff_key($above['owners'], $visited);
            }

            foreach ($this->pageDataProvider->findPageDataHolding($climbed) as $holding) {
                $pageData[] = $holding['pageData'];
                $unplaced = array_diff_key($unplaced, array_flip($holding['components']));
            }

            $next = array_diff_key($this->componentRelations->findHolders($unplaced), $visited);
        }

        return ['pages' => $this->findPages(array_keys($groups)), 'pageData' => $pageData];
    }

    /**
     * @param array<string, class-string> $components
     *
     * @return array{groups: array<string, true>, owners: array<string, class-string>, placed: array<string, true>}
     */
    private function findAbove(array $components): array
    {
        $queryBuilder = $this->getEntityManager(ComponentPosition::class)->createQueryBuilder()
            ->select('IDENTITY(cp.component) AS component', 'g.id AS grp', 'o.id AS owner', 'CASE WHEN g.pages IS EMPTY AND g.layouts IS EMPTY THEN 0 ELSE 1 END AS anchored')
            ->from(ComponentPosition::class, 'cp')
            ->innerJoin('cp.componentGroup', 'g')
            ->leftJoin('g.components', 'o')
            ->where('cp.component IN (:ids)')
            ->setParameter('ids', array_keys($components), ArrayParameterType::STRING);
        $classes = $this->componentRelations->selectClass($queryBuilder, 'o', AbstractComponent::class);
        $publishedAliases = $this->componentRelations->selectPublished($queryBuilder, 'o', AbstractComponent::class);

        $above = ['groups' => [], 'owners' => [], 'placed' => []];
        foreach ($queryBuilder->getQuery()->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)->getResult() as $row) {
            if (1 === (int) $row['anchored']) {
                $above['groups'][(string) $row['grp']] = true;
                $above['placed'][(string) $row['component']] = true;
            }
            if (null !== $row['owner']) {
                $above['owners'][$this->componentRelations->publishedId($row, $publishedAliases) ?? (string) $row['owner']] = $classes[$row['type']];
                $above['placed'][(string) $row['component']] = true;
            }
        }

        return $above;
    }

    /**
     * @param list<string> $groups
     *
     * @return list<Page>
     */
    private function findPages(array $groups): array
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
}
