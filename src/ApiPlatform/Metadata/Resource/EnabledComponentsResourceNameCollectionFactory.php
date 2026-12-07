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

use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\ResourceNameCollection;

final readonly class EnabledComponentsResourceNameCollectionFactory implements ResourceNameCollectionFactoryInterface
{
    /**
     * @param list<class-string> $disabledClasses
     */
    public function __construct(
        private ResourceNameCollectionFactoryInterface $decorated,
        private array $disabledClasses = [],
    ) {
    }

    public function create(): ResourceNameCollection
    {
        return new ResourceNameCollection(array_values(array_diff(iterator_to_array($this->decorated->create(), false), $this->disabledClasses)));
    }
}
