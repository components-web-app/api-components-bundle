<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Metadata\Factory;

use Cwa\ApiBundle\DataProvider\PageDataProvider;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\ComponentInterface;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentRelations;
use Cwa\ApiBundle\Helper\ComponentUsage\ComponentUsageLocator;
use Cwa\ApiBundle\Helper\Publishable\PublishableStatusChecker;
use Cwa\ApiBundle\Metadata\ComponentUsageMetadata;
use Cwa\ApiBundle\Repository\Core\ComponentPositionRepository;
use Cwa\ApiBundle\Utility\ClassMetadataTrait;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Component\PropertyAccess\PropertyAccess;
use Symfony\Component\PropertyAccess\PropertyAccessor;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @internal
 */
class ComponentUsageMetadataFactory
{
    use ClassMetadataTrait;

    private ComponentPositionRepository $componentPositionRepository;
    private PropertyAccessor $propertyAccessor;
    private PageDataProvider $pageDataProvider;
    private PublishableStatusChecker $publishableStatusChecker;

    public function __construct(
        ComponentPositionRepository $componentPositionRepository,
        PageDataProvider $pageDataProvider,
        PublishableStatusChecker $publishableStatusChecker,
        ManagerRegistry $registry,
        private readonly ComponentUsageLocator $locator,
        private readonly ComponentRelations $componentRelations,
    ) {
        $this->componentPositionRepository = $componentPositionRepository;
        $this->propertyAccessor = PropertyAccess::createPropertyAccessor();
        $this->pageDataProvider = $pageDataProvider;
        $this->publishableStatusChecker = $publishableStatusChecker;
        $this->initRegistry($registry);
    }

    public function create(ComponentInterface $component): ComponentUsageMetadata
    {
        $component = $this->publishedComponentOf($component);

        return new ComponentUsageMetadata(
            \count($this->componentPositionRepository->findByComponent($component)),
            \count($this->findPageDataUses($component)),
            \count($this->componentRelations->findUsesOf($component)),
        );
    }

    public function createWithLocations(ComponentInterface $component): ComponentUsageMetadata
    {
        $component = $this->publishedComponentOf($component);
        $componentPositions = array_values(array_filter($this->componentPositionRepository->findByComponent($component), static fn (ComponentPosition $position): bool => !$position->isBinned()));
        $pageDataUses = $this->findPageDataUses($component);
        $relationUses = $this->componentRelations->findUsesOf($component);

        return new ComponentUsageMetadata(
            \count($componentPositions),
            \count($pageDataUses),
            \count($relationUses),
            $this->locator->locate($componentPositions, $pageDataUses, $relationUses),
        );
    }

    private function publishedComponentOf(ComponentInterface $component): ComponentInterface
    {
        $annotationReader = $this->publishableStatusChecker->getAttributeReader();
        if ($annotationReader->isConfigured($component) && !$this->publishableStatusChecker->isActivePublishedAt($component)) {
            $configuration = $annotationReader->getConfiguration($component);
            $publishedResourceAssociation = $this->getClassMetadata($component)->getFieldValue($component, $configuration->associationName);
            if ($publishedResourceAssociation) {
                return $publishedResourceAssociation;
            }
        }

        return $component;
    }

    /**
     * @return list<array{pageData: AbstractPageData, property: string}>
     */
    private function findPageDataUses(ComponentInterface $component): array
    {
        $uses = [];
        foreach ($this->pageDataProvider->findPageDataComponentMetadata($component) as $pageDataComponentMetadata) {
            foreach ($pageDataComponentMetadata->getPageDataResources() as $pageDataResource) {
                foreach ($pageDataComponentMetadata->getProperties() as $property) {
                    if ($this->propertyAccessor->getValue($pageDataResource, $property) === $component) {
                        $uses[] = ['pageData' => $pageDataResource, 'property' => $property];
                    }
                }
            }
        }

        return $uses;
    }
}
