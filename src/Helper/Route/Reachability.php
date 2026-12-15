<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Helper\Route;

final class Reachability
{
    /**
     * @template TDate of \DateTimeInterface
     *
     * @param iterable<array{0: ?TDate, 1: ?TDate}> $routeDates
     *
     * @return array{0: ?TDate, 1: ?TDate}
     */
    public static function effectiveWindow(iterable $routeDates): array
    {
        $latestLiveAt = null;
        $earliestLiveUntil = null;
        $first = true;
        foreach ($routeDates as [$liveAt, $liveUntil]) {
            if ($first) {
                $latestLiveAt = $liveAt;
                $first = false;
            } elseif (null === $liveAt || (null !== $latestLiveAt && $liveAt > $latestLiveAt)) {
                $latestLiveAt = $liveAt;
            }
            if (null !== $liveUntil && (null === $earliestLiveUntil || $liveUntil < $earliestLiveUntil)) {
                $earliestLiveUntil = $liveUntil;
            }
        }

        return [$latestLiveAt, $earliestLiveUntil];
    }

    /**
     * @template TNode
     *
     * @param ReachabilityGraph<TNode> $graph
     * @param TNode                    $node
     */
    public static function isSource(ReachabilityGraph $graph, mixed $node, bool $conservative = false): bool
    {
        if ($conservative && $graph->isReachableWithoutRoute($node)) {
            return true;
        }

        if ($graph->hasRoute($node)) {
            return $graph->isRouteOpen($node);
        }

        if (!$graph->isReachableWithoutRoute($node)) {
            return false;
        }

        $nearestRouted = array_find(self::ancestors($graph, $node), static fn (mixed $ancestor): bool => $graph->hasRoute($ancestor));

        return null === $nearestRouted || $graph->isRouteOpen($nearestRouted);
    }

    /**
     * @template TNode
     *
     * @param ReachabilityGraph<TNode> $graph
     * @param TNode                    $node
     */
    public static function isReachable(ReachabilityGraph $graph, mixed $node, bool $conservative = false): bool
    {
        $queue = [$node];
        $visited = [];
        while ($queue) {
            $current = array_shift($queue);
            $key = $graph->keyOf($current);
            if (null !== $key) {
                if (isset($visited[$key])) {
                    continue;
                }
                $visited[$key] = true;
            }

            if (self::isSource($graph, $current, $conservative)) {
                return true;
            }

            foreach ($graph->childrenOf($current) as $child) {
                $queue[] = $child;
            }
            if ($conservative) {
                foreach ($graph->templateUsersOf($current) as $user) {
                    $queue[] = $user;
                }
            }
        }

        return false;
    }

    /**
     * @template TNode
     *
     * @param ReachabilityGraph<TNode>     $graph
     * @param TNode                        $node
     * @param (\Closure(TNode): bool)|null $isReachable
     */
    public static function isReadable(ReachabilityGraph $graph, mixed $node, bool $conservative = false, ?\Closure $isReachable = null): bool
    {
        $isReachable ??= static fn (mixed $reached): bool => self::isReachable($graph, $reached, $conservative);
        if ($isReachable($node)) {
            return true;
        }

        foreach ($graph->templateUsersOf($node) as $user) {
            if ($isReachable($user)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @template TNode
     *
     * @param ReachabilityGraph<TNode> $graph
     * @param iterable<TNode>          $sources
     *
     * @return array<string, TNode>
     */
    public static function readableFrom(ReachabilityGraph $graph, iterable $sources): array
    {
        $readable = [];
        foreach ($sources as $source) {
            foreach (self::ancestorsOrSelf($graph, $source) as $node) {
                foreach ([$node, $graph->templateOf($node)] as $reached) {
                    $key = null === $reached ? null : $graph->keyOf($reached);
                    if (null !== $key && !isset($readable[$key])) {
                        $readable[$key] = $reached;
                    }
                }
            }
        }

        return $readable;
    }

    /**
     * @template TNode
     *
     * @param ReachabilityGraph<TNode> $graph
     * @param TNode                    $node
     *
     * @return list<TNode>
     */
    public static function ancestorsOrSelf(ReachabilityGraph $graph, mixed $node): array
    {
        return [$node, ...self::ancestors($graph, $node)];
    }

    /**
     * @template TNode
     *
     * @param ReachabilityGraph<TNode> $graph
     * @param TNode                    $node
     *
     * @return list<TNode>
     */
    public static function ancestors(ReachabilityGraph $graph, mixed $node): array
    {
        $ancestors = [];
        $visited = [];
        $key = $graph->keyOf($node);
        if (null !== $key) {
            $visited[$key] = true;
        }

        $current = $graph->parentOf($node);
        while (null !== $current) {
            $key = $graph->keyOf($current);
            if (null !== $key) {
                if (isset($visited[$key])) {
                    break;
                }
                $visited[$key] = true;
            }
            $ancestors[] = $current;
            $current = $graph->parentOf($current);
        }

        return $ancestors;
    }
}
