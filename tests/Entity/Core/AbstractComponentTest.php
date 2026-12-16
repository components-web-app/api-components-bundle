<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Entity\Core;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Doctrine\Common\Collections\ArrayCollection;
use PHPUnit\Framework\TestCase;

class AbstractComponentTest extends TestCase
{
    protected $anonymousClassFromAbstract;

    protected function setUp(): void
    {
        // Create a new instance from the Abstract Class
        $this->anonymousClassFromAbstract = new class extends AbstractComponent {
        };
    }

    public function test_construct(): void
    {
        $this->assertInstanceOf(ArrayCollection::class, $this->anonymousClassFromAbstract->getComponentGroups());
        $this->assertCount(0, $this->anonymousClassFromAbstract->getComponentGroups());
    }
}
