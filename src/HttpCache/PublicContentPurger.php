<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\HttpCache;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\Exception\OperationNotFoundException;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Cwa\ApiBundle\AttributeReader\PublishableAttributeReader;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPage;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Utility\PublicationDate;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\PersistentCollection;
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
    private array $changedComponents = [];

    /**
     * @var array<string, true>
     */
    private array $changedGroups = [];

    public function __construct(
        private readonly HttpCachePurger $httpCachePurger,
        private readonly PublicContentReader $reader,
        private readonly IriConverterInterface $iriConverter,
        private readonly ResourceClassResolverInterface $resourceClassResolver,
        private readonly ComponentRelations $componentRelations,
        private readonly PublishableAttributeReader $publishableAttributeReader,
    ) {
    }

    public function beforeFlush(EntityManagerInterface $entityManager): void
    {
        if (!$this->httpCachePurger->canPurgeTags()) {
            return;
        }

        $unitOfWork = $entityManager->getUnitOfWork();
        $mayChangePages = false;

        foreach ($unitOfWork->getScheduledEntityInsertions() as $entity) {
            $this->collectFromInserted($entity, $entityManager);
        }

        foreach ($unitOfWork->getScheduledEntityDeletions() as $entity) {
            $mayChangePages = $mayChangePages || $entity instanceof AbstractPage || $this->isRouteOfAPage($entity);
            $this->collectFromDeleted($entity, $entityManager);
        }

        foreach ($unitOfWork->getScheduledEntityUpdates() as $entity) {
            $changeSet = $unitOfWork->getEntityChangeSet($entity);
            $mayChangePages = $mayChangePages || $this->mayChangePages($entity, $changeSet);
            $this->collectFromUpdated($entity, $changeSet, $entityManager);
        }

        $this->collectFromCollections($entityManager);

        if ($mayChangePages) {
            $this->before = $this->reader->read($entityManager);
        }
    }

    public function afterFlush(EntityManagerInterface $entityManager): void
    {
        $before = $this->before;
        $componentIds = array_keys($this->changedComponents);
        $components = $this->reader->findComponentsPlacedIn($entityManager, ComponentGroup::class, array_keys($this->changedGroups));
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
        $this->changedComponents = [];
        $this->changedGroups = [];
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
            || (isset($changeSet['liveAt']) && PublicationDate::isActive($changeSet['liveAt'][0]) !== PublicationDate::isActive($changeSet['liveAt'][1]))
            || (isset($changeSet['liveUntil']) && PublicationDate::hasEnded($changeSet['liveUntil'][0]) !== PublicationDate::hasEnded($changeSet['liveUntil'][1]));
    }

    private function isRouteOfAPage(object $entity): bool
    {
        return $entity instanceof Route && (null !== $entity->getPage() || null !== $entity->getPageData());
    }

    private function collectFromDeleted(object $entity, EntityManagerInterface $entityManager): void
    {
        if ($entity instanceof Page || $entity instanceof Layout) {
            $this->collectAll($entity->getComponentGroups());
        } elseif ($entity instanceof ComponentGroup) {
            foreach ($entity->componentPositions as $position) {
                $this->collectComponent($position->component);
            }
        } elseif ($entity instanceof ComponentPosition) {
            $this->collectComponent($entity->component);
        } else {
            $this->collectHeld($entity, $entityManager);
        }
    }

    private function collectFromInserted(object $entity, EntityManagerInterface $entityManager): void
    {
        if ($entity instanceof ComponentPosition) {
            $this->collectStored($entity->component, $entityManager);
        } else {
            $this->collectHeld($entity, $entityManager);
        }
    }

    private function collectHeld(object $entity, EntityManagerInterface $entityManager): void
    {
        $fields = match (true) {
            $entity instanceof AbstractPageData => $entityManager->getClassMetadata($entity::class)->getAssociationNames(),
            $entity instanceof AbstractComponent => $this->componentRelations->fieldsOf($entity),
            default => [],
        };
        foreach ($fields as $field) {
            $value = $entityManager->getClassMetadata($entity::class)->getFieldValue($entity, $field);
            foreach ($value instanceof Collection && $entity instanceof AbstractComponent ? $value : [$value] as $component) {
                $this->collectStored($component, $entityManager);
            }
        }
    }

    /**
     * @param array<string, mixed> $changeSet
     */
    private function collectFromUpdated(object $entity, array $changeSet, EntityManagerInterface $entityManager): void
    {
        if ($entity instanceof ComponentPosition && isset($changeSet['component'])) {
            $this->collectStored($changeSet['component'][0], $entityManager);
            $this->collectStored($changeSet['component'][1], $entityManager);
        } elseif ($entity instanceof ComponentPosition && isset($changeSet['componentGroup'])) {
            $this->collectComponent($entity->component);
        } elseif ($entity instanceof AbstractPageData || $entity instanceof AbstractComponent) {
            $changes = $entity instanceof AbstractComponent ? array_intersect_key($changeSet, array_flip($this->componentRelations->fieldsOf($entity))) : $changeSet;
            foreach ($changes as $change) {
                foreach (\is_array($change) ? $change : [] as $component) {
                    $this->collectStored($component, $entityManager);
                }
            }
            if ($entity instanceof AbstractComponent && ([] !== $changes || $this->stopsBeingPublished($entity, $changeSet))) {
                $this->collectComponent($entity);
            }
        }
    }

    /**
     * @param array<string, mixed> $changeSet
     */
    private function stopsBeingPublished(AbstractComponent $component, array $changeSet): bool
    {
        if (!$this->publishableAttributeReader->isConfigured($component)) {
            return false;
        }
        $change = $changeSet[$this->publishableAttributeReader->getConfiguration($component)->fieldName] ?? null;

        return \is_array($change) && PublicationDate::isActive($change[0]) && !PublicationDate::isActive($change[1]);
    }

    private function collectFromCollections(EntityManagerInterface $entityManager): void
    {
        $unitOfWork = $entityManager->getUnitOfWork();
        foreach ($unitOfWork->getScheduledCollectionUpdates() as $collection) {
            $this->collectAll($collection->getDeleteDiff());
            $owner = $collection->getOwner();
            if (null !== $owner && !($owner instanceof AbstractComponent && $unitOfWork->isScheduledForInsert($owner))) {
                $this->collectAll(array_filter($collection->getInsertDiff(), static fn (object $item): bool => !$unitOfWork->isScheduledForInsert($item)));
            }
        }
        foreach ($unitOfWork->getScheduledCollectionDeletions() as $collection) {
            $this->collectStoredItems($collection, $entityManager);
        }
    }

    /**
     * @param PersistentCollection<array-key, object> $collection
     */
    private function collectStoredItems(PersistentCollection $collection, EntityManagerInterface $entityManager): void
    {
        $owner = $collection->getOwner();
        $mapping = $collection->getMapping();
        $holdsGroups = is_a($mapping->targetEntity, ComponentGroup::class, true);
        if (null === $owner || (!$holdsGroups && !is_a($mapping->targetEntity, AbstractComponent::class, true))) {
            return;
        }

        $ids = $entityManager->createQueryBuilder()
            ->select('item.id')
            ->from($entityManager->getClassMetadata($owner::class)->getName(), 'owner')
            ->innerJoin('owner.' . $mapping->fieldName, 'item')
            ->where('owner = :owner')
            ->setParameter('owner', $owner)
            ->getQuery()
            ->getSingleColumnResult();
        $found = array_fill_keys(array_map(strval(...), $ids), true);
        if ($holdsGroups) {
            $this->changedGroups += $found;
        } else {
            $this->changedComponents += $found;
        }
    }

    private function collectComponent(mixed $component): void
    {
        if ($component instanceof AbstractComponent) {
            $this->changedComponents[(string) $component->getId()] = true;
        }
    }

    private function collectStored(mixed $component, EntityManagerInterface $entityManager): void
    {
        if ($component instanceof AbstractComponent && !$entityManager->getUnitOfWork()->isScheduledForInsert($component)) {
            $this->collectComponent($component);
        }
    }

    /**
     * @param iterable<object> $items
     */
    private function collectAll(iterable $items): void
    {
        foreach ($items as $item) {
            if ($item instanceof ComponentGroup) {
                $this->changedGroups[(string) $item->getId()] = true;
            } else {
                $this->collectComponent($item);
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
            $components = array_diff_key($this->reader->findComponentsPlacedIn($entityManager, AbstractComponent::class, array_keys($components)) + $this->componentRelations->findHeld($components), $found);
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
