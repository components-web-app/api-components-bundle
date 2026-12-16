<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Tests\Maker\Fixture;

use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\Route;

class ReadOnlyLabelNavigationLink extends AbstractComponent
{
    public private(set) ?string $label = null;

    public ?Route $route = null;
}
