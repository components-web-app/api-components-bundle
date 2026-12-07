<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\UnitOfWork;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class PublicContentPurger implements ResetInterface
{
    private const array PAGE_FIELDS = ['route', 'parentPage', 'parentPageData', 'isReachableWithoutRoute', 'page', 'layout'];

    private ?PublicContent $before = null;

    /**
     * @var array<string, true>
     */
    private array $removedComponents = [];

    /**
     * @var array<string, true>
     */
    private array $removedGroups = [];

    public function __construct(
        private readonly HttpCachePurger $httpCachePurger,
        private readonly PublicContentReader $reader,
        private readonly IriConverterInterface $iriConverter,
        private readonly ResourceClassResolverInterface $resourceClassResolver,
    ) {
    }

    public function beforeFlush(EntityManagerInterface $entityManager): void
    {
        if (!$this->httpCachePurger->canPurgeTags()) {
            return;
        }

        $unitOfWork = $entityManager->getUnitOfWork();
        $mayChangePages = false;

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $mayChangePages = $mayChangePages || $entity instanceof AbstractPage || $this->isRouteOfAPage($entity);
            $this->collectFromDeleted($entity, $entityManager);
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $changeSet = $unitOfWork->getEntityChangeSet($entity);
            $mayChangePages = $mayChangePages || $this->mayChangePages($entity, $changeSet);
            $this->collectFromUpdated($entity, $changeSet);
        }

        $this->collectRemovedGroups($unitOfWork);

        if ($mayChangePages) {
            $this->before = $this->reader->read($entityManager);
        }
    }

    public function afterFlush(EntityManagerInterface $entityManager): void
    {
        $before = $this->before;
        $componentIds = array_keys($this->removedComponents);
        $components = $this->reader->findComponentsPlacedIn($entityManager, ComponentGroup::class, array_keys($this->removedGroups));
        $this->reset();

        if (null !== $before) {
            $after = $this->reader->read($entityManager);
            $collections = $this->purgePages($before, $after);
            if ([] !== $collections) {
                array_push($componentIds, ...$this->reader->findCollectionComponentIds($entityManager, $collections));
            }

            $hidden = $before->pagesNotIn($after);
            $hiddenPages = array_keys($hidden, Page::class, true);
            array_push($componentIds, ...$this->reader->findComponentIdsHeldBy($entityManager, array_diff_key($hidden, array_flip($hiddenPages))));
            $components += $this->reader->findComponentsPlacedIn($entityManager, Page::class, $hiddenPages);
            $components += $this->reader->findComponentsPlacedIn($entityManager, Layout::class, $before->layoutsNotIn($after));
        }

        $components += $this->reader->findComponents($entityManager, array_values(array_unique($componentIds)));
        $this->purgeComponents($entityManager, $components);
    }

    public function reset(): void
    {
        $this->before = null;
        $this->removedComponents = [];
        $this->removedGroups = [];
    }

    /**
     * @param array<string, mixed> $changeSet
     */
    private function mayChangePages(object $entity, array $changeSet): bool
    {
        if ($entity instanceof AbstractPage) {
            return [] !== array_intersect(self::PAGE_FIELDS, array_keys($changeSet));
        }

        if (!$this->isRouteOfAPage($entity)) {
            return false;
        }

        return (isset($changeSet['path']) && $this->reader->dependsOnRoutePaths())
            || (isset($changeSet['liveAt']) && PublicationDate::isActive($changeSet['liveAt'][0]) !== PublicationDate::isActive($changeSet['liveAt'][1]));
    }

    private function isRouteOfAPage(object $entity): bool
    {
        return $entity instanceof Route && (null !== $entity->getPage() || null !== $entity->getPageData());
    }

    private function collectFromDeleted(object $entity, EntityManagerInterface $entityManager): void
    {
        if ($entity instanceof Page || $entity instanceof Layout) {
            $this->collectGroups($entity->getComponentGroups());
        } elseif ($entity instanceof ComponentGroup) {
            foreach ($entity->componentPositions as $position) {
                $this->collectComponent($position->component);
            }
        } elseif ($entity instanceof ComponentPosition) {
            $this->collectComponent($entity->component);
        } elseif ($entity instanceof AbstractPageData) {
            $metadata = $entityManager->getClassMetadata($entity::class);
            foreach ($metadata->getAssociationNames() as $field) {
                $this->collectComponent($metadata->getFieldValue($entity, $field));
            }
        }
    }

    /**
     * @param array<string, mixed> $changeSet
     */
    private function collectFromUpdated(object $entity, array $changeSet): void
    {
        if ($entity instanceof ComponentPosition && isset($changeSet['component'])) {
            $this->collectComponent($changeSet['component'][0]);
        } elseif ($entity instanceof ComponentPosition && isset($changeSet['componentGroup'])) {
            $this->collectComponent($entity->component);
        } elseif ($entity instanceof AbstractPageData) {
            foreach ($changeSet as $change) {
                $this->collectComponent(\is_array($change) ? $change[0] : null);
            }
        }
    }

    private function collectRemovedGroups(UnitOfWork $unitOfWork): void
    {
        foreach ($unitOfWork->getScheduledCollectionUpdates() as $collection) {
            $this->collectGroups($collection->getDeleteDiff());
        }
        foreach ($unitOfWork->getScheduledCollectionDeletions() as $collection) {
            $this->collectGroups($collection->getSnapshot());
        }
    }

    private function collectComponent(mixed $component): void
    {
        if ($component instanceof AbstractComponent) {
            $this->removedComponents[(string) $component->getId()] = true;
        }
    }

    /**
     * @param iterable<object> $groups
     */
    private function collectGroups(iterable $groups): void
    {
        foreach ($groups as $group) {
            if ($group instanceof ComponentGroup) {
                $this->removedGroups[(string) $group->getId()] = true;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function purgePages(PublicContent $before, PublicContent $after): array
    {
        $routes = $before->routesNotIn($after) + $after->routesNotIn($before);
        $tags = array_map($this->httpCachePurger->getRouteTag(...), array_column($routes, 'path'));

        $pages = $before->pagesNotIn($after) + $after->pagesNotIn($before) + array_map(static fn (array $route): string => $route['class'], $routes);
        foreach ($pages as $id => $class) {
            $iri = $this->itemIri($class, $id);
            if (null !== $iri) {
                array_push($tags, $iri, CwaTagCollector::MANIFEST_TAG_PREFIX . $iri);
            }
        }

        $classes = array_values(array_unique($pages));
        if ([] !== $routes) {
            $classes[] = Route::class;
        }
        $collections = array_values(array_filter(array_map(fn (string $class): ?string => $this->iri($class, new GetCollection()), $classes)));
        $this->httpCachePurger->addTags([...$tags, ...$collections]);

        return $collections;
    }

    /**
     * @param array<string, class-string> $components
     */
    private function purgeComponents(EntityManagerInterface $entityManager, array $components): void
    {
        $found = [];
        while ([] !== $components) {
            $found += $components;
            $components = array_diff_key($this->reader->findComponentsPlacedIn($entityManager, AbstractComponent::class, array_keys($components)), $found);
        }

        $this->httpCachePurger->addTags(array_values(array_filter(array_map($this->itemIri(...), $found, array_keys($found)))));
    }

    /**
     * @param class-string $class
     */
    private function itemIri(string $class, string $id): ?string
    {
        return $this->iri($class, new Get(), ['uri_variables' => ['id' => $id]]);
    }

    /**
     * @param class-string         $class
     * @param array<string, mixed> $context
     */
    private function iri(string $class, Operation $operation, array $context = []): ?string
    {
        $resourceClass = $class;
        while (!$this->resourceClassResolver->isResourceClass($resourceClass)) {
            $resourceClass = get_parent_class($resourceClass);
            if (false === $resourceClass) {
                return null;
            }
        }

        try {
            return $this->iriConverter->getIriFromResource($resourceClass, UrlGeneratorInterface::ABS_PATH, $operation->withClass($resourceClass), $context);
        } catch (InvalidArgumentException|OperationNotFoundException) {
            return null;
        }
    }
}
