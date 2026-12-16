<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Route;

use Cwa\ApiBundle\Entity\Core\RoutableInterface;
use Cwa\ApiBundle\Entity\Core\Route;

/**
 * @author Daniel West <daniel@silverback.is>
 */
interface RouteGeneratorInterface
{
    public function create(RoutableInterface $object, ?Route $route = null): Route;

    public function generatePath(RoutableInterface $object): ?string;

    public function createRedirect(string $fromPath, Route $targetRoute): Route;
}
