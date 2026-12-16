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

use Cwa\ApiBundle\Entity\Core\Layout;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Persistence\ObjectManager;

/**
 * @author Daniel West <daniel@silverback.is>
 */
class LayoutFixtures extends Fixture
{
    public function load(ObjectManager $manager): void
    {
        $layout = new Layout();
        $layout->default = true;
        $manager->persist($layout);
        $manager->flush();
    }
}
