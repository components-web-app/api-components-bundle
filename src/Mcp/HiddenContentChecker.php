<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\ComponentUsage\ComponentPlacements;
use Silverback\ApiComponentsBundle\Helper\Route\EntityReachabilityGraph;
use Silverback\ApiComponentsBundle\Helper\Route\Reachability;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentRelationRepository;

final readonly class HiddenContentChecker
{
    public function __construct(
        private ManagerRegistry $registry,
        private ComponentPlacements $componentPlacements,
        private ComponentRelationRepository $componentRelations,
        private PublishableComponents $publishableComponents,
    ) {
    }

    public function isPageHidden(AbstractPage $page): bool
    {
        return $this->arePagesHidden([$page]);
    }

    public function isGroupHidden(ComponentGroup $group): bool
    {
        if (!$group->layouts->isEmpty() || ($group->pages->isEmpty() && $group->components->isEmpty())) {
            return false;
        }
        foreach ($group->components as $owner) {
            if (!$this->isComponentHidden($owner)) {
                return false;
            }
        }

        return $this->arePagesHidden($group->pages->toArray());
    }

    public function isComponentHidden(AbstractComponent $component): bool
    {
        $component = $this->publishableComponents->publishedVersion($component) ?? $component;
        if ([] !== $this->componentRelations->findUsesOf($component)) {
            return false;
        }

        ['pages' => $pages, 'pageData' => $pageData] = $this->componentPlacements->find($component);

        return ([] !== $pages || [] !== $pageData) && $this->arePagesHidden([...$pages, ...$pageData]);
    }

    /**
     * @param array<AbstractPage> $pages
     */
    private function arePagesHidden(array $pages): bool
    {
        $graph = new EntityReachabilityGraph($this->registry, static fn (Route $route): bool => null !== $route->getLiveAt());

        return !array_any($pages, static fn (AbstractPage $page): bool => Reachability::isReadable($graph, $page, conservative: true));
    }
}
