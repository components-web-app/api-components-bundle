<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Fixture\Builder;

use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Route;

final class PageDataBuilder
{
    /** @var list<\Closure> */
    private array $nestedClosures = [];
    private ?\Closure $onRoutesCreated = null;
    private array $childPageRefs = [];
    private bool $hasLiveAt = false;
    private ?\DateTimeImmutable $liveAt = null;
    private ?\DateTimeImmutable $liveUntil = null;
    private bool $withoutRoute = false;
    private ?string $redirectTo = null;
    private ?AbstractPageData $existingPageData = null;

    /** @var list<array{string, string|PageBuilder|PageDataBuilder}> */
    private array $routeLinks = [];

    /** @var list<IriLink> */
    private array $iriLinks = [];

    public function __construct(private readonly AbstractPageData $pageData)
    {
    }

    public function nested(\Closure $configure): self
    {
        $this->nestedClosures[] = $configure;

        return $this;
    }

    /**
     * @internal
     *
     * @return list<\Closure>
     */
    public function getNestedClosures(): array
    {
        return $this->nestedClosures;
    }

    public function liveAt(?\DateTimeImmutable $liveAt): self
    {
        $this->hasLiveAt = true;
        $this->liveAt = $liveAt;

        return $this;
    }

    /**
     * @internal
     */
    public function hasLiveAt(): bool
    {
        return $this->hasLiveAt;
    }

    /**
     * @internal
     */
    public function getLiveAt(): ?\DateTimeImmutable
    {
        return $this->liveAt;
    }

    public function liveUntil(?\DateTimeImmutable $liveUntil): self
    {
        $this->liveUntil = $liveUntil;

        return $this;
    }

    /**
     * @internal
     */
    public function getLiveUntil(): ?\DateTimeImmutable
    {
        return $this->liveUntil;
    }

    public function redirectTo(string $routeName): self
    {
        $this->redirectTo = $routeName;

        return $this;
    }

    /**
     * @internal
     */
    public function takeRedirectTo(): ?string
    {
        $routeName = $this->redirectTo;
        $this->redirectTo = null;

        return $routeName;
    }

    public function linkRoute(string $property, ?string $routeName = null, PageBuilder|self|null $page = null): self
    {
        $this->routeLinks[] = RouteLink::to($property, $routeName, $page);

        return $this;
    }

    /**
     * @internal
     *
     * @return list<array{string, string|PageBuilder|PageDataBuilder}>
     */
    public function getRouteLinks(): array
    {
        return $this->routeLinks;
    }

    /**
     * @param string|int|array<string|int>|null $key
     */
    public function linkIri(string $property, string|int|array|null $key = null, string|PageBuilder|null $page = null, ?string $layout = null, string|self|null $pageData = null, string|PageBuilder|self|null $route = null): self
    {
        $this->iriLinks[] = IriLink::to($property, $key, $page, $layout, $pageData, $route);

        return $this;
    }

    /**
     * @internal
     *
     * @return list<IriLink>
     */
    public function getIriLinks(): array
    {
        return $this->iriLinks;
    }

    public function onRoutesCreated(\Closure $cb): self
    {
        $this->onRoutesCreated = $cb;

        return $this;
    }

    /**
     * @internal
     */
    public function getOnRoutesCreated(): ?\Closure
    {
        return $this->onRoutesCreated;
    }

    /**
     * @internal
     */
    public function setChildPageRefs(array $refs): void
    {
        $this->childPageRefs = $refs;
    }

    /**
     * @internal
     */
    public function getChildPageRefs(): array
    {
        return $this->childPageRefs;
    }

    public function getPageData(): AbstractPageData
    {
        return $this->pageData;
    }

    public function getRoute(): ?Route
    {
        return ($this->existingPageData ?? $this->pageData)->getRoute();
    }

    public function withoutRoute(): self
    {
        $this->withoutRoute = true;

        return $this;
    }

    /**
     * @internal
     */
    public function isWithoutRoute(): bool
    {
        return $this->withoutRoute;
    }

    /**
     * @internal
     */
    public function setExistingPageData(AbstractPageData $pageData): void
    {
        $this->existingPageData = $pageData;
    }
}
