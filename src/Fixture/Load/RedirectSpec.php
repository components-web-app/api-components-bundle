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

use Silverback\ApiComponentsBundle\Entity\Core\Route;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageBuilder;
use Silverback\ApiComponentsBundle\Fixture\Builder\PageDataBuilder;

/**
 * @internal
 */
final class RedirectSpec
{
    public private(set) ?Route $route = null;

    public function __construct(
        public readonly string $path,
        public readonly string|PageBuilder|PageDataBuilder $to,
        public readonly ?string $name,
    ) {
    }

    public function settle(Route $route): void
    {
        $this->route = $route;
    }
}
