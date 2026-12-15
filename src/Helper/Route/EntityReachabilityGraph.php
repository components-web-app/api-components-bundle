<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Route;

use Doctrine\Persistence\ManagerRegistry;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;

/**
 * @implements ReachabilityGraph<AbstractPage>
 */
final readonly class EntityReachabilityGraph implements ReachabilityGraph
{
    /**
     * @param \Closure(Route): bool $isRouteOpen
     */
    public function __construct(
        private ManagerRegistry $registry,
        private \Closure $isRouteOpen,
    ) {
    }

    public function keyOf(mixed $node): ?string
    {
        return $node->getId()?->toString();
    }

    public function parentOf(mixed $node): ?AbstractPage
    {
        return $node->getParentPage() ?? $node->getParentPageData();
    }

    public function templateOf(mixed $node): ?Page
    {
        return $node instanceof AbstractPageData && isset($node->page) ? $node->page : null;
    }

    public function hasRoute(mixed $node): bool
    {
        return null !== $node->getRoute();
    }

    public function isRouteOpen(mixed $node): bool
    {
        $route = $node->getRoute();

        return null !== $route && ($this->isRouteOpen)($route);
    }

    public function isReachableWithoutRoute(mixed $node): bool
    {
        return $node->isReachableWithoutRoute;
    }

    /**
     * @return list<AbstractPage>
     */
    public function childrenOf(mixed $node): array
    {
        if (null === $node->getId()) {
            return [];
        }

        $manager = $this->registry->getManagerForClass(Page::class);
        if (null === $manager) {
            return [];
        }

        $field = $node instanceof Page ? 'parentPage' : 'parentPageData';

        return [
            ...$manager->getRepository(Page::class)->findBy([$field => $node]),
            ...$manager->getRepository(AbstractPageData::class)->findBy([$field => $node]),
        ];
    }

    /**
     * @return list<AbstractPageData>
     */
    public function templateUsersOf(mixed $node): array
    {
        if (!$node instanceof Page || null === $node->getId()) {
            return [];
        }

        return $this->registry->getManagerForClass(AbstractPageData::class)?->getRepository(AbstractPageData::class)->findBy(['page' => $node]) ?? [];
    }
}
