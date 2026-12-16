<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Functional\TestBundle\DataFixtures;

use Cwa\ApiBundle\Entity\Core\Route;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class RouteFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        $route = new Route();
        $route->route = '/path';
        $route->name = 'new_route';
        $manager->persist($route);
        $manager->flush();
    }
}
