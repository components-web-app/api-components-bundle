<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Fixture\Load;

use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;
use Cwa\ApiBundle\Fixture\Builder\PageBuilder;

/**
 * @internal
 */
final readonly class PageSpec implements RoutableSpec
{
    public function __construct(
        public PageBuilder $builder,
        public string $layoutRef,
        public ?string $route,
        public ?string $routeName,
        public bool $isTemplate,
    ) {
    }

    public function entity(): Page
    {
        return $this->builder->getPage();
    }

    public function attach(Route $route): void
    {
        $route->setPage($this->entity());
    }

    public function generatesRoute(): bool
    {
        return !$this->isTemplate;
    }

    public function redirectLabel(): string
    {
        return \sprintf('the page "%s"', $this->entity()->reference);
    }
}
