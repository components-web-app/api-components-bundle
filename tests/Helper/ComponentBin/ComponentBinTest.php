<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Helper\ComponentBin;

use ApiPlatform\Validator\Exception\ValidationException;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Exception\ComponentBinException;
use Cwa\ApiBundle\Helper\ComponentBin\BinRefusal;
use Cwa\ApiBundle\Tests\Functional\TestBundle\Entity\DummyComponent;
use Cwa\ApiBundle\Validator\Constraints\ComponentPosition as ComponentPositionConstraint;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ComponentBinTest extends TestCase
{
    use ComponentBinHelperTrait;

    public function test_binning_remembers_the_group_and_the_time_in_utc_and_keeps_the_rest(): void
    {
        $position = self::position($group = new ComponentGroup(), 4);
        $component = $position->component;

        $this->componentBin()->bin($position);

        self::assertSame([null, $group, $component, 4, true], [$position->componentGroup, $position->getDeletedFrom(), $position->component, $position->sortValue, $position->isBinned()]);
        self::assertSame('2025-12-31T23:00:00+00:00', $position->getDeletedAt()?->format(\DATE_ATOM));
        self::assertSame(1, $this->flushes);
    }

    /**
     * @return iterable<string, array{int, list<int>, list<int>, int}>
     */
    public static function providePlaces(): iterable
    {
        yield 'its place is free' => [1, [0, 2], [0, 2], 1];
        yield 'its place is taken' => [1, [0, 1, 2], [0, 2, 3], 1];
        yield 'the group is shorter now' => [5, [0, 1], [0, 1], 5];
        yield 'the group is empty' => [3, [], [], 3];
    }

    /**
     * @param list<int> $others
     * @param list<int> $expected
     */
    #[DataProvider('providePlaces')]
    public function test_a_restore_puts_it_before_whatever_has_its_place_now(int $sortValue, array $others, array $expected, int $place): void
    {
        $group = new ComponentGroup();
        $position = self::position($group, $sortValue);
        $this->componentBin()->bin($position);
        foreach ($others as $other) {
            $group->addComponentPosition(self::position($group, $other));
        }

        $this->componentBin()->restore($position);

        $values = $group->componentPositions->filter(static fn (ComponentPosition $other): bool => $other !== $position)->map(static fn (ComponentPosition $other): ?int => $other->sortValue)->getValues();
        self::assertSame([$expected, $place], [$values, $position->sortValue]);
        self::assertTrue($group->componentPositions->contains($position));
        self::assertSame([$group, null, null], [$position->componentGroup, $position->getDeletedFrom(), $position->getDeletedAt()]);
        self::assertSame(2, $this->flushes);
    }

    /**
     * @return iterable<string, array{ComponentPosition, int, string, string}>
     */
    public static function provideWhatCannotBeBinned(): iterable
    {
        $binned = self::position(new ComponentGroup());
        $binned->bin(new \DateTimeImmutable());
        yield 'binned already' => [$binned, 409, BinRefusal::ALREADY_BINNED, 'This is already in the bin.'];
        $dynamic = self::position(new ComponentGroup());
        $dynamic->pageDataProperty = 'image';
        yield 'filled from page data' => [$dynamic, 422, BinRefusal::DYNAMIC_POSITION, 'A position filled from page data cannot be put in the bin.'];
        $empty = self::position(new ComponentGroup());
        $empty->component = null;
        yield 'empty' => [$empty, 422, BinRefusal::EMPTY_POSITION, 'A position with no component cannot be put in the bin.'];
    }

    #[DataProvider('provideWhatCannotBeBinned')]
    public function test_what_cannot_be_binned_is_refused_and_left_as_it_is(ComponentPosition $position, int $status, string $reason, string $message): void
    {
        $group = $position->componentGroup;

        $this->assertRefused($status, $reason, $message, fn () => $this->componentBin()->bin($position));
        self::assertSame($group, $position->componentGroup);
    }

    /**
     * @return iterable<string, array{ComponentPosition, string, string}>
     */
    public static function provideWhatCannotBeRestored(): iterable
    {
        yield 'not binned' => [self::position(new ComponentGroup()), BinRefusal::NOT_BINNED, 'This is not in the bin.'];
        $empty = self::position(new ComponentGroup());
        $empty->component = null;
        $empty->bin(new \DateTimeImmutable());
        yield 'its component has gone' => [$empty, BinRefusal::COMPONENT_GONE, 'The component no longer exists.'];
        $homeless = self::position(null);
        $homeless->bin(new \DateTimeImmutable());
        yield 'its group has gone' => [$homeless, BinRefusal::GROUP_GONE, 'The place this was removed from no longer exists. Move it to another place instead.'];
    }

    #[DataProvider('provideWhatCannotBeRestored')]
    public function test_what_cannot_be_restored_is_refused(ComponentPosition $position, string $reason, string $message): void
    {
        $this->assertRefused(409, $reason, $message, fn () => $this->componentBin()->restore($position));
    }

    public function test_a_restore_the_group_would_refuse_says_why_and_writes_nothing(): void
    {
        $full = new ComponentPositionConstraint()->fullMessage;
        $position = self::position(new ComponentGroup());
        $position->bin(new \DateTimeImmutable());

        $this->assertRefused(409, BinRefusal::GROUP_FULL, $full, fn () => $this->componentBin($full)->restore($position));
    }

    public function test_a_violation_with_no_reason_is_a_422(): void
    {
        $position = self::position(new ComponentGroup());
        $position->bin(new \DateTimeImmutable());

        $this->expectException(ValidationException::class);
        $this->componentBin('Something else.')->restore($position);
    }

    private function assertRefused(int $status, string $reason, string $message, \Closure $write): void
    {
        try {
            $write();
            self::fail('Nothing was refused.');
        } catch (ComponentBinException $exception) {
            self::assertSame([$status, $reason, $message], [$exception->getStatusCode(), $exception->reason, $exception->getMessage()]);
        }
        self::assertSame(0, $this->flushes);
    }

    private static function position(?ComponentGroup $group, int $sortValue = 0): ComponentPosition
    {
        $position = new ComponentPosition();
        $position->componentGroup = $group;
        $position->component = new DummyComponent();
        $position->sortValue = $sortValue;

        return $position;
    }
}
