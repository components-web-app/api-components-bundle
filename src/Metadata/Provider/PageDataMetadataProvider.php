<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Metadata\Provider;

use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Cwa\ApiBundle\Entity\Core\PageDataInterface;
use Cwa\ApiBundle\Metadata\Factory\PageDataMetadataFactoryInterface;
use Cwa\ApiBundle\Metadata\PageDataMetadata;

/**
 * @author Daniel West <daniel@silverback.is>
 *
 * @internal
 */
class PageDataMetadataProvider
{
    private ResourceNameCollectionFactoryInterface $resourceNameCollectionFactory;
    private PageDataMetadataFactoryInterface $pageDataMetadataFactory;

    public function __construct(
        ResourceNameCollectionFactoryInterface $resourceNameCollectionFactory,
        PageDataMetadataFactoryInterface $pageDataMetadataFactory,
    ) {
        $this->resourceNameCollectionFactory = $resourceNameCollectionFactory;
        $this->pageDataMetadataFactory = $pageDataMetadataFactory;
    }

    /**
     * @return PageDataMetadata[]|iterable
     */
    public function createAll(): iterable
    {
        foreach ($this->resourceNameCollectionFactory->create() as $pageDataResourceClass) {
            $reflectionClass = new \ReflectionClass($pageDataResourceClass);
            if (!$reflectionClass->implementsInterface(PageDataInterface::class)) {
                continue;
            }

            yield $this->pageDataMetadataFactory->create($pageDataResourceClass);
        }
    }
}
