<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Entity\Core;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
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

    public function test_a_binned_position_is_left_out_of_the_positions_but_not_of_every_position(): void
    {
        $component = $this->anonymousClassFromAbstract;
        [$binned, $placed] = [new ComponentPosition(), new ComponentPosition()];
        $component->setComponentPositions([$binned, $placed]);
        self::assertSame($component->componentPositionsWithBinned(), $component->getComponentPositions());

        $binned->bin(new \DateTimeImmutable());

        self::assertSame([$placed], $component->getComponentPositions()->toArray());
        self::assertSame([$binned, $placed], $component->componentPositionsWithBinned()->toArray());
    }

    public function test_construct(): void
    {
        $this->assertInstanceOf(ArrayCollection::class, $this->anonymousClassFromAbstract->getComponentGroups());
        $this->assertCount(0, $this->anonymousClassFromAbstract->getComponentGroups());
    }
}
