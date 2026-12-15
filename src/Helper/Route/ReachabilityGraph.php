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

/**
 * @template TNode
 */
interface ReachabilityGraph
{
    /**
     * @param TNode $node
     */
    public function keyOf(mixed $node): ?string;

    /**
     * @param TNode $node
     *
     * @return TNode|null
     */
    public function parentOf(mixed $node): mixed;

    /**
     * @param TNode $node
     *
     * @return TNode|null
     */
    public function templateOf(mixed $node): mixed;

    /**
     * @param TNode $node
     */
    public function hasRoute(mixed $node): bool;

    /**
     * @param TNode $node
     */
    public function isRouteOpen(mixed $node): bool;

    /**
     * @param TNode $node
     */
    public function isReachableWithoutRoute(mixed $node): bool;

    /**
     * @param TNode $node
     *
     * @return iterable<TNode>
     */
    public function childrenOf(mixed $node): iterable;

    /**
     * @param TNode $node
     *
     * @return iterable<TNode>
     */
    public function templateUsersOf(mixed $node): iterable;
}
