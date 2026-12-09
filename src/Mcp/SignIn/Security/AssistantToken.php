<?php

/*
 * This file is part of the Silverback API Components Bundle Project
 *
 * (c) Daniel West <daniel@silverback.is>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Silverback\ApiComponentsBundle\Mcp\SignIn\Security;

use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class AssistantToken extends PostAuthenticationToken
{
    public const string CONNECTION = 'cwa_assistant_connection';
    public const string CLIENT_NAME = 'cwa_assistant_client_name';
    public const string LIVE_CHANGES = 'cwa_assistant_live_changes';
}
