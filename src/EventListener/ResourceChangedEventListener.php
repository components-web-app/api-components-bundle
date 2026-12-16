<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\EventListener;

use Cwa\ApiBundle\Event\ResourceChangedEvent;
use Cwa\ApiBundle\HttpCache\ResourceChangedPropagatorInterface;

final readonly class ResourceChangedEventListener
{
    public function __construct(private iterable $resourceChangedPropagators)
    {
    }

    public function __invoke(ResourceChangedEvent $event): void
    {
        /** @var ResourceChangedPropagatorInterface $resourceChangedPropagator */
        foreach ($this->resourceChangedPropagators as $resourceChangedPropagator) {
            $resourceChangedPropagator->add($event->getResource(), $event->getType());
        }
    }
}
