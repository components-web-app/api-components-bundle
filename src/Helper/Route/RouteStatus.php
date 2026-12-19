<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\Route;

enum RouteStatus: string
{
    case Live = 'live';
    case Scheduled = 'scheduled';
    case NotLive = 'not_live';
    case Ended = 'ended';
    case NoRoute = 'no_route';
    case PublicWithoutRoute = 'public_without_route';
}
