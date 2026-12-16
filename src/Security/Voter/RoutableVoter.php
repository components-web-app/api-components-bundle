<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Security\Voter;

use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\RoutableInterface;
use Silverback\ApiComponentsBundle\Helper\Route\RouteReachabilityResolver;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RoutableVoter extends AbstractRoutableVoter
{
    public function __construct(
        private readonly ?string $securityStr,
        private readonly ResourceAccessCheckerInterface $resourceAccessChecker,
        private readonly RouteReachabilityResolver $reachabilityResolver,
        private readonly AuthorizationCheckerInterface $authorizationChecker,
    ) {
    }

    /**
     * @param RoutableInterface $routable
     */
    protected function voteOnAttribute(string $attribute, mixed $routable, TokenInterface $token, ?Vote $vote = null): bool
    {
        if ($routable instanceof AbstractPageData && !$this->isOwnRouteReadable($routable)) {
            return false;
        }

        if (!$this->securityStr) {
            return true;
        }

        if ($routable instanceof AbstractPage && $this->reachabilityResolver->isReadable($routable)) {
            return true;
        }

        return $this->resourceAccessChecker->isGranted($routable::class, $this->securityStr);
    }

    private function isOwnRouteReadable(AbstractPageData $pageData): bool
    {
        $route = $pageData->getRoute();

        return null === $route || $this->authorizationChecker->isGranted(RouteVoter::READ_ROUTE, $route);
    }
}
