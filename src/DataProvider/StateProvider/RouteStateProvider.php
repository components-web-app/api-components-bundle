<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\DataProvider\StateProvider;

use ApiPlatform\Doctrine\Orm\State\CollectionProvider;
use ApiPlatform\Doctrine\Orm\State\ItemProvider;
use ApiPlatform\Metadata\CollectionOperationInterface;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Silverback\ApiComponentsBundle\DataCollector\CwaCollectorData;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\EventListener\Api\UnpublishedRouteExceptionListener;
use Silverback\ApiComponentsBundle\Helper\Route\RouteLiveResolver;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RouteStateProvider implements ProviderInterface
{
    private RouteRepository $routeRepository;
    private ProviderInterface $defaultProvider;

    public function __construct(
        RouteRepository $routeRepository,
        ProviderInterface $defaultProvider,
        private readonly RouteLiveResolver $routeLiveResolver = new RouteLiveResolver(),
        private readonly ?CwaCollectorData $collectorData = null,
    ) {
        $this->routeRepository = $routeRepository;
        $this->defaultProvider = $defaultProvider;
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): object|array|null
    {
        if ($operation instanceof CollectionOperationInterface) {
            return $this->defaultProvider->provide($operation->withProvider(CollectionProvider::class), $uriVariables, $context);
        }

        $id = $uriVariables['id'];
        if (!\is_string($id)) {
            return $this->defaultProvider->provide($operation->withProvider(ItemProvider::class), $uriVariables, $context);
        }

        $route = $this->routeRepository->findOneByIdOrPath($id);

        if ($route instanceof Route) {
            $this->collectorData?->recordPathResolution($id, $route->getPath());
            if (!$this->routeLiveResolver->isLive($route)) {
                ($context['request'] ?? null)?->attributes->set(UnpublishedRouteExceptionListener::REQUEST_ATTRIBUTE, true);
            }
        }

        return $route;
    }
}
