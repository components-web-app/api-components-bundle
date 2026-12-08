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

/**
 * @phpstan-type PageRow array{class: class-string, parent: ?string, template: ?string, layout: ?string, routePath: ?string, routeIsLive: bool, routeIsRestricted: bool, isReachableWithoutRoute: bool}
 *
 * @author Daniel West <daniel@silverback.is>
 */
final class PublicContent
{
    /**
     * @var array<string, class-string>
     */
    private array $pages = [];

    /**
     * @var array<string, string>
     */
    private array $routePaths = [];

    /**
     * @var array<string, true>
     */
    private array $layouts = [];

    /**
     * @param array<string, PageRow> $rows
     */
    public function __construct(private readonly array $rows)
    {
        foreach ($rows as $id => $row) {
            if (null !== $row['routePath'] && $this->isRoutePublic($id)) {
                $this->routePaths[$id] = $row['routePath'];
            }
        }

        foreach ($rows as $id => $row) {
            if (!isset($this->routePaths[$id]) && !$this->isPublicWithoutRoute($id)) {
                continue;
            }
            foreach ($this->withAncestors($id) as $reachedId) {
                if (Page::class === $rows[$reachedId]['class'] || null === $rows[$reachedId]['routePath'] || isset($this->routePaths[$reachedId])) {
                    $this->addPage($reachedId);
                }
                $this->addPage($rows[$reachedId]['template']);
            }
        }
    }

    /**
     * @return array<string, class-string>
     */
    public function pagesNotIn(self $other): array
    {
        return array_diff_key($this->pages, $other->pages);
    }

    /**
     * @return array<string, array{class: class-string, path: string}>
     */
    public function routesNotIn(self $other): array
    {
        $routes = [];
        foreach (array_diff_key($this->routePaths, $other->routePaths) as $id => $path) {
            $routes[$id] = ['class' => $this->rows[$id]['class'], 'path' => $path];
        }

        return $routes;
    }

    /**
     * @return list<string>
     */
    public function layoutsNotIn(self $other): array
    {
        return array_keys(array_diff_key($this->layouts, $other->layouts));
    }

    private function addPage(?string $id): void
    {
        if (null === $id || !isset($this->rows[$id])) {
            return;
        }

        $this->pages[$id] = $this->rows[$id]['class'];
        if (null !== $this->rows[$id]['layout']) {
            $this->layouts[$this->rows[$id]['layout']] = true;
        }
    }

    private function isRoutePublic(string $pageId): bool
    {
        if ($this->rows[$pageId]['routeIsRestricted']) {
            return false;
        }

        return array_all(
            $this->withAncestors($pageId),
            fn (string $id): bool => null === $this->rows[$id]['routePath'] || $this->rows[$id]['routeIsLive'],
        );
    }

    private function isPublicWithoutRoute(string $pageId): bool
    {
        if (null !== $this->rows[$pageId]['routePath'] || !$this->rows[$pageId]['isReachableWithoutRoute']) {
            return false;
        }

        $nearestRouted = array_find($this->withAncestors($pageId), fn (string $id): bool => null !== $this->rows[$id]['routePath']);

        return null === $nearestRouted || isset($this->routePaths[$nearestRouted]);
    }

    /**
     * @return list<string>
     */
    private function withAncestors(string $pageId): array
    {
        $ids = [];
        $id = $pageId;
        while (null !== $id && isset($this->rows[$id]) && !\in_array($id, $ids, true)) {
            $ids[] = $id;
            $id = $this->rows[$id]['parent'];
        }

        return $ids;
    }
}
