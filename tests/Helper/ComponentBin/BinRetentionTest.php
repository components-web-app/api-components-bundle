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

use Cwa\ApiBundle\Helper\ComponentBin\BinRetention;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BinRetentionTest extends TestCase
{
    /**
     * @return iterable<string, array{int|string, string}>
     */
    public static function provideAges(): iterable
    {
        yield 'the shortest' => [1, '1'];
        yield 'the longest' => [3650, '3650'];
        yield 'from the environment' => ['7', '7'];
    }

    #[DataProvider('provideAges')]
    public function test_an_item_goes_that_many_days_after_it_was_binned(int|string $days, string $expected): void
    {
        $retention = new BinRetention($days);
        $at = new \DateTimeImmutable('2026-01-01T01:00:00+02:00');

        self::assertEquals($at->modify('+' . $expected . ' days'), $retention->removedAt($at));
        $cutoff = $retention->cutoff($at);
        self::assertEquals($at->modify('-' . $expected . ' days'), $cutoff);
        self::assertSame('UTC', $cutoff->getTimezone()->getName());
    }

    /**
     * @return iterable<string, array{mixed, string}>
     */
    public static function provideInvalidAges(): iterable
    {
        yield 'zero' => ['0', '0'];
        yield 'too long' => [3651, '3651'];
        yield 'a word' => ['abc', "'abc'"];
        yield 'a number and a word' => ['7d', "'7d'"];
        yield 'a word and a number' => ['d7', "'d7'"];
        yield 'nothing' => [null, 'null'];
    }

    #[DataProvider('provideInvalidAges')]
    public function test_an_age_out_of_bounds_is_refused_when_it_is_used(mixed $days, string $shown): void
    {
        $this->expectExceptionObject(new \InvalidArgumentException('cwa_api.bin.max_age_days must be an integer from 1 to 3650; got ' . $shown . '.'));

        new BinRetention($days)->cutoff(new \DateTimeImmutable());
    }
}
