<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Doctrine;

use ApiPlatform\Metadata\Exception\InvalidArgumentException;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\ResourceClassResolverInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\PersistentCollection;
use Doctrine\ORM\UnitOfWork;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use Doctrine\Persistence\ObjectRepository;
use Doctrine\Persistence\Proxy;
use Silverback\ApiComponentsBundle\AttributeReader\PublishableAttributeReader;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\DataProvider\PageDataProvider;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\CollaborationState;
use Silverback\ApiComponentsBundle\Entity\Core\PageDataInterface;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Entity\Core\SiteConfigParameter;
use Silverback\ApiComponentsBundle\EventListener\Console\FixtureLoadListener;
use Silverback\ApiComponentsBundle\Helper\Link\LinkHolders;
use Silverback\ApiComponentsBundle\HttpCache\PublicContentPurger;
use Silverback\ApiComponentsBundle\HttpCache\ResourceChangedPropagatorInterface;
use Silverback\ApiComponentsBundle\Mcp\SignIn\Entity\SignInEntityInterface;
use Silverback\ApiComponentsBundle\Repository\Core\ComponentPositionRepository;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;
use Symfony\Contracts\Service\ResetInterface;

class PropagateUpdatesListener implements ResetInterface
{
    private const array LINKED_ROUTE_FIELDS = ['path' => true, 'liveAt' => true, 'liveUntil' => true];

    private PropertyAccessor $propertyAccessor;
    private ObjectRepository|EntityRepository $collectionRepository;
    private \SplObjectStorage $updatedResources;
    private array $pageDataPropertiesChanged = [];

    /**
     * @var list<string>
     */
    private array $changedRouteIds = [];
    private array $updatedCollectionClassToIriMapping = [];

    /**
     * @param iterable|ResourceChangedPropagatorInterface[] $resourceChangedPropagators
     */
    public function __construct(
        private readonly IriConverterInterface $iriConverter,
        ManagerRegistry $entityManager,
        private readonly iterable $resourceChangedPropagators,
        private readonly ResourceClassResolverInterface $resourceClassResolver,
        private readonly PageDataProvider $pageDataProvider,
        private readonly ComponentPositionRepository $positionRepository,
        private readonly ?CwaCollectorData $collectorData = null,
        private readonly ?FixtureLoadListener $fixtureLoad = null,
        private readonly ?PublishableAttributeReader $publishableAttributeReader = null,
        private readonly ?PublicContentPurger $publicContentPurger = null,
        private readonly ?LinkHolders $linkHolders = null,
    ) {
        $this->propertyAccessor = PropertyAccess::createPropertyAccessor();
        $this->collectionRepository = $entityManager->getRepository(Collection::class);
        $this->reset();
    }

    public function onFlush(OnFlushEventArgs $eventArgs): void
    {
        if ($this->fixtureLoad?->isLoadingFixtures()) {
            return;
        }

        $em = $eventArgs->getObjectManager();
        $uow = $em->getUnitOfWork();

        foreach ($uow->getScheduledEntityInsertions() as $entity) {
            $this->gatherResourceAndAssociated($entity, 'created', $em, $uow);
        }

        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            $this->gatherResourceAndAssociated($entity, 'updated', $em, $uow);
        }

        foreach ($uow->getScheduledEntityDeletions() as $entity) {
            $this->gatherResourceAndAssociated($entity, 'deleted', $em, $uow);
        }

        foreach ($uow->getScheduledCollectionUpdates() as $collection) {
            if ($owner = $collection->getOwner()) {
                $this->collectUpdatedResource($owner, 'updated');
            }
        }
        foreach ($uow->getScheduledCollectionDeletions() as $collection) {
            if ($owner = $collection->getOwner()) {
                $this->collectUpdatedResource($owner, 'updated');
            }
        }

        $this->collectLinksOfChangedRoutes($em);
        $this->collectUpdatedPageDataAndPositions();
        $this->publicContentPurger?->beforeFlush($em);
    }

    public function postFlush(PostFlushEventArgs $eventArgs): void
    {
        if ($this->fixtureLoad?->isLoadingFixtures()) {
            return;
        }

        $this->publicContentPurger?->afterFlush($eventArgs->getObjectManager());
        $this->refreshUpdatedEntities($eventArgs->getObjectManager());
        $this->collectDynamicComponentPositionResources();
        $this->collectRelatedCollectionComponentResources();
        $this->purgeResources();
    }

    private function collectUpdatedPageDataAndPositions(): void
    {
        foreach ($this->updatedResources as $updatedResource) {
            $pageDataComponentMetadata = $this->pageDataProvider->findPageDataComponentMetadata($updatedResource);
            foreach ($pageDataComponentMetadata as $pageDataComponentMetadatum) {
                $pageDataResources = $pageDataComponentMetadatum->getPageDataResources();
                if (\count($pageDataResources)) {
                    foreach ($pageDataResources as $pageDataResource) {
                        $this->collectUpdatedResource($pageDataResource, 'updated');
                        $this->addToPropagators($pageDataResource, 'updated');
                    }

                    $pageDataComponentProperties = $pageDataComponentMetadatum->getProperties();
                    $this->collectDynamicComponentPositionResources($pageDataComponentProperties->toArray());
                }
            }
        }
    }

    private function refreshUpdatedEntities(ObjectManager $om): void
    {
        foreach ($this->updatedResources as $updatedResource) {
            $data = $this->updatedResources[$updatedResource];
            if ('deleted' !== $data['type'] && $om->contains($updatedResource)) {
                $om->refresh($updatedResource);
                $this->addToPropagators($updatedResource, $data['type']);
            }
        }
    }

    private function gatherResourceAndAssociated(object $entity, string $type, EntityManagerInterface $em, UnitOfWork $uow): void
    {
        if ($entity instanceof CollaborationState || $entity instanceof SignInEntityInterface) {
            return;
        }

        $changeSet = $uow->getEntityChangeSet($entity);
        $this->collectUpdatedResource($entity, $type);

        $class = $entity instanceof Proxy
            ? get_parent_class($entity)
            : $entity::class;

        $associationMappings = $em->getClassMetadata($class)->getAssociationMappings();

        if ($entity instanceof PageDataInterface) {
            $this->pageDataPropertiesChanged = array_values(array_unique([...$this->pageDataPropertiesChanged, ...array_keys($changeSet)]));
        }

        if ('updated' === $type) {
            $this->gatherUpdatedAssociatedEntities($associationMappings, $changeSet);
            $this->gatherPositionsOfPublicationChange($entity, $changeSet);
            $this->gatherRoutablesOfPathChange($entity, $changeSet);
            $this->gatherLinksOfRouteChange($entity, $changeSet);

            return;
        }

        $this->gatherAllAssociatedEntities($entity, $associationMappings);
    }

    private function gatherUpdatedAssociatedEntities(array $associationMappings, array $changeSet): void
    {
        foreach ($changeSet as $field => $values) {
            if (!isset($associationMappings[$field])) {
                continue;
            }

            if (isset($associationMappings[$field]['inversedBy'])) {
                if ($values instanceof PersistentCollection) {
                    $values = $values->toArray();
                }
                $notNullValues = array_filter($values);
                foreach ($notNullValues as $entityInverseValuesUpdated) {
                    $this->collectUpdatedResource($entityInverseValuesUpdated, 'updated');
                }
            }
        }
    }

    private function gatherPositionsOfPublicationChange(object $entity, array $changeSet): void
    {
        if (
            !$entity instanceof AbstractComponent
            || null === $this->publishableAttributeReader
            || !$this->publishableAttributeReader->isConfigured($entity)
            || !\array_key_exists($this->publishableAttributeReader->getConfiguration($entity)->fieldName, $changeSet)
        ) {
            return;
        }

        foreach ($this->positionRepository->findByComponent($entity) as $position) {
            $this->collectUpdatedResource($position, 'updated');
        }
    }

    private function gatherRoutablesOfPathChange(object $entity, array $changeSet): void
    {
        if (!$entity instanceof Route || !isset($changeSet['path'])) {
            return;
        }

        $this->collectUpdatedResource($entity->getPage(), 'updated');
        $this->collectUpdatedResource($entity->getPageData(), 'updated');
    }

    private function gatherLinksOfRouteChange(object $entity, array $changeSet): void
    {
        if ($entity instanceof Route && [] !== array_intersect_key($changeSet, self::LINKED_ROUTE_FIELDS)) {
            $this->changedRouteIds[] = (string) $entity->getId();
        }
    }

    private function collectLinksOfChangedRoutes(EntityManagerInterface $em): void
    {
        if (null === $this->linkHolders) {
            return;
        }

        foreach ($this->linkHolders->findLinkingTo($em, $this->changedRouteIds) as $holder) {
            $this->collectUpdatedResource($holder, 'updated');
        }
        $this->changedRouteIds = [];
    }

    private function gatherAllAssociatedEntities(object $entity, array $associationMappings): void
    {
        foreach (array_keys($associationMappings) as $property) {
            if (
                !$this->propertyAccessor->isReadable($entity, $property)
                || !$assocEntity = $this->propertyAccessor->getValue($entity, $property)
            ) {
                continue;
            }

            if ($assocEntity instanceof PersistentCollection) {
                foreach ($assocEntity as $oneToManyEntity) {
                    if (!$oneToManyEntity) {
                        continue;
                    }
                    $this->collectUpdatedResource($oneToManyEntity, 'updated');
                }
                continue;
            }
            $this->collectUpdatedResource($assocEntity, 'updated');
        }
    }

    private function collectUpdatedResource($resource, string $type): void
    {
        if (!$resource) {
            return;
        }
        $this->addResourceIrisFromObject($resource, $type);
        $this->addToPropagators($resource, $type);
        if ($resource instanceof Route) {
            if ($redirect = $resource->getRedirect()) {
                $this->collectUpdatedResource($redirect, $type);
            }
        }
    }

    private function addResourceIrisFromObject($resource, string $type): void
    {
        if (
            isset($this->updatedResources[$resource])
            && 'deleted' !== $type
        ) {
            return;
        }

        try {
            $resourceClass = $this->resourceClassResolver->getResourceClass($resource);
        } catch (InvalidArgumentException) {
            return;
        }

        if (!isset($this->updatedCollectionClassToIriMapping[$resourceClass]) && !is_a($resourceClass, SiteConfigParameter::class, true)) {
            try {
                $collectionIri = $this->iriConverter->getIriFromResource($resource, UrlGeneratorInterface::ABS_PATH, (new GetCollection())->withClass($resourceClass));
                $this->updatedCollectionClassToIriMapping[$resourceClass] = $collectionIri;
            } catch (InvalidArgumentException) {
            }
        }

        $resourceIri = $this->iriConverter->getIriFromResource($resource);

        $this->updatedResources[$resource] = [
            'iri' => $resourceIri,
            'type' => $type,
            'resourceClass' => $resourceClass,
        ];
        $this->collectorData?->recordInvalidationCount($type);
    }

    private function collectDynamicComponentPositionResources(?array $pageDataPropertiesChanged = null): void
    {
        if (!$pageDataPropertiesChanged) {
            $pageDataPropertiesChanged = $this->pageDataPropertiesChanged;
        }
        if (0 === \count($pageDataPropertiesChanged)) {
            return;
        }
        $positions = $this->positionRepository->findByPageDataProperties($pageDataPropertiesChanged);

        foreach ($positions as $position) {
            $this->collectUpdatedResource($position, 'updated');
            $this->addToPropagators($position, 'updated');
        }
    }

    private function collectRelatedCollectionComponentResources(): void
    {
        if (empty($this->updatedCollectionClassToIriMapping)) {
            return;
        }

        foreach ($this->updatedCollectionClassToIriMapping as $resourceIri) {
            $collections = $this->collectionRepository->findBy([
                'resourceIri' => $resourceIri,
            ]);
            foreach ($collections as $collection) {
                $this->collectUpdatedResource($collection, 'updated');
                $this->addToPropagators($collection, 'updated');
            }
        }
    }

    private function purgeResources(): void
    {
        foreach ($this->resourceChangedPropagators as $resourceChangedPropagator) {
            $resourceChangedPropagator->propagate();
        }

        $this->reset();
    }

    private function addToPropagators(object $item, string $type): void
    {
        foreach ($this->resourceChangedPropagators as $resourceChangedPropagator) {
            $resourceChangedPropagator->add($item, $type);
        }
    }

    public function reset(): void
    {
        $this->updatedResources = new \SplObjectStorage();
        $this->pageDataPropertiesChanged = [];
        $this->changedRouteIds = [];
        $this->updatedCollectionClassToIriMapping = [];
        $this->publicContentPurger?->reset();
    }
}
