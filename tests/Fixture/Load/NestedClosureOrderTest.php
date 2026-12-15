<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Fixture\Load;

use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Fixture\Load\NestedClosureOrder;

class NestedClosureOrderTest extends TestCase
{
    public function test_page_data_are_offered_before_pages_and_each_node_once(): void
    {
        $offered = [];
        $ran = NestedClosureOrder::pass(
            static fn (): array => ['pageData1', 'pageData2'],
            static fn (): array => ['page1'],
            static function (string $node) use (&$offered): bool {
                $offered[] = $node;

                return false;
            },
        );

        self::assertFalse($ran);
        self::assertSame(['pageData1', 'pageData2', 'page1'], $offered);
    }

    public function test_a_page_registered_by_a_page_data_node_is_offered_in_the_same_pass_and_a_page_data_registered_by_a_page_is_not(): void
    {
        $pageData = ['pageData'];
        $pages = ['page'];
        $offered = [];
        NestedClosureOrder::pass(
            static function () use (&$pageData): array {
                return $pageData;
            },
            static function () use (&$pages): array {
                return $pages;
            },
            static function (string $node) use (&$offered, &$pageData, &$pages): bool {
                $offered[] = $node;
                if ('pageData' === $node) {
                    $pageData[] = 'pageDataSibling';
                    $pages[] = 'pageChild';
                }
                if ('page' === $node) {
                    $pageData[] = 'pageDataChild';
                }

                return true;
            },
        );

        self::assertSame(['pageData', 'page', 'pageChild'], $offered);
    }

    /**
     * @param list<bool> $answers
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('answers')]
    public function test_a_pass_ran_when_any_node_ran_and_every_node_is_still_offered(array $answers, bool $expected): void
    {
        $offered = 0;
        $ran = NestedClosureOrder::pass(
            static fn (): array => [0, 1],
            static fn (): array => [2, 3],
            static function (int $node) use ($answers, &$offered): bool {
                ++$offered;

                return $answers[$node];
            },
        );

        self::assertSame($expected, $ran);
        self::assertSame(4, $offered);
    }

    public static function answers(): iterable
    {
        yield 'nothing ran' => [[false, false, false, false], false];
        yield 'the first page data ran' => [[true, false, false, false], true];
        yield 'the last page data ran' => [[false, true, false, false], true];
        yield 'the first page ran' => [[false, false, true, false], true];
        yield 'the last page ran' => [[false, false, false, true], true];
    }
}
