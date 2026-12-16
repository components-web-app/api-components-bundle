<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\DataProvider\StateProvider;

use ApiPlatform\Metadata\Get;
use ApiPlatform\State\ProviderInterface;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\DataProvider\StateProvider\DenyAccessStateProvider;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Security\ItemReadAccess;
use Silverback\ApiComponentsBundle\Tests\Functional\TestBundle\Entity\PageData;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class DenyAccessStateProviderTest extends TestCase
{
    public function test_the_inner_result_is_returned_when_the_caller_may_read_it(): void
    {
        $operation = new Get();
        $pageData = new PageData();
        $inner = $this->createMock(ProviderInterface::class);
        $inner->expects(self::once())->method('provide')->with($operation, ['id' => 1], ['resource_class' => Route::class])->willReturn($pageData);

        self::assertSame($pageData, (new DenyAccessStateProvider($inner, $this->itemReadAccess(true)))->provide($operation, ['id' => 1], ['resource_class' => Route::class]));
    }

    public function test_an_item_the_caller_may_not_read_is_denied_whatever_the_operation(): void
    {
        $inner = $this->createStub(ProviderInterface::class);
        $inner->method('provide')->willReturn(new PageData());

        $this->expectException(AccessDeniedException::class);

        (new DenyAccessStateProvider($inner, $this->itemReadAccess(false)))->provide(new Get(security: "is_granted('PUBLIC_ACCESS')"));
    }

    private function itemReadAccess(bool $granted): ItemReadAccess
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn($granted);

        return new ItemReadAccess($checker);
    }
}
