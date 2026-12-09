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

use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RouteLiveResolver implements ResetInterface
{
    /**
     * @var \WeakMap<Route, array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable, 2: ?\DateTimeImmutable, 3: ?\DateTimeImmutable}>
     */
    private \WeakMap $resolved;

    private ?\DateTimeImmutable $nextLiveUntil = null;

    public function __construct()
    {
        $this->resolved = new \WeakMap();
    }

    public function resolveEffectiveLiveAt(Route $route, ?AbstractPage $page = null): ?\DateTimeImmutable
    {
        return $this->resolve($route, $page)[0];
    }

    public function resolveEffectiveLiveUntil(Route $route): ?\DateTimeImmutable
    {
        return $this->resolve($route, null)[1];
    }

    public function isLive(Route $route): bool
    {
        [$liveAt, $liveUntil] = $this->resolve($route, null);
        if (!PublicationDate::isWithin($liveAt, $liveUntil)) {
            return false;
        }

        if (null !== $liveUntil && (null === $this->nextLiveUntil || $liveUntil < $this->nextLiveUntil)) {
            $this->nextLiveUntil = $liveUntil;
        }

        return true;
    }

    public function getNextLiveUntil(): ?\DateTimeImmutable
    {
        return $this->nextLiveUntil;
    }

    public function reset(): void
    {
        $this->resolved = new \WeakMap();
        $this->nextLiveUntil = null;
    }

    /**
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private function resolve(Route $route, ?AbstractPage $page): array
    {
        if (null !== $page) {
            return $this->walk($route, $page);
        }

        $ownLiveAt = $route->getLiveAt();
        $ownLiveUntil = $route->getLiveUntil();
        $memo = $this->resolved[$route] ?? null;
        if (null !== $memo && $memo[0] == $ownLiveAt && $memo[1] == $ownLiveUntil) {
            return [$memo[2], $memo[3]];
        }

        $effective = $this->walk($route, null);
        $this->resolved[$route] = [$ownLiveAt, $ownLiveUntil, ...$effective];

        return $effective;
    }

    /**
     * @return array{0: ?\DateTimeImmutable, 1: ?\DateTimeImmutable}
     */
    private function walk(Route $route, ?AbstractPage $page): array
    {
        $latest = $route->getLiveAt();
        $earliestUntil = $route->getLiveUntil();

        $page ??= $route->getPage() ?? $route->getPageData();
        $visitedIds = [];

        while (null !== $page) {
            $id = $page->getId()?->toString();
            if (null !== $id) {
                if (isset($visitedIds[$id])) {
                    break;
                }
                $visitedIds[$id] = true;
            }

            $parent = $page->getParentPage() ?? $page->getParentPageData();
            if (null === $parent) {
                break;
            }

            $parentRoute = $parent->getRoute();
            if (null !== $parentRoute) {
                $parentLiveAt = $parentRoute->getLiveAt();
                if (null === $parentLiveAt || (null !== $latest && $parentLiveAt > $latest)) {
                    $latest = $parentLiveAt;
                }
                $parentLiveUntil = $parentRoute->getLiveUntil();
                if (null !== $parentLiveUntil && (null === $earliestUntil || $parentLiveUntil < $earliestUntil)) {
                    $earliestUntil = $parentLiveUntil;
                }
            }

            $page = $parent;
        }

        return [$latest, $earliestUntil];
    }
}
