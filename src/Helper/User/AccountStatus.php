<?php

/*
 * This file is part of the CWA API Bundle
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Helper\User;

enum AccountStatus: string
{
    case Active = 'active';
    case Unverified = 'unverified';
    case Disabled = 'disabled';
}
