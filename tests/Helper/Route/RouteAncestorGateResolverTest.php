<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Route;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Route\RouteAncestorGateResolver;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;

class RouteAncestorGateResolverTest extends TestCase
{
    public function test_nothing_is_added_to_the_query_when_no_route_is_gated(): void
    {
        $repository = $this->createStub(RouteRepository::class);
        $repository->method('findGatedIds')->willReturn([]);
        $queryBuilder = $this->createMock(QueryBuilder::class);
        $queryBuilder->expects(self::never())->method('andWhere');
        $queryBuilder->expects(self::never())->method('setParameter');
        $queryNameGenerator = $this->createMock(QueryNameGeneratorInterface::class);
        $queryNameGenerator->expects(self::never())->method('generateParameterName');

        $resolver = new RouteAncestorGateResolver($repository);
        $resolver->andWhereNotGated($queryBuilder, $queryNameGenerator, 'o');

        self::assertSame([], $resolver->getGatedRouteIds());
    }
}
