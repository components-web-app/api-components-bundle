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

use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;

final readonly class GetCollectionOperationFinder
{
    public function __construct(private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory)
    {
    }

    public function find(string $resourceClass): ?HttpOperation
    {
        foreach ($this->resourceMetadataCollectionFactory->create($resourceClass) as $apiResource) {
            foreach (iterator_to_array($apiResource->getOperations() ?? new Operations()) as $operation) {
                if ($operation instanceof CollectionOperationInterface && HttpOperation::METHOD_GET === $operation->getMethod()) {
                    return $operation;
                }
            }
        }

        return null;
    }
}
