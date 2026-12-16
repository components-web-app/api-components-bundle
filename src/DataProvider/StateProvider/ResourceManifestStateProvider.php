<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\DataProvider\StateProvider;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProviderInterface;
use Cwa\ApiBundle\ApiResource\ResourceManifest;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\EventListener\Api\UnpublishedRouteExceptionListener;
use Cwa\ApiBundle\Helper\Route\RouteLiveResolver;
use Cwa\ApiBundle\Repository\Core\RouteRepository;
use Doctrine\ORM\EntityManagerInterface;
use Ramsey\Uuid\Uuid;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class ResourceManifestStateProvider implements ProviderInterface
{
    public function __construct(
        private readonly RouteRepository $routeRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly RouteLiveResolver $routeLiveResolver,
    ) {
    }

    public function provide(Operation $operation, array $uriVariables = [], array $context = []): ?ResourceManifest
    {
        $id = $uriVariables['id'];

        if (str_starts_with($id, '/')) {
            $entity = $this->routeRepository->findOneByIdOrPath($id);
        } elseif (!Uuid::isValid($id)) {
            return null;
        } else {
            $entity = $this->entityManager->find(Page::class, $id)
                ?? $this->entityManager->find(AbstractPageData::class, $id);
        }

        if (!$entity) {
            return null;
        }

        $gatingRoute = $entity instanceof Route ? $entity : $entity->getRoute();
        if ($gatingRoute && !$this->routeLiveResolver->isLive($gatingRoute)) {
            ($context['request'] ?? null)?->attributes->set(UnpublishedRouteExceptionListener::REQUEST_ATTRIBUTE, true);
        }

        $manifest = new ResourceManifest();
        $manifest->entity = $entity;

        return $manifest;
    }
}
