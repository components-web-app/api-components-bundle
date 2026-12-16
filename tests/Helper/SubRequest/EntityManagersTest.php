<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\SubRequest;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Doctrine\Persistence\ObjectManager;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\SubRequest\EntityManagers;

#[CoversClass(EntityManagers::class)]
final class EntityManagersTest extends TestCase
{
    public function test_an_open_manager_is_cleared_and_a_closed_one_is_reset(): void
    {
        $calls = [];
        $open = $this->createStub(EntityManagerInterface::class);
        $open->method('isOpen')->willReturn(true);
        $open->method('clear')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'open cleared';
        });
        $closed = $this->createMock(EntityManagerInterface::class);
        $closed->method('isOpen')->willReturn(false);
        $closed->expects(self::never())->method('clear');
        $other = $this->createStub(ObjectManager::class);
        $other->method('clear')->willReturnCallback(static function () use (&$calls): void {
            $calls[] = 'other cleared';
        });
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagers')->willReturn(['open' => $open, 'closed' => $closed, 'other' => $other]);
        $registry->method('resetManager')->willReturnCallback(static function (string $name) use (&$calls, $open): EntityManagerInterface {
            $calls[] = $name . ' reset';

            return $open;
        });

        EntityManagers::clear($registry);

        self::assertSame(['open cleared', 'closed reset', 'other cleared'], $calls);
    }
}
