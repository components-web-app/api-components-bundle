<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Entity\Utility;

use Silverback\ApiComponentsBundle\Entity\Core\Route;

interface LinkInterface
{
    public ?Route $route { get; }

    public ?string $rawPath { get; }
}
