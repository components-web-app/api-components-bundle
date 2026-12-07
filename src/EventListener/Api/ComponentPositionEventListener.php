<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\EventListener\Api;

use ApiPlatform\Metadata\CollectionOperationInterface;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class ComponentPositionEventListener
{
    public function onPostRespond(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        if (!$request->isMethod(Request::METHOD_GET)) {
            return;
        }

        $data = $request->attributes->get('data');
        $isDynamicPosition = $data instanceof ComponentPosition && $data->getPageDataProperty();
        $isPositionCollection = ComponentPosition::class === $request->attributes->get('_api_resource_class')
            && $request->attributes->get('_api_operation') instanceof CollectionOperationInterface;
        if (!$isDynamicPosition && !$isPositionCollection) {
            return;
        }

        $event->getResponse()->setVary('path', false);
    }
}
