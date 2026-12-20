<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\ComponentUsage;

use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Utility\ClassMetadataTrait;
use Cwa\ApiBundle\Utility\PublicationDate;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;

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
        private readonly PublishableAttributeReader $publishableAttributeReader,
    ) {
        $this->initRegistry($registry);
    }

    /**
     * @return array{pages: list<Page>, pageData: list<AbstractPageData>, heldBack: bool, isBinned: bool}
     */
    public function find(AbstractComponent $component, bool $throughInactive = false): array
    {
        if (null === $component->getId()) {
            return ['pages' => [], 'pageData' => [], 'heldBack' => false, 'isBinned' => false];
        }

        $visited = [];
        $groups = [];
        $pageData = [];
        $inactive = [];
        $isBinned = false;
        $next = [$component->getId()->toString() => $this->getClassMetadata($component)->getName()];

        while ([] !== $next) {
            $climbed = [];
            $unplaced = [];
            while ([] !== $next) {
                $visited += $next;
                $climbed += $next;
                $above = $this->findAbove($next);
                $groups += $above['groups'];
                $isBinned = $isBinned || $above['isBinned'];
                $unplaced += array_diff_key($next, $above['placed']);
                $owners = array_diff_key($above['owners'], $visited);
                $inactive += $throughInactive ? [] : $this->findInactive($owners);
                $next = array_diff_key($owners, $inactive);
            }

            foreach ($this->pageDataProvider->findPageDataHolding($climbed) as $holding) {
                $pageData[] = $holding['pageData'];
                $unplaced = array_diff_key($unplaced, array_flip($holding['components']));
            }

            $holders = array_diff_key($this->componentRelations->findHolders($unplaced), $visited);
            $inactive += $throughInactive ? [] : $this->findInactive($holders);
            $next = array_diff_key($holders, $inactive);
        }

        return ['pages' => $this->findPages(array_keys($groups)), 'pageData' => $pageData, 'heldBack' => [] !== $inactive, 'isBinned' => $isBinned];
    }

    /**
     * @param array<string, class-string> $components
     *
     * @return array<string, class-string>
     */
    private function findInactive(array $components): array
    {
        $inactive = [];
        foreach (array_keys($this->componentRelations->publishedAssociations()) as $class) {
            $publishable = array_filter($components, static fn (string $componentClass): bool => is_a($componentClass, $class, true));
            if ([] === $publishable) {
                continue;
            }
            $queryBuilder = $this->getEntityManager($class)->createQueryBuilder()
                ->select('c.id')
                ->from($class, 'c')
                ->where('c.id IN (:ids)')
                ->setParameter('ids', array_keys($publishable), ArrayParameterType::STRING);
            PublicationDate::andWhereActive($queryBuilder, 'c', $this->publishableAttributeReader->getConfiguration($class)->fieldName);
            $active = array_map(strval(...), $queryBuilder->getQuery()->getSingleColumnResult());
            $inactive += array_diff_key($publishable, array_flip($active));
        }

        return $inactive;
    }

    /**
     * @param array<string, class-string> $components
     *
     * @return array{groups: array<string, true>, owners: array<string, class-string>, placed: array<string, true>, isBinned: bool}
     */
    private function findAbove(array $components): array
    {
        $queryBuilder = $this->getEntityManager(ComponentPosition::class)->createQueryBuilder()
            ->select('IDENTITY(cp.component) AS component', 'g.id AS grp', 'o.id AS owner', 'CASE WHEN g.pages IS EMPTY AND g.layouts IS EMPTY THEN 0 ELSE 1 END AS anchored', 'CASE WHEN cp.deletedAt IS NULL THEN 0 ELSE 1 END AS binned')
            ->from(ComponentPosition::class, 'cp')
            ->leftJoin('cp.componentGroup', 'g')
            ->leftJoin('g.components', 'o')
            ->where('cp.component IN (:ids)')
            ->setParameter('ids', array_keys($components), ArrayParameterType::STRING);
        $classes = $this->componentRelations->selectClass($queryBuilder, 'o', AbstractComponent::class);
        $publishedAliases = $this->componentRelations->selectPublished($queryBuilder, 'o', AbstractComponent::class);

        $above = ['groups' => [], 'owners' => [], 'placed' => [], 'isBinned' => false];
        foreach ($queryBuilder->getQuery()->setHint(Query::HINT_FORCE_PARTIAL_LOAD, true)->getResult() as $row) {
            if (1 === (int) $row['binned']) {
                $above['isBinned'] = true;
                continue;
            }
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
