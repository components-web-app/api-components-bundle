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

use Silverback\ApiComponentsBundle\Security\AssistantAttributes;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;

final class AssistantToken extends PostAuthenticationToken
{
    public const string CONNECTION = AssistantAttributes::CONNECTION;
    public const string CLIENT_NAME = AssistantAttributes::CLIENT_NAME;
    public const string LIVE_CHANGES = 'cwa_assistant_live_changes';
}
