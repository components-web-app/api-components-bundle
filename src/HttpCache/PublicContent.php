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

/**
 * @phpstan-type PageRow array{class: class-string, parent: ?string, template: ?string, layout: ?string, routePath: ?string, liveAt: ?\DateTimeInterface, liveUntil: ?\DateTimeInterface, routeIsRestricted: bool, isReachableWithoutRoute: bool}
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
        $graph = new PublicContentRows($rows);
        $sources = [];
        foreach (array_keys($rows) as $id) {
            $id = (string) $id;
            if ($graph->hasRoute($id) && $graph->isRouteOpen($id)) {
                $this->routePaths[$id] = (string) $rows[$id]['routePath'];
            }
            if (Reachability::isSource($graph, $id)) {
                $sources[] = $id;
            }
        }

        foreach (Reachability::readableFrom($graph, $sources) as $id) {
            if (Page::class === $rows[$id]['class'] || null === $rows[$id]['routePath'] || isset($this->routePaths[$id])) {
                $this->addPage($id);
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

    private function addPage(string $id): void
    {
        $this->pages[$id] = $this->rows[$id]['class'];
        if (null !== $this->rows[$id]['layout']) {
            $this->layouts[$this->rows[$id]['layout']] = true;
        }
    }
}
