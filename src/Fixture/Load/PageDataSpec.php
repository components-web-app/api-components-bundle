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

use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageDataBuilder;

/**
 * @internal
 */
final readonly class PageDataSpec implements RoutableSpec
{
    public function __construct(
        public PageDataBuilder $builder,
        public ?string $templateRef,
        public ?string $route,
        public ?string $routeName,
    ) {
    }

    public function entity(): AbstractPageData
    {
        return $this->builder->getPageData();
    }

    public function attach(Route $route): void
    {
        $route->setPageData($this->entity());
    }

    public function generatesRoute(): bool
    {
        return true;
    }

    public function redirectLabel(): string
    {
        $pageData = $this->entity();

        return \sprintf('the page data "%s"', $pageData->getTitle() ?? $pageData::class);
    }
}
