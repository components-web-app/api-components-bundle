<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp;

use Cwa\ApiBundle\ApiResource\ComponentGroupOrder;
use Cwa\ApiBundle\Entity\Core\AbstractComponent;
use Cwa\ApiBundle\Entity\Core\AbstractPageData;
use Cwa\ApiBundle\Entity\Core\ComponentGroup;
use Cwa\ApiBundle\Entity\Core\ComponentPosition;
use Cwa\ApiBundle\Entity\Core\Layout;
use Cwa\ApiBundle\Entity\Core\Page;
use Cwa\ApiBundle\Entity\Core\Route;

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

    /**
     * @param class-string $class
     */
    public static function nameOf(string $class): string
    {
        return str_replace('Abstract', '', (new \ReflectionClass($class))->getShortName());
    }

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
