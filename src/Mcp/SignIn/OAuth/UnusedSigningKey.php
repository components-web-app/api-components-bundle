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

use League\OAuth2\Server\CryptKeyInterface;

final class UnusedSigningKey implements CryptKeyInterface
{
    public function getKeyPath(): string
    {
        return '';
    }

    public function getPassPhrase(): ?string
    {
        return null;
    }

    public function getKeyContents(): string
    {
        return '';
    }
}
