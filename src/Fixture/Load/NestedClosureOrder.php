<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture\Load;

/**
 * @internal
 */
final class NestedClosureOrder
{
    /**
     * @template T
     *
     * @param \Closure(): iterable<T> $pageData
     * @param \Closure(): iterable<T> $pages
     * @param \Closure(T): bool       $run
     */
    public static function pass(\Closure $pageData, \Closure $pages, \Closure $run): bool
    {
        $ran = false;
        foreach ($pageData() as $node) {
            $ran = $run($node) || $ran;
        }
        foreach ($pages() as $node) {
            $ran = $run($node) || $ran;
        }

        return $ran;
    }
}
