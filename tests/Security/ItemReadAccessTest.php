<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Security;

use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\Operation;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Security\ItemReadAccess;
use Cwa\ApiBundle\Security\Voter\AbstractRoutableVoter;
use Cwa\ApiBundle\Security\Voter\ComponentPositionVoter;
use Cwa\ApiBundle\Security\Voter\ComponentVoter;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\PageData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

class ItemReadAccessTest extends TestCase
{
    /** @var list<array{string, mixed}> */
    private array $asked = [];

    /**
     * @return iterable<string, array{object, string, string}>
     */
    public static function items(): iterable
    {
        yield 'a component' => [new DummyComponent(), ComponentVoter::READ_COMPONENT, 'Component access denied.'];
        yield 'a page' => [new Page(), AbstractRoutableVoter::READ_ROUTABLE, 'Page access denied.'];
        yield 'page data' => [new PageData(), AbstractRoutableVoter::READ_ROUTABLE, 'Page access denied.'];
        yield 'a position' => [new ComponentPosition(), ComponentPositionVoter::READ_POSITION, 'Component position access denied.'];
    }

    #[DataProvider('items')]
    public function test_an_item_the_caller_may_read_is_granted(object $item, string $attribute, string $message): void
    {
        $this->access(true)->denyUnlessGranted(new Get(), $item);

        self::assertSame([[$attribute, $item]], $this->asked);
    }

    #[DataProvider('items')]
    public function test_an_item_the_caller_may_not_read_is_denied(object $item, string $attribute, string $message): void
    {
        $this->expectException(AccessDeniedException::class);
        $this->expectExceptionMessage($message);

        $this->access(false)->denyUnlessGranted(new Get(), $item);
    }

    #[DataProvider('items')]
    public function test_an_operation_opted_out_applies_no_rule(object $item, string $attribute, string $message): void
    {
        $this->access(false)->denyUnlessGranted(new Get(extraProperties: [ItemReadAccess::OPT_OUT_EXTRA_PROPERTY => false]), $item);

        self::assertSame([], $this->asked);
    }

    /**
     * @return iterable<string, array{Operation}>
     */
    public static function operationsStillApplyingTheRule(): iterable
    {
        yield 'no extra property' => [new Get()];
        yield 'the property set to true' => [new Get(extraProperties: [ItemReadAccess::OPT_OUT_EXTRA_PROPERTY => true])];
        yield 'the property set to null' => [new Get(extraProperties: [ItemReadAccess::OPT_OUT_EXTRA_PROPERTY => null])];
        yield 'another resource opted out of the content write security' => [new Get(extraProperties: ['publishable_permission' => false])];
    }

    #[DataProvider('operationsStillApplyingTheRule')]
    public function test_only_an_explicit_false_opts_out(Operation $operation): void
    {
        $this->expectException(AccessDeniedException::class);

        $this->access(false)->denyUnlessGranted($operation, new PageData());
    }

    public function test_anything_else_is_not_checked(): void
    {
        $access = $this->access(false);

        $access->denyUnlessGranted(new Get(), new Route());
        $access->denyUnlessGranted(new Get(), null);
        $access->denyUnlessGranted(new Get(), [new PageData()]);

        self::assertSame([], $this->asked);
    }

    private function access(bool $granted): ItemReadAccess
    {
        $checker = $this->createStub(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(function (mixed $attribute, mixed $subject = null) use ($granted): bool {
            $this->asked[] = [$attribute, $subject];

            return $granted;
        });

        return new ItemReadAccess($checker);
    }
}
