<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Doctrine\Extension\ORM;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGeneratorInterface;
use Doctrine\ORM\QueryBuilder;
use Silverback\ApiComponentsBundle\Entity\Core\Route;

/**
 * @author Daniel West <daniel@silverback.is>
 */
trait RouteSecurityTrait
{
    /**
     * @return list<string>
     */
    private function getDeniedPatterns(): array
    {
        $patterns = [];
        foreach ($this->config ?? [] as $routeConfig) {
            if (!$this->resourceAccessChecker->isGranted(Route::class, $routeConfig['security'])) {
                $patterns[] = $routeConfig['route'];
            }
        }

        return $patterns;
    }

    /**
     * @param list<string> $routeIds
     */
    private function andWhereRouteNotIn(QueryBuilder $queryBuilder, QueryNameGeneratorInterface $queryNameGenerator, string $routeAlias, array $routeIds): void
    {
        if ([] === $routeIds) {
            return;
        }

        $parameter = $queryNameGenerator->generateParameterName('cwa_hidden_route_ids');
        $identifier = $queryBuilder->getEntityManager()->getClassMetadata(Route::class)->getSingleIdentifierFieldName();
        $queryBuilder
            ->andWhere($queryBuilder->expr()->notIn(\sprintf('%s.%s', $routeAlias, $identifier), ':' . $parameter))
            ->setParameter($parameter, $routeIds);
    }
}
