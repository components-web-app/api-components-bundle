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

/**
 * @internal
 */
enum FixtureLoadPhase
{
    case PersistDeclaredContent;
    case RunNestedClosures;
    case WriteRoutes;
    case LinkRoutesAndRunCallbacks;
    case PlaceComponents;
}
