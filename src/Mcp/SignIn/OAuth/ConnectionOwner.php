<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\OAuth;

use League\OAuth2\Server\Entities\Traits\EntityTrait;
use League\OAuth2\Server\Entities\UserEntityInterface;

final class ConnectionOwner implements UserEntityInterface
{
    use EntityTrait;

    /**
     * @param non-empty-string $connectionId
     */
    public function __construct(string $connectionId)
    {
        $this->setIdentifier($connectionId);
    }
}
