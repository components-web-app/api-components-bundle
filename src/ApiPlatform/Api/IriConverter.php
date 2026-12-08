<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\ApiPlatform\Api;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\IriConverterInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\Metadata\Operations;
use ApiPlatform\Metadata\Resource\Factory\ResourceMetadataCollectionFactoryInterface;
use ApiPlatform\Metadata\UrlGeneratorInterface;
use Silverback\ApiComponentsBundle\ApiPlatform\Metadata\Resource\UserResourceMetadataCollectionFactory;
use Silverback\ApiComponentsBundle\Entity\Core\Route;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class IriConverter implements IriConverterInterface
{
    public function __construct(private IriConverterInterface $decorated, private ResourceMetadataCollectionFactoryInterface $resourceMetadataCollectionFactory)
    {
    }

    public function getResourceFromIri(string $iri, array $context = [], ?Operation $operation = null): object
    {
        return $this->decorated->getResourceFromIri($iri, $context, $operation);
    }

    private function getItemGetOperation(?Operation $operation = null): Operation
    {
        $resourceIterator = $this->resourceMetadataCollectionFactory->create($operation->getClass())->getIterator();
        while ($resourceIterator->valid()) {
            $current = $resourceIterator->current();
            /**
             * @var Operations $resourceOperations
             */
            $resourceOperations = $current->getOperations();
            $operationIterator = $resourceOperations->getIterator();
            while ($operationIterator->valid()) {
                $checkOperation = $operationIterator->current();
                if ($checkOperation instanceof Get && !UserResourceMetadataCollectionFactory::isMeOperation($checkOperation)) {
                    return $checkOperation;
                }
                $operationIterator->next();
            }
            $resourceIterator->next();
        }

        return $operation;
    }

    public function getIriFromResource($resource, int $referenceType = UrlGeneratorInterface::ABS_PATH, ?Operation $operation = null, array $context = []): ?string
    {
        if (UserResourceMetadataCollectionFactory::isMeOperation($operation) || Route::REDIRECTS_OPERATION_NAME === $operation?->getName()) {
            $checkOperation = $this->getItemGetOperation($operation);
            $operation = $checkOperation;
            $context['operation'] = $checkOperation;
        }

        $originalIri = $this->decorated->getIriFromResource($resource, $referenceType, $operation, $context);

        if (!$resource instanceof Route || !($path = $resource->getPath())) {
            return $originalIri;
        }

        $path = preg_replace('/%(?=[0-9a-f]{2})/i', '%25', $path);
        $id = $resource->getId();
        if (!$id) {
            $parts = explode('/', $originalIri);
            array_pop($parts);
            $parts[] = $path;

            return implode('/', $parts);
        }

        return str_replace($id->toString(), $path, $originalIri);
    }
}
