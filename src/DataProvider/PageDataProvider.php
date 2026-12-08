<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProvider;

use ApiPlatform\Metadata\IriConverterInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManager;
use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Metadata\PageDataComponentMetadata;
use Silverback\ApiComponentsBundle\Metadata\PageDataPropertyMetadata;
use Silverback\ApiComponentsBundle\Metadata\Provider\PageDataMetadataProvider;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;
use Silverback\ApiComponentsBundle\Security\Voter\AbstractRoutableVoter;
use Silverback\ApiComponentsBundle\Security\Voter\RouteVoter;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class PageDataProvider
{
    public const string UNRESOLVED_PATH_ATTRIBUTE = '_cwa_unresolved_path';

    public function __construct(
        private readonly RequestStack $requestStack,
        private readonly RouteRepository $routeRepository,
        private readonly IriConverterInterface $iriConverter,
        private readonly PageDataMetadataProvider $pageDataMetadataProvider,
        private readonly ManagerRegistry $managerRegistry,
        private readonly Security $security,
    ) {
    }

    public function getOriginalRequestPath(): ?string
    {
        $request = $this->requestStack->getCurrentRequest();
        if (!$request) {
            return null;
        }
        $path = $request->headers->get('path');
        if (!$path) {
            throw new UnprocessableEntityHttpException('Could not find path header to retrieve page data');
        }

        return parse_url($path, \PHP_URL_PATH);
    }

    public function getPageData(): ?AbstractPageData
    {
        $path = $this->getOriginalRequestPath();
        if (!$path) {
            return null;
        }

        $route = $this->routeRepository->findOneByIdOrPath(rawurldecode($path));
        if ($route && $this->security->isGranted(RouteVoter::READ_ROUTE, $route)) {
            $this->tagResponseWith($route);

            return $route->getPageData();
        }

        $pageData = $this->findReadablePageData($path);
        if (!$pageData) {
            $this->requestStack->getCurrentRequest()?->attributes->set(self::UNRESOLVED_PATH_ATTRIBUTE, true);

            return null;
        }

        $this->tagResponseWith($pageData->getRoute() ?? $pageData);

        return $pageData;
    }

    private function findReadablePageData(string $iri): ?AbstractPageData
    {
        try {
            $object = $this->iriConverter->getResourceFromIri($iri);
        } catch (\Exception) {
            return null;
        }

        return $object instanceof AbstractPageData && $this->security->isGranted(AbstractRoutableVoter::READ_ROUTABLE, $object) ? $object : null;
    }

    private function tagResponseWith(Route|AbstractPageData $resource): void
    {
        $request = $this->requestStack->getCurrentRequest();
        $iri = $this->iriConverter->getIriFromResource($resource);
        $request?->attributes->set('_resources', $request->attributes->get('_resources', []) + [$iri => $iri]);
    }

    public function findPageDataComponentMetadata(object $component): iterable
    {
        $pageDataLocations = $this->getPageDataLocations($component::class);
        foreach ($pageDataLocations as $pageDataClassName => $properties) {
            if ($metadata = $this->findPageDataResourcesByPropertiesAndComponent($pageDataClassName, $properties, $component)) {
                yield $metadata;
            }
        }
    }

    /**
     * @param array<string, class-string> $components
     *
     * @return list<array{pageData: AbstractPageData, components: list<string>}>
     */
    public function findPageDataHolding(array $components): array
    {
        $locations = [];
        foreach (array_unique($components) as $componentClass) {
            foreach ($this->getPageDataLocations($componentClass) as $pageDataClass => $properties) {
                $locations[$pageDataClass] = array_unique([...$locations[$pageDataClass] ?? [], ...array_values($properties->toArray())]);
            }
        }

        $holding = [];
        foreach ($locations as $pageDataClass => $properties) {
            $em = $this->managerRegistry->getManagerForClass($pageDataClass);
            if (!$em instanceof EntityManager) {
                continue;
            }
            $qb = $em->createQueryBuilder()
                ->select('pd AS pageData')
                ->from($pageDataClass, 'pd')
                ->setParameter('components', array_keys($components), ArrayParameterType::STRING);
            foreach ($properties as $property) {
                $qb->addSelect(\sprintf('IDENTITY(pd.%1$s) AS held_%1$s', $property))->orWhere(\sprintf('pd.%s IN (:components)', $property));
            }
            foreach ($qb->getQuery()->getResult() as $row) {
                $holding[] = ['pageData' => $row['pageData'], 'components' => array_values(array_filter(\array_slice($row, 1)))];
            }
        }

        return $holding;
    }

    public function findPageDataResourcesByPages(iterable $pages): array
    {
        $em = $this->managerRegistry->getManagerForClass(AbstractPageData::class);
        if (!$em instanceof EntityManager) {
            return [];
        }
        $qb = $em->createQueryBuilder();
        $expr = $qb->expr();
        $qb
            ->select('pd')
            ->from(AbstractPageData::class, 'pd');
        foreach ($pages as $x => $page) {
            $paramName = 'page_' . $x;
            $qb->setParameter($paramName, $page);
            $qb->orWhere($expr->eq('pd.page', ":$paramName"));
        }

        return $qb->getQuery()->getResult() ?: [];
    }

    private function findPageDataResourcesByPropertiesAndComponent(string $pageDataClassName, ArrayCollection $properties, object $component): ?PageDataComponentMetadata
    {
        $em = $this->managerRegistry->getManagerForClass($pageDataClassName);
        if (!$em instanceof EntityManager) {
            return null;
        }
        $qb = $em->createQueryBuilder();
        $expr = $qb->expr();
        $qb
            ->select('pd')
            ->from($pageDataClassName, 'pd')
            ->setParameter('component', $component);
        foreach ($properties as $property) {
            $qb->orWhere($expr->eq('pd.' . $property, ':component'));
        }

        return new PageDataComponentMetadata($qb->getQuery()->getResult() ?: [], $properties);
    }

    private function getPageDataLocations(string $componentClass): array
    {
        $pageDataMetadatas = $this->pageDataMetadataProvider->createAll();
        $pageDataLocations = [];
        foreach ($pageDataMetadatas as $pageDataMetadata) {
            $resourceProperties = $pageDataMetadata->findPropertiesByComponentClass($componentClass);
            if ($resourceProperties->count() > 0) {
                $pageDataLocations[$pageDataMetadata->getResourceClass()] = $resourceProperties->map(static function (PageDataPropertyMetadata $metadata) {
                    return $metadata->getProperty();
                });
            }
        }

        return $pageDataLocations;
    }
}
