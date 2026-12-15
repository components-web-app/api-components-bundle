<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Page;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentTreeRepository;

final class ManifestTreeLoader
{
    public const int CHUNK_SIZE = 500;

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly PublishableAttributeReader $publishableAttributeReader,
        private readonly ComponentTreeRepository $repository,
        private readonly int $chunkSize = self::CHUNK_SIZE,
    ) {
    }

    public function load(Route|AbstractPage $root): void
    {
        $pages = [];
        $layouts = [];
        foreach ($this->renderedPages($root) as $page) {
            if (!$page instanceof Page) {
                continue;
            }
            $pages[(string) $page->getId()] = $page;
            $layout = $page->layout ?? null;
            if ($layout instanceof Layout) {
                $layouts[(string) $layout->getId()] = $layout;
            }
        }

        $owners = $this->loadGroupsOf(Page::class, $pages) + $this->loadGroupsOf(Layout::class, $layouts);
        $loaded = [];
        while ([] !== $owners) {
            $loaded += $owners;
            $owners = array_diff_key($this->loadGroupsOf(AbstractComponent::class, $owners), $loaded);
        }
    }

    /**
     * @return list<AbstractPage>
     */
    private function renderedPages(Route|AbstractPage $root): array
    {
        $pages = [];
        $seen = [];
        $queue = [$root];
        while (null !== ($item = array_shift($queue))) {
            $key = $item::class . ':' . $item->getId();
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;

            if ($item instanceof Route) {
                array_push($queue, ...array_filter([$item->getRedirect(), $item->getPage(), $item->getPageData()]));
                continue;
            }
            $pages[] = $item;
            if ($item instanceof AbstractPageData) {
                $queue[] = $item->page;
            }
            array_push($queue, ...array_filter([$item->getParentPage(), $item->getParentPageData()]));
        }

        return $pages;
    }

    /**
     * @param class-string                                 $class
     * @param array<string, Page|Layout|AbstractComponent> $owners
     *
     * @return array<string, AbstractComponent>
     */
    private function loadGroupsOf(string $class, array $owners): array
    {
        if ([] === $owners) {
            return [];
        }

        $manager = $this->registry->getManagerForClass($class);
        if (!$manager instanceof EntityManagerInterface) {
            return [];
        }

        $drafts = $this->loadPublishableComponentsOf($manager, $class, $owners);

        foreach (array_chunk(array_map(strval(...), array_keys($owners)), $this->chunkSize) as $ids) {
            $this->repository->loadGroupsPositionsAndComponentsOf($manager, $class, $ids);
        }

        $components = $drafts;
        foreach ($owners as $owner) {
            foreach ($owner->getComponentGroups() as $group) {
                foreach ($group->componentPositions as $position) {
                    $component = $position->component;
                    if ($component instanceof AbstractComponent) {
                        $components[(string) $component->getId()] = $component;
                    }
                }
            }
        }

        return $components;
    }

    /**
     * @param class-string                                 $class
     * @param array<string, Page|Layout|AbstractComponent> $owners
     *
     * @return array<string, AbstractComponent>
     */
    private function loadPublishableComponentsOf(EntityManagerInterface $manager, string $class, array $owners): array
    {
        $publishableClasses = $this->publishableComponentClasses($manager);
        if ([] === $publishableClasses) {
            return [];
        }

        $idsByType = [];
        foreach (array_chunk(array_map(strval(...), array_keys($owners)), $this->chunkSize) as $ids) {
            foreach ($this->repository->findPublishableComponentClassesPlacedIn($manager, $class, $ids, $publishableClasses) as $id => $type) {
                $idsByType[$type][$id] = true;
            }
        }

        $drafts = [];
        foreach ($idsByType as $type => $componentIds) {
            $publishableClass = $publishableClasses[$type];
            $draftField = $this->publishableAttributeReader->getConfiguration($publishableClass)->reverseAssociationName;
            $metadata = $manager->getClassMetadata($publishableClass);
            foreach (array_chunk(array_keys($componentIds), $this->chunkSize) as $ids) {
                $components = $this->repository->findWithDrafts($manager, $publishableClass, $draftField, array_map(strval(...), $ids));
                foreach ($components as $component) {
                    $draft = $metadata->getFieldValue($component, $draftField);
                    if ($draft instanceof AbstractComponent) {
                        $drafts[(string) $draft->getId()] = $draft;
                    }
                }
            }
        }

        return $drafts;
    }

    /**
     * @return list<class-string<AbstractComponent>>
     */
    private function publishableComponentClasses(EntityManagerInterface $manager): array
    {
        return array_values(array_filter(
            $manager->getClassMetadata(AbstractComponent::class)->discriminatorMap,
            fn (string $componentClass): bool => $this->publishableAttributeReader->isConfigured($componentClass),
        ));
    }
}
