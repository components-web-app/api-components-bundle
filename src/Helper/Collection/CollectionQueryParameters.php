<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Collection;

use ApiPlatform\Hydra\State\Util\SearchHelperTrait;
use ApiPlatform\Metadata\FilterInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Parameter;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameterInterface;
use ApiPlatform\Metadata\Util\AttributesExtractor;
use ApiPlatform\State\Pagination\Pagination;
use ApiPlatform\State\Util\StateOptionsTrait;
use Psr\Container\ContainerInterface;
use Silverback\ApiComponentsBundle\Entity\Component\Collection;
use Silverback\ApiComponentsBundle\Exception\InvalidArgumentException;
use Silverback\ApiComponentsBundle\Mcp\ContentClasses;
use Silverback\ApiComponentsBundle\Mcp\ToolRequest;
use Silverback\ApiComponentsBundle\Utility\ApiResourceRouteFinder;
use Symfony\Component\HttpFoundation\RequestStack;

final class CollectionQueryParameters
{
    use SearchHelperTrait;
    use StateOptionsTrait;

    public function __construct(
        private readonly ApiResourceRouteFinder $resourceRouteFinder,
        private readonly GetCollectionOperationFinder $getCollectionOperationFinder,
        private readonly ContainerInterface $filterLocator,
        private readonly Pagination $pagination,
        private readonly RequestStack $requestStack,
    ) {
    }

    /**
     * @return list<string>
     */
    public function of(Collection $collection): array
    {
        $resourceIri = $collection->getResourceIri();
        if (null === $resourceIri) {
            return [];
        }
        try {
            $resourceClass = AttributesExtractor::extractAttributes($this->resourceRouteFinder->findByIri($resourceIri))['resource_class'];
        } catch (InvalidArgumentException) {
            return [];
        }
        if (ToolRequest::isReadByTool(ToolRequest::getApiRequest($this->requestStack)) && !ContentClasses::contain($resourceClass)) {
            return [];
        }
        $operation = $this->getCollectionOperationFinder->find($resourceClass);
        if (null === $operation) {
            return [];
        }

        $names = array_unique([...$this->filterNames($operation, $resourceClass), ...$this->paginationNames($operation)]);
        sort($names);

        return $names;
    }

    /**
     * @return list<string>
     */
    private function filterNames(HttpOperation $operation, string $resourceClass): array
    {
        $filters = array_filter(array_map($this->findFilter(...), $operation->getFilters() ?? []));
        $parameters = iterator_to_array($operation->getParameters() ?? new Parameters());
        $names = $this->getSearchMappingAndKeys($operation, $this->getStateOptionsClass($operation, $resourceClass), $filters, new Parameters($parameters), $this->findFilter(...))['keys'];

        return [...$names, ...array_keys(array_filter($parameters, static fn (Parameter $parameter): bool => $parameter instanceof QueryParameterInterface))];
    }

    private function findFilter(string $filterId): ?FilterInterface
    {
        return $this->filterLocator->has($filterId) ? $this->filterLocator->get($filterId) : null;
    }

    /**
     * @return list<string>
     */
    private function paginationNames(HttpOperation $operation): array
    {
        $options = $this->pagination->getOptions();
        $clientEnabled = $operation->getPaginationClientEnabled() ?? $options['client_enabled'];
        if (!$clientEnabled && !($operation->getPaginationEnabled() ?? $options['enabled'])) {
            return [];
        }
        $names = [$options['page_parameter_name']];
        if ($clientEnabled) {
            $names[] = $options['enabled_parameter_name'];
        }
        if ($operation->getPaginationClientItemsPerPage() ?? $options['client_items_per_page']) {
            $names[] = $options['items_per_page_parameter_name'];
        }
        if ($operation->getPaginationClientPartial() ?? $options['client_partial']) {
            $names[] = $options['partial_parameter_name'];
        }

        return $names;
    }
}
