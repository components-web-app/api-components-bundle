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

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use Doctrine\ORM\QueryBuilder;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final class RouteAncestorGateResolver
{
    public function __construct(private readonly RouteRepository $routeRepository)
    {
    }

    public function andWhereNotGated(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $routeAlias): void
    {
        $gatedRouteIds = $this->getGatedRouteIds();
        if (!$gatedRouteIds) {
            return;
        }

        $parameter = $queryNameGenerator->generateParameterName('cwa_gated_route_ids');
        $identifier = $queryBuilder->getEntityManager()->getClassMetadata(Route::class)->getSingleIdentifierFieldName();

        $queryBuilder
            ->andWhere($queryBuilder->expr()->notIn("$routeAlias.$identifier", ':' . $parameter))
            ->setParameter($parameter, $gatedRouteIds);
    }

    /**
     * @return list<string>
     */
    public function getGatedRouteIds(): array
    {
        return $this->routeRepository->findGatedIds();
    }
}
