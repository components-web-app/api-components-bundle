<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource;

use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\HttpOperation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceMetadataCollection;
use Silverback\ApiComponentsBundle\Entity\Core\RoutableInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RoutableResourceMetadataCollectionFactory implements ResourceMetadataCollectionFactoryInterface
{
    private ResourceMetadataCollectionFactoryInterface $decorated;

    public function __construct(ResourceMetadataCollectionFactoryInterface $decorated, private readonly ?string $securityStr = null)
    {
        $this->decorated = $decorated;
    }

    public function create(string $resourceClass): ResourceMetadataCollection
    {
        $resourceMetadata = $this->decorated->create($resourceClass);

        $refl = new \ReflectionClass($resourceClass);
        if (!$refl->implementsInterface(RoutableInterface::class)) {
            return $resourceMetadata;
        }

        $newResources = [];
        /** @var ApiResource $resourceMetadatum */
        foreach ($resourceMetadata as $resourceMetadatum) {
            $newOperations = [];
            $operations = $resourceMetadatum->getOperations();
            if ($operations) {
                foreach ($operations as $i => $operation) {
                    if ($this->securityStr && HttpOperation::METHOD_POST === $operation->getMethod()) {
                        $security = $operation->getSecurity();
                        $operation = $operation->withSecurity($security ? \sprintf('(%s) and (%s)', $security, $this->securityStr) : $this->securityStr);
                    }

                    $newOperations[$i] = $operation;
                }
            }
            $newResources[] = $resourceMetadatum->withOperations(new Operations($newOperations));
        }

        return new ResourceMetadataCollection($resourceClass, $newResources);
    }
}
