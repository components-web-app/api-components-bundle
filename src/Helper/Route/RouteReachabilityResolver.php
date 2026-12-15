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
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Mercure\CallerScopedStateInterface;
use Silverback\ApiComponentsBundle\Security\Voter\RouteVoter;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RouteReachabilityResolver implements CallerScopedStateInterface
{
    /**
     * @var \WeakMap<AbstractPage, bool>
     */
    private \WeakMap $resolved;

    public function __construct(
        private readonly ManagerRegistry $registry,
        private readonly Security $security,
    ) {
        $this->resolved = new \WeakMap();
    }

    public function isolate(): \Closure
    {
        $resolved = $this->resolved;
        $this->resolved = new \WeakMap();

        return function () use ($resolved): void {
            $this->resolved = $resolved;
        };
    }

    public function isReachable(AbstractPage $page): bool
    {
        if (isset($this->resolved[$page])) {
            return $this->resolved[$page];
        }

        $reachable = Reachability::isReachable($this->graph(), $page);
        $this->resolved[$page] = $reachable;

        return $reachable;
    }

    public function isReadable(AbstractPage $page): bool
    {
        return Reachability::isReadable($this->graph(), $page, isReachable: $this->isReachable(...));
    }

    private function graph(): EntityReachabilityGraph
    {
        return new EntityReachabilityGraph($this->registry, fn (Route $route): bool => $this->security->isGranted(RouteVoter::READ_ROUTE, $route));
    }
}
