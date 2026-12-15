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

use Silverback\ApiComponentsBundle\Entity\Core\AbstractPage;
use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageDataBuilder;

/**
 * @internal
 */
interface RoutableSpec
{
    public PageBuilder|PageDataBuilder $builder { get; }

    public ?string $route { get; }

    public ?string $routeName { get; }

    public function entity(): AbstractPage;

    public function attach(Route $route): void;

    public function generatesRoute(): bool;

    public function redirectLabel(): string;
}
