<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp;

use Silverback\ApiComponentsBundle\ApiResource\ComponentGroupOrder;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractComponent;
use Silverback\ApiComponentsBundle\Entity\Core\AbstractPageData;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentGroup;
use Silverback\ApiComponentsBundle\Entity\Core\ComponentPosition;
use Silverback\ApiComponentsBundle\Entity\Core\Layout;
use Silverback\ApiComponentsBundle\Entity\Core\Page;
use Silverback\ApiComponentsBundle\Entity\Core\Route;

final class ContentClasses
{
    public const array ALL = [
        Page::class,
        AbstractPageData::class,
        Layout::class,
        ComponentGroup::class,
        ComponentPosition::class,
        AbstractComponent::class,
        Route::class,
    ];

    public const array RESPONSES = [
        ComponentGroupOrder::class,
    ];

    public static function contain(string $class): bool
    {
        foreach (self::ALL as $contentClass) {
            if (is_a($class, $contentClass, true)) {
                return true;
            }
        }

        return false;
    }
}
