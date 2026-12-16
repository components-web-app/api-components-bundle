<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache\Warm;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\RouteExtension;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Repository\Core\RouteRepository;

/**
 * @author Daniel West <daniel@silverback.is>
 */
final readonly class PublicRoutePaths
{
    public function __construct(private RouteRepository $routeRepository, private RouteExtension $routeExtension)
    {
    }

    /**
     * @return list<string>
     */
    public function find(?int $limit): array
    {
        $queryBuilder = $this->routeRepository->createPathsShortestFirstQueryBuilder($limit);
        $this->routeExtension->applyToCollection($queryBuilder, new QueryNameGenerator(), Route::class);

        return $queryBuilder->getQuery()->getSingleColumnResult();
    }
}
