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

use Silverback\ApiComponentsBundle\Helper\Route\ReachabilityGraph;

/**
 * @implements ReachabilityGraph<string>
 */
final readonly class ArrayReachabilityGraph implements ReachabilityGraph
{
    /**
     * @param array<string, array{parent?: string, template?: string, open?: bool, flag?: bool}> $site
     */
    public function __construct(private array $site)
    {
    }

    public function keyOf(mixed $node): string
    {
        return $node;
    }

    public function parentOf(mixed $node): ?string
    {
        return $this->site[$node]['parent'] ?? null;
    }

    public function templateOf(mixed $node): ?string
    {
        return $this->site[$node]['template'] ?? null;
    }

    public function hasRoute(mixed $node): bool
    {
        return \array_key_exists('open', $this->site[$node]);
    }

    public function isRouteOpen(mixed $node): bool
    {
        return $this->site[$node]['open'] ?? false;
    }

    public function isReachableWithoutRoute(mixed $node): bool
    {
        return $this->site[$node]['flag'] ?? false;
    }

    public function childrenOf(mixed $node): array
    {
        return array_keys(array_filter($this->site, static fn (array $child): bool => ($child['parent'] ?? null) === $node));
    }

    public function templateUsersOf(mixed $node): array
    {
        return array_keys(array_filter($this->site, static fn (array $user): bool => ($user['template'] ?? null) === $node));
    }
}
