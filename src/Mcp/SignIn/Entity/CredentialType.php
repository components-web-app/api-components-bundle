<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Entity;

/**
 * @internal
 */
enum CredentialType: string
{
    case Code = 'code';
    case Access = 'access';
    case Refresh = 'refresh';
}
