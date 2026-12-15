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

use Silverback\ApiComponentsBundle\Doctrine\Extension\ORM\RouteExtension;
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
        return $this->routeRepository->findPathsShortestFirst($this->routeExtension, $limit);
    }
}
