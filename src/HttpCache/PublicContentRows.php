<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\HttpCache;

use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Helper\Route\Reachability;
use Silverback\ApiComponentsBundle\Helper\Route\ReachabilityGraph;
use Silverback\ApiComponentsBundle\Utility\PublicationDate;

/**
 * @phpstan-import-type PageRow from PublicContent
 *
 * @implements ReachabilityGraph<string>
 */
final class PublicContentRows implements ReachabilityGraph
{
    /**
     * @var array<string, bool>
     */
    private array $routeOpen = [];

    /**
     * @var array<string, list<string>>|null
     */
    private ?array $children = null;

    /**
     * @var array<string, list<string>>|null
     */
    private ?array $templateUsers = null;

    /**
     * @param array<string, PageRow> $rows
     */
    public function __construct(private readonly array $rows)
    {
    }

    public function keyOf(mixed $node): string
    {
        return $node;
    }

    public function parentOf(mixed $node): ?string
    {
        return $this->existing($this->rows[$node]['parent']);
    }

    public function templateOf(mixed $node): ?string
    {
        return $this->existing($this->rows[$node]['template']);
    }

    public function hasRoute(mixed $node): bool
    {
        return null !== $this->rows[$node]['routePath'];
    }

    public function isRouteOpen(mixed $node): bool
    {
        if (!isset($this->routeOpen[$node])) {
            $routed = array_filter(Reachability::ancestorsOrSelf($this, $node), $this->hasRoute(...));
            $this->routeOpen[$node] = $this->hasRoute($node)
                && !$this->rows[$node]['routeIsRestricted']
                && PublicationDate::isWithin(...Reachability::effectiveWindow(array_map(fn (string $id): array => [$this->rows[$id]['liveAt'], $this->rows[$id]['liveUntil']], $routed)));
        }

        return $this->routeOpen[$node];
    }

    public function isReachableWithoutRoute(mixed $node): bool
    {
        return $this->rows[$node]['isReachableWithoutRoute'];
    }

    /**
     * @return list<string>
     */
    public function childrenOf(mixed $node): array
    {
        if (null === $this->children) {
            $this->children = [];
            foreach (array_keys($this->rows) as $id) {
                $parent = $this->parentOf($id);
                if (null !== $parent) {
                    $this->children[$parent][] = $id;
                }
            }
        }

        return $this->children[$node] ?? [];
    }

    /**
     * @return list<string>
     */
    public function templateUsersOf(mixed $node): array
    {
        if (null === $this->templateUsers) {
            $this->templateUsers = [];
            foreach (array_keys($this->rows) as $id) {
                $template = $this->templateOf($id);
                if (null !== $template && Page::class === $this->rows[$template]['class']) {
                    $this->templateUsers[$template][] = $id;
                }
            }
        }

        return $this->templateUsers[$node] ?? [];
    }

    private function existing(?string $id): ?string
    {
        return null !== $id && isset($this->rows[$id]) ? $id : null;
    }
}
