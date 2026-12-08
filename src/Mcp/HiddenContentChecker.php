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
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\ComponentUsage\ComponentPlacements;
use Silverback\ApiComponentsBundle\Helper\ComponentUsage\ComponentRelations;

final readonly class HiddenContentChecker
{
    public function __construct(
        private ManagerRegistry $registry,
        private ComponentPlacements $componentPlacements,
        private ComponentRelations $componentRelations,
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
        $visited = [];
        while ($pages) {
            $page = array_shift($pages);
            $id = (string) $page->getId();
            if (isset($visited[$id])) {
                continue;
            }
            $visited[$id] = true;

            if ($page->isReachableWithoutRoute || null !== $page->getRoute()?->getLiveAt()) {
                return false;
            }

            array_push($pages, ...$this->pagesReaching($page));
        }

        return true;
    }

    /**
     * @return list<AbstractPage>
     */
    private function pagesReaching(AbstractPage $page): array
    {
        $parent = $page instanceof Page ? 'parentPage' : 'parentPageData';
        $pageData = $this->registry->getRepository(AbstractPageData::class);
        $pages = [
            ...$this->registry->getRepository(Page::class)->findBy([$parent => $page]),
            ...$pageData->findBy([$parent => $page]),
        ];

        return $page instanceof Page ? [...$pages, ...$pageData->findBy(['page' => $page])] : $pages;
    }
}
