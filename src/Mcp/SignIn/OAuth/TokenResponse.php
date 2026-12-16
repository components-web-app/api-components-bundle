<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Cwa\ApiBundle\Mcp\SignIn\OAuth;

use Cwa\ApiBundle\Mcp\SignIn\SignInUrls;
use League\OAuth2\Server\Entities\AccessTokenEntityInterface;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;

final class TokenResponse extends BearerTokenResponse
{
    protected function getExtraParams(#[\SensitiveParameter] AccessTokenEntityInterface $accessToken): array
    {
        return ['scope' => implode(' ', SignInUrls::PERMISSIONS)];
    }
}
