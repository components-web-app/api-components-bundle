<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Tests\Helper\Route;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Silverback\ApiComponentsBundle\Helper\Route\Reachability;

#[CoversClass(Reachability::class)]
final class ReachabilityTest extends TestCase
{
    public static function windows(): iterable
    {
        $early = new \DateTimeImmutable('2000-01-01');
        $late = new \DateTimeImmutable('2001-01-01');
        yield 'no route' => [[], [null, null]];
        yield 'the route alone' => [[[$early, $late]], [$early, $late]];
        yield 'the latest live at and the earliest end' => [[[$early, null], [$late, $late], [$early, $early]], [$late, $early]];
        yield 'an ancestor with no live at gates everything below it' => [[[$late, null], [null, null], [$early, null]], [null, null]];
        yield 'the route itself with no live at' => [[[null, null], [$early, $late]], [null, $late]];
    }

    #[DataProvider('windows')]
    public function test_the_effective_window_is_the_latest_live_at_and_the_earliest_end(array $dates, array $expected): void
    {
        self::assertSame($expected, Reachability::effectiveWindow($dates));
    }

    public static function sites(): iterable
    {
        yield 'an open route reaches its page' => [['a' => ['open' => true]], ['a']];
        yield 'a closed route reaches nothing' => [['a' => ['open' => false]], []];
        yield 'a page with no route is not reached' => [['a' => []], []];
        yield 'a route reaches every ancestor and nothing beside it' => [
            ['top' => [], 'middle' => ['parent' => 'top'], 'bottom' => ['parent' => 'middle', 'open' => true], 'sibling' => ['parent' => 'top']],
            ['top', 'middle', 'bottom'],
        ];
        yield 'an unrouted ancestor is skipped, never a boundary' => [
            ['top' => ['open' => true], 'middle' => ['parent' => 'top'], 'bottom' => ['parent' => 'middle', 'open' => true]],
            ['top', 'middle', 'bottom'],
        ];
        yield 'a closed route above does not stop a route below from reaching it' => [
            ['top' => ['open' => false], 'bottom' => ['parent' => 'top', 'open' => true]],
            ['top', 'bottom'],
        ];
        yield 'a flagged page with no routed ancestor is a source' => [['a' => ['flag' => true]], ['a']];
        yield 'a flagged page under an open route is a source' => [
            ['top' => ['open' => true], 'middle' => ['parent' => 'top'], 'flagged' => ['parent' => 'middle', 'flag' => true]],
            ['top', 'middle', 'flagged'],
        ];
        yield 'a flagged page under a closed route is held back' => [
            ['top' => ['open' => false], 'middle' => ['parent' => 'top'], 'flagged' => ['parent' => 'middle', 'flag' => true]],
            [],
        ];
        yield 'a flagged page with a route of its own follows its route' => [['a' => ['open' => false, 'flag' => true]], []];
        yield 'page data using a template makes the template readable' => [
            ['template' => [], 'data' => ['template' => 'template', 'open' => true]],
            ['template', 'data'],
        ];
        yield 'a template is not readable through hidden page data' => [
            ['template' => [], 'data' => ['template' => 'template', 'open' => false]],
            [],
        ];
        yield 'page data reached through a page below it makes its template readable' => [
            ['template' => [], 'data' => ['template' => 'template'], 'child' => ['parent' => 'data', 'open' => true]],
            ['template', 'data', 'child'],
        ];
        yield 'a loop of parents ends' => [['a' => ['parent' => 'b'], 'b' => ['parent' => 'a']], []];
        yield 'a loop of parents under an open route' => [['a' => ['parent' => 'b', 'open' => true], 'b' => ['parent' => 'a']], ['a', 'b']];
    }

    #[DataProvider('sites')]
    public function test_a_page_is_readable_exactly_when_a_source_below_it_or_below_page_data_using_it_reaches_it(array $site, array $readable): void
    {
        $graph = new ArrayReachabilityGraph($site);

        $byReadable = array_values(array_filter(array_keys($site), static fn (string $node): bool => Reachability::isReadable($graph, $node)));
        $sources = array_filter(array_keys($site), static fn (string $node): bool => Reachability::isSource($graph, $node));
        $fromSources = array_keys(Reachability::readableFrom($graph, $sources));
        sort($fromSources);
        $expected = $readable;
        sort($expected);

        self::assertSame($readable, $byReadable);
        self::assertSame($expected, $fromSources);
    }

    public function test_the_conservative_mode_counts_any_flagged_page_as_a_source(): void
    {
        $graph = new ArrayReachabilityGraph(['top' => ['open' => false], 'flagged' => ['parent' => 'top', 'flag' => true]]);

        self::assertFalse(Reachability::isReadable($graph, 'top'));
        self::assertTrue(Reachability::isReadable($graph, 'top', conservative: true));
        self::assertTrue(Reachability::isSource($graph, 'flagged', conservative: true));
    }

    public function test_the_conservative_mode_follows_page_data_using_a_template_at_every_level(): void
    {
        $graph = new ArrayReachabilityGraph(['top' => [], 'child' => ['parent' => 'top'], 'data' => ['template' => 'child', 'open' => true]]);

        self::assertTrue(Reachability::isReadable($graph, 'top', conservative: true));
        self::assertTrue(Reachability::isReachable($graph, 'top', conservative: true));
        self::assertFalse(Reachability::isReadable($graph, 'top'));
        self::assertFalse(Reachability::isReachable($graph, 'child'));
    }

    public function test_the_reachable_answer_can_be_supplied_by_the_caller(): void
    {
        $graph = new ArrayReachabilityGraph(['template' => [], 'data' => ['template' => 'template']]);
        $asked = [];

        $readable = Reachability::isReadable($graph, 'template', isReachable: static function (string $node) use (&$asked): bool {
            $asked[] = $node;

            return 'data' === $node;
        });

        self::assertTrue($readable);
        self::assertSame(['template', 'data'], $asked);
    }

    public function test_the_ancestors_of_a_node_stop_at_a_loop(): void
    {
        $graph = new ArrayReachabilityGraph(['a' => ['parent' => 'b'], 'b' => ['parent' => 'c'], 'c' => ['parent' => 'a']]);

        self::assertSame(['b', 'c'], Reachability::ancestors($graph, 'a'));
        self::assertSame(['a', 'b', 'c'], Reachability::ancestorsOrSelf($graph, 'a'));
    }

    public function test_generated_sites_agree_between_the_downward_and_the_upward_walk(): void
    {
        srand(225);
        for ($run = 0; $run < 300; ++$run) {
            $site = [];
            $count = random_int(1, 8);
            for ($i = 0; $i < $count; ++$i) {
                $node = ['flag' => 0 === random_int(0, 4)];
                $route = random_int(0, 2);
                if ($route > 0) {
                    $node['open'] = 1 === $route;
                }
                if ($i > 0 && 0 !== random_int(0, 2)) {
                    $node['parent'] = 'n' . random_int(0, $count - 1);
                }
                if (0 === random_int(0, 3)) {
                    $node['template'] = 'n' . random_int(0, $count - 1);
                }
                $site['n' . $i] = $node;
            }
            $graph = new ArrayReachabilityGraph($site);
            $byReadable = array_values(array_filter(array_keys($site), static fn (string $node): bool => Reachability::isReadable($graph, $node)));
            $fromSources = array_keys(Reachability::readableFrom($graph, array_filter(array_keys($site), static fn (string $node): bool => Reachability::isSource($graph, $node))));
            sort($byReadable);
            sort($fromSources);

            self::assertSame($byReadable, $fromSources, json_encode($site, \JSON_THROW_ON_ERROR));
        }
    }
}
