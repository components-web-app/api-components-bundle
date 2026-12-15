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

use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentRelationRepository;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentUsageRepository;
use Silverback\ApiComponentsBundle\Utility\ClassMetadataTrait;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class ComponentPlacements
{
    use ClassMetadataTrait;

    public function __construct(
        ManagerRegistry $registry,
        private readonly ComponentRelationRepository $componentRelations,
        private readonly ComponentUsageRepository $componentUsage,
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

        return ['pages' => $this->componentUsage->findPagesPlacingGroups(array_keys($groups)), 'pageData' => $pageData];
    }

    /**
     * @param array<string, class-string> $components
     *
     * @return array{groups: array<string, true>, owners: array<string, class-string>, placed: array<string, true>}
     */
    private function findAbove(array $components): array
    {
        $above = ['groups' => [], 'owners' => [], 'placed' => []];
        foreach ($this->componentUsage->findPlacementsAbove(array_keys($components)) as $placement) {
            if ($placement['anchored']) {
                $above['groups'][$placement['group']] = true;
                $above['placed'][$placement['component']] = true;
            }
            if (null !== $placement['owner'] && null !== $placement['ownerClass']) {
                $above['owners'][$placement['owner']] = $placement['ownerClass'];
                $above['placed'][$placement['component']] = true;
            }
        }

        return $above;
    }
}
