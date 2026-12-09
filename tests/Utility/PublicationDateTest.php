<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Utility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;

final class PublicationDateTest extends TestCase
{
    /**
     * @return iterable<string, array{?\DateTimeImmutable, bool}>
     */
    public static function endDates(): iterable
    {
        yield 'no end date' => [null, false];
        yield 'an end date in the past' => [new \DateTimeImmutable('-1 second'), true];
        yield 'an end date in the future' => [new \DateTimeImmutable('+1 hour'), false];
    }

    #[DataProvider('endDates')]
    public function test_a_date_has_ended_only_once_it_is_set_and_reached(?\DateTimeImmutable $until, bool $ended): void
    {
        self::assertSame($ended, PublicationDate::hasEnded($until));
    }

    public function test_a_date_reached_this_second_has_ended(): void
    {
        self::assertTrue(PublicationDate::hasEnded(new \DateTimeImmutable()));
    }

    /**
     * @return iterable<string, array{?\DateTimeImmutable, ?\DateTimeImmutable, bool}>
     */
    public static function windows(): iterable
    {
        $past = new \DateTimeImmutable('-1 hour');
        $future = new \DateTimeImmutable('+1 hour');

        yield 'started with no end' => [$past, null, true];
        yield 'started and ending later' => [$past, $future, true];
        yield 'started and ended' => [$past, new \DateTimeImmutable('-1 minute'), false];
        yield 'not started' => [$future, null, false];
        yield 'no start date' => [null, null, false];
        yield 'no start date and ending later' => [null, $future, false];
    }

    #[DataProvider('windows')]
    public function test_a_window_is_open_from_its_start_until_its_end(?\DateTimeImmutable $from, ?\DateTimeImmutable $until, bool $within): void
    {
        self::assertSame($within, PublicationDate::isWithin($from, $until));
    }
}
