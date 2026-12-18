<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\ApiPlatform\Metadata\Resource;

use ApiPlatform\Doctrine\Common\Filter\OrderFilterInterface;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Parameters;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;

final readonly class PageDataSortResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    public function __construct(private ResourceMetadataCollectionFactoryInterface $decorated)
    {
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $collection = $this->decorated->create($resourceClass);
        if (!is_subclass_of($resourceClass, AbstractPageData::class)) {
            return $collection;
        }

        foreach ($collection as $resource) {
            $operations = $resource->getOperations();
            foreach ($operations ?? [] as $name => $operation) {
                if ($operation instanceof CollectionOperationInterface) {
                    $operations->add($name, $operation->withParameters($this->addSorts($operation->getParameters())));
                }
            }
        }

        return $collection;
    }

    private function addSorts(?Parameters $declared): Parameters
    {
        $parameters = null === $declared ? new Parameters() : clone $declared;
        foreach ([
            'order[modifiedAt]' => new QueryParameter(filter: new SortFilter(), property: 'modifiedAt'),
            'order[route.path]' => new QueryParameter(filter: new SortFilter(OrderFilterInterface::NULLS_ALWAYS_LAST), property: 'route.path'),
        ] as $key => $parameter) {
            if (!$parameters->has($key)) {
                $parameters->add($key, $parameter);
            }
        }

        return $parameters;
    }
}
