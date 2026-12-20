<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Doctrine\Extension\ORM;

use ApiPlatform\Doctrine\Orm\Util\QueryNameGenerator;
use Cwa\ApiBundle\Doctrine\Extension\ORM\BinnedPositionExtension;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use PHPUnit\Framework\TestCase;

final class BinnedPositionExtensionTest extends TestCase
{
    public function test_only_a_list_of_positions_leaves_out_the_binned_ones(): void
    {
        self::assertSame('p.deletedAt IS NULL', $this->conditionFor(ComponentPosition::class));
        self::assertSame('', $this->conditionFor(ComponentGroup::class));
    }

    /**
     * @param class-string $class
     */
    private function conditionFor(string $class): string
    {
        $queryBuilder = new QueryBuilder($this->createStub(EntityManagerInterface::class))->select('p')->from($class, 'p');
        new BinnedPositionExtension()->applyToCollection($queryBuilder, new QueryNameGenerator(), $class);

        return (string) $queryBuilder->getDQLPart('where');
    }
}
