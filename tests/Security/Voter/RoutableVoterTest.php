<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Security\Voter;

use ApiPlatform\Metadata\ResourceAccessCheckerInterface;
use Doctrine\Persistence\ManagerRegistry;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Helper\Route\RouteReachabilityResolver;
use Silverback\ApiComponentsBundle\Security\Voter\AbstractRoutableVoter;
use Silverback\ApiComponentsBundle\Security\Voter\RoutableVoter;
use Silverback\ApiComponentsBundle\Security\Voter\RouteVoter;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

class RoutableVoterTest extends TestCase
{
    public function test_page_data_whose_own_route_is_not_readable_is_denied_whatever_the_fallback_security(): void
    {
        $route = new Route();
        $pageData = new PageData();
        $pageData->setRoute($route);
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::exactly(2))->method('isGranted')->with(RouteVoter::READ_ROUTE, $route)->willReturn(false);
        $accessChecker = $this->createMock(ResourceAccessCheckerInterface::class);
        $accessChecker->expects(self::never())->method('isGranted');

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter(null, $checker, $accessChecker)->vote(new NullToken(), $pageData, [AbstractRoutableVoter::READ_ROUTABLE]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter("is_granted('ROLE_ADMIN')", $checker, $accessChecker)->vote(new NullToken(), $pageData, [AbstractRoutableVoter::READ_ROUTABLE]));
    }

    public function test_page_data_whose_own_route_is_readable_goes_on_to_the_routable_rule(): void
    {
        $route = new Route();
        $pageData = new PageData();
        $pageData->setRoute($route);
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::once())->method('isGranted')->with(RouteVoter::READ_ROUTE, $route)->willReturn(true);
        $accessChecker = $this->createMock(ResourceAccessCheckerInterface::class);
        $accessChecker->expects(self::once())->method('isGranted')->with(PageData::class, "is_granted('ROLE_ADMIN')")->willReturn(false);
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn(false);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter("is_granted('ROLE_ADMIN')", $checker, $accessChecker, $security)->vote(new NullToken(), $pageData, [AbstractRoutableVoter::READ_ROUTABLE]));
    }

    public function test_page_data_with_no_route_asks_for_no_route_and_is_granted_when_no_security_is_configured(): void
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->expects(self::never())->method('isGranted');

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter(null, $checker, $this->createStub(ResourceAccessCheckerInterface::class))->vote(new NullToken(), new PageData(), [AbstractRoutableVoter::READ_ROUTABLE]));
    }

    private function voter(?string $securityStr, AuthorizationCheckerInterface $checker, ResourceAccessCheckerInterface $accessChecker, ?Security $security = null): RoutableVoter
    {
        return new RoutableVoter(
            $securityStr,
            $accessChecker,
            new RouteReachabilityResolver($this->createStub(ManagerRegistry::class), $security ?? $this->createStub(Security::class)),
            $checker,
        );
    }
}
